<?php
/**
 * Refreshes the list of Cloudflare's edge address ranges (App\Lib\Production\CloudflareRanges):
 * the trusted proxies of a site behind Cloudflare, and the nginx allow list of an origin only
 * Cloudflare may reach. Run it at setup and from time to time; it writes files only.
 *
 *   php bin/cloudflare-ips-refresh.php --out=FILE [--nginx=FILE] [--from-dir=DIR]
 *
 * Reads https://www.cloudflare.com/ips-v4 and https://www.cloudflare.com/ips-v6 (or the files
 * ips-v4 and ips-v6 in --from-dir, nothing fetched), checks every line is a CIDR range and that
 * both lists hold some, then writes --out (JSON, the shape of app/Config/cloudflare_ips.json; point
 * SCOURJET_CLOUDFLARE_IPS_FILE at it) and, with --nginx, the body of an nginx `geo` block, one
 * `<range> 1;` line per range (deploy/production's site file includes it in
 * `geo $remote_addr $sj_from_cloudflare`, to refuse requests that do not come through Cloudflare). Each file
 * is replaced whole or not at all. Then run `nginx -t && systemctl reload nginx`, and reload
 * PHP-FPM so the app reads the new list. Exit 1 when a list is missing, empty or malformed
 * (the old files are kept); exit 2 on a usage error.
 */
require __DIR__ . '/../vendor/autoload.php';

use App\Lib\Production\CloudflareRanges;

$opts = getopt('', ['out:', 'nginx:', 'from-dir:']);
if (!isset($opts['out']) || count($argv) - 1 !== count($opts)) {
    fwrite(STDERR, "usage: php bin/cloudflare-ips-refresh.php --out=FILE [--nginx=FILE] [--from-dir=DIR]\n");
    exit(2);
}
$fetch = static function (string $name) use ($opts): ?string {
    if (isset($opts['from-dir'])) {
        $f = rtrim((string) $opts['from-dir'], '/') . '/' . $name;
        return is_file($f) ? (string) file_get_contents($f) : null;
    }
    \App\Lib\Net\NoNetwork::check('https://www.cloudflare.com/' . $name, 'the Cloudflare ranges refresh');
    $c = curl_init('https://www.cloudflare.com/' . $name);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false]);
    $body = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    return is_string($body) && $code === 200 ? $body : null;
};
$lists = [];
foreach (['ipv4' => 'ips-v4', 'ipv6' => 'ips-v6'] as $key => $name) {
    $body = $fetch($name);
    if ($body === null) { fwrite(STDERR, "cloudflare-ips: could not read {$name}; nothing written\n"); exit(1); }
    $ranges = array_values(array_filter(array_map('trim', preg_split('/\R/', $body) ?: []), static fn(string $l): bool => $l !== ''));
    $bad = array_filter($ranges, static fn(string $r): bool => !CloudflareRanges::valid($r));
    if ($ranges === [] || $bad !== []) { fwrite(STDERR, "cloudflare-ips: {$name} is empty or holds a line that is not a range; nothing written\n"); exit(1); }
    $family = $key === 'ipv4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
    foreach ($ranges as $r) {
        if (filter_var(explode('/', $r)[0], FILTER_VALIDATE_IP, $family) === false) { fwrite(STDERR, "cloudflare-ips: {$name} holds a range of the other family; nothing written\n"); exit(1); }
    }
    $lists[$key] = $ranges;
}
$put = static function (string $file, string $content): void {
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $content) === false || !rename($tmp, $file)) { fwrite(STDERR, "cloudflare-ips: cannot write {$file}\n"); exit(1); }
    chmod($file, 0644);
};
$source = isset($opts['from-dir']) ? 'the files ips-v4 and ips-v6 given with --from-dir' : 'https://www.cloudflare.com/ips-v4 and https://www.cloudflare.com/ips-v6';
$put((string) $opts['out'], json_encode(['_source' => $source, '_as_of' => gmdate('Y-m-d\TH:i:s\Z') . ' (bin/cloudflare-ips-refresh.php)'] + $lists,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if (isset($opts['nginx'])) {
    $lines = ['# Cloudflare edge ranges, written by bin/cloudflare-ips-refresh.php at ' . gmdate('Y-m-d\TH:i:s\Z') . '. Do not edit.'];
    foreach ([...$lists['ipv4'], ...$lists['ipv6']] as $r) { $lines[] = "{$r} 1;"; }
    $put((string) $opts['nginx'], implode("\n", $lines) . "\n");
}
fwrite(STDOUT, sprintf("cloudflare-ips: %d IPv4 and %d IPv6 ranges written\n", count($lists['ipv4']), count($lists['ipv6'])));
