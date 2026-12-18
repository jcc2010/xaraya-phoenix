<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Auth\Http;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Xaraya\Kernel\Auth\SecondStep\CodeCheck;
use Xaraya\Kernel\Auth\SecondStep\PendingLogin;
use Xaraya\Kernel\Auth\SecondStep\SecondStep;
use Xaraya\Kernel\Auth\UserRepository;
use Xaraya\Kernel\Http\Controller;
use Xaraya\Kernel\View\Page;

/** GET/POST /login/code: the code after the password (LoginController starts the pending sign-in). */
final class SecondStepController extends Controller
{
    public const WRONG = 'That code is wrong or has already been used.';
    public const LOCKED = 'Too many wrong codes. Try again in {minutes} minutes.';

    public function __construct(
        private readonly SecondStep $steps,
        private readonly PendingLogin $pending,
        private readonly UserRepository $users,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface|Page
    {
        $session = LoginController::session($request);
        if ($this->pending->user($session, self::now()) === null) {
            return $this->redirect(PendingLogin::exists($session) ? '/login?expired=1' : '/login', 303);
        }

        return PendingLogin::isSetup($session) ? $this->redirect('/account/security/setup', 303) : self::form();
    }

    public function submit(ServerRequestInterface $request): ResponseInterface|Page
    {
        $session = LoginController::session($request);
        $now = self::now();
        $user = $this->pending->user($session, $now);
        if ($user === null || PendingLogin::isSetup($session)) {
            return $this->show($request);
        }
        $body = $request->getParsedBody();
        $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : '';
        $check = $this->steps->check($user, $code, $now);
        if ($check === CodeCheck::Locked) {
            return self::form(self::LOCKED, max(1, $this->steps->retryAfter($user, $now)));
        }
        if ($check === CodeCheck::Wrong) {
            return self::form(self::WRONG);
        }
        $next = PendingLogin::next($session);
        $session->login($user->id);
        $this->users->recordLogin($user, $now);

        return $this->redirect($next, 303);
    }

    /** @param int|null $retryAfter seconds until a code is looked at again, when the step is locked */
    private static function form(?string $error = null, ?int $retryAfter = null): Page
    {
        return new Page('auth/code', ['error' => $error, 'minutes' => (int) ceil(($retryAfter ?? 0) / 60)], 'Enter your code', status: match (true) {
            $retryAfter !== null => 429,
            $error !== null => 422,
            default => 200,
        }, headers: ['Cache-Control' => 'no-store'] + ($retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter]));
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
