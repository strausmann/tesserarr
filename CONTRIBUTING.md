<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contributing to Tesserarr

Thanks for your interest in contributing. This document explains how to take part and what a pull request needs before it
can be merged.

## Code of Conduct

This project follows the [Contributor Covenant 2.1](https://www.contributor-covenant.org/version/2/1/code_of_conduct/). By
taking part you agree to its terms. Report unacceptable behaviour to `projects@strausmann.ch`.

## Contributor License Agreement

Contributions need a signed [Contributor License Agreement](CLA.md). You sign it once through
[CLA assistant](https://cla-assistant.io/): when you open your first pull request, the bot comments with a link; follow it,
sign in with GitHub and accept. The `license/cla` check must pass before a pull request can be merged.

The repository is public, so CLA assistant can see it. Once the maintainer has linked the repository to the CLA text in
CLA assistant, `license/cla` becomes a required check of the ruleset `main: licence gate`. Until that link exists the
check does not report, and the maintainer signs off the licence step by hand.

## No environment details, ever

This repository must never contain anything that identifies a real installation: not in code, issues, commit messages, pull
requests, documentation, examples, the Docker Hub description or the image. That includes host names, domains, IP
addresses, user names, account identifiers, share names, file system paths of a real machine, tokens and screenshots that
show any of them.

| Instead of a real value | Write                                  |
| ----------------------- | -------------------------------------- |
| a host name             | `media.example.org`                    |
| an IP address           | `192.0.2.10` (documentation range)     |
| a path                  | `/media/movies`, `/syncthing/outgoing` |
| a user                  | `alice`, `bob`                         |
| a token                 | `<token>`                              |

This project hands out access to a private library. Anything that maps a configuration to a real person or machine makes
that person easier to target. The `Privacy / secret scan` check rejects obvious leaks; it cannot catch everything.

## Ways to contribute

| Contribution          | Where                                                          |
| --------------------- | -------------------------------------------------------------- |
| Report a bug          | [Issues](../../issues/new)                                     |
| Suggest a feature     | [Issues](../../issues/new)                                     |
| Improve documentation | Pull request directly                                          |
| Security issue        | Write to `security@strausmann.ch` (see [SECURITY.md](SECURITY.md)); do **not** open a public issue |

## Development workflow

### 1. Clone

```bash
gh repo clone strausmann/tesserarr
cd tesserarr
```

### 2. Set up your environment

Docker is the only requirement; PHP 8.5, Composer, Node and PostgreSQL run in containers.

```bash
cp .env.example .env
mkdir -p .dev/backups && sudo chown 10001:10001 .dev/backups   # the image runs as UID 10001
docker compose --env-file docker/base-images.env -f compose.dev.yaml build
docker compose --env-file docker/base-images.env -f compose.dev.yaml run --rm --no-deps web artisan key:generate --show   # put the key into .env as APP_KEY
echo "base64:$(openssl rand -base64 32)"   # twice: TESSERARR_PII_KEY and TESSERARR_BLIND_INDEX_KEY in .env
docker compose --env-file docker/base-images.env -f compose.dev.yaml up
```

The base images of `docker/Dockerfile` are pinned in `docker/base-images.env` only, and every build passes them as build
arguments: Compose reads them with `--env-file docker/base-images.env`, `docker build` with
`$(python3 scripts/base_images.py cli)`. A build without them stops with "base name should not be blank".

`up` first runs the one-off `migrate` service (`artisan tesserarr:migrate`); `web`, `worker` and `scheduler` start only
after it has finished successfully. When migrations are pending, `tesserarr:migrate` first writes a `pg_dump` backup to
`TESSERARR_BACKUP_DIR` (in the dev stack `.dev/backups/`), keeps the newest five (the setting `backups.keep`, 1 to 50; `TESSERARR_BACKUP_KEEP` overrides it)
and stops without migrating when the backup fails or is empty. Nothing pending means no backup. A satellite never
migrates: it has no database. The web interface is then on <http://localhost:8080>.

The dev database is PostgreSQL 18; its data lives in `.dev/postgresql/`. A data directory of an older major version
cannot be opened by PostgreSQL 18: a stack from before the switch starts with an empty database, and an old
`.dev/postgres/` can be deleted.

### 3. Create a branch

Branch from the milestone branch `milestone/X.Y.0` for a feature, and from `main` for a fix, docs, CI or another change
that does not release on its own. Which base a pull request targets decides what it may contain, see
[Milestones, branches and releases](#milestones-branches-and-releases).

| Prefix                             | Use for                                                                        |
| ---------------------------------- | ------------------------------------------------------------------------------ |
| `milestone/X.Y.0`, `milestone/X.Y.x` | Integration branch of a minor or major milestone, or of a patch milestone (maintainers create it) |
| `feat/`                            | New feature                                                                    |
| `fix/`                             | Bug fix                                                                        |
| `docs/`                            | Documentation only                                                             |
| `refactor/`                        | Code change without behaviour change                                           |
| `test/`                            | Test additions or changes                                                      |
| `chore/`                           | Tooling, dependencies                                                          |
| `ci/`                              | CI changes only                                                                |

Example: `git checkout -b feat/invitation-expiry origin/milestone/0.1.0`.

### 4. Make changes with TDD

Every behaviour change starts with a failing test:

1. Write the test and watch it fail for the expected reason.
2. Make it pass with the smallest change.
3. Run the counter-test: remove the one cause your change adds and check that the test turns red again, with the expected
   status code or exception. A test that stays green proves nothing; say so in the pull request.
4. Refactor if needed, then commit.

Tests use [Pest](https://pestphp.com) against PostgreSQL, never SQLite:

```bash
./vendor/bin/pest                         # all tests
./vendor/bin/pest tests/Unit              # unit tests only
docker build $(python3 scripts/base_images.py cli) -f docker/Dockerfile --target test .   # the test stage of the image
```

The `<env>` values of `phpunit.xml` do not override variables that are already set in the shell. A key exported as
`base64:…` (the form `compose.dev.yaml` documents for `TESSERARR_PII_KEY` and `TESSERARR_BLIND_INDEX_KEY`) therefore reaches the
tests as it is; tests that need the key bytes decode it with `PiiKeys::decode()` instead of reading the raw config string.

**Database migrations: expand first, remove later.** Migrations only go forward; going back means restoring the backup
`tesserarr:migrate` wrote and starting the previous image. A release first adds what the new code needs (a table, a
column that is nullable or has a default, an index) and leaves what the previous release still uses. Dropping or
renaming a column or table, or tightening a constraint, comes in the next minor release at the earliest.

### 5. Commit messages: Conventional Commits

This is **mandatory**. [semantic-release](https://github.com/semantic-release/semantic-release) derives version numbers
and the changelog from commit messages, so the type matters. The `commitlint` check validates the pull request title,
which becomes the squash commit.

```
<type>(<scope>): <subject>

<body>

<footer>
```

| Type                                       | Effect on version | When to use         |
| ------------------------------------------ | ----------------- | ------------------- |
| `feat`                                     | minor             | New feature         |
| `fix`, `perf`                              | patch             | Bug fix, speed-up   |
| `docs`, `test`, `refactor`, `chore`, `ci`, `build`, `style` | none | Internal  |
| `feat!` or a `BREAKING CHANGE:` footer     | major             | Breaking change     |

The subject is lower case after the colon and has no full stop. Link the issue in the footer (`Closes #N` or `Refs #N`).

### 6. Push and open a pull request

- Describe what changed and why, list side effects, link the issue.
- Paste the results of the counter-tests from step 4.
- Wait for CI and the reviews.

Task and topic pull requests are squash-merged; the squash commit message must follow Conventional Commits. The milestone
pull request and the sync pull requests are merged with a merge commit, see
[Milestones, branches and releases](#milestones-branches-and-releases).

### 7. Code review by humans and bots

| Reviewer                              | What they look at                                                    | How to read their feedback                       |
| ------------------------------------- | -------------------------------------------------------------------- | ------------------------------------------------ |
| **Maintainer**                        | Architecture fit, decisions, security, judgement calls               | Authoritative                                    |
| **Codex** (`chatgpt-codex-connector`) | Every pull request, with access to the whole repository: bugs, cross-file effects, security | Take it seriously; reply when you disagree |
| **GitHub Copilot**                    | When requested on a pull request                                     | Same: read every comment, fix or reply           |

1. Open the pull request **as a draft** and keep it a draft while you work on it.
2. Run the local CI checks. Mark the pull request **Ready for review** only when they are green.
3. Wait for green CI and the Codex review. After new commits, comment `@codex review` to request a new one.
4. Read every bot comment. Fix it or reply with the reason you do not.
5. The maintainer reviews and merges.

**Codex and drafts.** Codex reviews when a pull request is opened for review, when a draft is marked ready, and on the
comment `@codex review` (this is the wording of its own review summary). It does **not** review a draft on its own:
verified on this repository (26 Nov 2026), a draft got no review in three minutes, and the comment `@codex review` on
the same draft was answered with a full review within two minutes. So a draft can be reviewed early by asking for it;
without that comment, the review starts when the draft is marked ready.

A pull request is not ready while CI is red, a bot finding is neither fixed nor answered, or the title does not follow
Conventional Commits. One change per pull request: an unrelated bug found on the way gets its own issue and pull request.

## Pull request metadata

Every pull request carries a milestone and a `type:` label; the workflow `PR metadata`
(`.github/workflows/pr-metadata.yml`) sets them and the `area:` labels, and its check fails when a milestone or a
`type:` label is still missing. Nobody has to remember them, but you can set them by hand; a value that is already set
is never replaced.

| What | Rule |
| ---- | ---- |
| Milestone | The branch decides: a pull request into `milestone/x.y.z` (or from it) gets milestone `x.y.z`, a patch branch `milestone/x.y.x` gets `x.y.x`. Into `main` it is the milestone of the first issue named by `Closes #n` or `Refs #n` in the description, else the open patch milestone, else (for `docs`, `ci`, `chore`, `test`, `refactor`, `build`, `style`) the lowest open minor milestone, because that is the first release that carries it. A `fix` from a Renovate branch also gets the lowest open minor milestone while no patch milestone is open, so that it does not wait for a person; the milestone is then only its place in the list, the fix itself ships with the next patch release. Any other `fix` or `perf` on `main` that matches none of these gets `status:needs-triage` and a red check: name an issue or set the milestone |
| `type:` label | From the Conventional Commit type of the title: `feat` is `type:feature`, `fix` is `type:bug`, `docs` is `type:docs`, `refactor` is `type:refactor`, `test` is `type:test`, `chore`, `ci`, `build`, `perf`, `style` and `revert` are `type:chore` |
| `area:` labels | From the changed paths, see `.github/labeler.yml`. Sync pull requests get none |
| `dependencies` | Pull requests from Renovate |

The workflow runs on `pull_request`, not `pull_request_target` (GitHub blocks that trigger in public repositories by
default since 2 December 2026), and it never checks out or runs code of the pull request. For a pull request from this
repository it sets the milestone and the labels as described. The token of a pull request from a fork (or from
Dependabot) is read-only, so for those the workflow writes nothing: its job summary lists what the maintainer has to set,
and the check stays red until the milestone and the `type:` label exist; setting them starts the check again.

The area labels are read from `.github/labeler.yml` of the pull request. A branch gets the file with the next `main`
into milestone sync; until then its pull requests get a milestone and a type label, but no area labels.

The labels are those of `.github/labels.yml`; the labels sync deletes every other one. GitHub creates a label that is
added through the API and does not exist, so the check also fails on a label the file (on `main`) does not list: a `ci`
change is `type:chore`, not `type:ci`, and there is no `bug` or `enhancement` beside `type:bug` and `type:feature`.

Which `type:` label a feature carries decides nothing about the release; the release type comes from the title (see
[Milestones, branches and releases](#milestones-branches-and-releases)).

## Triage

A maintainer sets the labels while triaging: one `type:` label (`type:bug`, `type:feature`, `type:docs`, `type:chore`,
`type:refactor`, `type:test`, `type:question`, `type:security`), the `area:` labels it touches, a `priority:` label and a
`status:` label (`status:needs-triage`, `status:needs-info`, `status:in-progress`, `status:blocked`,
`status:implemented`). Every issue gets the milestone of the release it ships in when it is opened.

## Local CI checks

The CI jobs run the same commands. All of them are hard gates; none is warn-only.

```bash
composer validate --strict
./vendor/bin/pint --test                       # formatting (Laravel preset, strict types)
./vendor/bin/phpstan analyse                   # Larastan, level 8, no baseline, worker-safe code
# without a .env, tests/PHPStan/larastan-env.php sets a throwaway APP_KEY for the analysis, so the result matches CI
composer audit --locked --abandoned=fail
./vendor/bin/pest --coverage --min=80 --coverage-clover=clover.xml
php scripts/coverage_gate.php clover.xml       # per-directory minimums, as listed in .github/workflows/ci.yml
npm run types                                  # svelte-check
npm run lint                                   # Oxlint (type-aware, warnings fail) and the formatter (Svelte included; `npm run check:fix` rewrites)
npm run test:coverage                          # Vitest; resources/js/lib 80 %, every Svelte component 70 %
npm run build
scripts/e2e/run.sh                             # Playwright against the built image (see "Browser tests")
python -m pytest scripts/                      # release guard and registry rules (standard library only)
python3 -m unittest discover -s e2e/experiments/v2   # the rules of experiment V2
python3 scripts/base_images.py check           # base image pins on the allowlist, matching docker/Dockerfile
python3 scripts/lockfile_sources.py            # locked downloads only from the expected hosts
php artisan scramble:export                    # then `git status website/openapi`: nothing may change
python3 scripts/openapi_quality.py             # every exported operation documented (see "API documentation")
php artisan list --format=json > /tmp/artisan-list.json && python3 scripts/cli_reference.py /tmp/artisan-list.json
npm --prefix website ci && npm --prefix website run build   # the website, with the links validator (Node 26)
node --test website/scripts/*.test.mjs && node website/scripts/check-locale-parity.mjs
python3 scripts/privacy_scan.py website/src website/public website/openapi
python3 scripts/privacy_scan.py --suffix .html --suffix .xml website/dist
```

| Check                               | Job in CI                                  |
| ----------------------------------- | ------------------------------------------ |
| Pint, Larastan, audit, migrations, Pest, coverage gate, API spec, API quality, CLI reference | `PHP — lint, static analysis, test` |
| svelte-check, lint, tests, build    | `Web — typecheck, lint, test, build`       |
| Image build and smoke tests         | `Docker — build smoke test`                |
| Licences of every dependency        | `Licence gate (composer, npm)`             |
| Self-tests of the scripts           | `Scripts — self-tests`                     |
| Base image pins and their allowlist | `Base image pins`                          |
| Download hosts of the lockfiles     | `Lockfile sources`                         |
| Version impact of a pull request    | `release-impact`                           |
| Migrations from the last release    | `Upgrade — migrations from the last release` |
| Static analysis for security bugs   | `Semgrep`                                  |
| Private network artefacts, secrets  | `Privacy / secret scan`                    |
| SPDX header or annotation per file  | `REUSE — licensing of every file`          |
| Vale on the English docs            | `Prose`                                    |
| Pull request title                  | `commitlint`                               |
| Website parity, real-data scan, build | `website / locale parity`, `website / real-data scan`, `website / build` |

Pull requests into `main` additionally need the checks of the ruleset `main: licence gate`:
`Licence gate (composer, npm)`, `release-impact` and `Docker — build smoke test` (and `license/cla` once CLA assistant is
linked to the repository, see "Contributor License Agreement").

**Coverage.** The whole application needs 80 %. Security-relevant directories need more: `app/Authorization`,
`app/Invitations`, `app/Mfa`, `app/Identity` and `app/Tokens` 90 %; `app/Execution`, `app/Catalog`, `app/Satellites` and
`app/Connections` 85 %. `scripts/coverage_gate.php` checks a directory only once it exists, so the pull request that
creates one of these directories adds its `<path>:<min>` to the coverage gate step in `.github/workflows/ci.yml`. A
directory that exists but has no lines in the report fails.

The web interface has its own minimums in `vitest.config.ts`: `resources/js/lib` 80 % (all files together) and every
Svelte component, page and layout 70 % **each** (lines, functions, branches, statements), so a well tested file cannot
hide an untested one. A new `.svelte` file is measured without being listed. Only the harness components that tests
mount (`resources/js/components/test/`, `resources/js/test-support/`) are left out. Tests check what a person sees and
does, not snapshots.

**Privacy sweep.** `tests/Privacy/PlaintextSweepTest.php` (group `privacy`, the CI job "PHP — plain-text sweep for personal
data") runs nine flows with made-up addresses. It then searches for them in every text column of every table and in the
stored sessions (as Base64 and decoded). It searches every log and the output of a real queue worker as well. `phpunit.xml` keeps it out
of the normal run. It needs the drivers of production, and `<env>` never replaces a variable of the shell, so the run
sets them:

```bash
QUEUE_CONNECTION=database SESSION_DRIVER=database SESSION_ENCRYPT=true CACHE_STORE=database MAIL_MAILER=tesserarr \
LOG_CHANNEL=stack LOG_STACK=single,stderr LOG_LEVEL=debug ./vendor/bin/pest --group=privacy
```

A change that handles an address or other personal data adds its flow to this test.

**Mutation tests** run nightly (`pest --mutate --min=70`) on the directories that carry authorisation, invitations,
second factors, execution and the catalogue.

### Worker-safe code

Tesserarr will run in FrankenPHP worker mode with Laravel Octane. A worker boots the application once and serves many
requests, of different users, from the same memory. Whatever one request leaves behind, the next request of another user
sees. For Tesserarr that is a data leak between friends. Code is written for worker mode now, before Octane arrives.

Rules:

- **No state in `static`.** No static property, no `static` variable in a function, no `global`. That covers caches too:
  a static cache keyed by anything less than the full request context serves the first user's answer to the next.
- **`scoped()`, not `singleton()`, for anything that depends on the request.** A singleton must not be built from the
  request, the auth guard or the signed-in user, the session, the configuration or the locale. That holds for its
  constructor and for the closure that builds it. Read such values per call, or bind the service with `scoped()`.
- **A singleton writes its properties only in its constructor.** A memo of the current user, a list it appends to or a
  counter on a singleton keeps what one request left there. Per-request state goes into a `scoped()` service or is
  passed per call.
- **No public property that anyone can write** on a service, a singleton, a controller or a middleware. Use `readonly`
  or a private property. Eloquent models and queued jobs are exempt: each is one object per row or job.
- **No runtime writes to the configuration**: no `config([...])`, `Config::set()` or `config()->set()` in request code.
  Pass the value to the code that needs it.
- **No `App::setLocale()` outside a middleware.** A middleware sets the locale for each request, and Octane resets it
  after the request.
- **Event listeners are registered in `register()` or `boot()` of a service provider.** Octane does not reset the event
  dispatcher: a listener registered in a request is added again on every request and runs for every later user.
- **No `View::share()` and no Inertia shared props from a boot method.** Shared Inertia props are built per request in
  `HandleInertiaRequests::share()`.
- **Models read request state inside the closure.** `boot()`, `booted()` and the `boot<Trait>()` methods run once per
  worker, so a value read there and captured in a global scope or a model event is the first request's value. The same
  holds for a scope class that reads it in its constructor.
- **The rate limiter never uses the `array` cache store.** Octane empties it between requests, and the limits of the
  sign-in would count nothing.
- **No `exit` or `die`, no `register_shutdown_function()`**, and no calls that change the process for every later
  request (`setlocale()`, `umask()`, `chdir()`, `putenv()`, `ini_set()`, `date_default_timezone_set()`,
  `set_error_handler()`, `set_exception_handler()`, writes to `$_ENV`).

```php
// Leaks: the first user's shares are served to everyone after them.
final class ShareList
{
    private static array $cache = [];

    public function for(User $user): array
    {
        return self::$cache['shares'] ??= $user->shares()->get()->all();
    }
}

// Leaks: the guard of the first request stays in the singleton.
$this->app->singleton(ShareList::class, fn ($app) => new ShareList($app->make(Guard::class)));

// Safe: built per request, and the user is passed per call.
$this->app->scoped(ShareList::class);
```

**What PHPStan checks.** `phpstan analyse` runs the rules in `tests/PHPStan/worker-safety.neon` on `app/` and
`routes/`: own rules in `tests/PHPStan/Rules/Worker/` and
[spaze/phpstan-disallowed-calls](https://github.com/spaze/phpstan-disallowed-calls). Each rule has a test against a
fixture in `tests/PHPStan/Fixtures/`. It reports:

- static properties, `static` variables and `global` statements;
- public properties that are not `readonly`, outside models, queued jobs, mailables and notifications, and except
  `$singletons` and `$bindings` of a service provider, which Laravel requires to be public;
- `singleton()`, `singletonIf()` and `instance()` (also on an untyped `$app`, and inside an arrow function),
  `App::singleton()`, `#[Singleton]` bindings and the entries of a provider's `$singletons` whose class takes request
  state, the configuration or the container in its constructor (also as `?Request`, `Request|null` or a union), or whose
  closure reads request state or returns a class that takes it (`new X`, `make(X::class)` or `app(X::class)`, also
  through a local variable, a ternary, `?:`, `??`, `match`, `tap()` or `with()`);
- singletons, bound with `singleton()` or `#[Singleton]`, that write `$this->property` outside the constructor (also
  `$this->list[] = …` and `++`);
- request state read in a model's `boot()`, `booted()` or `boot<Trait>()` outside a closure, and in the constructor of
  a scope class. It reads the same ways as the singleton rules (one shared list in `RequestState`: helpers, facades,
  the container by name, class or as an array, the locale and the cookie), except the configuration, which a model may
  read once at boot;
- `Event::listen()`, `Event::subscribe()` and `listen()`/`subscribe()` on the dispatcher outside `register()` and
  `boot()` of a class in `App\Providers`, and inside a closure there that is stored for later (a listener, a binding,
  a callback kept in a variable). A closure that runs at once counts as part of the method: one handed to `booted()`,
  `booting()`, `array_map()`, `usort()` and the other sort and walk functions, `Arr::...`, `Collection::times()`,
  `each()`, `tap()`, `when()`, `map()` or `filter()` on a chain that starts at
  `collect()` (a lazy collection runs them later), or called on the spot;
- `exit`/`die`, the process-wide calls listed above, `session_start()`, configuration writes, `View::share()`,
  `App::setLocale()` outside a middleware, `$_ENV` and `$GLOBALS`.

The facades are also recognised by their global alias (`\Auth::id()`, `\Event::listen()`).

`tests/Feature/Runtime/RateLimiterStoreTest.php` checks that the rate limiter is not on the `array` store by default
and in `.env.example`.

**What PHPStan does not check.** These cases pass the gate. The two-user test and the review have to find them:

- Inertia shared props or `View::share()` values built in a boot method rather than per request.
- Transitive dependencies: a singleton whose constructor takes a service that takes the request. Only the direct
  constructor parameters and the binding closure are read, not a factory method it calls.
- State a singleton keeps by calling methods on an object it holds (`$this->items->push(…)`), and `bind(…, shared: true)`.
- Static state of the framework or of libraries changed in request code (`static::$wrap = …` on a vendor parent,
  `Model::preventLazyLoading()`, `Str::createUuidsUsing()`, `Carbon::setLocale()`).
- Closures that capture by reference (`use (&$seen)`) in a boot method or a route file.
- Request state reached through another name than the ones the rules know (a custom helper, a container alias other
  than the names of the request, the guard, the session, the configuration, the translator and the cookies, a facade
  alias that an application adds to `config/app.php` itself).
- A binding closure that gets its object from a place the rule cannot follow: a factory method, a property, a variable
  it captures with `use ($service)`, or `make($name)` with a name held in a variable. Only `new X`, `make(X::class)`
  and `app(X::class)` are followed, directly or through a local variable.
- Entries of `$singletons` that are not class names, and `$singletons` set anywhere but in the property default.
- A closure that a function or method calls at once but that is not on the list of the event listener rule (a helper of
  its own that runs the closure, `map()` on a collection held in a variable): a listener registered in it is
  reported, and needs a `@phpstan-ignore` with a reason.
- The variable tracking in a binding closure is an approximation, not a full data-flow analysis. It follows assignments in
  source order, both sides of an `if`, the cases of a `switch` (with fall-through), a loop body twice, and every state in a
  `try` body for the `catch`; it does not follow references, `list()` unpacking, property or array element assignments,
  or values returned by methods it cannot resolve.
- Assignments in a branch, a loop body or a `try` block are merged: a variable holds every class any path assigned, so a
  binding closure that replaces a request-holding object only on some paths is still reported.
- Request state captured before the binding and used inside it (`$req = request(); singleton('x', fn () => new Plain($req->path()))`).
- A listener registered on a dispatcher held in an untyped variable (`$events = $this->app['events']; … use ($events)`).
- `singleton()` and `instance()` on an object whose type is not known to be a container.
- A production `.env` that sets `CACHE_STORE=array`.

**Exceptions.** An exception needs a reason in the code. For the static, global, public-property and singleton-binding
rules, a comment that starts with `worker-safe:` and says why the value holds no request data. For every other rule,
`// @phpstan-ignore <identifier> (<reason>)`; PHPStan refuses an ignore without a reason. A bare marker is not enough.

**The two-user test.** Every page and controller that loads user-specific data gets a case with
`assertNoStateLeakBetweenUsers()` (`tests/Pest.php`, cases in `tests/Worker/UserPagesTest.php`). It sends a request as
user A, then as user B, then as a guest through one Octane worker, without booting in between, and the same with B
first. It fails when A's response does not show A's data, because then the test proves nothing. It fails when B or the
guest sees anything of A. A and B may open different pages, which catches a leak from one route into another. The
helper wraps Octane's test worker (`tests/Support/Worker/OneWorker.php`), which Octane does not document, so an Octane
update breaks it in one place.

The users of the test exist in memory (`workerUser()`). The worker has its own database connection and cannot see rows
a test writes inside its transaction. A page that reads the user's rows from the database therefore gets them committed.
`CommittedUsers::boot()` inserts the users while the worker boots and deletes them after the last request
(`tests/Worker/CommittedUsersTest.php`). Other rows of the page are written and removed the same way in the page's own
boot closure.

```php
it('shows each user only their own shares', function () {
    $alice = workerUser('Alice', 900_001);
    $bob = workerUser('Bob', 900_002);

    assertNoStateLeakBetweenUsers(
        fn () => UserRequest::as($alice, Request::create('/shares'), 'Alice', 'Movies of Alice'),
        fn () => UserRequest::as($bob, Request::create('/shares'), 'Bob', 'Series of Bob'),
        CommittedUsers::boot($alice, $bob),
    );
});
```

A page that needs a permission asks the Authorizer, which reads the account and its roles from the database: commit the
accounts with `CommittedUsers::operators($alice, $bob)` instead.

### Permissions on routes

Every permission decision goes through `App\Authorization\Authorizer` (ADR-0016), and every route says which check
applies. A route is one of three kinds:

| Kind | How it is declared | Examples |
| --- | --- | --- |
| Public | the fixed list `PUBLIC_ROUTES` in `tests/Support/Routes.php` | `/up`, `/login`, the passkey sign-in |
| Self-service: a signed-in account, no permission | `#[App\Http\SelfService]` on the controller or the action, plus `auth` | the own profile, the start page |
| Everything else | the `can:<permission>` route middleware, which asks the gate and with it the Authorizer | `/users` (`can:users.view`) |

`tests/Feature/Security/AuthorizerCallersTest.php` calls every other route as an account without any role and expects
a 403 with the reason `owner_lacks_permission` and a call of the Authorizer for that route; a new route without a check
fails there with its URI. Do not call `hasRole()`, `hasPermissionTo()` or `Gate::allows()` in controllers; use the
shared Inertia prop `permissions` to show or hide controls. Static analysis refuses spatie's checks outside the
Authorizer and the RoleGuard, and any lookup of an account by its e-mail address (`tests/PHPStan/authorization.neon`).

### Rate limits on routes

A limited route names its counter: `throttle:N,M,<route name>` (ADR-0024). Without the third parameter the framework keys
a signed-in person by the account only, and every such route would share one counter, so polling one route could use up
the limit of another. Routes that share a budget on purpose (issuing a token, redeeming an
invitation, the proof for a sensitive action, the mail connection) use one counter name and are listed with a reason in
`App\Http\Throttle\RouteCounters::SHARED`. `tests/Feature/Security/RouteCountersTest.php` reads the middleware of each route as the router resolves it (groups,
aliases, classes) and holds a table of every limit, the number of requests and the minutes both: a route without a
counter name, a limit that is dropped, loosened (`throttle:6,0` too) or moved, a counter name used by several routes
that is not listed, a throttle that is not our `AddressThrottle`, and a sensitive route without a limit all fail it. A
new limited route is added to its table; a sensitive route that is meant to have none is listed with the reason. A named
limiter (`throttle:login`) has its own counter by its name, and its numbers are held in the same test (`NAMED`).

A source address in a key is never in plain text and never a plain hash (SHA-1, MD5, SHA-256: an IPv4 address has only
2^32 values): the alias `throttle` keys a guest by `App\Http\Throttle\AddressKey::of()` (`AddressThrottle`), a named
limiter builds its `by()` with `AddressKey::of((string) $request->ip())`, and so does a key of your own
(`RateLimiter::hit`). The address is put in one form first (IPv4-mapped and NAT64 are the IPv4 address, a zone identifier is cut off, every IPv6 address except `::1` is its /64 network, private and link-local too, with no
exception and no setting). In
the browser tests the e2e sign-in empties the numeric counters of the account (not the named limiters kept per account).

A page that sends a request tells a 429 from a fault, once and with the wait from `Retry-After`
(`resources/js/lib/throttled.ts`): send through `appFetch` (it toasts) or, where the answer is shown in a place of its own
(a dialog, a form step), through `inlineFetch` and show `throttledText()` there. No raw `fetch`, also not as `window.fetch`
(a test fails it; a request a library sends itself is not seen by it), and report no fault of your own for a 429. A layout
that `app.ts` hands out needs a `<Toaster />` in it or in what it builds on for the toast to be seen (a test reads the
layouts from `app.ts`).

### Web UI: the on-screen keyboard and inputs

Tesserarr is used on phones. When a field has the focus and the on-screen keyboard is open, the field, its list and the
main buttons of a dialog must stay in sight, or be reachable by scrolling inside the dialog. Browsers make room for the
keyboard in two ways: Chromium resizes the layout viewport (`interactive-widget=resizes-content`), iOS Safari only shrinks
`window.visualViewport`. A layout that works in one can fail in the other. These rules apply to every interface with an
input:

- Every field goes through `resources/js/components/ui/Field.svelte` with a `purpose` (`search`, `name`, `username`,
  `email`, `password`, `new-password`, `one-time-code`, `url`, `api-key`, `number`). The purpose sets `type`,
  `inputmode`, `autocomplete`, `autocapitalize`, `autocorrect` and `spellcheck` from the table in
  `resources/js/lib/fields.ts`; `enterkeyhint` follows the field's place in its form (`next`, then `go` or `done`,
  always `search` on a search), and Enter moves to the next field. Do not set them by hand on a bare `<input>`. An error
  goes into the field's `error`, which sets `aria-invalid` and `aria-describedby`; what happens after a refused submit
  is under "Web UI: refusals".
- Every dialog, the phone menu included, goes through `resources/js/components/ui/Dialog.svelte`: the layer covers the
  visible area, the frame sits at the top on a short screen and scrolls inside, the focus stays inside, Escape and a tap
  beside it close it (a child that handles Escape first calls `preventDefault`), and the focus goes back to the opener.
- A search on a phone is `resources/js/components/ui/SearchDialog.svelte`: 250 ms after the last keystroke, stale answers
  dropped, Escape closes the list first and then the dialog. A page does not mount it: it reports what it searches with
  `useSearch` (`resources/js/lib/search-bar.svelte.ts`, the pattern of the live sign) and the top bar of
  `AppSidebarLayout.svelte` shows the magnifier and the dialog. The catalogue and the status page report one; a page
  without a search reports nothing and the bar shows no magnifier. The keyboard case `search in the catalogue` covers
  the dialog.
- Anything fixed or sized to the screen uses `var(--vvh)`, the visible height published by `resources/js/lib/viewport.ts`,
  never `vh`, `dvh` or `window.innerHeight`.
- Text in fields is at least 16 px, so iOS does not zoom the page.
- A clear button (the small cross) appears only while the field has a value, is 44 px square and keeps the focus in the
  field.
- A list next to a field (a combobox, a popover) measures its room with `listRoom()` from `lib/viewport.ts` each time
  it opens and flips above the field when the keyboard leaves too little below.
- Every interface with an input gets a case in `e2e/support/keyboard-cases.ts` (run by `e2e/keyboard.spec.ts`), in both
  modes: `resized` (layout viewport shrinks) and `covered` (the keyboard only covers the visual viewport). The case
  asserts that the field, its first option and the main buttons lie inside the visible area, and that the frame of a
  dialog lies inside the screen. Test data has long names (a word without a break opportunity at the length of the
  field), so a title that cannot wrap or a dialog that does not scroll inside fails.
- The first option is checked for a list the page draws itself (a `Segmented` radio group, a combobox of the page). The
  popup of a native `<select>` or `<datalist>` is drawn by the browser outside the page, so no test can measure it: a
  case for such a control checks the field and what the page offers around it, and the real device check covers the
  popup.
- A guard (`e2e/source-guards.spec.ts`, no browser) follows the imports the way the bundler does and fails for every
  dialog, search field and combobox of a file the application reaches, when no case names that usage in `covers`
  (`<file>#<kind>:<key>`, read from the source by `e2e/support/keyboard-surfaces.ts`). It counts per usage, not per file
  and not per spelling of an import: an alias, a relative path, a barrel, a re-export (`export … from`, also through
  further modules), a native `<select>`, `<datalist>`, `<input list>`, `<dialog>`, `role="dialog"` and `role="listbox"`
  all count, and a second dialog in a file that already has one needs its own case. A dynamic `import('…')` of a dialog
  source is reported as a usage named `dynamic` that a case has to cover, because the source does not say which tag
  shows it. Each of these has a probe in the spec. It reads text, so a dialog built from a path assembled at run time,
  or a component chosen by name (`<svelte:component this={…}>`), is not seen; a component of its own that wraps a dialog
  is the usage of the file that holds the dialog. Add the case with the dialog, not afterwards.
- A case's data goes away in `cleanup`, which the spec runs in a context of its own after the case, also after a
  timeout. Names of test data start with `E2E keyboard`, so a cleanup finds what an interrupted run left.
- `vh`, `dvh`, `svh`, `lvh` and Tailwind's `h-screen`, `h-dvh` need `var(--vvh, …)` instead; the vitest guard
  `resources/js/lib/viewport-units.test.ts` fails on a fixed viewport height anywhere in `resources/js`, `resources/css`
  and `resources/views`.

### Web UI: refusals

A refusal of the server is seen without scrolling, read by a screen reader and worded in the reader's language: the
account's once `SetLocale` has run, the guest's cookie or else the browser's where the answer is made before that.
The token API and the satellites answer other programs and stay in English.
One place shows it for every page and dialog, so a new form has little to do (`resources/js/lib/refusals.ts`,
`resources/js/components/Refusals.svelte`):

- **An Inertia form or visit: nothing but the marking.** Put the message at its field: `error` of `Field` or `Segmented`,
  or for an own control `aria-invalid="true"` plus `aria-describedby` naming the element with the message. After the
  answer, the first refused field of the form or dialog that was sent gets the focus and comes into view. The focus is
  not moved for a button that is no form, or when the person has put it elsewhere since sending.
- **A message that no field carries** (`confirmation`, `login_method`, any other key) may be shown where it belongs, in a
  `role="alert"` of its own. Whatever the page or dialog does not show appears in the shared place, so nothing is
  swallowed. "Shown" means that a visible element contains the message text; a page that words a message itself, from a
  code, marks that element with `data-refusal="<key>"`.
- **A background request** (`async: true`, polling) follows the same rules, but moves no focus and leaves what the shared
  place already shows. An answer for a page the person has left is dropped. It also leaves the messages of the fields:
  Inertia is told to keep them for every background visit, and a poll that brings its own error adds it in
  `onBeforeUpdate`. While a message stands, Inertia reports such a reload as `onError` although the props arrived, so a
  caller takes them from `onBeforeUpdate`. `layouts/toasters.test.ts` lists every `async: true`.
- **A request answered in JSON** calls `showRefusal(errors, form)` once the messages are in the component's state, with
  the form taken before the first `await`, right after the component has set its own message. `layouts/toasters.test.ts`
  counts those calls, and fails for a component that reads `errors`, `message` or `reason` of an awaited value without
  one and without being listed there; it does not follow a value handed on to another function or component.
- **A message of a JSON answer is shown through `serverWords(status, message)`** (`resources/js/lib/server-words.ts`):
  only the application's own words for 403, 409 and 422 pass; an expired page and any other status get the interface's
  words. Never put `body.message` on the page as it is.
- **Only what the server judged is a field's error.** A network failure, the rate limit or a fault of the server says
  nothing about the input: show it in a `role="alert"` of its own, keep what was typed, and do not set `aria-invalid`.
- Do not add a `scrollIntoView` or a focus move of your own for a refusal.
- **A section that opens and closes** (`<details>`) is bound (`bind:open`), not set from data: an attribute is written
  again with other changes around it, and the section would close over a refusal.
- A second, identical change sent while the first is on its way is held back (`resources/js/lib/double-send.ts`), so a
  form needs no guard of its own against Enter plus a click. A request that stays without an answer is given up when its
  dialog is closed and opened again, and a later second press says that the change is still being sent.
- A message that belongs to a field of a group (permissions) stands above the choices, so that it is in sight together
  with the first one, which gets the focus.
- The message comes translated from the server: `__()` with a key that has a German text
  (`tests/Feature/GermanRefusalsTest.php`). `SetLocale` runs right after the session, before the sign-in check, the rate
  limit and the confirmation check. What refuses earlier (the global checks, the session limits, another site's
  request without a session, an unknown address or method) does not read the account: it takes the language of the
  guest's cookie, else the browser's.
- A full status page (`resources/views/errors/`) says in a sentence what to do, from the keys `error_page.<code>.title`
  and `.message`; a code without its own uses `4xx` or `5xx`.

### Web UI: language, sections and empty views

- **Two languages.** Every text of the interface is a key in `lang/en.json` and `lang/de.json`, read with `t(key,
  params)` from `resources/js/lib/i18n.ts` (placeholders `:name`). Both files hold the same keys and placeholders; a
  test fails otherwise. The server picks the language per request (`App\Http\Middleware\SetLocale`: the profile, then
  the guest's cookie, then `Accept-Language`, then the setting `locale.default`, which is English until set) and sends
  it as the Inertia props `locale` and `translations`.
- **Collapsible sections** use `resources/js/components/ui/Collapsible.svelte` with a key from
  `App\Http\Ui\CollapsibleSection`; the server stores the state per user (`ui.collapsed`) and refuses other keys. A
  new collapsible section adds its case there.
- **Empty views** show `resources/js/components/EmptyState.svelte`: one sentence of what is missing, and the action that
  fixes it where there is one.
- **Navigation** is `resources/js/lib/navigation.ts`, separately for a friend and for the operator; the server says
  which one a user gets (`App\Http\Ui\Audience`). `tests/Feature/NavigationTargetsTest.php` checks that every target
  has a page. A target whose page a later task builds goes into its list `NAVIGATION_PENDING` with that task, and the
  task that builds the page removes it. The list must be empty before a release: the test fails in every run that
  goes to `main` (the milestone pull request, `GITHUB_BASE_REF=main`, and runs on `main` itself).

### Browser tests

`e2e/` holds the Playwright suite. It runs against the built image, as it ships, with PostgreSQL 18 next to it, in the
production environment. The only difference is the `e2e` stage of `docker/Dockerfile`: it adds `routes/testing.php` and
`app/Testing/`, which sign a test in through `/_testing/login/{role}` and issue an invitation through
`/_testing/invitation/{kind}` (`access`, `expired` or `recovery`, as the console commands do; the test container cannot
call Artisan) and remove the accounts of the header portal specs through `/_testing/portal-accounts/remove`, and creates
the marker file `.e2e-image`. The
routes are registered only when the marker and the route file exist (`App\Runtime\E2eImage`). The published image contains
neither: the vendor stage deletes both files, `.dockerignore` keeps a marker out of the build context, and
`scripts/smoke/runtime.sh` checks that every `_testing` route answers 404 even with `APP_ENV=testing`. No environment variable can
switch it on.

```bash
docker build $(python3 scripts/base_images.py cli) -f docker/Dockerfile --target e2e -t tesserarr:e2e .
npm ci
scripts/e2e/run.sh tesserarr:e2e               # extra arguments go to `playwright test`
```

The script runs the suite in the official Playwright container, pinned by digest, so no browser is installed on the
host. The container must be the same version as `@playwright/test` in `package-lock.json`; the script stops with a named
error when the two differ.

The whole suite is long: CI runs it, and a local run is for the views you changed. CI cuts it into
four shards (`scripts/e2e/run.sh tesserarr:e2e --shard=1/4`), each in a job of its own with its own instance and its own
database (`Web e2e (shard n of 4)`). The job `Web — typecheck, lint, test, build` waits for the static checks and all four shards and is red when one of them is.

- **UI gate** (`e2e/ui-gate.spec.ts`, ADR-0006). Every view in `gatedViews` (`e2e/support/views.ts`) is rendered at 360,
  390, 768 and 1440 px and at 360 × 420 (keyboard open); the phone sizes run in a browser with touch emulation
  (`hasTouch`, `isMobile`). Each size runs in the light and the dark theme. At the width of a phone the **phone rules**
  of `e2e/support/phone-rules.ts` apply as well: nothing scrolls sideways inside the page, no word is broken in the
  middle when it would fit on a line, every input, select and text area has a font of 16 px or more, every touch target
  is 44 px each way (a link inside running text is the one exception), and no translation key is shown instead of its
  text. Every dialog keeps space between its frame and its content (checked in `e2e/keyboard.spec.ts`). Lists are drawn with
  `DataList` (a table on a wide screen, cards on a phone) and row actions with `RowActions`; a new list uses them. It fails on a
  console error, an uncaught exception or a failed request (DNS, connection, abort). It fails on any 5xx answer, and on
  a 4xx answer for the page or one of its stylesheets, scripts, images, fonts or media. A 4xx answer to `fetch` or XHR
  is allowed. It also fails on horizontal scrolling and on any serious or critical axe violation. Tab walks every
  focusable element, at most 30, and each must show a visible ring. Screenshots are attached to the report; nothing is
  compared against them. Each rule has a self-test against a fixture page in `e2e/fixtures/` that breaks exactly that
  rule.
- **Artboards.** Each view names its artboard in the mockup canvas and lists what the artboard shows: headings, controls
  (`role:name`, found with `getByRole`) and states (`empty`, `error`, `loading`, `filled`). Every state has a fixture in
  `e2e/support/artboard.ts` that puts the view into it, and the artboard is checked again in every state. A task that
  builds or changes a view adds the view, its artboard and its states in the same pull request. A deliberate difference
  from the artboard is explained in the pull request.
- **Every artboard is bound** (`e2e/artboard-binding.spec.ts`, table `e2e/support/bindings.ts`). Each artboard has one
  entry: a view of `gatedViews` or of `detailViews` (`e2e/support/detail-views.ts`, pages that need a record their spec
  makes) at its own size (a phone artboard runs at 390 × 844 with touch), a spec file that imports the expectation, or
  a deferral with a version and a reference. An element the view does not check is named in `omit`, with the view or
  spec that checks it, or with a version and a reference; a new artboard without an entry, an element a view no longer
  expects, a stale omission and an expired deferral turn the test red. Do not shorten an expectation without naming
  what is left out.
- **Media folder with content.** The e2e image holds `/srv/media-test/titles` with 75 titles (empty files made at build
  time, in the e2e stage only), so the filled catalogue is checked (`e2e/catalog-filled.spec.ts`).
- **Two versions** (`e2e/update-notice.spec.ts`). The update notice is checked against two real builds of the same
  commit. With `E2E_NEXT_IMAGE` set, `scripts/e2e/run.sh` starts a second instance of that image next to the first, on
  the same database and with the same `APP_KEY`, and passes its address as `E2E_NEXT_URL`; the spec sends the requests
  of an open page there, as if the server had been restarted with a new version. CI builds the second image with
  `--build-arg TESSERARR_VERSION=0.0.1-e2e`. Without it the spec is skipped locally and fails in CI:

  ```bash
  docker build $(python3 scripts/base_images.py cli) --build-arg TESSERARR_VERSION=0.0.1-e2e \
      -f docker/Dockerfile --target e2e -t tesserarr:e2e-next .
  E2E_NEXT_IMAGE=tesserarr:e2e-next scripts/e2e/run.sh tesserarr:e2e
  ```
- **Content Security Policy** (`e2e/security-headers.spec.ts`, ADR-0023). A spec takes `test` from `./support/test`,
  never from `@playwright/test`: that `test` fails every test in which the browser reports a policy violation on a
  page it visits (`securitypolicyviolation` and the console). A source the page needs is added at one place, the
  table in `app/Http/Security/SecurityHeaders.php`, with the pinned text in `tests/Feature/Security/SecurityHeadersTest.php`;
  a spec that opens a foreign host on purpose does it from a page of another origin, not from one of the instance.
- **On-screen keyboard** (`e2e/keyboard.spec.ts`). Every dialog, search and combobox adds a case to `keyboardCases` in
  `e2e/support/keyboard-cases.ts` (with `covers`, and `prepare`/`open`/`cleanup` for data it makes and the state it
  starts from); each case runs once, in all four modes one after the other, and uses `expectInSight` from
  `e2e/support/keyboard.ts`. A check on a real Android
  phone with Chrome and an iPhone with Safari stays part of the release acceptance.

## Website

The user documentation lives in [`website/`](website/) (Astro Starlight, its own `package.json` and `package-lock.json`)
and is published from `main` to GitHub Pages (`.github/workflows/website.yml`). Pull requests and milestone pushes only
build and check it. The site is **public**. Deploying needs GitHub Pages switched
on with the source "GitHub Actions" (repository settings); until then the `deploy` job fails and the built site is
still available as the artifact `website-dist`.

- English and German are maintained together: a change to a page under `website/src/content/docs/` is complete only when
  the English and the German page change in the same pull request. The `locale parity` job fails when a page exists in one
  language only.
- Every feature comes with its page, in the pull request that builds it.
- A page shows a command and its expected answer: a `bash` block followed by a `text` block. A page with nothing to run is
  listed with its reason in `website/scripts/page-commands.test.mjs`, which fails otherwise.
- The compose template for installations is `deploy/compose.yaml` with `deploy/env.example`; the guide downloads both.
- Internal links start with the base path, `/tesserarr/…/` with the trailing slash, as long as the site sits under the
  repository name on GitHub Pages. `starlight-links-validator` fails the build on a broken internal link and on a relative
  one.
- Two pages are generated and checked in the PHP job: `reference/cli.md` (both languages) from
  `php artisan list --format=json` by `scripts/cli_reference.py` ("CLI reference is up to date"), and the API reference
  from `website/openapi/openapi.json` ("API spec is up to date", see "API documentation"). Change the command or the
  route, regenerate, commit.
- The `real-data scan` job (`scripts/privacy_scan.py`) fails on private IPv4 addresses (the carrier-grade NAT range of Tailscale included), host
  names of an installation and personal e-mail addresses in `website/src`, `website/public` and `website/openapi`; the
  `build` job runs it again over the pages and the sitemap of the built site in `website/dist`. The scan reads every
  file as bytes, whatever its format: once as UTF-8 with replacement and once without NUL bytes, which also covers
  UTF-16 and UTF-32 text. It cannot see into compressed content (zip, gzip, compressed PNG text). A file with a chance
  match that cannot change is listed in `EXEMPT_FILES` by path and SHA-256 with a reason, never by a suffix. The
  `Privacy / secret scan` check runs the same script over every versioned file (`python3 scripts/privacy_scan.py --git-files`),
  less the few files `REPO_EXCLUDES` names.
- The website needs Node 22.23.4 or newer (Astro's minimum); `website/.nvmrc` pins the Node 26 line that CI uses. The
  `NODE_IMAGE` of `docker/base-images.env` builds the app's assets with the same Node 26 line.

## API documentation

The token API under `/api/v1` is described by an OpenAPI document that [Scramble](https://scramble.dedoc.co/) generates
from the code. Only `/api/v1` is exported, never the session API under `/api/v1/app` (`App\OpenApi\PublicApiRouteResolver`).
The document is committed as `website/openapi/openapi.json`; the website renders it, and so does the API reference in the
app at `/docs/api` (Scalar, for signed-in users, without a CDN). Scramble's own pages are switched off.

Every operation needs, and the `API quality gate` (`scripts/openapi_quality.py`) fails without:

| Item | How |
| ---- | --- |
| A unique `operationId` | the route name or `#[Endpoint(operationId: '…')]` |
| Summary and description | the PHPDoc of the controller method (first line, then the rest) or `#[Endpoint(title: …, description: …)]` |
| A description for every parameter | a PHPDoc comment on the validation rule, or `#[QueryParameter]`, `#[PathParameter]`, `#[BodyParameter]` |
| Examples for the request body and every 2xx response | `@example` in the PHPDoc comment of each validation rule (see below), `example:` on the parameter attributes, `#[Response(200, '…', examples: [...])]` |
| At least one 4xx response, each with its meaning | `#[Response(403, 'The token lacks …')]`, and the ones Scramble infers from `validate()` (422) and from `authorize()` or `abort(403)` (403); Scramble writes those as references into `components/responses`, which the gate resolves |
| The token ability | the route's `can:<permission>` middleware; `App\OpenApi\TokenAbilityExtension` writes it as the scope of the `apiToken` security requirement, from the same middleware that checks it |

A body example is required, also for a body that only comes from `validate()`. Give each rule a PHPDoc comment with its
meaning and an `@example`:

```php
$request->validate([
    /**
     * Why the invitation is revoked.
     *
     * @example no longer needed
     */
    'reason' => ['required', 'string'],
]);
```

**`authorize()` alone does not satisfy the gate.** A check inside the controller (`$this->authorize()`, `Gate::authorize()`)
is invisible to the export; the permission of a `/api/v1` route must also be its `can:<permission>` middleware, or the gate
reports "no token ability". An empty security alternative (`{}`) is refused, and `operationId`s are compared without
case.

A pull request that adds or changes a route under `/api/v1` runs `php artisan scramble:export` and commits the document.
"API spec is up to date" fails when the committed file differs from the export, is missing or is new.

## Writing

All prose in this repository is **English**: documentation, code comments, commit messages, pull requests, issues and
release notes. Only the German pages of the website and the German interface texts are German.

Write for the reader: what they want to do, then how. Short sentences, one idea each. The `Prose` check runs
[Vale](https://vale.sh/) (rules in `.vale.ini` and `.vale/`) on `README.md`, `CONTRIBUTING.md`, `CLAUDE.md`, `docs/` and
the English website pages. German prose markers in an English document are an error and fail the check; filler words and
long sentences are warnings that are only reported. Run it locally with `scripts/vale_setup.sh`, then
`.vale/bin/vale $(scripts/vale_scope.sh)`.

## Dependencies and licences

Tesserarr is licensed under the GNU Affero General Public License v3.0 or later. Every dependency that ships in the image
must carry a licence the project can redistribute under it. One file decides: [`licence-policy.yml`](licence-policy.yml)
(JSON, which is valid YAML). It holds the allow list (`allow-licenses`) and the reviewed exceptions
(`x-licence-exceptions`).

The `Licence gate (composer, npm)` check judges the **whole** locked dependency tree, not only what a pull request
changes:

```bash
composer licenses --no-plugins --format=json --no-dev --locked > composer-licences.json
npm --prefix .github/licence-tools ci --ignore-scripts
.github/licence-tools/node_modules/.bin/license-checker-rseidelsohn --production --excludePrivatePackages --json > npm-licences.json
php scripts/licence_gate.php composer-licences.json npm-licences.json licence-policy.yml
```

It prints every refused package with its licence and exits 1. A Composer licence list is a choice (one allowed entry is
enough); an npm expression follows SPDX (`OR` needs one allowed side, `AND` needs all). The same job runs `composer audit`
and `npm audit --omit=dev --audit-level=high`. It runs the same `npm audit` threshold, on the lockfile alone, for the
other npm projects: `.github/licence-tools/`, `.github/release-tools/` and `website/`.

**A new dependency whose licence is on the list needs nothing.** If the gate refuses a package whose real licence is
acceptable (metadata that is wrong, ambiguous or missing), add an exception in the same pull request:

```json
{"purl": "pkg:npm/example@1.2.3", "licence": "MIT", "reason": "package.json has no licence field; the LICENSE file is the MIT text."}
```

The purl names the exact version (`pkg:composer/vendor/name@version` or `pkg:npm/name@version`), so an update is judged
again. `licence` is the SPDX expression of the licence file and has to pass the allow list itself.

A licence that is **not** on the list is not an exception to add quietly: it is a decision about what the project may
redistribute. Open an issue first. `GPL-2.0-only`, `LGPL-2.0-only` and SSPL are left out on purpose (incompatible with
AGPL-3.0), as is anything non-free.

### THIRD_PARTY_NOTICES

[`THIRD_PARTY_NOTICES`](THIRD_PARTY_NOTICES) carries the licence texts of the third-party packages that ship in the image: the
Composer production tree (without the project's own path package) and the npm production tree, reduced to what the bundle
can contain. It is **generated** from the same two lists the gate judges, and it ships in the image as `/app/THIRD_PARTY_NOTICES`.
It names no versions, so a plain version bump leaves it as it is; a package that comes or goes, or a changed licence text,
makes the `Licence gate (composer, npm)` check fail with a diff until you regenerate it:

```bash
composer install --no-dev --no-scripts --no-plugins --no-autoloader --ignore-platform-reqs
npm ci --omit=dev --ignore-scripts
composer licenses --no-plugins --format=json --no-dev --locked > composer-licences.json
npm --prefix .github/licence-tools ci --ignore-scripts
.github/licence-tools/node_modules/.bin/license-checker-rseidelsohn --production --excludePrivatePackages --json > npm-licences.json
php scripts/third_party_notices.php generate composer-licences.json npm-licences.json licence-policy.yml > THIRD_PARTY_NOTICES
```

(That replaces `vendor/` and `node_modules/` with the production trees; run it in a throw-away copy of the repository or
reinstall the development trees afterwards.)

**Renovate pull requests.** A Renovate update that adds a package to the production tree or removes one makes the file stale. The
workflow `Renovate notices` (`.github/workflows/renovate-notices.yml`) regenerates it for such a pull request and commits it
to the `renovate/*` branch as the Renovate app (`chore(deps): regenerate THIRD_PARTY_NOTICES`, one commit that GitHub writes
only if the branch still ends where the file was generated); every check then runs again on the new head. It reacts to pull
requests that change `composer.lock` or `package-lock.json`, come from this repository, from the Renovate app and from a branch
`renovate/*`, and only runs `generate` with the installs of the licence gate (`npm ci --ignore-scripts`,
`composer install --no-scripts --no-plugins`): the job that runs the repository's scripts has no secret, and the job that holds the app
token checks out nothing and writes the one file it is handed.

**A new or removed package never merges without the maintainer.** The ruleset of `milestone/**` asks for no review and
Renovate merges by itself once the checks are green, so a code owner on the file would stop nothing there. The required check
`Licence gate (composer, npm)` does it instead: for a pull request of a bot (the user type GitHub sets) that changes
`THIRD_PARTY_NOTICES`, it is red, with the message "a code owner has to approve the pull request", until a code owner of that
file (read from `.github/CODEOWNERS` on the base branch) has approved exactly the head commit the check runs for
(`scripts/notices_approval.py`). A new commit voids the approval, as does a later request for changes or a dismissal.
Submitting or dismissing the review runs the gate again by itself (`.github/workflows/licence-gate-review.yml` re-runs the
latest run for the head as a new attempt, so the check keeps its name and one result). A pull request of a person is not
affected, and neither is a bot's pull request that leaves the file alone. The workflow files and the script are owned files:
a bot's change to them does not merge by itself (`renovate.json` lets only lockfiles and `docker/base-images.env` automerge).
Without the app credentials, or when the commit does not come (the check `Renovate notices` shows why), regenerate by hand with the commands
above and push the file to the Renovate branch. Renovate stops updating a branch that carries a commit of somebody else, so
after a hand-made commit the rebase of that branch is yours too.

**Scope.** The file covers the Composer and npm packages that ship, plus the texts in `resources/licenses/base-image/`
(FrankenPHP, Caddy, PHP, and the helper code of the build tool that sits in the browser bundle: the module preload
helper of Vite, whose licence is the one of Vite-Plus, Rolldown and Vite). The operating system packages of the base
image (Debian) are not in it, and neither are the Go modules compiled into the Caddy and FrankenPHP binary or the
libraries linked into PHP (their sources and licences are those of the upstream projects at the versions in
`docker/base-images.env`); the licence texts of the Debian packages are in the image under `/usr/share/doc/<package>/copyright`, and the
`Docker` job of CI checks with `test -s` that the ones it names exist. The four texts in
`resources/licenses/base-image/` are held against their upstream files by the same job (`verify-upstream`): it reads the
versions from `frankenphp version` in the built image, fetches `LICENSE` of `php/frankenphp`, `caddyserver/caddy` and
`php/php-src` at that tag, and cuts the build tool text from the `LICENSE` inside the npm package that `package-lock.json`
names for `vite`. A new version with the same text passes; a changed text fails and asks you to update the file and
regenerate; an upstream that cannot be read fails with its own message. Evidence for the build tool: the browser bundle
contains the module preload helper of Vite and no other runtime of Rolldown. Repeat it on a built bundle
(`npm run build`, or `/app/public/build` in the image) with
`grep -l 'vite:preloadError' public/build/assets/*.js` (finds the helper) and
`grep -liE 'rolldown' public/build/assets/*.js` (finds nothing).

**What is taken over.** From the root of each shipped package: `LICENSE`, `LICENCE`, `COPYING`, `UNLICENSE`, `NOTICE`
and the third-party notice files (`THIRD_PARTY_NOTICES`, `THIRD-PARTY-NOTICES`, `ThirdPartyNotices`,
`ThirdPartyNoticeText`, `CopyrightNotice`), which carry the licences of code a package bundles (on the real tree
`@scalar/api-reference` with pbkit, `@scalar/use-codemirror` with `@replit/codemirror-css-color-picker` and `unhead`
with html5lib). No shipped package keeps such a file in a subfolder. The generator stops when a package that asks for its
licence text has none, except for MIT: a package whose metadata names MIT but which ships no licence file gets an entry
that says so, names the authors and the source its `composer.json`/`package.json` gives, and carries the terms of the
MIT licence without a year or holder of its own. A package without a licence file and without an author or source
stops the run. Two lists in `licence-policy.yml` steer the generator: `x-notice-build-only` names the roots of
`package.json` that run at build time only (they and what only they need are left out; the run stops when a root named
there is not in `dependencies` any more or when a shipped package needs it), and `x-notice-borrowed-text` names a
package that takes the licence file of a sibling from the same repository. The `Docker` job of CI reads the file inside
the built image and checks that it names every Composer package of the image and carries the base image texts.

### Dependency updates (Renovate)

[Renovate](https://docs.renovatebot.com/) keeps the dependencies current: Composer, npm (also the release toolchain in
`.github/release-tools/`), GitHub Actions (pinned by SHA), the base images in `docker/base-images.env` and the images
pinned by digest in the workflows and scripts (PostgreSQL, Playwright, Trivy). It runs self-hosted twice a day, at
02:17 and 14:17 UTC (`.github/workflows/renovate.yml`; a merge happens in the run after the checks finished), as its own
GitHub App, which is no bypass actor of the rulesets, reads `renovate.json`
from `main` and opens pull requests against `main` and every `milestone/**` branch. The app is identified by its **client ID**,
the repository variable `RENOVATE_APP_CLIENT_ID` (not a secret), and the secret `RENOVATE_APP_PRIVATE_KEY`; the secret
`RENOVATE_APP_ID` (the numeric app ID, `app-id` of `actions/create-github-app-token`, deprecated) is only used while the variable is empty. Set the variable,
and the Renovate workflows use it from the next run; then the secret can be deleted. Files shared with `main` (workflows, scripts, `docker/base-images.env`) are updated on `main` only
and reach a milestone with its sync pull request. Dependabot opens no version updates; Dependabot alerts stay on.

- **Commit messages** follow Conventional Commits: `chore(deps):` for updates that do not ship (development
  dependencies, lockfile updates, base images), `fix(deps):` for a security fix of a dependency in the image, which
  releases a patch, and `ci(deps):` for GitHub Actions and the release toolchain.
- **Weekly groups.** Patch, minor and digest updates of what is pinned inside the workflows come once a week (Monday
  morning) in one pull request, as do patch and minor updates of development and optional dependencies, so that the
  maintainer approves two pull requests instead of one per package. Majors stay single pull requests. Workflows hold
  the release and registry secrets and build tools make the shipped bundle, so none of these merges by itself.
  `conventional-changelog-writer` is an override of the release toolchain, pinned to 9.2.0 on purpose (#123), and
  Renovate does not touch it. vite, vite-plus, vitest and `@vitest/coverage-v8` move as one group, because vite-plus
  pins vitest and the vite core exactly. A security update of one of them comes in that group too
  (`vulnerabilityAlerts.groupName`); Renovate would otherwise open it alone, and it could not build. It takes the lowest
  fixed version while the others take the newest, so a mismatch is possible and the checks refuse it.
- **npm lockfiles.** Renovate deletes the entries of the updated packages from a lockfile before it runs `npm install`.
  One run then drops packages whose peer dependency points at them (#227), so it runs twice
  (`postUpdateOptions: npmInstallTwice`).
- **Waiting time.** An update is offered once the release is three days old (npm, Composer, GitHub Actions) or two days
  (Docker images); a security fix comes at once. A release without a timestamp is never treated as old enough. Docker Hub
  dates every tag by its last push, so a re-pushed tag starts the wait again for its digest update. GHCR and MCR give no
  timestamps; their updates are offered without a wait, but they only sit in owned files and never merge by themselves.
- **Automerge.** Renovate merges an update by itself once every check of the pull request is green, but only for the
  kinds `renovate.json` marks `automerge`: updates inside the declared range, which change only `composer.lock` or a
  `package-lock.json`, and patch, minor and digest updates of the base images in `docker/base-images.env`. Those files
  have no code owner (`.github/CODEOWNERS`), and `renovate.json` stays owned, because it decides what merges without
  review. The exception is the tooling under `.github/`: the release tools run with the release key, so nothing in
  `.github/release-tools/` merges by itself and its lockfile has a code owner; the licence checker in
  `.github/licence-tools/` is not in the automerge rules either. The ruleset of `main` asks for a code owner's
  approval, the one of `milestone/**` for no review at all, so on a
  milestone only these `automerge` rules and the required checks stand between an update and the merge; anything else
  waits for the maintainer. Lockfile maintenance
  (Mondays) refreshes the transitive versions and is merged by the maintainer: it has no release timestamps, so the
  waiting time cannot hold its new versions back. The required check `Lockfile sources` (`scripts/lockfile_sources.py`) keeps every locked download on its
  expected host: `https://registry.npmjs.org/` with a sha512 integrity for npm, GitHub or Packagist over https for
  Composer. Beyond the host, every locked package must equal its published metadata (npm registry, Packagist), be
  required from `package.json` or `composer.json`, and, on a pull request, not go down or change its major against the
  target branch unless the manifest changes as well. Versions are compared per package name, wherever the package
  sits in `node_modules`, and per major: within each major of the target branch the highest version may not go down
  and no new copy may sit below it, a major may only disappear for a higher one the branch already had, and a major
  it did not hold fails. For npm, the version each package loads for a dependency may not go down either, also for a
  package that moved to another place in `node_modules` (compared with the copies of the same package on the target
  branch); bundled copies inside another package's tarball are never an allowed version. Whether an entry is
  bundled follows from the tree (a package above it that bundles it), not from its `inBundle` flag, and the two must
  agree. Every dependency must also resolve, by Node's lookup, to a copy that satisfies the range its consumer declares
  (the "invalid" of `npm ls`, with the range rules of node-semver 7.8.6, the version in npm 11.21 and 12.2: `^`, `~`, `||`, hyphen and x-ranges, prereleases only next to a
  comparator of the same `major.minor.patch`, `npm:` aliases, flat `overrides` of `package.json`), so a package that moved
  in the tree cannot load a version its own range excludes, and a dependency that the lock does not hold at all (a required
  one; optional ones and optional peers may be missing) is refused too. An override that names a scope or a selector (`a@^1`,
  `{"a": {"b": ...}}`) is refused by name: npm picks it per consumer by rules this check does not copy. The lockfiles are found with `git ls-files`: one committed
  under `vendor/`, `node_modules/` or `.dev/` is checked like the others, one that git ignores is not, and a `yarn.lock`,
  `pnpm-lock.yaml`, `npm-shrinkwrap.json`, `bun.lock` or `bun.lockb` anywhere is refused, because nothing here would check
  what it installs. A Composer package belongs in
  `packages` exactly when `require` needs it, and Composer prereleases are ordered like Composer orders them
  (`beta9` < `beta10` < `RC1`). A `--base` that is not a commit fails the check.
- **The stand-in in the release tools (`.github/release-tools/package.json`).** `semantic-release` depends on
  `@semantic-release/npm`, which brings the whole npm CLI as a bundle inside its tarball. `overrides` cannot reach a bundled
  copy, so its advisories could not be fixed. This project publishes no npm package and `.releaserc.json` names its
  plugins, so the plugin is never loaded: an override puts `@semantic-release/error` (no dependencies, no scripts) in its
  place. Adding `@semantic-release/npm` to `.releaserc.json` needs the override removed first; the CI step "The release
  configuration loads" (`.github/release-tools/check-config.mjs`) fails otherwise.
- **The overrides of the website (`website/package.json`).** `css-select`, `css-what` and `form-data` are held at fixed
  versions that their consumers (`svgo`, `httpsnippet`) do not declare yet, because of advisories.
  `website/scripts/dependencies/overrides.test.mjs` runs the consumers on them. Remove an override, and its case in the
  test, once the consumer declares a fixed version itself.
- **When `Lockfile sources` refuses a legitimate update.** The check fails closed on cases the project does not have
  today: an npm alias that only a dependency declares, a Composer metapackage, a `dev-*` version, a path repository
  declared with a glob, an npm dedupe that lets a package load an older copy that already sat in the tree (still
  within its range, but lower than what it loaded on the target branch), and a dependency range that is a dist tag
  (`latest`), a URL or `workspace:`, which no version comparison can read. Such a pull request needs the maintainer: confirm the change by hand (the package, its source
  and why it is needed), then extend `scripts/lockfile_sources.py` with a test for that case in the same pull request,
  instead of merging past a red check. An update that changes `composer.json`,
  `package.json`, a workflow, a GitHub Action or `docker/Dockerfile` waits for the maintainer's review, as does every
  major update.
- **Base images.** `docker/base-images.env` is the only place the base images are pinned (`NAME_IMAGE=repository:tag@sha256:<digest>`);
  `docker/Dockerfile` declares them as `ARG` without a default. The check `Base image pins` (`scripts/base_images.py
  check`, a required check) fails when the two differ, and when a pin names an image that is not on the allowlist in
  `scripts/base_images.py`: the pin file is one of the two kinds of file Renovate may merge by itself (`renovate.json`), so only a tag or a digest may change unreviewed. On a
  pull request a pin may also not go down against the target branch or change its flavour (`-php8.5-trixie`), and
  every pin that changes must carry the digest Docker Hub serves for its tag at that moment.

## Licence headers

<!-- REUSE-IgnoreStart -->

Every file the project owns starts with two SPDX lines in its own comment syntax:

```text
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
```

Put them at the top, after `<?php`, a shebang (`#!`) or a `<!doctype html>` line if the file has one:

```php
<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);
```

Every PHP file declares strict types, after the SPDX lines where it has them. Pint enforces it (`declare_strict_types`
in `pint.json`).

```yaml
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
```

The `#` form applies to shell, YAML, TOML, INI, `Dockerfile`, `Caddyfile` and `.gitignore`; the `//` form to TypeScript and
JavaScript; Markdown and HTML use an HTML comment, Svelte components too, CSS uses `/* … */`.

- The year is the year the file was created. It is not bumped when the file changes.
- You may add your own line `SPDX-FileCopyrightText: <year> <your name>` below the first one. This is voluntary; the
  [CLA](CLA.md) stays as it is.
- Files that cannot carry a comment (JSON, lockfiles, images) and third-party files are covered by
  [`REUSE.toml`](REUSE.toml). A new entry there needs a comment that says why. Third-party files keep their own licence and
  copyright: the files taken over from the Laravel Svelte starter kit and the shadcn-svelte components stay MIT.
- `packages/laravel-jmap-client/` is licensed under **MIT**, not AGPL, so the package can be used in projects under any
  licence. Its files carry `SPDX-License-Identifier: MIT`; the package has its own `LICENSE`.
- `reuse lint` must pass (CI job `REUSE — licensing of every file`, locally
  `docker run --rm -v "$PWD":/data fsfe/reuse:6.3.0-debian lint`).

<!-- REUSE-IgnoreEnd -->

## Milestones, branches and releases

Patch releases come from `main`. Minor and major releases come from a **milestone**: an integration branch
`milestone/X.Y.0` that collects the features of version `X.Y.0` and is merged into `main` as one pull request. Releases are
made from `main` only; a milestone ships by merging `milestone/X.Y.0` into `main`, never from the milestone branch itself.

| Change                                         | Branch from                         | Pull request targets          | Merge style      | Released as               |
| ---------------------------------------------- | ----------------------------------- | ----------------------------- | ---------------- | ------------------------- |
| Feature (`feat`)                               | `milestone/X.Y.0`                   | `milestone/X.Y.0`             | squash           | part of `X.Y.0`           |
| Breaking change (`!`, `BREAKING CHANGE:`)      | `milestone/X.0.0`                   | `milestone/X.0.0`             | squash           | part of `X.0.0`           |
| Bug or security fix (`fix`, `perf`)            | `main`                              | `main`                        | squash           | next patch release        |
| Docs, CI, chore, refactor, tests               | `main` (or the milestone it belongs to) | same                      | squash           | not released on its own   |
| Milestone                                      | (none)                              | `milestone/X.Y.0` into `main` | **merge commit** | exactly `X.Y.0`           |
| Patch milestone                                | (none)                              | `milestone/X.Y.x` into `main` | **merge commit** | next free patch `X.Y.Z`   |
| Sync after a fix                               | (none)                              | `main` into `milestone/X.Y.0` | **merge commit** | (nothing)                 |

**Starting a milestone.** A maintainer opens the GitHub milestone `X.Y.0` and creates `milestone/X.Y.0` from `main`. CI
runs for pull requests into `milestone/**` exactly as for `main`. Major versions only come through a milestone `X.0.0`.
The first release of the project is `0.1.0`. The repository carries the tag `v0.0.0` on the initial commit as the
starting point: without it, semantic-release computes `1.0.0` for the first `feat`, and the release guard stops the run.
A maintainer sets it once:

```bash
git tag -a v0.0.0 85c6f9bb0a560e4f957451260de09f8c8875e140 -m "v0.0.0: baseline before the first release"
git push origin v0.0.0
```

**One branch and one pull request per task.** Each task of a milestone gets its own branch from the milestone branch and
one pull request against it, squash-merged after review.

**Workflow and repository files go to `main` first.** GitHub runs `schedule` and `workflow_dispatch` only from workflow
files on the default branch, and Renovate and Dependabot read their configuration only there. So workflows,
`renovate.json`, `.github/dependabot.yml`, `docker/base-images.env`, CODEOWNERS, the CLA, the licence policy and the
scripts they call come in a separate `chore:` or `ci:` pull request into
`main`; application code comes through the milestone branch. Until the milestone is merged, the jobs that need the
application pass on `main` as an explicitly named no-op; on every other branch a missing `composer.json` or
`package.json` fails them.

**Every issue has a release.** An issue gets a milestone when it is opened: a feature the minor milestone `X.Y.0` it ships
in, a fix the patch milestone `X.Y.x`. The label `status:implemented` marks an issue whose work is done, reviewed and on
the milestone branch; it closes when the milestone pull request is merged (`Closes #N`).

**Shipping a milestone.** Open one pull request `milestone/X.Y.0` into `main` and merge it with a **merge commit**, never
squash or rebase. GitHub then writes the standard subject `Merge pull request #N from strausmann/milestone/X.Y.Z`, which is
how the release guard recognises a milestone release. Do not change that subject (no custom subject when merging). A merge
commit keeps every feature commit, so semantic-release computes exactly `X.Y.0` and the changelog lists each entry.

**The milestone is empty before its release.** A release that merges a milestone needs the GitHub milestone to have no
open issue: close them, move them to another milestone with a reason, or have a maintainer waive one with the label
`release:waived-by-maintainer`. After the release, close the GitHub milestone.

**Patch milestones `X.Y.x`.** A group of fixes for a release line is collected in a patch milestone titled `X.Y.x` (branch
`milestone/X.Y.x`). The title covers every patch `X.Y.Z` with `Z >= 1`: the milestone pull request gets the next free patch
number when it is merged, because dependency updates, weekly rebuilds and single fixes may already have released patches
on the way. Such a milestone takes only `fix`, `perf`, `refactor`, `test`, `docs`, `ci`, `chore` and `build` commits.
Renovate pull requests and single fixes go to `main` at any time.

**Fixes while a milestone is open.** Fixes go to `main` and ship as patch releases. After every patch release from `main`,
merge `main` back into each open milestone branch with a sync pull request (`chore: sync main into milestone/X.Y.0`) and a
merge commit.

**Two guards keep the numbering honest.** The `release-impact` check classifies every pull request into `main`: from a
branch other than `milestone/*` only patch-level or non-releasing changes pass. The release guard runs inside the release
and stops it when the computed version is neither the next patch nor covered by an open milestone, or when a minor version
did not come in through the milestone merge.

## Releases

Releases are scheduled, not made on every merge. The `Release` workflow runs nightly at 04:00 UTC and can be started
early from the Actions tab (with `dry_run` to see the computed version without publishing anything). semantic-release
reads the Conventional Commits on `main` since the last tag, computes the next version, checks it against the release
guard, writes the changelog and tags `v<version>`. Maintainers do not tag by hand.

**Draft first, publish last.** semantic-release creates the GitHub release as a draft. The images are then built from the
tag, the SBOM is attached to the draft, and only then is the draft published. A failed image or SBOM job leaves a draft
and a step summary with the rerun command, never a published release with missing assets.

**Images.** Every release is published as one multi-arch image (`linux/amd64`, `linux/arm64`) to both registries,
`ghcr.io/strausmann/tesserarr` and `docker.io/bstrausmann/tesserarr`, with the same tags:

| Tag          | Built from                         | Example      |
| ------------ | ---------------------------------- | ------------ |
| `x.y.z`      | a release                          | `0.1.0`      |
| `x.y`, `x`   | a stable release                   | `0.1`, `0`   |
| `latest`     | the newest stable release          | `latest`     |
| `dev`        | every push to `main`               | `dev`        |
| `x.y.z-rc.N` | a preview of a milestone           | `0.1.0-rc.1` |
| `x.y.z-preview` | the newest preview of a milestone | `0.1.0-preview` |

A preview gets only its exact tag and the moving `x.y.z-preview`, never `x.y`, `x` or `latest`. Each image carries build provenance (`mode=max`) and an
SBOM; the CycloneDX SBOM is also attached to the GitHub release. The image index is signed without a key (cosign with the
workflow's OIDC token), from `main` and `milestone/*` only:

```bash
cosign verify docker.io/bstrausmann/tesserarr:0.1.0-rc.1 \
  --certificate-identity-regexp '^https://github\.com/strausmann/tesserarr/\.github/workflows/docker-publish\.yml@refs/heads/(main|milestone/[0-9]+\.[0-9]+\.(0|x))$' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

The identity expression accepts one workflow file on the branches that are signed. An expression that only names the
repository would also accept a signature made by any workflow of any branch.

This needs **cosign v3 or newer**. cosign v3 stores the signature as a Sigstore bundle in the OCI referrers of the image;
cosign v2 does not look there and reports `no signatures found`. Without a local installation, run cosign in a container:

```bash
docker run --rm ghcr.io/sigstore/cosign/cosign:v3.0.2 verify docker.io/bstrausmann/tesserarr:0.1.0-rc.1 \
  --certificate-identity-regexp '^https://github\.com/strausmann/tesserarr/\.github/workflows/docker-publish\.yml@refs/heads/(main|milestone/[0-9]+\.[0-9]+\.(0|x))$' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

**Previews.** Every merge into a milestone branch (`milestone/x.y.z`, or `milestone/x.y.x` for a patch milestone)
builds a preview automatically: `Preview image` runs on the push, counts the rc number up from the tags in GHCR
(`0.1.0-rc.4`) and moves the tag `0.1.0-preview` to the same image. A push after the release of that version, a push that
changes only documentation, and a push to a branch that is not signed build nothing. A maintainer can still run
`Preview image` by hand with the milestone version (`0.1.0`, or `0.1.x` for the next free patch); by hand, any branch but
`main` and the milestone branches is refused, because only these are signed. Two merges in a row queue behind each other
and never get the same rc number. A preview is signed like a release image (the signature covers the image index with its
SBOM and provenance attestations), and gets no git tag, no release and no changelog entry. `Registry cleanup` removes
`x.y.z-rc.N` and `x.y.z-preview` on both registries once the release exists; it deletes only when the repository
variable `GHCR_CLEANUP_ENABLED` is `true`, a manual run is a dry run.

A test instance can follow `x.y.z-preview`. When the repository secrets `TESTSTACK_WEBHOOK_URL` and
`TESTSTACK_WEBHOOK_TOKEN` are set, the job `redeploy` calls that webhook (a POST with the token in the header
`X-Gitlab-Token`) after the image is published, so the instance pulls the new image. Without the secrets the job ends
with a notice and the run stays green.

**Weekly rebuild.** `Image rebuild` (Mondays, and by hand) rebuilds the highest published release from its tag, with the
base image pins of `main` and freshly upgraded Debian packages, and scans the rebuild and the published image with the
same Trivy and the same database as the CI report (`scripts/trivy_report.py`). When the rebuild has no more critical and
no more high findings than the published image and fewer of both together, it pushes the empty commit
`fix(image): rebuild with updated base packages` to `main` with the deploy key and starts `Release`: semantic-release
computes the next patch, which the release guard allows, and the release is built, signed and published like any
other, with its SBOM and the Docker Hub description. A commit instead of a release outside semantic-release keeps one
way to release: the changelog lists the rebuild, the tag comes from semantic-release, and the release guard decides.
Critical findings without a fixed version open one issue labelled `type:security`, or are added to the open one; a
finding already listed changes nothing. When the vulnerability database cannot be downloaded, nothing is compared,
released or opened. Before the first release (only `v0.0.0`) the workflow ends with a notice.

**Docker Hub page.** `Docker Hub description` writes `docs/dockerhub/README.md` and the short description to Docker Hub
when the file changes on `main` and after every release. The Docker Hub page is public, so that file follows the same
rule as the rest of the repository: no details of a real installation.

**Repository settings the release needs:**

| Name                         | Kind     | Used by                                              |
| ---------------------------- | -------- | ---------------------------------------------------- |
| `SEMANTIC_RELEASE_SSH_KEY`   | secret   | `Release`: deploy key with write access (ruleset bypass) to push the tag and the changelog; `Image rebuild`: to push the rebuild commit |
| `DOCKERHUB_USERNAME`         | secret   | `Docker — publish`, `Preview image`: the organization name `bstrausmann`, the login of the organization access token |
| `DOCKERHUB_TOKEN`            | secret   | the same jobs: organization access token with Image Push on `bstrausmann/tesserarr` |
| `DOCKERHUB_ADMIN_USERNAME`   | secret   | `Docker Hub description`, `Registry cleanup`: a personal account that is a member or owner of the organization (not the organization) |
| `DOCKERHUB_TOKEN_ADMIN`      | secret   | the same jobs: personal access token of that account, permission Read, Write, Delete. Organization access tokens cannot edit repository metadata (peter-evans/dockerhub-description#294) |
| `TESTSTACK_WEBHOOK_URL`      | secret   | `Preview image`: optional; webhook that redeploys a test instance after each preview |
| `TESTSTACK_WEBHOOK_TOKEN`    | secret   | the same job: the token the webhook expects in the header `X-Gitlab-Token` |
| `ARM64_NATIVE_RUNNER`        | variable | `true` builds arm64 on the native runner (public repositories only); otherwise QEMU |
| `GHCR_CLEANUP_ENABLED`       | variable | `true` lets the weekly `Registry cleanup` delete     |
| `RENOVATE_APP_ID`            | secret   | `Renovate`: ID of the Renovate GitHub App, installed on this repository only |
| `RENOVATE_APP_PRIVATE_KEY`   | secret   | `Renovate`: a private key of that app; each run makes an installation token for this repository from it |

## Trademarks

Sonarr, Radarr, Prowlarr, Plex, Syncthing and other names are trademarks of their owners. Tesserarr is an independent
project; do not add wording that suggests endorsement by, partnership with or affiliation to any of them.
