<?php
namespace App\Lib\Harvester\Entity;

/**
 * A Google Maps place's own id, read off the link a row's sighting was seen on: the place link the Maps search gives each
 * result (Provider\UjeebuProvider::placeUrl: its "?cid=3495202344111610186", or "?q=place_id:ChIJ..."), and the forms Google
 * writes it in elsewhere ("ludocid=", "query_place_id="). Maps names one place by it, in every language
 * it is read in: two rows seen on one place link are one entity, its name and address translated ("Centre de ioga Iyengar
 * de Barcelona", "..., Spain" read in English; "Centro de yoga Iyengar", "..., España" in Spanish). EntityKeys keys a row by
 * it (strong kind `place`); it only joins: one business may have two places on Maps (two ids never tell two entities apart).
 */
final class MapsPlace
{
    /** The place id a link names ("cid:<digits>" or "pid:<place id>"), null for any other link. */
    public static function idOf(mixed $url): ?string
    {
        if (!is_string($url) || $url === '' || stripos($url, 'google.') === false) { return null; }
        $p = parse_url(trim($url));
        $host = strtolower((string) ($p['host'] ?? ''));
        $path = strtolower((string) ($p['path'] ?? ''));
        // maps.google.<tld>, or google.<tld>/maps (www. or not); a Google search link carries a place only as ludocid.
        $maps = preg_match('/^maps\.google\.[a-z.]+$/', $host) === 1 || (preg_match('/^(?:www\.)?google\.[a-z.]+$/', $host) === 1 && str_starts_with($path, '/maps'));
        $google = $maps || preg_match('/^(?:www\.)?google\.[a-z.]+$/', $host) === 1;
        if (!$google) { return null; }
        parse_str((string) ($p['query'] ?? ''), $q);
        foreach ($maps ? ['cid', 'ludocid'] : ['ludocid'] as $k) {
            $v = is_string($q[$k] ?? null) ? trim($q[$k]) : '';
            if (preg_match('/^\d{5,20}$/', $v) === 1) { return 'cid:' . ltrim($v, '0'); }
        }
        if (!$maps) { return null; }
        $id = is_string($q['query_place_id'] ?? null) ? trim($q['query_place_id']) : '';
        if ($id === '' && is_string($q['q'] ?? null) && preg_match('/^place_id:(\S+)$/', trim($q['q']), $m) === 1) { $id = $m[1]; }
        return preg_match('/^[A-Za-z0-9_-]{10,}$/', $id) === 1 ? 'pid:' . $id : null;
    }
}
