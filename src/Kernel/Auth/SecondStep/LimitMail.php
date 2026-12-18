<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Auth\SecondStep;

use Xaraya\Kernel\Auth\User;
use Xaraya\Kernel\Mail\Mailer;
use Xaraya\Kernel\Mail\Message;
use Xaraya\Kernel\Routing\UrlGenerator;
use Xaraya\Kernel\View\Translator;

/** Tells an account's owner that wrong codes reached a limit: only someone with the password gets that far. */
final class LimitMail
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly UrlGenerator $urls,
        private readonly Translator $translator,
    ) {}

    public function send(User $user): void
    {
        $t = $this->translator;
        $this->mailer->send(new Message($user->email, $t->t('Wrong sign-in codes on your account'), $t->t(
            "Someone gave the right password for the account {handle}, but too many wrong codes after it. Codes for this account are refused for a while.\n\nIf this was you, wait and try again. If not, someone else knows your password. Choose a new one here:\n\n{url}",
            ['handle' => $user->handle, 'url' => $this->urls->generate('auth.forgot', [], true)],
        )));
    }
}
