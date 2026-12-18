<?php

declare(strict_types=1);

namespace Xaraya\Tests\Kernel\Auth;

use DateTimeImmutable;
use Xaraya\Kernel\App;
use Xaraya\Kernel\Auth\Http\LoginController;
use Xaraya\Kernel\Auth\Http\SecondStepController;
use Xaraya\Kernel\Auth\SecondStep\PendingLogin;
use Xaraya\Kernel\Auth\SecondStep\SecondStep;
use Xaraya\Kernel\Auth\Session;
use Xaraya\Kernel\Auth\SessionStore;
use Xaraya\Kernel\Auth\User;
use Xaraya\Tests\Support\AuthTestCase;
use Xaraya\Tests\Support\Browser;
use Xaraya\Tests\Support\Codes;
use Xaraya\Tests\Support\Html;

final class SecondStepLoginTest extends AuthTestCase
{
    private static function whoami(Browser $browser): ?string
    {
        $last = $browser->last;
        $user = json_decode((string) $browser->get('/probe/whoami')->getBody(), true)['user'];
        $browser->last = $last;

        return $user;
    }

    /** @return array{secret: string, codes: list<string>} */
    private static function turnOn(App $app, User $user): array
    {
        return Codes::turnOn($app, $user, new DateTimeImmutable('-1 hour'));
    }

    /** Moves the pending sign-in of the only session back in time. */
    private function age(App $app, int $seconds): void
    {
        $row = $this->db($app)->select('sessions')->first() ?? self::fail('no session');
        $data = json_decode((string) $row['data'], true);
        $data[PendingLogin::KEY]['at'] -= $seconds;
        $this->db($app)->update('sessions', ['data' => json_encode($data)], ['id' => $row['id']]);
    }

    public function testTheRightPasswordAloneDoesNotSignIn(): void
    {
        $app = $this->probeApp();
        $ada = $this->user($app, 'ada');
        $secret = self::turnOn($app, $ada)['secret'];
        $browser = new Browser($app);
        $browser->get('/login');
        $before = $browser->cookies['xar_session'];

        $response = $browser->login('ada', self::PASSWORD, '/hello?x=1');
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/login/code', $response->getHeaderLine('Location'));
        self::assertNotSame($before, $browser->cookies['xar_session']);
        self::assertNull(self::whoami($browser));
        self::assertNull($this->users($app)->find($ada->id)?->lastLogin);
        self::assertSame(0, $this->db($app)->select('sessions')->where('user_id', '=', $ada->id)->count());

        $page = $browser->get('/login/code');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('no-store', $page->getHeaderLine('Cache-Control'));
        $pending = $browser->cookies['xar_session'];
        $wrong = $browser->post('/login/code', ['code' => Codes::wrong($secret, new DateTimeImmutable())]);
        self::assertSame(422, $wrong->getStatusCode());
        self::assertStringContainsString(SecondStepController::WRONG, $browser->body());
        self::assertNull(self::whoami($browser));

        $right = $browser->post('/login/code', ['code' => Codes::at($secret, new DateTimeImmutable())]);
        self::assertSame(303, $right->getStatusCode());
        self::assertSame('/hello?x=1', $right->getHeaderLine('Location'));
        self::assertNotSame($pending, $browser->cookies['xar_session'], 'a new session id');
        self::assertSame('ada', self::whoami($browser));
        self::assertNotNull($this->users($app)->find($ada->id)->lastLogin);
        self::assertSame('/login', $browser->get('/login/code')->getHeaderLine('Location'), 'nothing is pending any more');
    }

    public function testThePasswordStartsANewSessionLifetime(): void
    {
        $app = $this->probeApp();
        self::turnOn($app, $this->user($app, 'ada'));
        $browser = new Browser($app);
        $browser->get('/login');
        // A login page left open for nearly a day: the code must not run into that session's end.
        $this->db($app)->query('UPDATE {sessions} SET created_at = ?', [new DateTimeImmutable('-86340 seconds')]);
        $browser->post('/login', ['login' => 'ada', 'password' => self::PASSWORD]);
        $rows = $this->db($app)->select('sessions')->all();
        self::assertCount(1, $rows);
        self::assertGreaterThan(time() - 60, (new DateTimeImmutable($rows[0]['created_at'] . ' UTC'))->getTimestamp());
    }

    public function testASecondClickOnLogInStillLeadsToTheCodePage(): void
    {
        $app = $this->probeApp();
        $ada = $this->user($app, 'ada');
        self::turnOn($app, $ada);
        $store = $app->container()->get(SessionStore::class);
        $pending = $app->container()->get(PendingLogin::class);
        $now = new DateTimeImmutable();
        $page = Session::fresh();
        $page->token();
        $store->save($page, $now, 7200);
        $clicks = [$store->load((string) $page->id(), $now), $store->load((string) $page->id(), $now)];
        foreach ($clicks as $session) {
            self::assertNotNull($session);
            $pending->start($session, $ada, '/', false, $now);
            self::assertTrue($store->save($session, $now, 7200));
        }
    }

    public function testARecoveryCodeSignsInOnce(): void
    {
        $app = $this->probeApp();
        $codes = self::turnOn($app, $this->user($app, 'ada'))['codes'];
        foreach ([303, 422] as $status) {
            $browser = new Browser($app);
            $browser->login('ada', self::PASSWORD);
            $browser->get('/login/code');
            self::assertSame($status, $browser->post('/login/code', ['code' => $codes[0]])->getStatusCode());
        }
    }

    public function testWithoutTheStepSigningInIsAsBefore(): void
    {
        $app = $this->probeApp();
        self::turnOn($app, $this->user($app, 'ada'));
        $this->user($app, 'bob', ['Administrators']);
        $browser = new Browser($app);
        self::assertSame('/', $browser->login('bob', self::PASSWORD)->getHeaderLine('Location'));
        self::assertSame('bob', self::whoami($browser));
    }

    public function testACodePageNeedsAPasswordFirst(): void
    {
        $app = $this->probeApp();
        $browser = new Browser($app);
        $response = $browser->get('/login/code');
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('Location'));
        $browser->get('/login');
        self::assertSame('/login', $browser->post('/login/code', ['code' => '123456'])->getHeaderLine('Location'));
        self::assertSame(403, $browser->post('/login/code', ['code' => '123456', '_csrf' => 'x'])->getStatusCode());
    }

    public function testThePasswordStepIsForgottenAfterFiveMinutes(): void
    {
        $app = $this->probeApp();
        $secret = self::turnOn($app, $this->user($app, 'ada'))['secret'];
        $browser = new Browser($app);
        $browser->login('ada', self::PASSWORD);
        $browser->get('/login/code');
        $this->age($app, 290);
        self::assertSame(422, $browser->post('/login/code', ['code' => 'x'])->getStatusCode());
        $this->age($app, 20);
        $late = $browser->post('/login/code', ['code' => Codes::at($secret, new DateTimeImmutable())]);
        self::assertSame('/login?expired=1', $late->getHeaderLine('Location'));
        $browser->get('/login?expired=1');
        self::assertStringContainsString(LoginController::EXPIRED, $browser->body());
        self::assertNull(self::whoami($browser));
    }

    public function testAPasswordChangeADisabledAccountOrTheStepTurnedOffEndsAPendingSignIn(): void
    {
        $app = $this->probeApp();
        foreach (['new-password', 'disabled', 'off'] as $case) {
            $user = $this->user($app, $case);
            $secret = self::turnOn($app, $user)['secret'];
            $browser = new Browser($app);
            $browser->login($case, self::PASSWORD);
            $browser->get('/login/code');
            match ($case) {
                'new-password' => $this->users($app)->setPassword($user, 'another password'),
                'disabled' => $this->users($app)->setStatus($user, 'disabled'),
                'off' => $app->container()->get(SecondStep::class)->turnOff($user),
            };
            self::assertSame('/login?expired=1', $browser->post('/login/code', ['code' => Codes::at($secret, new DateTimeImmutable())])->getHeaderLine('Location'), $case);
            self::assertNull(self::whoami($browser), $case);
        }
    }

    public function testTooManyWrongCodesAreRefusedFromAnyAddress(): void
    {
        $app = $this->probeApp(['mail.driver' => 'memory']);
        $secret = self::turnOn($app, $this->user($app, 'ada'))['secret'];
        for ($i = 0; $i < 5; $i++) {
            $browser = new Browser($app, "198.51.100.{$i}");
            $browser->login('ada', self::PASSWORD);
            $browser->get('/login/code');
            self::assertSame(422, $browser->post('/login/code', ['code' => 'nope'])->getStatusCode());
        }
        $browser = new Browser($app, '203.0.113.50');
        $browser->login('ada', self::PASSWORD);
        $browser->get('/login/code');
        $locked = $browser->post('/login/code', ['code' => Codes::at($secret, new DateTimeImmutable())]);
        self::assertSame(429, $locked->getStatusCode());
        self::assertGreaterThan(800, (int) $locked->getHeaderLine('Retry-After'));
        self::assertStringContainsString('Too many wrong codes. Try again in 15 minutes.', $browser->body());
        self::assertNull(self::whoami($browser));
    }

    public function testSigningInAsSomeoneElseSignsTheFirstUserOutAtOnce(): void
    {
        $app = $this->probeApp();
        self::turnOn($app, $this->user($app, 'ada'));
        $this->user($app, 'bob');
        $browser = new Browser($app);
        $browser->login('bob', self::PASSWORD);
        self::assertSame('bob', self::whoami($browser));
        $browser->login('ada', self::PASSWORD);
        self::assertNull(self::whoami($browser));
    }

    public function testBeforeTheMigrationHasRunSigningInStillWorks(): void
    {
        $app = $this->probeApp(['auth.second_step' => 'admins']);
        $this->user($app, 'ada', ['Administrators']);
        $this->db($app)->query('DROP TABLE {recovery_codes}');
        $this->db($app)->query('DROP TABLE {second_steps}');
        $browser = new Browser($app);
        $browser->login('ada', self::PASSWORD);
        self::assertSame('ada', self::whoami($browser));
        self::assertSame(404, $browser->get('/account/security')->getStatusCode());
    }

    public function testTheCodePageIsTheSameInBothEngines(): void
    {
        $pages = [];
        foreach (['php', 'twig'] as $engine) {
            $app = $this->probeApp(['view.engine' => $engine]);
            self::turnOn($app, $this->user($app, 'ada' . $engine));
            $browser = new Browser($app);
            $browser->login('ada' . $engine, self::PASSWORD);
            $browser->get('/login/code');
            $pages[$engine][] = $browser->body();
            $browser->post('/login/code', ['code' => 'nope']);
            $pages[$engine][] = $browser->body();
            $pages[$engine] = array_map(static fn(string $html): string => Html::normalize((string) preg_replace('/value="[A-Za-z0-9_-]{43}"/', 'value="TOKEN"', $html)), $pages[$engine]);
        }
        self::assertSame($pages['php'], $pages['twig']);
        self::assertStringContainsString('autocomplete="one-time-code"', $pages['php'][0]);
        self::assertStringContainsString('aria-invalid="true"', $pages['php'][1]);
    }
}
