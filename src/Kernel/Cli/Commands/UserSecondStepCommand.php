<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Cli\Commands;

use InvalidArgumentException;
use Xaraya\Kernel\Auth\SecondStep\SecondStep;
use Xaraya\Kernel\Auth\SessionStore;
use Xaraya\Kernel\Auth\UserRepository;
use Xaraya\Kernel\Cli\Command;
use Xaraya\Kernel\Cli\Input;
use Xaraya\Kernel\Cli\Output;
use Xaraya\Kernel\Db\Connection;

/** The way back in for a user who lost both the app and the recovery codes: whoever runs the server vouches for them. */
final class UserSecondStepCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly SecondStep $steps,
        private readonly SessionStore $sessions,
        private readonly Connection $db,
    ) {}

    public function name(): string
    {
        return 'user:second-step';
    }

    public function description(): string
    {
        return "Show a user's second step at sign-in, or turn it off";
    }

    public function usage(): string
    {
        return 'user:second-step <handle> [--off]';
    }

    public function run(Input $input, Output $output): int
    {
        $handle = $input->argument(0);
        if ($handle === null) {
            $output->error('Usage: xar ' . $this->usage());

            return 1;
        }
        $user = $this->users->findByHandle($handle) ?? throw new InvalidArgumentException("Unknown user '{$handle}'");
        if (!$input->flag('off')) {
            $output->line($this->steps->isOn($user)
                ? "The second step is on for '{$user->handle}', with {$this->steps->codesLeft($user)} recovery codes left."
                : "The second step is off for '{$user->handle}'.");

            return 0;
        }
        $ended = $this->db->transaction(function () use ($user): int {
            $this->steps->turnOff($user);

            return $this->sessions->deleteForUser($user->id);
        });
        $output->line("Turned the second step off for '{$user->handle}'" . ($ended > 0 ? " and ended {$ended} session(s)" : '') . '.');

        return 0;
    }
}
