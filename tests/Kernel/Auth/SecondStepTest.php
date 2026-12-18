<?php

declare(strict_types=1);

namespace Xaraya\Tests\Kernel\Auth;

use chillerlan\QRCode\QRCode;
use DateTimeImmutable;
use LogicException;
use Xaraya\Kernel\App;
use Xaraya\Kernel\Auth\Grants;
use Xaraya\Kernel\Auth\SecondStep\CodeCheck;
use Xaraya\Kernel\Auth\SecondStep\SecondStep;
use Xaraya\Tests\Support\AuthTestCase;
use Xaraya\Tests\Support\Codes;

final class SecondStepTest extends AuthTestCase
{
    private const NOW = '2026-12-18 12:00:00 UTC';

    private static function now(string $change = '+0 seconds'): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::NOW))->modify($change);
    }

    private static function steps(App $app): SecondStep
    {
        return $app->container()->get(SecondStep::class);
    }

    /** @param array<string, mixed> $overrides */
    private function memoryApp(array $overrides = []): App
    {
        return $this->installed(['mail.driver' => 'memory', ...$overrides]);
    }

    public function testTheCodesAreThoseOfRfc6238(): void
    {
        // Appendix B, SHA-1: the last 6 of the 8 digits given there.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 20000000000 => '353130'] as $time => $code) {
            self::assertSame($code, Codes::at($secret, $time));
        }
        $app = $this->memoryApp();
        $ada = $this->user($app, 'ada');
        self::assertNotNull(self::steps($app)->turnOn($ada, $secret, '005924', new DateTimeImmutable('@1234567890')));
    }

    public function testOnlyARightCodeTurnsItOnAndGivesTenRecoveryCodes(): void
    {
        $app = $this->memoryApp();
        $ada = $this->user($app, 'ada');
        $steps = self::steps($app);
        $secret = $steps->newSecret();
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/D', $secret);
        self::assertNotSame($secret, $steps->newSecret());

        self::assertNull($steps->turnOn($ada, $secret, Codes::wrong($secret, self::now()), self::now()));
        self::assertFalse($steps->isOn($ada));

        $codes = $steps->turnOn($ada, $secret, Codes::at($secret, self::now()), self::now());
        self::assertNotNull($codes);
        self::assertTrue($steps->isOn($ada));
        self::assertCount(10, array_unique($codes));
        self::assertSame(10, $steps->codesLeft($ada));
        $stored = json_encode($this->db($app)->select('recovery_codes')->all(), JSON_THROW_ON_ERROR);
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^[0-9a-hjkmnp-tv-z]{4}(-[0-9a-hjkmnp-tv-z]{4}){2}$/D', $code);
            self::assertStringNotContainsString($code, $stored);
            self::assertStringNotContainsString(str_replace('-', '', $code), $stored);
        }
        self::assertNull($steps->turnOn($ada, $steps->newSecret(), '000000', self::now()), 'a second setup never replaces a working one');
        self::assertFalse($steps->isOn($this->user($app, 'bob')), 'one account only');
    }

    public function testACodeWorksForThirtySecondsEitherSideAndOnlyOnce(): void
    {
        $app = $this->memoryApp();
        $steps = self::steps($app);
        $ada = $this->user($app, 'ada');
        $secret = $steps->newSecret();
        $setup = Codes::at($secret, self::now());
        $steps->turnOn($ada, $secret, $setup, self::now());
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, $setup, self::now()), 'the code that turned it on is used');

        $later = self::now('+20 minutes');
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, Codes::at($secret, $later->modify('-60 seconds')), $later));
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, Codes::at($secret, $later->modify('+60 seconds')), $later));
        self::assertSame(CodeCheck::Right, $steps->check($ada, Codes::at($secret, $later->modify('-30 seconds')), $later));
        self::assertSame(CodeCheck::Right, $steps->check($ada, ' ' . substr(Codes::at($secret, $later), 0, 3) . ' ' . substr(Codes::at($secret, $later), 3), $later), 'spaces are ignored');
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, Codes::at($secret, $later), $later), 'used');
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, Codes::at($secret, $later->modify('-30 seconds')), $later), 'older than the last one used');
        self::assertSame(CodeCheck::Right, $steps->check($ada, Codes::at($secret, $later->modify('+30 seconds')), $later));
    }

    public function testARecoveryCodeWorksOnceHoweverItIsTyped(): void
    {
        $app = $this->memoryApp();
        $steps = self::steps($app);
        $ada = $this->user($app, 'ada');
        $bob = $this->user($app, 'bob');
        $codes = Codes::turnOn($app, $ada, self::now())['codes'];
        Codes::turnOn($app, $bob, self::now());

        self::assertSame(CodeCheck::Wrong, $steps->check($bob, $codes[0], self::now()), "another account's code");
        self::assertSame(CodeCheck::Right, $steps->check($ada, $codes[0], self::now()));
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, $codes[0], self::now()));
        self::assertSame(9, $steps->codesLeft($ada));
        $typed = strtr(strtoupper(str_replace('-', ' ', $codes[1])), ['0' => 'O', '1' => 'l']);
        self::assertSame(CodeCheck::Right, $steps->check($ada, $typed, self::now()));

        $new = $steps->newRecoveryCodes($ada);
        self::assertCount(10, $new);
        self::assertSame(10, $steps->codesLeft($ada));
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, $codes[2], self::now()), 'new codes replace the old ones');
        self::assertSame(CodeCheck::Right, $steps->check($ada, $new[2], self::now()));
    }

    public function testFiveWrongCodesLockTheAccountForFifteenMinutesAndMailItsOwnerOnce(): void
    {
        $app = $this->memoryApp();
        $steps = self::steps($app);
        $ada = $this->user($app, 'ada');
        ['secret' => $secret, 'codes' => $codes] = Codes::turnOn($app, $ada, self::now('-1 hour'));
        foreach (['000000x', 'zzzz-zzzz-zzzz', '', Codes::wrong($secret, self::now())] as $wrong) {
            self::assertSame(CodeCheck::Wrong, $steps->check($ada, $wrong, self::now()));
        }
        self::assertSame(CodeCheck::Right, $steps->check($ada, Codes::at($secret, self::now()), self::now()), 'four wrong ones are allowed');
        self::assertSame([], self::mailer($app)->sent);
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, 'zzzz-zzzz-zzzz', self::now()), 'a right code does not forgive the wrong ones');

        self::assertCount(1, self::mailer($app)->sent);
        self::assertSame('ada@example.com', self::mailer($app)->sent[0]->to);
        self::assertStringContainsString('ada', self::mailer($app)->sent[0]->text);
        self::assertSame(CodeCheck::Locked, $steps->check($ada, Codes::at($secret, self::now('+30 seconds')), self::now()), 'the right code');
        self::assertSame(CodeCheck::Locked, $steps->check($ada, $codes[0], self::now()), 'and a recovery code');
        self::assertSame(10, $steps->codesLeft($ada), 'which is not spent');
        self::assertSame(900, $steps->retryAfter($ada, self::now()));
        self::assertCount(1, self::mailer($app)->sent);

        $bob = $this->user($app, 'bob');
        $bobs = Codes::turnOn($app, $bob, self::now('-1 hour'));
        self::assertSame(CodeCheck::Right, $steps->check($bob, $bobs['codes'][0], self::now()), 'other accounts are not locked');
        self::assertSame(CodeCheck::Right, $steps->check($ada, $codes[0], self::now('+901 seconds')));
    }

    public function testTwentyWrongCodesInADayLockTheAccountForTheRestOfIt(): void
    {
        $app = $this->memoryApp();
        $steps = self::steps($app);
        $ada = $this->user($app, 'ada');
        $codes = Codes::turnOn($app, $ada, self::now())['codes'];
        for ($round = 0; $round < 4; $round++) {
            $now = self::now('+' . 20 * $round . ' minutes');
            for ($i = 0; $i < 5; $i++) {
                self::assertSame(CodeCheck::Wrong, $steps->check($ada, 'zzzz-zzzz-zzzz', $now), "round {$round}, guess {$i}");
            }
            self::assertSame(CodeCheck::Locked, $steps->check($ada, 'zzzz-zzzz-zzzz', $now), 'not counted towards the day');
        }
        self::assertSame(CodeCheck::Locked, $steps->check($ada, $codes[0], self::now('+80 minutes')));
        self::assertSame(86400 - 80 * 60, $steps->retryAfter($ada, self::now('+80 minutes')));
        self::assertCount(4, self::mailer($app)->sent);
        self::assertSame(CodeCheck::Right, $steps->check($ada, $codes[0], self::now('+86401 seconds')));
    }

    public function testAMailThatCannotBeSentStillLocks(): void
    {
        $app = $this->memoryApp();
        $steps = self::steps($app);
        $ada = $this->user($app, 'ada');
        Codes::turnOn($app, $ada, self::now());
        $this->db($app)->update('users', ['email' => "broken\n@example.com"], ['id' => $ada->id]);
        $ada = $this->users($app)->find($ada->id) ?? self::fail();
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(CodeCheck::Wrong, $steps->check($ada, '1', self::now()));
        }
        self::assertSame(CodeCheck::Locked, $steps->check($ada, '1', self::now()));
    }

    public function testTurningItOffForgetsTheSecretTheCodesAndTheLimits(): void
    {
        $app = $this->memoryApp();
        $steps = self::steps($app);
        $ada = $this->user($app, 'ada');
        Codes::turnOn($app, $ada, self::now());
        for ($i = 0; $i < 6; $i++) {
            $steps->check($ada, '1', self::now());
        }
        $steps->turnOff($ada);
        self::assertFalse($steps->isOn($ada));
        self::assertSame(0, $this->db($app)->select('recovery_codes')->count());
        self::assertSame(CodeCheck::Wrong, $steps->check($ada, '1', self::now()), 'off: no code is right');
        $steps->turnOff($ada);
        self::assertCount(10, Codes::turnOn($app, $ada, self::now('+1 hour'))['codes']);
    }

    public function testTheSettingRequiresItOfAdministratorsAndRolesBelowThem(): void
    {
        $plain = $this->memoryApp();
        self::assertFalse(self::steps($plain)->isRequired($this->user($plain, 'first', ['Administrators'])), 'optional by default');

        $app = $this->memoryApp(['auth.second_step' => 'admins']);
        $app->container()->get(Grants::class)->ensureRole('Deputies', 'Administrators');
        $steps = self::steps($app);
        $root = $this->user($app, 'root', ['Editors', 'Administrators']);
        $deputy = $this->user($app, 'dep', ['Deputies']);
        $editor = $this->user($app, 'ed', ['Editors']);
        self::assertSame([true, true, false], array_map($steps->isRequired(...), [$root, $deputy, $editor]));
        self::assertTrue($steps->mustSetUp($root));
        Codes::turnOn($app, $root, self::now());
        self::assertFalse($steps->mustSetUp($root));
    }

    public function testAMistypedSettingIsAnErrorNotOptional(): void
    {
        $app = $this->memoryApp(['auth.second_step' => 'admin']);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('AUTH_SECOND_STEP');
        self::steps($app)->isRequired($this->user($app, 'ada'));
    }

    public function testWithoutItsTablesTheStepIsOffForEveryone(): void
    {
        $app = $this->memoryApp(['auth.second_step' => 'admins']);
        $ada = $this->user($app, 'ada', ['Administrators']);
        $this->db($app)->query('DROP TABLE {recovery_codes}');
        $this->db($app)->query('DROP TABLE {second_steps}');
        self::assertFalse(self::steps($app)->ready());
        self::assertFalse(self::steps($app)->isOn($ada));
        self::assertFalse(self::steps($app)->mustSetUp($ada));
    }

    public function testTheQrCodeHoldsTheKeyForTheApp(): void
    {
        $app = $this->memoryApp(['app.name' => 'My: Site']);
        $uri = self::steps($app)->qr($this->user($app, 'ada'), 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
        self::assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $svg = (string) base64_decode(substr($uri, 26), true);
        self::assertStringStartsWith('<svg ', $svg);
        self::assertLessThan(40000, strlen($svg), 'the light modules are one rectangle');
        if (!extension_loaded('gd')) {
            self::markTestSkipped('Reading the code back needs gd');
        }

        self::assertSame(1, preg_match('/viewBox="0 0 (\d+) \1"/', $svg, $m));
        $size = (int) $m[1];
        $image = imagecreatetruecolor(8 * $size, 8 * $size);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, 0xFFFFFF);
        preg_match_all('/M(\d+) (\d+) h1/', $svg, $dark, PREG_SET_ORDER);
        foreach ($dark as [, $x, $y]) {
            imagefilledrectangle($image, 8 * (int) $x, 8 * (int) $y, 8 * (int) $x + 7, 8 * (int) $y + 7, 0);
        }
        ob_start();
        imagepng($image);
        $text = (string) (new QRCode())->readFromBlob((string) ob_get_clean());
        self::assertStringStartsWith('otpauth://totp/My%20%20Site%3Aada?', $text);
        parse_str((string) parse_url($text, PHP_URL_QUERY), $query);
        self::assertSame(['GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'My: Site', '30', '6'], [$query['secret'], $query['issuer'], $query['period'], $query['digits']]);
    }
}
