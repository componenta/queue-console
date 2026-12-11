# Componenta Queue Console

Console commands and process supervision for `componenta/queue`. The package
provides a worker loop, graceful SIGTERM/SIGINT handling and bounded failure
administration. Core `Worker` continues to own decoding, handling, retries and
settlement. Console does not implement another message bus or transport.

Requires **64-bit PHP 8.5.13+ within 8.x**, JSON, `componenta/queue:^1.0` and
`symfony/console:^7.4 || ^8.0`. The console commands run on Windows. The
worker subscribes to SIGTERM and SIGINT on POSIX when PCNTL is available.

The production manifest targets the published Queue line. Use the development
fixture below to test a reviewed local checkout.

## Register the commands lazily

The application supplies two independent factories:

- `Closure(string $queueName): WorkerSession`, returning a **fresh** session for
  the requested configured queue.
- `Closure(string $queueName): FailedMessageStoreInterface`, returning the failed
  message store bound to that configured destination.

Constructing these closures and registering the commands must not open queue
connections. Resolve the receiver, codec, handler and retry policy inside the
worker closure. Resolve only the failure store inside the administration closure.
Do not return a previous, closed worker session from a factory.

```php
use Componenta\Queue\Console\Command\FailureDiscardCommand;
use Componenta\Queue\Console\Command\FailureListCommand;
use Componenta\Queue\Console\Command\FailureRedriveCommand;
use Componenta\Queue\Console\Command\FailureShowCommand;
use Componenta\Queue\Console\Command\WorkCommand;
use Componenta\Queue\Console\WorkerSession;
use Componenta\Queue\FailedMessageStoreInterface;
use Symfony\Component\Console\Application;

// These lazy factories are supplied by your application bootstrap.
/** @var Closure(string): WorkerSession $openWorker */
/** @var Closure(string): FailedMessageStoreInterface $openFailureStore */

$application = new Application('Application console');
$application->addCommand(new WorkCommand($openWorker));
$application->addCommand(new FailureListCommand($openFailureStore));
$application->addCommand(new FailureShowCommand($openFailureStore));
$application->addCommand(new FailureRedriveCommand($openFailureStore));
$application->addCommand(new FailureDiscardCommand($openFailureStore));
$application->run();
```

The commands use Symfony's `AsCommand` metadata and can also be registered through
an application's lazy command registry. `componenta/app-console` follows this
same command/factory pattern; its optional configuration belongs in the separate
`componenta/queue-app` integration.

The worker factory constructs the concrete session from the normal core services:

```php
return new WorkerSession(
    receiver: $receiver,
    codec: $codec,
    handler: $handler,
    retryPolicy: $retryPolicy,
    logger: $logger, // Optional; the default is a NullLogger.
);
```

`WorkerSession` keeps the receiver paired with its core worker, and exposes only
`processOne()` and `close()`. It prevents work after closing and invalidates itself
before fallible resource cleanup. The factory owns cleanup of any resources it
opens before it can return a complete session.

Command constructors, discovery, `list`, and every `--help` path resolve neither
factory. Numeric options are validated before a factory is invoked. Failure
administration does not create a worker or receive a delivery.

## Run a worker

```sh
php bin/console queue:work orders \
  --max-messages=1000 \
  --max-runtime-ms=3600000 \
  --memory-limit-bytes=134217728 \
  --idle-wait-ms=500
```

| Option | Meaning |
|---|---|
| `queue` | Required application-configured queue name; there is no implicit default destination |
| `--max-messages` | Maximum completed core delivery steps; omitted disables this limit; zero stops before session creation |
| `--max-runtime-ms` | Monotonic elapsed runtime limit in milliseconds; omitted disables it; zero stops before session creation |
| `--memory-limit-bytes` | PHP allocated-memory ceiling in bytes; omitted disables it; zero stops before session creation |
| `--idle-wait-ms` | Positive idle polling interval, default 1000 ms |
| `--stop-when-empty` | Stop after a single `Idle` result |

Integers are decimal, non-negative and checked without overflowing or converting
to floating point. Leading zeros retain their decimal meaning. Runtime and idle
milliseconds are limited to `RunOptions::MAX_MILLISECONDS`
(9,223,372,036,854 ms). A negative, overflowing, fractional or scientific-notation
value fails before lazy composition. The idle interval must be positive, so an
empty queue does not silently become an unbounded busy loop.

`Acknowledged`, `RetryScheduled` and `Failed` each count as one processed delivery.
The count is not the number of unique message IDs, successful business operations
or published retry successors. `Idle` does not count. An adapter may perform
bounded recovery maintenance during an idle poll; `--stop-when-empty` therefore
does not prove that the destination is globally empty.

Each receive is a zero-wait core poll. Idle waiting happens outside the transport
and outside transactions, in chunks of at most 50 ms. The loop rechecks stop and
resource limits between those chunks. A transport's own I/O may still block and
needs its separately configured connection and operation deadlines.

Runtime uses `hrtime()` through `ProcessRuntimeInterface`, independently of wall
clock changes, message timestamps and database lease clocks. Memory measurement
uses `memory_get_usage(true)`: it measures PHP's allocated memory, not process RSS
or all native extension allocations.

Limits are **soft acquisition limits**. They are checked before creating a session,
again after the factory returns, and before each subsequent poll. A delivery
already being handled is completed even if its handler crosses a runtime or
memory threshold. There is no safe general-purpose interruption of arbitrary
synchronous PHP code. The CLI suspends a configured PHP `max_execution_time`
while running the worker and restores the setting on exit, including if opening
a session or running the worker throws.

On a normal exit, the command prints one JSON report with `processed`,
`stoppedBecause` and `elapsedMilliseconds`. Stop reasons are `requested`,
`message_limit`, `runtime_limit`, `memory_limit`, and `empty_poll`. Expected limit
or signal exits return status 0.

## Signals and ownership

`WorkCommand` subscribes to SIGTERM and SIGINT through the actual Symfony
Application signal registry. Its callback only sets a `StopRequest` flag and
returns control to the running operation. It performs no logging, SQL,
acknowledgment or resource cleanup from the signal callback.

After observing stop, the loop starts no new receive. If a receive was already in
progress and returns a delivery, that delivery is drained through the ordinary
core worker before closing. A handler in progress finishes, the worker performs
its selected settlement, and the loop closes the session in `finally`. PHP
without PCNTL uses the same polling loop and configured stop limits. A forced
process termination relies on the queue adapter's delivery recovery.

Run the command through a Symfony `Application` to install its handlers; calling
`Command::run()` directly is not the Symfony signal-registration lifecycle.
The package does not configure a global alarm or replace application handlers
outside that command lifecycle.

Use the supervisor's grace period for a final hard-stop policy. Lease duration,
cooperative renewal and the grace period must suit the workload. SIGKILL, process
crashes and host failure can bypass all cleanup. Durable recovery remains the
transport's responsibility, and handler effects must tolerate redelivery where
the application requires that safety.

## Infrastructure errors and cleanup

The loop never retries an infrastructure-failed worker or resumes a closed
session. The core worker closes on an infrastructure exit; Console also owns
final cleanup for every normal or exceptional loop exit. Closing is idempotent
and does not acknowledge unfinished work.

The programmatic `WorkerLoop::run()` propagates the original execution error when
cleanup succeeds, and the original close error when cleanup alone fails. When
both execution and final cleanup fail, `WorkerRunException` preserves both as
`runError` and `closeError`, with the execution error as its exception cause.
An existing core `ProcessingException` remains intact, including its handler,
infrastructure and close causes.

Commands return status 1 for runtime, transport, absence and state-conflict
failures, and status 2 for invalid input. Errors are JSON on stderr when the
output supports a separate error stream. Default diagnostics include exception
classes and transport outcome, and preserve the categories of aggregated causes.
They do not print exception messages, traces, bodies or headers, including at
verbose output levels. Use the programmatic exception APIs and an explicitly
controlled application logging policy when deeper diagnostics are needed.

An `Indeterminate` outcome is not a request to retry the same handler. Stop the
process and recover with a new session according to the adapter's guarantees.
The Console package never chooses an opposite disposition as cleanup.

## Inspect and resolve failed messages

```sh
php bin/console queue:failed:list orders --limit=50 --status=pending
php bin/console queue:failed:list orders --limit=50 --status=pending --cursor='OPAQUE_CURSOR'
php bin/console queue:failed:show orders FAILURE_ID
php bin/console queue:failed:show orders FAILURE_ID --include-body --body-limit-bytes=4096
php bin/console queue:failed:show orders FAILURE_ID --include-diagnostics
php bin/console queue:failed:redrive orders FAILURE_ID --delay-ms=5000
php bin/console queue:failed:discard orders FAILURE_ID
```

`list` requests exactly one page, with a default of 50 and a maximum of 500
summaries. It returns `items` and `nextCursor`; there is no implicit all-pages loop
or bulk mutation. Status is one of `pending`, `redriven`, `discarded`, or omitted
for all. Cursors remain opaque and must be reused with the same store and filter.

Failure IDs and cursors are accepted as non-empty UTF-8 tokens and forwarded
unchanged, including characters JSON represents with escapes. The commands do
not trim or normalize them. Pass the decoded token as one command-line argument;
JSON escaping is not part of the token. Queue names and status values still
require text without control characters. The shell and operating system retain
their normal argument restrictions; no binary-token encoding is introduced.

`show` defaults to the summary, delivery counters, body byte length and header
count. It does not output message bytes, header values or stored exception
diagnostics. `--include-body` adds a base64 preview and an explicit truncation
flag. Its limit defaults to 65,536 bytes and is bounded to 1–1,048,576 bytes.
The store's `find()` still materializes the failure record according to its own
storage limits; the preview bound limits CLI output, not backend retrieval.
`--include-diagnostics` adds the bounded diagnostics deliberately stored in
`FailureDetails`. Raw headers remain available through the core store API.

All data output is JSON written with Symfony formatting disabled. JSON escapes
terminal control characters; stored `<error>`-like text cannot become Console
markup. Body output is base64 so arbitrary binary bytes do not become terminal
instructions. Explicit payload/diagnostic output can still contain sensitive
business data and belongs in an appropriately controlled terminal or file.

Malformed UTF-8 from a failure store is never substituted in an identifier or
cursor. JSON encoding fails before any successful record is printed; the command
returns status 1 with a safe `JsonException` diagnostic. The CLI does not add a
binary-token protocol. The normal in-memory and Cycle identifiers and cursors
continue to work unchanged. An exception class name that itself contains invalid
UTF-8 is reported as `Throwable` so the error path remains valid JSON.

Redrive and discard affect the single supplied failure ID. They report success
only after the store returns successfully and preserve its idempotency/conflict
semantics. Redrive preserves the original logical identity and raw message. A
different repeated delay conflicts; discard cannot cancel a later redriven run.
No command silently changes an envelope, automatically re-enqueues pending
failures, or deletes transport history. The application owns administrative
authorization and the configured destination allowlist.

## Programmatic supervision

```php
use Componenta\Queue\Console\RunOptions;
use Componenta\Queue\Console\StopRequest;
use Componenta\Queue\Console\WorkerLoop;

$stop = new StopRequest();
$report = (new WorkerLoop())->run(
    open: fn () => $openWorker('orders'),
    options: new RunOptions(maxMessages: 100, maxRuntimeMilliseconds: 60_000),
    stop: $stop,
);
```

`WorkerLoop` is concrete orchestration. `ProcessRuntimeInterface` separates
monotonic time, memory and waiting from that orchestration so limits can be
verified deterministically. It is not a business clock. A custom runtime must
return non-negative monotonic nanoseconds, meaningful memory bytes, and a sleep
that may return early on interruption. A `StopRequest` belongs to one run; a new
command invocation uses a new stop request and a new worker session. Stop state
is finalized even when Symfony rejects the input before command execution; an
early signal belonging to the current invocation is still honored.
Symfony's next signal subscription starts a fresh lifetime even if an application
event disabled the preceding command or received a signal while handling its
error. Inspecting signal subscriptions during an active command does not clear
an already requested stop.

## Move a CQRS Transport worker to Queue

Register `WorkCommand` in the application instead of the CQRS Transport Console
provider. With App Console, register a service factory for `WorkCommand::class`
and add that service ID to `console.commands`. Let the command open a fresh
`WorkerSession` with the receiver for the selected destination and the
`cqrs-queue` handler for the same destination.

Call `queue:work <destination>` and pass the name explicitly, including
`default` if that is the configured destination. Translate deployment options
when changing the process command.

| CQRS Transport Console option | Queue Console option |
|---|---|
| `--limit` | `--max-messages` |
| `--time-limit` | `--max-runtime-ms`, in milliseconds |
| `--memory-limit` | `--memory-limit-bytes`, in bytes |
| `--sleep` | `--idle-wait-ms`, in milliseconds |

Convert seconds to milliseconds and multiply the old memory value by 1,048,576
to obtain bytes. A worker uses a positive idle interval. Update tooling that reads the old
console output to consume the JSON report and the exit statuses described above.

## Measuring worker supervision

After installing the development dependencies, run `composer bench` or
`php -d opcache.enable_cli=0 benchmarks/WorkerLoopWorkload.php`.
The bounded workload compares direct core processing with the Console loop using
only a message limit and using message, runtime and memory limits together.
It reports seven samples of 2,000 consumed messages per subject, rotates subject
order, and checks actual handling, acknowledgment, stop reason and final queue state.
Publication is setup outside the measured region; consumption and session close
are included. The 256-byte body, fixed queue clock and process settings are
reported with the JSON results. These are local CPU costs without database,
network, business effects or signal latency; no timing threshold is asserted.

## Development and executed checks

The production dependency constraint stays `componenta/queue:^1.0`. For local work
against an explicitly reviewed checkout:

```sh
php tools/development-manifest.php ../componenta-queue '^8.0'
COMPOSER=composer.dev.json composer update --prefer-dist
COMPOSER=composer.dev.json composer check
```

The generator derives an ignored `composer.dev.json` with a `^1.0@dev`
requirement for the local Queue checkout. Clock and Backoff come from their
published releases.
The optional last argument selects `^7.4` or `^8.0` for compatibility checks.
The generated manifest, lock file and vendor directory remain local development
artifacts. CI resolves the published Queue and Backoff tags from GitHub and
checks the lowest and latest allowed graphs in both supported Symfony lines.

Initial local acceptance on PHP 8.5.13:

| Dependency line | Executed behavior suite | Static analysis |
|---|---|---|
| Symfony Console 8.1.12 | 43 tests, 191 assertions | PHPStan maximum level, no errors |
| Symfony Console 7.4.24 | 43 tests, 191 assertions | PHPStan maximum level, no errors |

The follow-up audit passed **47 tests / 201 assertions** on Symfony Console
8.1.12, with maximum-level PHPStan and PSR-12 checks. Its additional regressions
cover pre-execution signal state, exact output identifiers/cursors, and an
encodable diagnostic for a byte-oriented PHP exception class name. CI repeats
the complete updated suite on both dependency lines.

A later event-lifecycle review passed **51 tests / 221 assertions** on Symfony
Console 8.1.12, with maximum-level PHPStan and PSR-12 checks. Real application
events and SIGTERM reproduce cancellation before `Command::run()` and an error
listener after its cleanup. The regressions also preserve an early current-run
signal and a requested stop during signal-subscription inspection.

A subsequent opaque-token review passed **60 tests / 256 assertions** on Symfony
Console 8.1.12, with maximum-level PHPStan and PSR-12 checks. Its regressions
reuse JSON-decoded cursors and failure IDs containing escaped control characters
for pagination, inspection, redrive and discard. Empty and malformed UTF-8
tokens still fail before resolving a store, and queue labels retain their
control-character restriction.

The suite verifies actual command help/list laziness, resource limits, zero and
overflow inputs, failure pagination and explicit output, state conflicts,
infrastructure/cleanup causes and six independent PHP process signal scenarios.
Those processes use a real Symfony Application and receive actual SIGTERM/SIGINT
from the parent. Parent/child barriers prove the handler or receive remains in
flight after the signal, then prove completion, acknowledgment, final close and
absence of a subsequent poll. Assertions stay in the parent, outside handlers
the worker may catch.

Tests use the core in-memory adapter to isolate Console behavior; they are not
additional PostgreSQL durability or external side-effect proofs. The durable
adapter has its own separate real-database suite. No performance throughput or
universal handler timeout is inferred from these tests.

Primary references: [core behavior](https://github.com/componenta/queue/blob/e940a3c68aa31b890263b238af8758c8be522526/docs/specification.md),
[integration boundaries](https://github.com/componenta/queue/blob/e940a3c68aa31b890263b238af8758c8be522526/docs/integrations.md),
[Symfony signal lifecycle](https://symfony.com/doc/7.4/console.html#handling-signals),
and [PHP monotonic time](https://www.php.net/manual/en/function.hrtime.php).
