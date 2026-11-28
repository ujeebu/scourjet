<?php
namespace App\Test\Support;

/**
 * A run log holding every kind of secret a line can carry (the audit in LogRedactor's doc), as the
 * engine would write it, with the strings that must never reach a page. Shared by LogRedactorTest
 * (the redactor itself) and HostedLogTabTest (the hosted Log tab as served).
 *
 * The credentials are hidden in every edition; the emails, paths and addresses ('hosted' => true)
 * in the hosted edition only.
 */
final class LogSecrets
{
    public const OWN_EMAIL = 'me@acme.example';
    public const ENV_NAME = 'SJ_TEST_SMTP_PASSWORD';
    public const ENV_VALUE = 'Sm7pP4ss-w0rd-2026-xYz9';

    /**
     * @param string $appRoot the app's folder as the server writes it
     * @param string $storage the storage folder
     * @param string $hostName this server's host name
     * @return list<array{kind:string, type:string, line:string, secrets:list<string>, hosted:bool}>
     */
    public static function lines(string $appRoot, string $storage, string $hostName): array
    {
        $session = str_repeat('9c1e', 16);
        $csrf = str_repeat('4f3e2d1c', 8);
        return [
            ['kind' => 'Ujeebu key in a header', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example: HTTP GET failed for https://api.ujeebu.com/scrape?url=https%3A%2F%2Fshop.example%2F (ApiKey: Uj8kQ2mZ7rT4) : Operation timed out',
             'secrets' => ['Uj8kQ2mZ7rT4']],
            ['kind' => 'Ujeebu key echoed in an answer', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example: Ujeebu /scrape returned HTTP 401: {"error":"Invalid API key","key":"Uj8kQ2mZ7rT4vX1bN6cP9sD3fG5hJ0aL","success":false}',
             'secrets' => ['Uj8kQ2mZ7rT4vX1bN6cP9sD3fG5hJ0aL']],
            ['kind' => 'Ujeebu key as a bare hex run', 'type' => 'error', 'hosted' => false,
             'line' => 'search failed for bakeries porto: key 3f2a9c1d8e7b6a5f4c3d2e1f0a9b8c7d is over its monthly limit',
             'secrets' => ['3f2a9c1d8e7b6a5f4c3d2e1f0a9b8c7d']],
            ['kind' => 'ScraperAPI key in a query string', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for api.scraperapi.com: HTTP GET failed for https://api.scraperapi.com?api_key=9f8e7d6c5b4a3928&url=https%3A%2F%2Fshop.example%2F&render=false: Operation timed out after 30001 milliseconds',
             'secrets' => ['9f8e7d6c5b4a3928']],
            ['kind' => 'Serper key in an answer', 'type' => 'error', 'hosted' => false,
             'line' => 'search failed for dentists casablanca: Serper /search returned HTTP 403: {"message":"Unauthorized","X-API-KEY":"a1b2c3d4e5f6a7b8c9d0"}',
             'secrets' => ['a1b2c3d4e5f6a7b8c9d0']],
            ['kind' => 'Anthropic key in an AI error', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example (recipe): Anthropic API error 401: {"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key sk-ant-api03-Zx9Yw8Vu7Ts6Rq5Po4Nm3Lk2Ji1Hg0Fe-AbCdEf"}}',
             'secrets' => ['sk-ant-api03', 'Zx9Yw8Vu7Ts6Rq5Po4Nm3Lk2Ji1Hg0Fe']],
            ['kind' => 'OpenAI key in an AI error', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example: Incorrect API key provided: sk-proj-AbCdEfGh12345678IjKlMnOp',
             'secrets' => ['AbCdEfGh12345678IjKlMnOp']],
            ['kind' => 'Bearer token and a JSON web token', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for api.example-ai.com: HTTP POST failed for https://api.example-ai.com/v1/chat (Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJzY291cmpldCJ9.c2lnbmF0dXJlLXZhbHVlLTEyMw): connection reset; retry with Bearer tKn5x8Qe2Lw9Rz3Vb7Mn',
             'secrets' => ['eyJhbGciOiJIUzI1NiJ9', 'c2lnbmF0dXJlLXZhbHVlLTEyMw', 'tKn5x8Qe2Lw9Rz3Vb7Mn']],
            ['kind' => "The partner API's credentials", 'type' => 'error', 'hosted' => false,
             'line' => 'search failed for partner: POST https://partner.ujeebu.example/v1/sessions/exchange?client_id=scourjet-prod-7f3a&client_secret=PaRtNeR5ecretValue2026 refused: {"client_secret":"PaRtNeR5ecretValue2026","signature":"9a8b7c6d5e4f"}',
             'secrets' => ['scourjet-prod-7f3a', 'PaRtNeR5ecretValue2026', '9a8b7c6d5e4f']],
            ['kind' => 'Crawl and notification webhook secrets', 'type' => 'notice', 'hosted' => false,
             'line' => 'Crawl jobs are not available for this account: {"webhook":{"url":"https://scourjet.com/crawl/hook","secret":"whsec_Cr4wlH00kS3cret"},"webhook_secret":"Cr4wlH00kS3cret2"}; told https://hooks.slack.com/services/T0123ABCD/B0456EFGH/abcdEFGHijklMNOPqrstUVWX',
             'secrets' => ['Cr4wlH00kS3cret', 'B0456EFGH', 'abcdEFGHijklMNOPqrstUVWX']],
            ['kind' => 'Session ids and cookies', 'type' => 'notice', 'hosted' => false,
             'line' => 'shop.example answered 302 with Set-Cookie: PHPSESSID=q8w7e6r5t4y3u2i1o0p9; path=/; HttpOnly',
             'secrets' => ['q8w7e6r5t4y3u2i1o0p9']],
            ['kind' => 'A session id in a URL', 'type' => 'progress', 'hosted' => false,
             'line' => 'discovering https://shop.example/list;jsessionid=A1B2C3D4E5F6G7H8?page=2, page 2 (12 found)',
             'secrets' => ['A1B2C3D4E5F6G7H8']],
            ['kind' => "ScourJet's own session cookie and form token", 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example: request had Cookie: sj_session=' . $session . '; theme=dark and _csrf=' . $csrf . ' {"cookies":{"sid":"zz9988xxyy7766"}}',
             'secrets' => [$session, $csrf, 'zz9988xxyy7766']],
            ['kind' => 'A signed download address', 'type' => 'progress', 'hosted' => false,
             'line' => 'discovering https://files.example.org/report.pdf?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20261117%2Feu-west-1&X-Amz-Signature=0a1b2c3d4e5f6071, page 1 (0 found)',
             'secrets' => ['AKIAIOSFODNN7EXAMPLE', '0a1b2c3d4e5f6071']],
            ['kind' => 'A token inside an address passed as a parameter', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example: HTTP GET failed for https://api.ujeebu.com/scrape?url=https%3A%2F%2Fshop.example%2Fp%3Fid%3D7%26access_token%3Dtok3nV4lu3xyz%26x%3D1: timed out',
             'secrets' => ['tok3nV4lu3xyz']],
            ['kind' => 'A password in a URL', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example: HTTP GET failed for https://admin:Hunter2Pass!@shop.example/feed.xml: 401',
             'secrets' => ['Hunter2Pass!']],
            ['kind' => 'A private key block', 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for shop.example: -----BEGIN RSA PRIVATE KEY-----MIIEpAIBAAKCAQEA7x2PrIvAtEkEyBoDy-----END RSA PRIVATE KEY-----',
             'secrets' => ['MIIEpAIBAAKCAQEA7x2PrIvAtEkEyBoDy']],
            ['kind' => "A secret of the server's environment, whole and cut short", 'type' => 'error', 'hosted' => false,
             'line' => 'discover failed for mail: SMTP refused ' . self::ENV_VALUE . ' and then ' . substr(self::ENV_VALUE, 0, 14) . '…',
             'secrets' => [self::ENV_VALUE, substr(self::ENV_VALUE, 0, 14)]],
            ['kind' => "Other people's email addresses", 'type' => 'notice', 'hosted' => true,
             'line' => 'shop.example shows bob.smith@other-company.example as its own contact; also carol%40agency.example and {"to":"dan' . chr(92) . 'u0040x.example"}; yours: ' . self::OWN_EMAIL,
             'secrets' => ['bob.smith@other-company.example', 'carol%40agency.example', 'dan@x.example', 'dan' . chr(92) . 'u0040x.example']],
            ['kind' => "The server's file paths", 'type' => 'error', 'hosted' => true,
             'line' => 'discover failed for shop.example: file_put_contents(' . $storage . '/datasets/a.json): Failed to open stream in ' . $appRoot . '/app/Lib/Harvester/Read/UjeebuPageReader.php:331; read /etc/myapp/myapp.env and /var/log/myapp/php-error.log; {"file":"\/srv\/myapp\/shared\/credentials.env"}',
             'secrets' => [$storage, $appRoot, '/etc/myapp', '/var/log/myapp', '/srv/myapp', 'myapp.env', 'credentials.env']],
            ['kind' => "The production server's addresses", 'type' => 'error', 'hosted' => true,
             'line' => 'discover failed for shop.example: Failed to connect to 10.0.3.7 port 443; 127.0.0.1:8080; http://localhost:11434/api/generate; http://php-fpm:9000/status; db.internal; cache.lan; [::1]:6379; fe80::1ff:fe23:4567:890a; origin 203.0.113.7; host ' . $hostName,
             'secrets' => ['10.0.3.7', '127.0.0.1', 'localhost', 'php-fpm', 'db.internal', 'cache.lan', '::1', 'fe80::1ff', '203.0.113.7', $hostName]],
        ];
    }

    /** Ordinary lines the redactor must leave exactly as they are, in either edition. @return list<string> */
    public static function ordinary(): array
    {
        return [
            'search: dentists casablanca',
            'search: best-dentists-in-casablanca-2026-top-10-clinics',
            'discovering https://www.dabadoc.com/ma/dentiste/casablanca?page=2&sort=asc, page 2 (14 found)',
            'discovering https://www.youtube.com/channel/UCX6OQ3DkcsbYNE6H8uQQuVA/videos?view=0&sort=p, page 1 (30 found)',
            'page 2 of dabadoc.com: 12 new, 3 merged',
            'scoring: 10 of 14 rows passed the gate',
            'enriching: Dr Amal Benali',
            'read 4 detail pages on dabadoc.com (1 revealed): 9 fields filled',
            'discover failed for buyandsell.gc.ca: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched","success":false}',
            'Ujeebu rate limit: waiting 60s',
            'source diagnostics: 2 blocked/empty (likely anti-bot): a.example, b.example',
            'filling gaps: 3 fields filled on 2 rows',
            'Crawl of shop.example: 12 pages read for 120 credits',
            'The duplicate key: website; session: 2; max tokens: 1000',
            'evaluating: proposing next queries',
        ];
    }
}
