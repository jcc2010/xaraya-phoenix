<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Auth\SecondStep;

use DateTimeImmutable;
use Xaraya\Kernel\Auth\Http\LoginController;
use Xaraya\Kernel\Auth\Session;
use Xaraya\Kernel\Auth\User;
use Xaraya\Kernel\Auth\UserRepository;

/**
 * A sign-in whose password was right and whose second step is still to come, kept in the session's data.
 * Session::userId() stays null, so nothing takes the visitor for signed in. It ends after a few minutes, and at once
 * when the password changes, the account is disabled, or the step it waits for no longer applies.
 */
final class PendingLogin
{
    public const KEY = '_second_step';
    /** Seconds to give a code. */
    public const LIFETIME = 300;
    /** Seconds to set the step up: longer, as an app may have to be installed first. */
    public const SETUP_LIFETIME = 900;

    public function __construct(private readonly UserRepository $users, private readonly SecondStep $steps) {}

    /**
     * Signs out whoever the session belonged to and remembers that $user gave the right password.
     *
     * @param bool $setup the user must first set the step up
     */
    public function start(Session $session, User $user, string $next, bool $setup, DateTimeImmutable $now): void
    {
        $session->restart();
        $session->set(self::KEY, [
            'user' => $user->id,
            'mark' => $this->users->passwordMark($user),
            'at' => $now->getTimestamp(),
            'next' => $next,
            'setup' => $setup,
        ]);
    }

    /** Whether the session holds one, still good or not. */
    public static function exists(Session $session): bool
    {
        return self::entry($session) !== [];
    }

    /** Whether it waits for the step to be set up rather than for a code. */
    public static function isSetup(Session $session): bool
    {
        return (self::entry($session)['setup'] ?? null) === true;
    }

    /** Where to go once signed in. */
    public static function next(Session $session): string
    {
        return LoginController::safeNext(self::entry($session)['next'] ?? null);
    }

    /** The user who gave the password, or null when there is no pending sign-in or it has ended. */
    public function user(Session $session, DateTimeImmutable $now): ?User
    {
        $entry = self::entry($session);
        $id = $entry['user'] ?? null;
        $at = $entry['at'] ?? null;
        $mark = $entry['mark'] ?? null;
        $setup = self::isSetup($session);
        if (!is_string($id) || !is_int($at) || !is_string($mark) || $now->getTimestamp() - $at > ($setup ? self::SETUP_LIFETIME : self::LIFETIME)) {
            return null;
        }
        $user = $this->users->find($id);
        if ($user === null || !$user->isActive() || !hash_equals($mark, $this->users->passwordMark($user))) {
            return null;
        }

        return ($setup ? $this->steps->mustSetUp($user) : $this->steps->isOn($user)) ? $user : null;
    }

    /** @return array<mixed> */
    private static function entry(Session $session): array
    {
        $entry = $session->get(self::KEY);

        return is_array($entry) ? $entry : [];
    }
}
