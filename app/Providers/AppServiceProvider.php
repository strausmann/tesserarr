<?php

declare(strict_types=1);

namespace App\Providers;

use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Authorization\PermissionSubject;
use App\Broadcasting\CheckedSubscriptions;
use App\Broadcasting\LiveStamp;
use App\Broadcasting\OriginCheckingServer;
use App\Broadcasting\StartLiveServer;
use App\Concurrency\AdvisoryConcurrencyBarrier;
use App\Concurrency\ConcurrencyBarrier;
use App\Concurrency\NullConcurrencyBarrier;
use App\Database\Backup\DatabaseDumper;
use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\PgDump;
use App\Database\Backup\PgRestore;
use App\Database\MigrationLock;
use App\Database\MigrationLockGuard;
use App\Database\PostgresMigrationLock;
use App\Database\WebStatementTimeout;
use App\Http\Security\HstsMaxAge;
use App\Http\Throttle\AddressKey;
use App\Identity\Header\HeaderAuthConfig;
use App\Identity\HostSessionGuard;
use App\Identity\Oidc\DnsHostResolver;
use App\Identity\Oidc\GuardedOidcClient;
use App\Identity\Oidc\HostResolver;
use App\Identity\Oidc\OidcHttpClient;
use App\Mail\MailQueuePurge;
use App\Mail\MailSendLedger;
use App\Mail\MailSetup;
use App\Mail\Transport\AccountTransport;
use App\Mail\Transport\DeadlineSmtpTransport;
use App\Privacy\CleanedFailedJobs;
use App\Privacy\PiiEncrypter;
use App\Privacy\PiiKeys;
use App\Privacy\RedactingLogManager;
use App\Runtime\InstanceRole;
use App\Runtime\RequiredMailer;
use App\Runtime\RequiredQueue;
use App\Runtime\RequiredSecrets;
use App\Runtime\RequiredSession;
use App\Runtime\RoleBoot;
use App\Session\SessionManager;
use App\Session\StartSession;
use App\Settings\Settings;
use App\Settings\SettingsRegistry;
use App\Support\SelfTest\Heartbeat;
use App\Validation\QuietPwnedVerifier;
use App\Validation\TypeStrictValidator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\Rules\Password;
use Laravel\Reverb\Protocols\Pusher\EventHandler;
use Laravel\Reverb\Protocols\Pusher\Server as PusherServer;
use Laravel\Reverb\Servers\Reverb\Console\Commands\StartServer;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use RuntimeException;
use Strausmann\JmapClient\Discovery\DnsResolver;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Discovery\SystemDnsResolver;
use Strausmann\JmapClient\SendLedger;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        RoleBoot::apply($this->app, InstanceRole::fromEnv());

        // The framework adds its own mailers to those of config/mail.php; only the supported ones exist.
        // @phpstan-ignore disallowed.method (the same for every request: this runs once while the providers register)
        $this->app->make('config')->set('mail.mailers', array_intersect_key(
            (array) $this->app->make('config')->get('mail.mailers'),
            array_flip(RequiredMailer::supported($this->app->environment())),
        ));

        // A statement of a web request is stopped after a while (ADR-0045). Set here and not in config/database.php: a
        // configuration cached on the command line would carry "no limit" into the web server.
        // @phpstan-ignore disallowed.method (the same for every request of a process)
        $this->app->make('config')->set('database.connections.pgsql.server_options', WebStatementTimeout::serverOptions(PHP_SAPI));

        // Reverb's origin check compares the scheme and the port too (AllowedOrigins).
        $this->app->bind(PusherServer::class, OriginCheckingServer::class);

        // What the mail sender remembers of the sends it began (issue 202): the first attempt sends at once, later ones look first.
        $this->app->singleton(SendLedger::class, MailSendLedger::class);
        // A request saves only what it changed and never revives a session that ended (ADR-0043).
        // worker-safe: the lifetime of the framework's own two bindings, which these replace. What belongs to one request
        // lives in the store and is reset when it reads the session (MergesOnSave::readFromHandler).
        $this->app->singleton('session', fn (Application $app) => new SessionManager($app));
        // worker-safe: as above; the middleware holds the manager and nothing of a request.
        $this->app->singleton(FrameworkStartSession::class, fn (Application $app) => new StartSession($app->make('session'), fn () => $app->make(CacheFactory::class)));

        $this->app->singleton(ConcurrencyBarrier::class, fn (Application $app) => self::barrier($app));

        // The parsed configuration of the live connection (DB_URL included).
        $this->app->bind(DatabaseDumper::class, fn () => new PgDump(
            DB::connection()->getConfig(),
            (string) config('tesserarr.backup.pg_dump'),
        ));
        $this->app->bind(DatabaseRestorer::class, fn () => new PgRestore(DB::connection()->getConfig()));
        // One instance per command run: the lock and the swap use the same
        // connection, so a restore that lost the lock cannot go on to swap.
        $this->app->scoped(DatabaseSwap::class, fn () => new DatabaseSwap(DB::connection()->getConfig()));
        $this->app->bind(MigrationLock::class, function (): PostgresMigrationLock {
            $swap = $this->app->make(DatabaseSwap::class);

            return new PostgresMigrationLock($swap->maintenance(), $swap->database());
        });

        // tesserarr:migrate hands its lock in; no further migration starts without it.
        $this->app->scoped(MigrationLockGuard::class);

        // A failed job is stored with its exception cleaned as in the log.
        $this->app->extend('queue.failer', fn (FailedJobProviderInterface $store) => new CleanedFailedJobs(
            $store,
            fn (string $payload): bool => app(MailQueuePurge::class)->mayBeStored($payload),
        ));

        // Stateless: it reads request and guard on every call. A binding, not
        // a class name in the gates, so a test can decorate it.
        $this->app->bind(Authorizer::class);

        // Reverb asks again before a private channel is subscribed (ADR-0025).
        $this->app->singleton(EventHandler::class, CheckedSubscriptions::class);
        // And while it is subscribed: `reverb:start` checks its open sockets itself.
        $this->app->bind(StartServer::class, StartLiveServer::class);

        // Personal data (task 8a): the keys are fixed for the process and read
        // from the environment only. Built on first use, so artisan commands
        // that never touch an address (key:generate, migrate on an empty
        // database) run without them; the long-running processes check them
        // while they boot (boot()).
        // worker-safe: the keys come from the environment, which is fixed for the process; nothing of a request is read.
        $this->app->singleton(PiiKeys::class, fn (Application $app) => PiiKeys::fromConfig(
            (array) $app->make('config')->get('tesserarr.pii'),
            self::stringOrNull($app->make('config')->get('app.key')),
        ));
        $this->app->singleton(PiiEncrypter::class, fn (Application $app) => new PiiEncrypter($app->make(PiiKeys::class)));

        // Mail (task 10a): the DNS lookups of discovery and the guard against
        // private hosts. The switch is read on every check: a controller and
        // its services outlive the request under Octane (the route keeps the
        // controller), and the operator may change the switch at any time.
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
        $this->app->bind(HostGuard::class, fn (Application $app) => new HostGuard(
            $app->make(DnsResolver::class),
            fn (): bool => $app->make(Settings::class)->get(MailSetup::ALLOW_PRIVATE_HOSTS, false) === true,
        ));

        // OIDC (task 13): every request to a provider goes through the guard
        // against private addresses (OidcEndpointPolicy, TESSERARR_OIDC_PRIVATE_HOSTS).
        $this->app->bind(HostResolver::class, DnsHostResolver::class);
        $this->app->bind(OidcHttpClient::class, GuardedOidcClient::class);

        // No address reaches a log, not even through the emergency logger.
        // worker-safe: applies to worker/Octane operation. The image runs classically today (`frankenphp run`, `php_server` without `worker`), so the container is rebuilt per request anyway. In worker mode it keeps the container like Laravel's own LogManager does, and Octane hands every request's application to it (GiveNewApplicationInstanceToLogManager calls setApplication()).
        $this->app->singleton('log', fn (Application $app) => new RedactingLogManager($app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->stopAfterAFailedType();

        $auth = $this->app->make(AuthManager::class);
        $auth->extend(HostSessionGuard::DRIVER, fn (Application $app, string $name) => HostSessionGuard::make($app, $app->make(AuthManager::class), $name));

        $this->refuseToStartWithPlaceholderSecrets();
        $this->refuseToServeWithoutPiiKeys();
        $this->refuseAnotherQueue();
        $this->refuseToServeWithBadHeaderAuthSettings();
        $this->warnAboutBadHstsSetting();

        TrustProxies::at(config('tesserarr.trusted_proxies'));

        $this->definePermissionGates();

        $this->refuseTokensOfBlockedOwners();

        $this->limitTheTokenApi();

        // The default mailer sends over the account of the settings page.
        $this->callAfterResolving('mail.manager', function (MailManager $mail): void {
            $mail->extend('tesserarr', fn () => $this->app->make(AccountTransport::class));
            // The emergency mailer MAIL_MAILER=smtp: built as the framework builds it, with the time budget of the
            // account mailer (DeadlineSmtpTransport). Failover uses this creator too.
            $mail->extend('smtp', fn (array $config) => DeadlineSmtpTransport::replacing(
                (new ReflectionMethod($mail, 'createSmtpTransport'))->invoke($mail, $config),
                fn (): float => $this->app->make(AccountTransport::class)->budget(),
            ));
        });

        // A queue worker that loops leaves its mark (task 23, WorkerCheck); the central instance only: a satellite has
        // no queue, and an array cache to keep a mark in is no use.
        if (app(InstanceRole::class) === InstanceRole::Central) {
            Event::listen(Looping::class, static fn (Looping $loop) => app(Heartbeat::class)->beatWorker($loop->connectionName));
        }

        // Every announcement to the open pages moves the stamp the pages compare when they subscribe (LiveStamp).
        Event::listen(LiveStamp::EVENTS, static fn () => LiveStamp::bump());

        Event::listen(MigrationStarted::class, static fn () => app(MigrationLockGuard::class)->beforeMigration());

        // The queue worker and the scheduler run for the whole process with one
        // "request" object; the settings read for one job or task are dropped
        // before the next (SettingsRegistry::forget()).
        Event::listen(
            [JobProcessing::class, ScheduledTaskStarting::class],
            static fn () => app(SettingsRegistry::class)->forget(),
        );
    }

    /** A list where a rule asks for text is refused with 422 and reaches no later rule (TypeStrictValidator). */
    private function stopAfterAFailedType(): void
    {
        $this->callAfterResolving('validator', function (ValidationFactory $factory): void {
            $factory->resolver(fn (Translator $translator, array $data, array $rules, array $messages, array $attributes) => new TypeStrictValidator($translator, $data, $rules, $messages, $attributes));
        });
    }

    /**
     * In production no process of the central instance starts with a secret
     * that is empty or still the CHANGE_ME of deploy/env.example. The
     * realtime server is given fewer secrets and is asked for those only.
     */
    private function refuseToStartWithPlaceholderSecrets(): void
    {
        if (app(InstanceRole::class) !== InstanceRole::Central || ! $this->app->environment('production')) {
            return;
        }
        $realtime = $this->app->runningConsoleCommand('reverb:start');
        if (! $realtime && ! $this->servesOrMigrates()) {
            return;
        }

        $config = $this->app->make('config');
        $unset = $realtime ? RequiredSecrets::unsetForRealtime($config) : RequiredSecrets::unset($config);
        if ($unset !== []) {
            throw new RuntimeException(sprintf('Set a value for %s in .env: empty or still CHANGE_ME.', implode(', ', $unset)));
        }
    }

    /**
     * The processes of the central instance that read or write personal data
     * do not start without usable keys (PiiKeys): a web request, the queue
     * worker, the scheduler and the commands that migrate or rotate the
     * data. A satellite holds no personal data.
     */
    private function refuseToServeWithoutPiiKeys(): void
    {
        if (app(InstanceRole::class) !== InstanceRole::Central) {
            return;
        }

        if ($this->servesOrMigrates()) {
            $this->app->make(PiiKeys::class);
        }
    }

    /**
     * The same processes do not start with another queue than the database of the application (RequiredQueue),
     * with a mailer that is not supported (RequiredMailer) or another session store (RequiredSession).
     * The test environment is excepted: it runs jobs at once (`sync`).
     */
    private function refuseAnotherQueue(): void
    {
        // `tesserarr:migrate` checks itself, to end with the exit code and the message of the other roles
        // (MigrateCommand); the scheduler and the worker of the image ask `tesserarr:start --check` first.
        if (app(InstanceRole::class) !== InstanceRole::Central || $this->app->environment('testing') || ! $this->servesOrMigrates()
            || $this->app->runningConsoleCommand('tesserarr:migrate')) {
            return;
        }
        $config = $this->app->make('config');
        $problem = RequiredQueue::problem($config) ?? RequiredMailer::problem($config, $this->app->environment())
            ?? RequiredSession::problem($config, $this->app->environment());
        if ($problem !== null) {
            throw new RuntimeException($problem);
        }
    }

    /** A web request, the queue worker, the scheduler, or a command that migrates or rotates the data. */
    private function servesOrMigrates(): bool
    {
        return ! $this->app->runningInConsole() || $this->app->runningConsoleCommand(
            'queue:work', 'queue:listen', 'schedule:work', 'schedule:run', 'tesserarr:migrate', 'tesserarr:pii:rotate',
        );
    }

    /**
     * The same processes do not start when the header sign-in is set up
     * wrongly (task 15, Go audit #5.2): a shared secret shorter than 32 bytes,
     * a proxy entry that is no address, an unknown portal, a secret without a
     * subject header (a portal without a stable key and no
     * TESSERARR_HEADER_AUTH_HEADER_SUBJECT). An empty secret is no mistake:
     * the method is just not set up and refuses every request.
     */
    private function refuseToServeWithBadHeaderAuthSettings(): void
    {
        if (app(InstanceRole::class) !== InstanceRole::Central) {
            return;
        }

        if ($this->servesOrMigrates()) {
            HeaderAuthConfig::fromConfig((array) $this->app->make('config')->get('tesserarr.header_auth'));
        }
    }

    /**
     * TESSERARR_HSTS_MAX_AGE that is no whole number of seconds sends no HSTS (HstsMaxAge), and whoever typed it
     * believes it is on: said once at every start, in the migration run that `up` makes first, and by the
     * self-test check "hsts". The value is not logged.
     */
    private function warnAboutBadHstsSetting(): void
    {
        if ($this->app->runningInConsole() && $this->app->runningConsoleCommand('tesserarr:migrate')) {
            HstsMaxAge::warn(Log::channel(), config('tesserarr.hsts_max_age_setting'));
        }
    }

    public const TOKEN_API_TOKEN_LIMITER = 'token-api-token';

    /** Requests per minute and source address on the token path, valid token or not. */
    public const TOKEN_API_PER_ADDRESS = 600;

    /** Requests per minute and token on the token path. */
    public const TOKEN_API_PER_TOKEN = 300;

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * One gate per permission of the catalogue, and each of them only asks
     * the Authorizer (ADR-0016). The credential is the token Sanctum resolved
     * for the request, or null for a session (sanctum.guard = []). A refusal
     * carries the reason of the decision as its message.
     */
    private function definePermissionGates(): void
    {
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, static function (Authenticatable $user) use ($permission): Response {
                $credential = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
                $decision = app(Authorizer::class)->allows(
                    $user,
                    $credential instanceof HasAbilities ? $credential : null,
                    $permission,
                );

                return $decision->allowed ? Response::allow() : Response::deny($decision->reason);
            });
        }
    }

    /**
     * The rate limits of the token path (bootstrap/app.php, group token-api),
     * generous on purpose: the arr apps poll an indexer regularly and search
     * in bursts. Per token after the sign-in, here; per source address before
     * it, in App\Http\Middleware\LimitTokenPathByAddress.
     */
    private function limitTheTokenApi(): void
    {
        RateLimiter::for(self::TOKEN_API_TOKEN_LIMITER, static function (Request $request) {
            $token = $request->user()?->currentAccessToken();

            return Limit::perMinute(self::TOKEN_API_PER_TOKEN)
                ->by($token instanceof PersonalAccessToken ? 'token:'.$token->getKey() : 'address:'.AddressKey::of((string) $request->ip()));
        });
    }

    /**
     * A token of a locked account is no sign-in at all (ADR-0008 point 5):
     * not even on a self-service route that asks no permission. Sanctum
     * already refuses expired tokens; this adds the owner's state, read
     * from the database on every request (User::isBlocked).
     */
    private function refuseTokensOfBlockedOwners(): void
    {
        Sanctum::authenticateAccessTokensUsing(static function (PersonalAccessToken $token, bool $isValid): bool {
            $owner = $token->getAttribute('tokenable');

            return $isValid && $owner instanceof PermissionSubject && ! $owner->isBlocked();
        });
    }

    /**
     * The advisory barrier exists for race tests only: it is bound when the
     * environment is "testing" AND TESSERARR_TEST_BARRIER=advisory. Anywhere
     * else the variable is ignored.
     */
    private static function barrier(Application $app): ConcurrencyBarrier
    {
        if (! $app->environment('testing') || Env::get('TESSERARR_TEST_BARRIER') !== 'advisory') {
            return new NullConcurrencyBarrier;
        }

        return new AdvisoryConcurrencyBarrier(
            (string) Env::get('TESSERARR_TEST_BARRIER_POINT'),
            (int) Env::get('TESSERARR_TEST_BARRIER_KEY'),
        );
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(function (): ?Password {
            if (! app()->isProduction()) {
                return null;
            }
            $rule = Password::min(12)->mixedCase()->letters()->numbers()->symbols();

            return config('tesserarr.password_breach_check.enabled') ? $rule->uncompromised() : $rule;
        });

        // The service that is asked has five seconds, not the framework's thirty: it fails open either way.
        $this->app->extend(UncompromisedVerifier::class, fn (UncompromisedVerifier $verifier, Application $app) => new QuietPwnedVerifier(
            $app->make(HttpFactory::class),
            (int) $app->make('config')->get('tesserarr.password_breach_check.timeout'),
        ));
    }
}
