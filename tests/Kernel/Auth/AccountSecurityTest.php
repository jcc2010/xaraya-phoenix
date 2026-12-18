<?php

declare(strict_types=1);

namespace Xaraya\Tests\Kernel\Auth;

use DateTimeImmutable;
use Xaraya\Kernel\App;
use Xaraya\Kernel\Auth\Grants;
use Xaraya\Kernel\Auth\Http\AccountSecurityController;
use Xaraya\Kernel\Auth\SecondStep\SecondStep;
use Xaraya\Tests\Support\AuthTestCase;
use Xaraya\Tests\Support\Browser;
use Xaraya\Tests\Support\Codes;
use Xaraya\Tests\Support\Html;
use Xaraya\Tests\Support\InterruptedStatement;

final class AccountSecurityTest extends AuthTestCase
{
    private static function whoami(Browser $browser): ?string
    {
        $last = $browser->last;
        $user = json_decode((string) $browser->get('/probe/whoami')->getBody(), true)['user'];
        $browser->last = $last;

        return $user;
    }

    private static function steps(App $app): SecondStep
    {
        return $app->container()->get(SecondStep::class);
    }

    /** The key shown on the setup page. */
    private static function key(Browser $browser): string
    {
        self::assertSame(1, preg_match('/<code class="setup-key">([A-Z2-7 ]+)<\/code>/', $browser->body(), $m), $browser->body());

        return str_replace(' ', '', $m[1]);
    }

    /** @return list<string> the recovery codes on the page */
    private static function codes(Browser $browser): array
    {
        preg_match_all('/<li><code>([^<]+)<\/code><\/li>/', $browser->body(), $m);

        return $m[1];
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }

    public function testGuestsAreSentToLogIn(): void
    {
        $app = $this->probeApp();
        foreach (['/account/security', '/account/security/setup'] as $path) {
            self::assertStringContainsString('/login', (new Browser($app))->get($path)->getHeaderLine('Location'));
        }
        $browser = new Browser($app);
        foreach (['begin', 'off', 'codes'] as $action) {
            $browser->get('/login');
            self::assertSame(401, $browser->post('/account/security/' . $action, ['password' => self::PASSWORD])->getStatusCode());
        }
    }

    public function testAUserTurnsItOnAndOtherSessionsEnd(): void
    {
        $app = $this->probeApp();
        $ada = $this->user($app, 'ada');
        $other = new Browser($app);
        $other->login('ada', self::PASSWORD);
        $browser = new Browser($app);
        $browser->login('ada', self::PASSWORD);

        $browser->get('/account/security');
        self::assertSame(422, $browser->post('/account/security/begin', ['password' => 'not it'])->getStatusCode());
        self::assertSame('/account/security', $browser->get('/account/security/setup')->getHeaderLine('Location'), 'the password comes first');
        $browser->get('/account/security');
        $begin = $browser->post('/account/security/begin', ['password' => self::PASSWORD]);
        self::assertSame('/account/security/setup', $begin->getHeaderLine('Location'));

        $setup = $browser->get('/account/security/setup');
        self::assertStringContainsString('no-store', $setup->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('<img class="setup-qr" src="data:image/svg+xml;base64,', $browser->body());
        $key = self::key($browser);
        self::assertSame(422, $browser->post('/account/security/setup', ['code' => Codes::wrong($key, self::now())])->getStatusCode());
        self::assertSame($key, self::key($browser), 'a typing mistake keeps the key');
        self::assertFalse(self::steps($app)->isOn($ada));

        $done = $browser->post('/account/security/setup', ['code' => Codes::at($key, self::now())]);
        self::assertSame(200, $done->getStatusCode());
        self::assertStringContainsString('no-store', $done->getHeaderLine('Cache-Control'));
        $codes = self::codes($browser);
        self::assertCount(10, $codes);
        self::assertTrue(self::steps($app)->isOn($ada));
        self::assertSame('ada', self::whoami($browser), 'this session goes on');
        self::assertNull(self::whoami($other), 'the others end');

        $browser->get('/account/security');
        self::assertStringContainsString('You have 10 recovery codes left.', $browser->body());
        self::assertStringNotContainsString($codes[0], $browser->body());
        self::assertSame('/account/security', $browser->get('/account/security/setup')->getHeaderLine('Location'), 'the key is gone');
    }

    public function testASecondClickOnTurnOnDoesNotCallTheCodeWrong(): void
    {
        $app = $this->probeApp();
        $ada = $this->user($app, 'ada');
        $browser = new Browser($app);
        $browser->login('ada', self::PASSWORD);
        $browser->get('/account/security');
        $browser->post('/account/security/begin', ['password' => self::PASSWORD]);
        $browser->get('/account/security/setup');
        $code = Codes::at($key = self::key($browser), self::now());
        // The first click's request turns the step on after this one found it off.
        $on = false;
        InterruptedStatement::before($this->db($app)->pdo(), 'second_steps', 2, static function () use ($app, $ada, $key, $code, &$on): void {
            $on = self::steps($app)->turnOn($ada, $key, $code, self::now()) !== null;
        });

        $second = $browser->post('/account/security/setup', ['code' => $code]);
        self::assertSame(303, $second->getStatusCode());
        self::assertSame('/account/security', $second->getHeaderLine('Location'));
        self::assertTrue($on, 'the other request came in between');
    }

    public function testNewCodesAndTurningOffNeedThePasswordAndACode(): void
    {
        $app = $this->probeApp();
        $ada = $this->user($app, 'ada');
        ['secret' => $secret, 'codes' => $codes] = Codes::turnOn($app, $ada, self::now()->modify('-1 hour'));
        $browser = new Browser($app);
        $browser->login('ada', self::PASSWORD);
        $browser->get('/login/code');
        $browser->post('/login/code', ['code' => $codes[0]]);

        foreach (['codes', 'off'] as $action) {
            $browser->get('/account/security');
            self::assertSame(422, $browser->post('/account/security/' . $action, ['password' => 'not it', 'code' => $codes[1]])->getStatusCode(), $action);
            self::assertSame(422, $browser->post('/account/security/' . $action, ['password' => self::PASSWORD, 'code' => 'nope'])->getStatusCode(), $action);
        }
        self::assertTrue(self::steps($app)->isOn($ada));
        self::assertSame(9, self::steps($app)->codesLeft($ada), 'a wrong password does not spend the code');

        self::assertSame(200, $browser->post('/account/security/codes', ['password' => self::PASSWORD, 'code' => $codes[1]])->getStatusCode());
        $new = self::codes($browser);
        self::assertCount(10, $new);
        self::assertSame([], array_intersect($codes, $new));

        $browser->get('/account/security');
        $off = $browser->post('/account/security/off', ['password' => self::PASSWORD, 'code' => Codes::at($secret, self::now())]);
        self::assertSame(303, $off->getStatusCode());
        self::assertFalse(self::steps($app)->isOn($ada));
        self::assertSame('ada', self::whoami($browser));
    }

    public function testPasswordGuessesOnThePageAreLimited(): void
    {
        $app = $this->probeApp();
        $this->user($app, 'ada');
        $browser = new Browser($app);
        $browser->login('ada', self::PASSWORD);
        $browser->get('/account/security');
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(422, $browser->post('/account/security/begin', ['password' => 'guess'])->getStatusCode());
        }
        $locked = $browser->post('/account/security/begin', ['password' => self::PASSWORD]);
        self::assertSame(429, $locked->getStatusCode());
        self::assertNotSame('', $locked->getHeaderLine('Retry-After'));
    }

    public function testARequiredAdministratorMustSetItUpBeforeAnythingElse(): void
    {
        $app = $this->probeApp(['auth.second_step' => 'admins']);
        $app->container()->get(Grants::class)->ensureRole('Deputies', 'Administrators');
        $this->user($app, 'ed', ['Editors']);
        $editor = new Browser($app);
        $editor->login('ed', self::PASSWORD);
        self::assertSame('ed', self::whoami($editor));

        foreach (['root' => 'Administrators', 'dep' => 'Deputies'] as $handle => $role) {
            $user = $this->user($app, $handle, [$role]);
            $browser = new Browser($app);
            self::assertSame('/account/security/setup', $browser->login($handle, self::PASSWORD, '/hello')->getHeaderLine('Location'));
            self::assertNull(self::whoami($browser));
            self::assertSame('/account/security/setup', $browser->get('/login/code')->getHeaderLine('Location'));
            self::assertStringContainsString('/login', $browser->get('/account/security')->getHeaderLine('Location'));
            $browser->get('/account/security/setup');
            $key = self::key($browser);
            self::assertSame(422, $browser->post('/account/security/setup', ['code' => 'nope'])->getStatusCode());
            self::assertNull(self::whoami($browser));
            self::assertSame(200, $browser->post('/account/security/setup', ['code' => Codes::at($key, self::now())])->getStatusCode());
            self::assertCount(10, $codes = self::codes($browser));
            self::assertStringContainsString('href="/hello"', $browser->body());
            self::assertSame($handle, self::whoami($browser));
            self::assertNotNull($this->users($app)->find($user->id)?->lastLogin);

            $browser->get('/account/security');
            self::assertStringNotContainsString('/account/security/off', $browser->body());
            self::assertSame(403, $browser->post('/account/security/off', ['password' => self::PASSWORD, 'code' => $codes[0]])->getStatusCode());
            self::assertTrue(self::steps($app)->isOn($user));
        }
    }

    public function testMakingItRequiredEndsTheSessionsOfAdministratorsWithoutIt(): void
    {
        $before = $this->probeApp();
        $this->user($before, 'root', ['Administrators']);
        $browser = new Browser($before);
        $browser->login('root', self::PASSWORD);
        self::assertSame('root', self::whoami($browser));

        $after = new Browser($this->probeApp(['auth.second_step' => 'admins']));
        $after->cookies = $browser->cookies;
        self::assertNull(self::whoami($after));
    }

    public function testThePagesAreTheSameInBothEngines(): void
    {
        $pages = [];
        foreach (['php', 'twig'] as $engine) {
            $app = $this->probeApp(['view.engine' => $engine]);
            $this->user($app, $engine);
            $browser = new Browser($app);
            $browser->login($engine, self::PASSWORD);
            $browser->get('/account/security');
            $pages[$engine][] = $browser->body();
            $browser->post('/account/security/begin', ['password' => 'x']);
            $pages[$engine][] = $browser->body();
            $browser->post('/account/security/begin', ['password' => self::PASSWORD]);
            $browser->get('/account/security/setup');
            $pages[$engine][] = $browser->body();
            $key = self::key($browser);
            $browser->post('/account/security/setup', ['code' => 'x']);
            $pages[$engine][] = $browser->body();
            $browser->post('/account/security/setup', ['code' => Codes::at($key, self::now())]);
            $pages[$engine][] = $browser->body();
            $browser->get('/account/security');
            $pages[$engine][] = $browser->body();
            $browser->post('/account/security/off', ['password' => self::PASSWORD, 'code' => 'x']);
            $pages[$engine][] = $browser->body();
            $pages[$engine] = array_map(static fn(string $html): string => Html::normalize((string) preg_replace(
                ['/value="[A-Za-z0-9_-]{43}"/', '/base64,[^"]+/', '/([A-Z2-7]{4} ){7}[A-Z2-7]{4}/', '/<li><code>[^<]+/', '/Signed in as \w+/'],
                ['value="TOKEN"', 'base64,QR', 'KEY', '<li><code>CODE', 'Signed in as NAME'],
                $html,
            )), $pages[$engine]);
        }
        self::assertSame($pages['php'], $pages['twig']);
        self::assertStringContainsString(AccountSecurityController::WRONG_PASSWORD, $pages['php'][1]);
        self::assertStringContainsString('KEY', $pages['php'][2]);
    }
}
