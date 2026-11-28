<?php

namespace App\Controllers;

use App\Lib\Clock;
use App\Lib\Local\{LocalSession, SessionList, SetupState, Throttle};
use Taphra\Exceptions\NotFoundException;

/**
 * Self-hosted sign-in and the pages around it (LocalGate guards each):
 *  - GET and POST /login: the one admin's password (5 wrong tries a quarter hour per address, 20 in all), then a new
 *    session (a new id: rotated at sign-in) and back to where the person was going;
 *  - POST /logout: this session ends for good (removed server side, the cookie cleared);
 *  - POST /settings/password: the current password, then a new one; every session ends, this browser's gets a new one;
 *  - GET /privacy: what leaves this machine, open to anyone who reaches the address.
 * Not found in the hosted edition and wherever the gate is off.
 */
class LocalAccessController extends AppController
{
    private function only(): void
    {
        if (!LocalSession::active()) { throw new NotFoundException('Not found'); }
    }

    /** GET /login, POST /login */
    public function login(): string
    {
        $this->only();
        $n = $_POST['next'] ?? $_GET['next'] ?? '';
        $next = self::safeNext(is_string($n) ? $n : '');
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $msg = isset($_GET['out']) ? ['info', 'You are signed out.'] : (isset($_GET['changed']) ? ['ok', 'Password changed. Sign in with the new one.'] : null);
            return $this->localPage('login', ['next' => $next, 'msg' => $msg], 'Sign in');
        }
        $now = Clock::now();
        if (($wait = self::tooMany($now)) !== null) {
            return $this->localPage('login', ['next' => $next, 'msg' => ['err', $wait]], 'Sign in', 429);
        }
        $pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if (!SetupState::app()->verifyPassword($pw)) {
            self::countTry($now);
            return $this->localPage('login', ['next' => $next, 'msg' => ['err', 'That password is not right.']], 'Sign in', 401);
        }
        SetupController::signIn($now);
        return $this->redirectTo($next !== '' ? $next : '/');
    }

    /** POST /logout */
    public function logout(): string
    {
        $this->only();
        if (($sid = LocalSession::sid()) !== null) { SessionList::app()->remove($sid); }
        LocalSession::end();
        return $this->redirectTo('/login?out=1');
    }

    /** POST /settings/password */
    public function changePassword(): string
    {
        $this->only();
        $now = Clock::now();
        $back = static fn(string $q): string => '/settings?tab=password&' . $q;
        if (self::tooMany($now) !== null) { return $this->redirectTo($back('pw=slow')); }
        $current = is_string($_POST['current'] ?? null) ? $_POST['current'] : '';
        $new = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $again = is_string($_POST['password_again'] ?? null) ? $_POST['password_again'] : '';
        $state = SetupState::app();
        if (!$state->verifyPassword($current)) {
            self::countTry($now);
            return $this->redirectTo($back('pw=wrong'));
        }
        if (($p = SetupState::passwordProblem($new)) !== null) { return $this->redirectTo($back('pw=' . $p)); }
        if (!hash_equals($new, $again)) { return $this->redirectTo($back('pw=differ')); }
        if ($state->changePassword($new, $now) !== 'ok') { return $this->redirectTo($back('pw=failed')); }
        SessionList::app()->clear($now);   // every browser signed in with the old password is signed out
        SetupController::signIn($now);
        return $this->redirectTo($back('saved=password'));
    }

    /** GET /privacy */
    public function privacy(): string
    {
        $this->only();
        return $this->localPage('privacy', ['signedIn' => LocalSession::signedIn(), 'onPrivacy' => true], 'What leaves this machine');
    }

    /** Why a sign-in must wait now, or null. */
    private static function tooMany(int $now): ?string
    {
        $t = Throttle::app();
        $wait = max($t->blockedFor('login|' . LocalSession::client(), 5, $now), $t->blockedFor('login|all', 20, $now));
        return $wait > 0 ? 'Too many tries. Wait ' . max(1, (int) ceil($wait / 60)) . ' minutes, then try again.' : null;
    }

    private static function countTry(int $now): void
    {
        $t = Throttle::app();
        $t->hit('login|' . LocalSession::client(), $now);
        $t->hit('login|all', $now);
    }

    /** A path on this site to go back to after sign-in, '' for anything else. */
    public static function safeNext(string $next): string
    {
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//') || str_contains($next, '\\') || preg_match('/[\x00-\x1f]/', $next) === 1) { return ''; }
        $path = (string) parse_url('http://x' . $next, PHP_URL_PATH);
        return in_array($path, ['/login', '/logout', '/setup'], true) ? '' : mb_substr($next, 0, 500);
    }

    private function localPage(string $view, array $vars, string $title, int $status = 200): string
    {
        http_response_code($status);
        $this->viewTitle = $title . ' · ScourJet';
        $this->vv = $vars + ['csrf' => LocalSession::csrf()];
        return $this->render($view, 'local', false);
    }
}
