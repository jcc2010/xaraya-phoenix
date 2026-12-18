<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Auth\Http;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Xaraya\Kernel\Auth\Auth;
use Xaraya\Kernel\Auth\SecondStep\CodeCheck;
use Xaraya\Kernel\Auth\SecondStep\PendingLogin;
use Xaraya\Kernel\Auth\SecondStep\SecondStep;
use Xaraya\Kernel\Auth\Session;
use Xaraya\Kernel\Auth\SessionStore;
use Xaraya\Kernel\Auth\Throttle;
use Xaraya\Kernel\Auth\User;
use Xaraya\Kernel\Auth\UserRepository;
use Xaraya\Kernel\Http\Controller;
use Xaraya\Kernel\Http\Exception\Forbidden;
use Xaraya\Kernel\View\Page;

/**
 * /account/security: each user turns the second step on and off and makes new recovery codes. Everything here asks
 * for the password again, and a code too once the step is on, so a browser left open is not enough.
 *
 * The setup page also serves a pending sign-in (PendingLogin) of a user who must have the step and does not yet; the
 * other pages need a signed-in user (the "auth" route middleware).
 */
final class AccountSecurityController extends Controller
{
    public const WRONG_PASSWORD = 'The password is wrong.';
    public const LOCKED = 'Too many wrong passwords. Try again in {minutes} minutes.';

    /** The session key of the app key waiting for its first code. */
    private const SETUP = '_second_step_setup';
    private const PAGE = '/account/security';
    private const HEADERS = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly Auth $auth,
        private readonly UserRepository $users,
        private readonly SecondStep $steps,
        private readonly PendingLogin $pending,
        private readonly SessionStore $sessions,
        private readonly Throttle $throttle,
    ) {}

    public function show(): Page
    {
        return $this->page($this->user());
    }

    /** The password, then the setup page. */
    public function begin(ServerRequestInterface $request): ResponseInterface|Page
    {
        $user = $this->user();
        if ($this->steps->isOn($user)) {
            return $this->redirect(self::PAGE, 303);
        }
        $refused = $this->checkPassword($request, $user, 'begin');
        if ($refused !== null) {
            return $refused;
        }
        $this->newKey(LoginController::session($request));

        return $this->redirect(self::PAGE . '/setup', 303);
    }

    public function setupForm(ServerRequestInterface $request): ResponseInterface|Page
    {
        $found = $this->settingUp($request);

        return $found instanceof ResponseInterface ? $found : $this->setupPage(...$found);
    }

    public function setup(ServerRequestInterface $request): ResponseInterface|Page
    {
        $found = $this->settingUp($request);
        if ($found instanceof ResponseInterface) {
            return $found;
        }
        [$user, $secret] = $found;
        $now = self::now();
        $codes = $this->steps->turnOn($user, $secret, self::field($request, 'code'), $now);
        if ($codes === null) {
            // On after all: another request (a second click) was first, so the code was not wrong.
            return $this->steps->isOn($user) ? $this->setupForm($request) : $this->setupPage($user, $secret, SecondStepController::WRONG);
        }
        $session = LoginController::session($request);
        $signingIn = !$this->auth->check();
        $next = $signingIn ? PendingLogin::next($session) : self::PAGE;
        // Sessions that never gave a code end here; this one starts anew.
        $this->sessions->deleteForUser($user->id);
        $session->login($user->id);
        if ($signingIn) {
            $this->users->recordLogin($user, $now);
            $this->auth->actAs($user);
        }

        return self::codesPage($codes, $next, true);
    }

    public function newCodes(ServerRequestInterface $request): ResponseInterface|Page
    {
        $user = $this->user();
        if (!$this->steps->isOn($user)) {
            return $this->redirect(self::PAGE, 303);
        }

        return $this->checkBoth($request, $user, 'codes') ?? self::codesPage($this->steps->newRecoveryCodes($user), self::PAGE, false);
    }

    public function off(ServerRequestInterface $request): ResponseInterface|Page
    {
        $user = $this->user();
        if ($this->steps->isRequired($user)) {
            throw new Forbidden('This site requires the second step for your account');
        }
        $refused = $this->steps->isOn($user) ? $this->checkBoth($request, $user, 'off') : null;
        if ($refused !== null) {
            return $refused;
        }
        $this->steps->turnOff($user);

        return $this->redirect(self::PAGE, 303);
    }

    /**
     * Who is setting the step up, and the key their app must hold.
     *
     * @return array{0: User, 1: string}|ResponseInterface where to go instead
     */
    private function settingUp(ServerRequestInterface $request): array|ResponseInterface
    {
        $session = LoginController::session($request);
        $user = $this->auth->user();
        if ($user !== null) {
            $secret = $this->key($session);

            return $secret === null || $this->steps->isOn($user) ? $this->redirect(self::PAGE, 303) : [$user, $secret];
        }
        $user = $this->pending->user($session, self::now());
        if ($user === null) {
            return $this->redirect(PendingLogin::exists($session) ? '/login?expired=1' : '/login', 303);
        }

        return PendingLogin::isSetup($session) ? [$user, $this->key($session) ?? $this->newKey($session)] : $this->redirect('/login/code', 303);
    }

    private function newKey(Session $session): string
    {
        $secret = $this->steps->newSecret();
        $session->set(self::SETUP, ['secret' => $secret, 'at' => self::now()->getTimestamp()]);

        return $secret;
    }

    private function key(Session $session): ?string
    {
        $setup = $session->get(self::SETUP);
        $setup = is_array($setup) ? $setup : [];
        $secret = $setup['secret'] ?? null;
        $at = $setup['at'] ?? null;

        return is_string($secret) && is_int($at) && self::now()->getTimestamp() - $at <= PendingLogin::SETUP_LIFETIME ? $secret : null;
    }

    private function checkBoth(ServerRequestInterface $request, User $user, string $form): ?Page
    {
        $refused = $this->checkPassword($request, $user, $form);
        if ($refused !== null) {
            return $refused;
        }
        $now = self::now();

        return match ($this->steps->check($user, self::field($request, 'code'), $now)) {
            CodeCheck::Right => null,
            CodeCheck::Wrong => $this->page($user, $form, SecondStepController::WRONG),
            CodeCheck::Locked => $this->page($user, $form, SecondStepController::LOCKED, $this->steps->retryAfter($user, $now)),
        };
    }

    /** Null when the password is right. Counted per account, as the login form's limit is not in front of this one. */
    private function checkPassword(ServerRequestInterface $request, User $user, string $form): ?Page
    {
        $now = self::now();
        $key = 'account-password|' . $user->id;
        if ($this->throttle->hit($key, LoginController::WINDOW, $now) > LoginController::MAX_FAILURES) {
            return $this->page($user, $form, self::LOCKED, $this->throttle->retryAfter($key, LoginController::MAX_FAILURES, $now));
        }
        if (!$this->users->verifyPassword($user, self::field($request, 'password'))) {
            return $this->page($user, $form, self::WRONG_PASSWORD);
        }
        $this->throttle->undo($key);

        return null;
    }

    /** @param string $form the form $error belongs to: "begin", "codes" or "off" */
    private function page(User $user, string $form = '', ?string $error = null, ?int $retryAfter = null): Page
    {
        $retryAfter = $retryAfter === null ? null : max(1, $retryAfter);

        return new Page('auth/security', [
            'on' => $this->steps->isOn($user),
            'required' => $this->steps->isRequired($user),
            'left' => $this->steps->codesLeft($user),
            'form' => $form,
            'error' => $error,
            'minutes' => (int) ceil(($retryAfter ?? 0) / 60),
        ], 'Sign-in security', status: match (true) {
            $retryAfter !== null => 429,
            $error !== null => 422,
            default => 200,
        }, headers: self::HEADERS + ($retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter]));
    }

    private function setupPage(User $user, #[SensitiveParameter] string $secret, ?string $error = null): Page
    {
        return new Page('auth/security-setup', [
            'qr' => $this->steps->qr($user, $secret),
            'key' => implode(' ', str_split($secret, 4)),
            'required' => $this->steps->isRequired($user),
            'error' => $error,
        ], 'Set up the second step', status: $error === null ? 200 : 422, headers: self::HEADERS);
    }

    /** @param list<string> $codes */
    private static function codesPage(array $codes, string $next, bool $turnedOn): Page
    {
        return new Page('auth/security-codes', ['codes' => $codes, 'next' => $next, 'turnedOn' => $turnedOn], 'Your recovery codes', headers: self::HEADERS);
    }

    private function user(): User
    {
        return $this->steps->ready() ? $this->auth->user() ?? throw new Forbidden() : $this->notFound();
    }

    private static function field(ServerRequestInterface $request, string $name): string
    {
        $body = $request->getParsedBody();

        return is_array($body) && is_string($body[$name] ?? null) ? $body[$name] : '';
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
