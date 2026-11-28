<?php

namespace App\Test\Http;

use App\Lib\Clock;
use App\Lib\Local\{LocalConfig, SessionList, SetupState, SignedCookie};

/**
 * For HTTP tests of self-hosted production (where LocalGate always runs): an install set up under the test's storage and a
 * signed-in admin's browser on localhost:8080, as headers to send (its Host, its session cookie, and on writes the
 * same-origin Origin and the CSRF token sj.js would add). Call leaveLocal() in tearDown.
 */
trait LocalSignedIn
{
    /** @var array<string,string>|null */
    private ?array $localHeaders = null;

    /** @return array<string,string> */
    protected function localAdmin(): array
    {
        if ($this->localHeaders !== null) { return $this->localHeaders; }
        putenv('SCOURJET_APP_KEY=' . str_repeat('t', 40));
        putenv('SCOURJET_PORT=8080');
        $now = Clock::now();
        $s = SetupState::app();
        if (!$s->initialized()) {
            $r = $s->redeem($s->mint($now), $now);
            $s->complete($r['sid'], 'a test admin password', $now);
        }
        $sid = SignedCookie::newSid();
        SessionList::app()->add($sid, $now + 3600, $now);
        $signer = new SignedCookie(LocalConfig::appKey());
        return $this->localHeaders = ['Host' => 'localhost:8080', 'Cookie' => 'sj_local=' . $signer->seal(['k' => 'admin', 'sid' => $sid, 'exp' => $now + 3600]),
            'Origin' => 'http://localhost:8080', 'X-CSRF-Token' => $signer->csrf($sid)];
    }

    protected function leaveLocal(): void
    {
        $this->localHeaders = null;
        putenv('SCOURJET_APP_KEY');
        putenv('SCOURJET_PORT');
    }
}
