<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Auth\SecondStep;

use Closure;
use DateTimeImmutable;
use LogicException;
use PDOException;
use Psr\Log\LoggerInterface;
use RobThree\Auth\TwoFactorAuth;
use SensitiveParameter;
use Throwable;
use Xaraya\Kernel\Auth\Grants;
use Xaraya\Kernel\Auth\Throttle;
use Xaraya\Kernel\Auth\User;
use Xaraya\Kernel\Auth\UserRepository;
use Xaraya\Kernel\Db\Connection;

/**
 * The second step at sign-in: one-time codes from an authenticator app (RFC 6238, by robthree/twofactorauth), and
 * recovery codes that stand in for them. Every code works once. Wrong ones are counted per account, whatever the
 * address they come from and whichever kind they are; the password was right by then, so a stranger can't lock
 * anyone out.
 *
 * Until `xar migrate` has made its tables the step is off for everyone, so new code never breaks signing in.
 */
final class SecondStep
{
    public const RECOVERY_CODES = 10;
    public const MAX_WRONG = 5;
    public const WINDOW = 900;
    public const MAX_WRONG_A_DAY = 20;
    public const DAY = 86400;

    private const KIND = 'totp';
    private const ROLE = 'Administrators';
    /** Crockford's base32, lower case: no i, l, o or u. */
    private const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    private readonly TwoFactorAuth $totp;

    private bool $ready = false;

    /**
     * @param Closure(): LimitMail $mail lazy, so a mail setting that is wrong can't stop anyone signing in
     * @param string $site the name authenticator apps show
     * @param string $setting auth.second_step: "admins", or "optional" (or empty)
     */
    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly Grants $grants,
        private readonly Throttle $throttle,
        private readonly LoggerInterface $logger,
        private readonly Closure $mail,
        private readonly string $site,
        private readonly string $setting,
    ) {
        $this->totp = new TwoFactorAuth(new QrSvg(), $site);
    }

    public function ready(): bool
    {
        return $this->ready || ($this->ready = array_diff(['second_steps', 'recovery_codes'], $this->db->tables()) === []);
    }

    public function isOn(User $user): bool
    {
        return $this->row($user) !== null;
    }

    /** Whether the site's setting makes this user use the step: an Administrator, also through a parent role. */
    public function isRequired(User $user): bool
    {
        return match ($this->setting) {
            '', 'optional' => false,
            'admins' => $this->grants->inherits($this->users->rolesOf($user), self::ROLE),
            default => throw new LogicException('auth.second_step (AUTH_SECOND_STEP) must be "optional" or "admins"'),
        };
    }

    /** A required user without the step may do nothing but set it up. */
    public function mustSetUp(User $user): bool
    {
        return $this->isRequired($user) && $this->ready() && !$this->isOn($user);
    }

    public function newSecret(): string
    {
        return $this->totp->createSecret();
    }

    /** The setup QR code as a data: URI. */
    public function qr(User $user, #[SensitiveParameter] string $secret): string
    {
        return $this->totp->getQRCodeImageAsDataUri(str_replace(':', ' ', $this->site) . ':' . $user->handle, $secret);
    }

    /**
     * Turns the step on once a code proves that the app holds $secret. That code counts as used.
     *
     * @return list<string>|null the recovery codes, to show once; null for a wrong code or when the step is on already
     */
    public function turnOn(User $user, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, DateTimeImmutable $now): ?array
    {
        $step = $this->matchingStep($secret, self::clean($code), $now);
        if ($step === null || $this->isOn($user)) {
            return null;
        }
        try {
            return $this->db->transaction(function (Connection $db) use ($user, $secret, $step, $now): array {
                $db->insert('second_steps', [
                    'user_id' => $user->id,
                    'kind' => self::KIND,
                    'secret' => $secret,
                    'last_step' => $step,
                    'created_at' => $now,
                ]);

                return $this->newRecoveryCodes($user);
            });
        } catch (PDOException $e) {
            if (Throttle::isIntegrityViolation($e)) {
                return null; // another request turned it on first
            }
            throw $e;
        }
    }

    /** Checks an app code or a recovery code and uses it up. */
    public function check(User $user, #[SensitiveParameter] string $code, DateTimeImmutable $now): CodeCheck
    {
        $row = $this->row($user);
        if ($row === null) {
            return CodeCheck::Wrong;
        }
        // Count first, then compare: the increment is atomic, so a burst of guesses cannot slip past a limit.
        $wrong = $this->throttle->hit(self::key($user), self::WINDOW, $now);
        if ($wrong > self::MAX_WRONG) {
            return CodeCheck::Locked;
        }
        $today = $this->throttle->hit(self::dayKey($user), self::DAY, $now);
        if ($today > self::MAX_WRONG_A_DAY) {
            return CodeCheck::Locked;
        }
        if ($this->spend($user, (string) $row['secret'], self::clean($code), $now)) {
            // Only this attempt is taken back. Clearing the counters would hand a guesser a new set of tries each
            // time the owner signs in.
            $this->throttle->undo(self::key($user));
            $this->throttle->undo(self::dayKey($user));

            return CodeCheck::Right;
        }
        if ($wrong === self::MAX_WRONG || $today === self::MAX_WRONG_A_DAY) {
            $this->warn($user);
        }

        return CodeCheck::Wrong;
    }

    /** Seconds until a code is looked at again; 0 when one would be now. */
    public function retryAfter(User $user, DateTimeImmutable $now): int
    {
        return max(
            $this->throttle->retryAfter(self::key($user), self::MAX_WRONG, $now),
            $this->throttle->retryAfter(self::dayKey($user), self::MAX_WRONG_A_DAY, $now),
        );
    }

    /**
     * Replaces the account's recovery codes.
     *
     * @return list<string> the new ones, to show once
     */
    public function newRecoveryCodes(User $user): array
    {
        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $code = '';
            for ($i = 0; $i < 12; $i++) {
                $code .= self::ALPHABET[random_int(0, 31)];
            }
            $codes[$code] = implode('-', str_split($code, 4));
        }
        $this->db->transaction(function (Connection $db) use ($user, $codes): void {
            $db->delete('recovery_codes', ['user_id' => $user->id]);
            foreach (array_keys($codes) as $code) {
                // 60 random bits: a slow password hash would add nothing.
                $db->insert('recovery_codes', ['user_id' => $user->id, 'code_hash' => hash('sha256', (string) $code), 'used_at' => null]);
            }
        });

        return array_values($codes);
    }

    public function codesLeft(User $user): int
    {
        return $this->ready() ? $this->db->select('recovery_codes')->where('user_id', '=', $user->id)->whereNull('used_at')->count() : 0;
    }

    /** Removes the step, its recovery codes and its counters. */
    public function turnOff(User $user): void
    {
        if (!$this->ready()) {
            return;
        }
        $this->db->transaction(function (Connection $db) use ($user): void {
            $db->delete('recovery_codes', ['user_id' => $user->id]);
            $db->delete('second_steps', ['user_id' => $user->id]);
            $this->throttle->clear(self::key($user));
            $this->throttle->clear(self::dayKey($user));
        });
    }

    /** Uses $code up if it is right. Each is one conditional UPDATE, so of two requests with one code only one wins. */
    private function spend(User $user, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, DateTimeImmutable $now): bool
    {
        $step = $this->matchingStep($secret, $code, $now);
        if ($step !== null) {
            return $this->db->query(
                'UPDATE {second_steps} SET last_step = ? WHERE user_id = ? AND kind = ? AND last_step < ?',
                [$step, $user->id, self::KIND, $step],
            )->rowCount() === 1;
        }
        $hash = hash('sha256', strtr($code, ['o' => '0', 'i' => '1', 'l' => '1']));

        return $this->db->query(
            'UPDATE {recovery_codes} SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [$now, $user->id, $hash],
        )->rowCount() === 1;
    }

    /** The 30-second step $code belongs to, at most one step from now, or null. */
    private function matchingStep(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, DateTimeImmutable $now): ?int
    {
        $step = 0;

        return preg_match('/^\d{6}$/D', $code) === 1 && $this->totp->verifyCode($secret, $code, 1, $now->getTimestamp(), $step) ? (int) $step : null;
    }

    private static function clean(#[SensitiveParameter] string $code): string
    {
        return strtolower((string) preg_replace('/[\s-]+/', '', $code));
    }

    /** @return array<string, mixed>|null */
    private function row(User $user): ?array
    {
        return $this->ready()
            ? $this->db->select('second_steps')->where('user_id', '=', $user->id)->where('kind', '=', self::KIND)->first()
            : null;
    }

    private function warn(User $user): void
    {
        try {
            ($this->mail)()->send($user);
        } catch (Throwable $e) {
            $this->logger->error('Could not warn {handle} about wrong sign-in codes: {reason}', ['handle' => $user->handle, 'reason' => $e->getMessage()]);
        }
    }

    private static function key(User $user): string
    {
        return 'second-step|' . $user->id;
    }

    private static function dayKey(User $user): string
    {
        return 'second-step-day|' . $user->id;
    }
}
