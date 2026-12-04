<?php

namespace App\Lib\Share;

use App\Lib\Account\Edition;
use App\Lib\Production\ClientAddress;

/**
 * What the public pages (a share link's, the examples) need around their table: their own address, the "Run your own
 * search" link, the "Report this page" address, and the dates as a page says them.
 */
final class PublicPages
{
    /** The site's address without a trailing slash: SCOURJET_PUBLIC_URL or hosted.json public_url, else this request's host. */
    public static function base(): string
    {
        $u = Edition::publicUrl();
        if ($u !== '') { return $u; }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || preg_match('/^[A-Za-z0-9.:\[\]-]+$/', $host) !== 1) { return ''; }
        return (ClientAddress::isHttps() ? 'https://' : 'http://') . $host;
    }

    /**
     * "Run your own search": a new search with the request filled in (Home reads ?prompt=). Hosted, a visitor who is not
     * signed in signs up first.
     */
    public static function ownSearchHref(string $request): string
    {
        if (Edition::isHosted() && \App\Lib\Edition\Extensions::accounts()->accountId() === null) { return \App\Lib\Edition\Extensions::pages()->publicLink('/signup'); }   // with the visit's source
        return '/?prompt=' . rawurlencode(mb_substr(trim($request), 0, 2000));
    }

    /**
     * The address "Report this page" writes to: hosted.json links.report, else links.support; '' when there is none
     * (self-hosted: the install's person shared it), and then the link is not shown. Never an admin's own address: it
     * would show on every public page.
     */
    public static function reportAddress(): string
    {
        if (!Edition::isHosted()) { return ''; }
        foreach ([Edition::get('links.report', ''), Edition::supportEmail()] as $a) {
            $a = is_string($a) ? trim($a) : '';
            if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) !== false) { return $a; }
        }
        return '';
    }

    /**
     * The mailto: link of "Report this page" for the page at $url, '' when there is no address. Its body asks for what a notice
     * about content needs (the terms, section 9; the EU Digital Services Act, Art. 16(2)): the page's address, already filled
     * in, what is wrong with it and why, the sender's name (not needed for a report of sexual content involving a minor), and
     * a statement that the report is accurate and complete. The sender's address comes with the email.
     */
    public static function reportHref(string $url): string
    {
        $to = self::reportAddress();
        if ($to === '') { return ''; }
        $body = "Page: " . $url . "\n\nWhat is wrong with it, and why it is illegal or breaks the terms:\n\n\n"
            . "Your name (not needed for a report of sexual content involving a minor):\n\n"
            . "I believe the information in this report is accurate and complete.\n";
        return 'mailto:' . $to . '?subject=' . rawurlencode('Report of a ScourJet page') . '&body=' . rawurlencode($body);
    }

    /** A stored UTC time as a page says the day, in the page's language: "21 November 2026", "21 novembre 2026"; '' when it is not one. */
    public static function day(string $ts): string
    {
        $t = strtotime($ts, \App\Lib\Clock::now());
        return $t === false || $ts === '' ? '' : \App\Lib\I18n\Formats::day($t);
    }

    /** A short day for lists: "21 Nov 2026". */
    public static function shortDay(string $ts): string
    {
        $t = strtotime($ts, \App\Lib\Clock::now());
        return $t === false || $ts === '' ? '' : gmdate('j M Y', $t);
    }
}
