# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Scope

This is one XenForo add-on — `Hampel/Monolog`, "Monolog Logging Service". It sits at
`src/addons/Hampel/Monolog/` inside a XenForo install and is its own git repository; the install
around it is not, and any sibling add-ons beside it are other repositories.

Where the install has an `AGENTS.md` at its root, read it first — it carries the XF conventions,
the `_output`/`_data` boundary, the `cmd.php` command signatures and the per-add-on git layout.
This file covers only what is specific to this add-on.

## What this add-on is

**A service for other add-ons, not a feature.** It registers a `monolog` sub-container on the XF
app so any add-on can log through Monolog without bundling it, and adds nothing to the public side
of a forum. `README.md` is the consumer-facing guide.

**The public API is one method returning a PSR-3 logger:**

```php
$logger = \XF::app()->get('monolog')->channel('myaddon');   // Psr\Log\LoggerInterface
```

**That return type is the contract, and nothing Monolog-specific is.** Consumers — and the Composer
packages they hand the logger to — type against `Psr\Log\LoggerInterface`, so the Monolog major
version stays an internal detail. Do not widen the API with methods that return Monolog classes.

Consumers treat the add-on as optional: none names it in `addon.json` `require`. So they check
`$container->offsetExists('monolog')` and fall back to `Psr\Log\NullLogger`, which XenForo core
ships. Anything that breaks that pattern breaks them.

Two 4.x entry points survive as deprecated shims, and `tests/` pins both:

- **`newChannel($name)`** — an alias for `channel()`. Every consumer written against 4.x calls it.
- **`Helper\Log`** — static PSR-3 methods on the `xenforo` channel, documented since 2.1.0.

Add-ons wanting more than a logger — their own handlers or processors — use the
`hampel_monolog_setup` code event, which is the one surface that exposes Monolog types.

The moving parts, and where each is wired:

| piece | registered by | does |
|---|---|---|
| `SubContainer/MonologApi.php` | `Listener::appSetup` (`app_setup`) as `$container['monolog']` | builds handlers, processors and the base logger from the options; hands out channels |
| `Handler/LazyHandler.php` | `MonologApi`, around the email stack | defers building a handler until a record reaches its level |
| `Handler/XenForoMailHandler.php` | inside that `LazyHandler` | sends records through XF's own `Mail`, on 2.2 and 2.3 alike |
| `Processor/VisitorProcessor.php` | `MonologApi`, behind `monologAddVisitorExtra` | adds `extra.visitor` |
| `Processor/ContextProcessor.php` | `MonologApi`, when the format is `json` | adds `extra.schema`, `extra.site` and `extra.app` |
| `Option/*.php` | the `callback` edit format and validation of every option in `_output/options/` | getters that read `config.php` first, then the option, then a default; and each option's renderer |
| `Config.php` | nothing — static calls | reads `$config['monolog']`, including level names |
| `XF/Admin/Controller/Tools.php` | class extension of `XF\Admin\Controller\Tools` | the ACP *Test Monolog* page |
| `Test/*.php` | `Listener::appAdminSetup` as the `monolog.test` factory | the routine that page runs |
| `Check/HealthCheck.php` | nothing — `monolog:validate` constructs it, and so may an admin API add-on | the checks `monolog:validate` prints, as rows of outcome, label and detail |

**`Listener::adminApiRedaction()` declares the add-on's secrets** — the Slack webhook, as
`monologSlack.webhook` and as `monolog.slack.webhook` under `$config['monolog']` — for an admin
API add-on that reports a forum's settings with secrets removed. Nothing depends on that add-on:
an event nobody defines never fires. **A new option, a new member of an array option, or a new
`config.php` key must be decided in the same commit** — declared, or added to
`SecretsDeclarationTest::NOT_SECRETS` with its reason. The test fails on a member that reads like
a credential as well as an id, because this add-on's one secret is a member.

**`Listener::adminApiValidate()` declares `monolog:validate`'s checks** to the same add-on, which
runs the ones marked `api` over HTTP and returns their outcomes, never their text. That is why the
checks live in `Check/HealthCheck.php` and not in the command: the endpoint calls its public
methods by name, and one class is what keeps the two callers from drifting. **Every check that only
reads is marked `api`; `stack()` is not**, because it calls `config.php`'s factories, which are
arbitrary code. The level sweep stays in the command, since it sends. **A new check is declared in
the same commit that adds it** — `ValidateDeclarationTest` fails otherwise, and also pins which
checks are API-safe. `get*` methods on `HealthCheck` are helpers for the command, not checks.

**`Test/` is not the PHPUnit suite.** It is the ACP diagnostic behind *Tools > Checks and tests >
Test Monolog*, which writes one message at every level so an admin can see where they land. The
PHPUnit suite is `tests/`; `TESTING.md` says what it covers and what it cannot.

## How a channel is built

**One base logger per request, built from the options and never modified afterwards.** A channel
is `withName()` of it — a clone sharing the same handler and processor objects — cached by name, so
asking twice returns the same logger and every channel writes through one file handle and one
email buffer.

**The stack is assembled in one place, before the base `Logger` exists**: built-in handlers and
processors, then `config.php`'s, then `hampel_monolog_setup`. The event fires once, inside the
`logger` container closure, with the handler and processor arrays by reference — `SetupEventTest`
fails if it moves after construction. The id is prefixed because code event ids are global, and a
bare `monolog_setup` is a name XenForo could one day claim. There is no `xf-make` command for code
events: the definition is hand-written in `_output/code_events/`, and `_metadata.json`'s hash is an
md5 of the file.

**Never push a handler or processor onto the base logger or a channel.** 4.x did exactly that,
building its default logger by pushing handlers onto a shared instance, so whether a logger
carried them depended on what had already been resolved in the request, and records could be
written twice. Anything that needs to change the stack changes the list it is built from.

The stack, from `MonologApi::initialize()`:

- **file** — a `StreamHandler` at `file.path` if `config.php` sets one, otherwise
  `internalDataPath` plus the `monologLogFile` name; level from `FileMinimumLogLevel::get()`
  (default `WARNING`). Formatted by `file.formatter` if set, as JSON when `LogFormat::get()` is
  `json`, otherwise as a line with the date forced back to Monolog 1's `Y-m-d H:i:s`, because
  existing parsers expect it;
- **email** — a `LazyHandler` around a `DeduplicatingHandler` around `XenForoMailHandler`, when
  `SendEmail::isEnabled()`. Level from `EmailMinimumLogLevel::get()` (default `ERROR`); the
  recipient falls back to the board's `contactEmailAddress`;
- **slack** — a `LazyHandler` around a `DeduplicatingHandler` around `XenForoSlackHandler`, when
  `SlackWebhook::isEnabled()` (on, and an https webhook). It posts through XenForo's HTTP client
  with a 5-second timeout, not Monolog's `SlackWebhookHandler`, which uses raw cURL with no timeout
  and throws after five retries — a slow Slack would hang the page and an unreachable one break the
  caller. A failure goes to `\XF::logError()` **with the webhook replaced by `[webhook]`**: Guzzle
  puts the URL in its messages, and the URL is the credential. Nothing prints the webhook —
  `monolog:config` and the locked option show only that it is set;
- **per-channel levels** — when a section's `channels` in `config.php` lists any, its handler is
  built at the lowest of them and wrapped in a `ChannelLevelHandler`, which decides each record by
  its own channel. **Its `isHandling()` must pass the lowest level when the record has no
  channel**: Monolog 2's `Logger` asks with `['level' => $level]` alone, so the section level there
  drops a raised channel's records before `handle()` sees whose they are. Monolog 3 passes the
  whole record, so only the Monolog 2 suite catches it. Without `channels` nothing is wrapped;
- **processors** — `ContextProcessor` when the format is `json`; `RequestIdProcessor` when the
  format is `json` or *Add Request ID* is on; then Monolog's `WebProcessor` and `VisitorProcessor`,
  each behind its option. **A server-supplied request id is trusted only if it is shaped like an
  id** — a header value lands in the log, so a newline in one would forge a line.

**`ContextProcessor` runs for JSON output only, deliberately.** Its fields exist for a log store
holding several forums; a line log is one forum's file read by a person, where all three are
implied, and adding them would change every line existing readers parse. `extra.app` reports
`job` whenever `Job\Manager` is running one — read from its protected `runningJob` through a bound
closure, and only if something already built the manager. **Bump `ContextProcessor::SCHEMA` when
the meaning of an existing field changes**; adding a field does not need it.

**`$config['monolog']` in `config.php` wins over every option, one key per option.** The
layout is documented on `Config` and in the README: a `file` section (`path`, `format`, `level`,
`formatter`), an `email` section (`to`, `level`, `subject`, `dedup`), and `visitor`, `web` and
`site`, plus `handlers` and `processors`. **Read settings through the option classes' getters,
never through `\XF::options()` directly** — the getter is what puts `config.php` first, so a
direct read silently ignores the server owner. A value the getter cannot use is ignored, and the
option decides.

**An option `config.php` sets is locked on the options page, and the lock is a correctness
measure, not a nicety.** `OptionController::actionUpdate()` saves `false` for every option on the
page's `options_listed` list whose input sent nothing, so a merely disabled field would wipe the
stored value on every save. Every option therefore renders through
`AbstractConfigurableOption::renderOption()`: when locked it shows the value in force and *Set in
config.php*, with no input and **without `listedHtml`**, so the option is never listed; and its
`verifyOption()` keeps the stored value for a save that arrives some other way. `OptionsPageTest`
has a test for each layer and a save through the real controller that needs both removed to fail.
A new option must extend `AbstractConfigurableOption` and use the `callback` edit format, or it
reopens the trap.

**Switching a section off in `config.php` locks every option in it.** An option's `DEPENDS_ON`
names its section, `file`, `email` or `slack`; when `Config::enabled()` returns `false` for that
section the option renders as *Not used* and is locked the same way. Only `config.php` does this —
switching a section off on the options page leaves its options editable. A new option in one of
those sections must set `DEPENDS_ON`.

`handlers`, `processors` and `file.formatter` are **callables** — `config.php` is read before
`XF\App::setup()` registers this add-on's autoloader, so an object built there is a "class not
found" fatal, which is also why `$config['fsAdapters']` takes callables. `MonologApi::fromConfig()`
calls each one when the logger is built and skips, with `\XF::logError()`, any entry that is not
callable or builds the wrong type, so a `config.php` mistake cannot take down every page that
logs.

**The log file option must stay inside `internal_data`.** Any admin with option permission can
set it, and the file receives log lines that can carry user-supplied text — so a path into the
web root is a way to plant a script. `LogFile::isInsideInternalData()` refuses leading slashes,
drive letters, stream wrappers and `..` segments, both in `verifyOption()` on save and in
`getLogFile()` on read, since a value saved before 5.0 was never checked. Anywhere else is
`config.php`'s job, because only the server owner controls that file. Do not loosen this to make
an absolute path work from the options page.

**The email handler must not be built when a channel is.** Building it needs `$app->mailer()`,
which fires `mailer_transport_setup`; a mail add-on answering that event by asking for its own
channel re-entered channel construction and recursed until the stack ran out in 4.x.
`LazyHandler` checks the level without building, so the mailer is touched only by a record that
will be emailed. `LazyMailTest` pins it with `isCached('mailer')`.

**The request's records go out as one email, at shutdown.** `DeduplicatingHandler` is a buffer: it
flushes when closed — `register_shutdown_function` in production, an explicit `close()` in tests —
and skips a batch holding nothing new within `monologEmailDeduplicationTimeout`, using a store in
XF's temp directory. A record logged *during* the send lands in a buffer that is then cleared, so
it reaches the file but not the email.

**The store is read and written with `@`, deliberately, and `monolog:validate` checks it for that
reason.** A logging service must not take a page down over its own bookkeeping, so a store that
cannot be written fails open and silently: every record looks new, and every request that logs an
error sends — the flood the handler exists to prevent, arriving during an incident. The command's
*Deduplication* check is the only thing that says so; it warns rather than fails, since logging
still works. `MonologApi::deduplicationStore()` is the one place the path is built.

**`DeduplicatingHandler` is ours, not Monolog's `DeduplicationHandler`, because of what counts as
a repeat.** Monolog's test is level and message alone. Messages here are fixed strings with the
variable part in the context, so that test calls two different errors one, and two add-ons logging
the same sentence suppress each other. Ours keys on channel, level, message, and a discriminator:
the context's `fingerprint` if given, otherwise an `exception`'s class, file and line. It could
not be a subclass — Monolog 2's `isDuplicate()` and `appendRecord()` are private, and Monolog 3's
equivalents have other names and signatures. `DeduplicationTest` pins each part of the key, and
`LazyMailTest` fails if the buffer is cleared before the send rather than after.

**Every row this add-on writes to XenForo's server error log begins `Monolog: `.** That is a
contract with any add-on that mirrors the error log into a log channel: it skips rows by that
prefix. A logging failure reported without it is mirrored, alerted on through the handler that
just failed, and logged again — once per mirror run, for as long as the fault lasts.
`ConfigStackTest` scans the source for a `\XF::logError()` or `logException()` without it.

**A transport that logs every send cannot loop the email handler, for two reasons.** The buffer
takes its batch before sending and is cleared afterwards, so the record about the log email itself
is never emailed — at most one log email per request. And the guard below stops the loop even
unbuffered. `LazyMailTest` covers the Debug-level case, and fails if the buffer is removed.

**`XenForoMailHandler` also refuses to send while it is sending.** That static guard is what stops
a failing transport that logs its failure at `ERROR` from feeding back into itself when the handler
is used unbuffered; `XenForoMailHandlerTest` proves it without the buffer in the way.

**Every handler and processor here must run on Monolog 2 and Monolog 3.** XenForo's class loader
is consulted before any add-on's, so if XenForo itself provides Monolog, every `Monolog\` and
`Psr\Log\` class resolves to core's copy whatever this add-on bundles — and that copy may be
Monolog 3. Monolog 2 passes records as arrays and Monolog 3 as `LogRecord` objects, so:

- **leave record parameters untyped** — an untyped parameter satisfies both `array $record` and
  `LogRecord $record`; either type alone is a fatal declaration error under the other version;
- **read and assign `extra` whole** (`$extra = $record['extra']; … $record['extra'] = $extra;`) —
  `LogRecord` allows setting `extra`, but most of its fields are read-only;
- **use nothing Monolog 3 removed** — `Logger::getLevels()` is gone, which is why the level select
  carries its own table.

**Run the suite against Monolog 3 before committing any change to a handler or processor:**

```bash
composer install -d tests/monolog3      # first time; its vendor/ is gitignored
MONOLOG3=1 vendor/bin/phpunit
```

`tests/TestCase.php` repoints XenForo's own class loader at `tests/monolog3/vendor` for that run,
which is the order a XenForo that provides Monolog itself would load them in.
`Monolog3SimulationTest` fails if the switch is set and the classes still come from anywhere else,
so a green run is not a silent fallback to v2.

## Composer and the version floors

**`vendor/` is gitignored and required at runtime.** Resolving anything from the `monolog`
sub-container, and the log-level option callbacks that call `Monolog\Logger`, fail without it, so
`Setup::checkRequirements()` refuses to install when it is missing. Composer autoloading reaches
XF through `addon.json`'s `composer_autoload`. After a clone, from the add-on root:

```bash
composer install
```

**The floors are XenForo 2.2.0 and PHP 7.4, declared identically in three places** —
`addon.json` `require`, `composer.json` `require.php`, and the README. They drift independently
because nothing checks one against another, so change all three together or none.

The PHP floor is derived, not chosen. XF 2.2 enforces 7.0, Monolog 2 requires 7.2, and 7.4 is the
lowest PHP a XenForo instance has been built and tested on for these add-ons — declaring 7.2 would
promise something never run. **Raising it is a support decision, not a tidy-up**: it strands users
on older PHP at the previous major.

**`config.platform.php` is `8.3`, not the 7.4 floor, and `psr/log` is capped at `^1.1` to
compensate.** The pin governs the whole solve, and `hampel/xenforo-test-framework` requires PHP
8.3, so no pin at the floor can install the dev tools. So the runtime tree is constrained
explicitly instead: `monolog/monolog` `^2` resolves to a release needing 7.2, and the `psr/log`
cap holds it at the 1.x XenForo itself ships — without it the solve picks psr/log 3, which never
loads (core's copy wins) but makes the lock misstate what runs. `composer.json` cannot carry a
comment, so this paragraph is the record; after any `composer update`, re-check that every
runtime package still accepts 7.4:

```bash
python3 -c "
import json; l=json.load(open('composer.lock'))
for p in l['packages']: print(f\"  {p['name']:25} {p['version']:8} {p.get('require',{}).get('php','-')}\")"
```

**Monolog 3 cannot be used while XenForo bundles psr/log 1.** XF appends add-on autoloaders after
its own, so core's `Psr\Log\LoggerInterface` always wins, and Monolog 3's typed methods cannot
implement v1's untyped ones — a fatal error on first use. Monolog 2 accepts psr/log 1, 2 or 3.

## Commands

Run from the XenForo install root:

```bash
php cmd.php xf-dev:import --addon=Hampel/Monolog       # after hand-editing anything in _output/
php cmd.php xf-addon:build-release Hampel/Monolog      # release zip into _releases/
```

Options, the option group, phrases, the admin navigation entry, the admin template, the class
extension and both listeners all live in `_output/` and are edited there, then imported.

Tests run from the add-on root, against the XenForo install around it, on
`hampel/xenforo-test-framework`:

```bash
composer install                                  # first time; vendor/ is gitignored
vendor/bin/phpunit                                # whole suite
vendor/bin/phpunit --testsuite Feature            # one suite
vendor/bin/phpunit --filter EmailTest             # one class
```

**PHPStan runs on `hampel/xenforo-phpstan` at level max**, and every ignore in `phpstan.neon`
carries its reason. Three rules keep it there without breaking anything that runs:

- **Shipped code is typed in docblocks only.** The floor is PHP 7.4, several methods override
  XenForo's untyped ones, and a native type on a record breaks one Monolog or the other.
- **A record is Monolog's `Record` shape**, imported with `@phpstan-import-type Record from
  \Monolog\Logger`. PHPStan reads Monolog 2 only; Monolog 3's `LogRecord` offers the same keys
  through `ArrayAccess`, so the type holds for both, and `MONOLOG3=1` is what proves it.
- **Check what XenForo really passes before narrowing a `mixed`.** An option renderer's
  `inputName` is an `XF\PreEscaped`, and an `is_string()` guard emptied it; the options page
  test caught that, and is why a narrowing needs the suite run, not only PHPStan.

PHPStan analyses the tests at the 7.4 floor too, so anything 7.4 cannot declare goes in a docblock
there as well. Check the forum's generated stubs with `--check` rather than regenerating them,
since every add-on on the forum reads the same set:

```bash
vendor/bin/xenforo-phpstan generate --check
vendor/bin/phpstan analyse
```

**`monolog:config` and `monolog:validate`** (`Cli/Command/`) follow the convention the house uses
for `app:config` and `app:validate`: config reads and prints, validate exercises the real thing,
four outcomes (`[ ok ]`, `[warn]`, `[fail]`, and a blank `[    ]` for a check that did not apply),
exit 1 only on a failure, no check may end the run, and `--unattended` skips only the sends — the
level sweep — while the checks that are facts about the configuration run above it.

**`--strict` makes a warning exit 2, and does nothing else.** So: 0 fine, 1 failed, 2 warnings
only — **not** the monitoring-plugin order, where 1 is a warning. It is that way round so that 1
means failed with the flag, without it, and in every other tool that follows the `app:validate`
convention; and it is called `--strict` rather than `--monitor` so nobody takes it for
plugin-compatible. Agreed with the Event Logging add-on's session and decided by Simon on
2026-10-07. **Keep it a pure function of the tallies** — `RendersReport::checkExitCode()` — and
orthogonal to `--unattended`: a row that should be heard under `--strict` is a `[warn]` row
always, which is why a logger with no handlers warns rather than skips.

**Every record the sweep and the *Test Monolog* page write carries `'probe' => true`.** They log at
Error and above on purpose, so an alert over the log needs one filter that leaves all probes out,
whatever channel they use — the `monolog-validate` and `monolog-test` channels are kept, but a
channel name per add-on does not scale. A new probe carries the key too.

**The sweep counts only its own records** — `monolog-validate` channel, exact message, in the line
or JSON layout — because another record can quote one. A mail transport that logs its
transmissions writes the emailed copy, run id and all, into the same file; on a production forum
that read as "9 of 8". A line that mentions the run is reported, and a wrong count prints them.

**Extend `monolog:validate` whenever logging gains a new dependency on the environment** — as a
method on `Check/HealthCheck.php` returning rows, rendered by the command and declared to the Admin
API, as above. The
rendering is `Cli/RendersReport.php`, a copy of `hampel/console-report`'s layout, because that
package needs PHP 8.3: it pads with `mb_str_pad()`, native only from 8.3, and XenForo does not ship
the polyfill that supplies it below that. XenForo's own `symfony/console` is not the obstacle.
**The trait also holds `probe()`**, which wraps each check so none can end the run, and logs what
one throws under the command's `errorLogPrefix()` — abstract in the trait, so a command without
one does not load. It is kept free of anything Monolog-specific, so another add-on's copy differs
only in its namespace. **Its method and property names are `hampel/console-report`'s**, where that
package has one, so the copies and the package stay one vocabulary; add to it, do not rename it.

**XenForo 2.2's `symfony/console` is a fork that knows only the eight basic colours**, and throws
on `gray`. `monolog:config` died at its first annotation on 2.2 from Beta 4 until a sandbox run
found it; grey now goes only through `RendersReport::muted()`, and `CommandsTest` fails on a
literal tag. Any new style must exist in that fork, or fall back the same way.

**Two traps, both hit writing them, both fatal for every command in `cmd.php`, not only these.**
XenForo loads every add-on's command classes to list them, so a class that cannot load stops the
whole CLI:

- `xf-make:cli-command` scaffolds `extends XF\Cli\Command\AbstractCommand`, which does not exist on
  XenForo 2.2. Extend Symfony's `Command` directly, and return `0` / `1` rather than
  `Command::SUCCESS`, which XenForo 2.2's console fork may lack.
- A private helper named `run()` collides with `Command::run()`, which is public. The tests load
  every command class through the test framework's `assertConsoleCommandsLoad()`, which walks
  `Cli/Command/` the way XenForo's runner does, to catch either — and assert the list it returns
  whole, so a command added without a test fails too.

**Check the exit code unpiped** — `vendor/bin/phpunit >/dev/null 2>&1; echo $?` — because a
pipeline reports its last command's status, and `| tail` reports 0 whatever happened.

## Release packaging

**`build.json` runs `composer install --no-dev` in `_build/upload/…` only**, which strips the dev
dependencies from what ships. It must not also run in the add-on directory itself — that would
delete PHPUnit from the working copy on every build. It then `rm`s `phpunit.xml`, `phpstan.neon`,
`tests/`, the PHPUnit and PHPStan caches and the dev-only markdown, and `mv`s every remaining root
`*.md` to the zip root.

**That `mv` promotes, it does not exclude.** Any root markdown file not removed by an earlier
`rm -fv` step ships at the top of the release zip — which includes this file and
`CLAUDE.local.md`. Both belong in the `rm` step, and in `.gitattributes` `export-ignore` for
`git archive`. The version bump, tagging and zip checks are in the install's release conventions
rather than here.
