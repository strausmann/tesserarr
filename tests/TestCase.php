<?php

declare(strict_types=1);

namespace Tests;

use App\Broadcasting\ConnectionStatusChanged;
use App\Broadcasting\SatelliteJobFinished;
use App\Broadcasting\SatelliteStatusChanged;
use App\Identity\LoginMethod;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Features;
use Tests\Support\ChildDatabase;

abstract class TestCase extends BaseTestCase
{
    /**
     * The environment of the machine that runs the tests must not override a
     * general setting (TZ is set almost everywhere): the override variables
     * (config/tesserarr.php, setting_env) start empty in every test. A test
     * of the override sets one itself.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Under `pest --parallel` this worker's database is not the one a child process would pick from the environment.
        ChildDatabase::export();

        config(['tesserarr.setting_env' => array_fill_keys(array_keys((array) config('tesserarr.setting_env')), null)]);

        // The test environment uses the Reverb driver (the channel tests need its authorisation), and the queue is
        // synchronous: an announcement would be sent to a server that is not there. The three announcements are only recorded; the tests of
        // what they carry (LiveEventsTest) look at the recorded events.
        Event::fake([SatelliteStatusChanged::class, SatelliteJobFinished::class, ConnectionStatusChanged::class]);
    }

    /**
     * Signs $user in for the next requests, as a complete sign-in leaves it:
     * with a second factor proven in this session (task 12,
     * SessionAuthContext), so a test that is not about MFA is not sent to
     * the enrolment. A test of the MFA rules uses signedInWithPasswordOnly().
     */
    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);
        if ($user instanceof User) {
            $this->withSignInOf($user, new SessionAuthContext((int) $user->getKey(), LoginMethod::Password, CarbonImmutable::now()));
        }

        return $this;
    }

    /** Signs $user in with the password and nothing else: no second factor in this session. */
    public function signedInWithPasswordOnly(User $user): static
    {
        parent::be($user);
        $this->withSignInOf($user, SessionAuthContext::password($user));

        return $this;
    }

    /** What a sign-in writes into the session: its context and the account's sign-in number (SignInEpoch). */
    private function withSignInOf(User $user, SessionAuthContext $context): void
    {
        $this->withSession([
            SessionAuthContext::SESSION_KEY => self::contextEntry($context),
            SignInEpoch::SESSION_KEY => (int) ($user->getAttributes()['sign_in_epoch'] ?? 0),
        ]);
    }

    /** @return array<string, mixed> the session entry of $context */
    private static function contextEntry(SessionAuthContext $context): array
    {
        $session = new Store('test', new ArraySessionHandler(1));
        $context->store($session);

        return (array) $session->get(SessionAuthContext::SESSION_KEY);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
