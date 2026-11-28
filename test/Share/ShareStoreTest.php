<?php

namespace App\Test\Share;

use App\Lib\Share\{ShareLimits, ShareStore};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The share links' files (design sections 4 and 6): <storage>/shares/<token>.json, the index by search and the views apart.
 * Tokens are 128 random bits, URL-safe, and checked before any path is built; a revoked, expired or unknown token reads as
 * none; only the search's own workspace lists, updates or revokes its links; views are a count and a time, no address.
 */
class ShareStoreTest extends TestCase
{
    private string $dir;
    private ShareStore $store;
    private const NOW = 1_800_000_000;
    private const COPY = ['request' => 'Bakeries in Porto', 'rows' => [[['Padaria', 'https://a.example/']]], 'columns' => [['name' => 'name', 'label' => 'Name']]];

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_share_store_');
        $this->store = ShareStore::in($this->dir);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_share_store_');
    }

    public function test_tokens_are_128_random_bits_url_safe(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $t = ShareStore::newToken();
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', $t);
            $this->assertSame(16, strlen((string) base64_decode(strtr($t, '-_', '+/') . '==')));
            $seen[$t] = true;
        }
        $this->assertCount(200, $seen, 'never the same token twice');
    }

    public function test_a_link_is_made_read_listed_and_its_copy_kept(): void
    {
        $rec = $this->store->create('ds1', 'ws_a', self::COPY, self::NOW, 90);
        $this->assertTrue(ShareStore::validToken($rec['token']));
        $this->assertFileExists($this->dir . '/shares/' . $rec['token'] . '.json');
        $this->assertSame(self::COPY, $this->store->live($rec['token'], self::NOW)['copy']);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW + 90 * 86400), $rec['expires']);
        $this->assertSame([$rec['token']], array_column($this->store->forDataset('ds1', 'ws_a', self::NOW), 'token'));
        $this->assertSame([], $this->store->forDataset('ds1', 'ws_b', self::NOW), 'another workspace lists nothing');
        $this->assertSame([], $this->store->forDataset('ds2', 'ws_a', self::NOW));
    }

    public function test_a_revoked_expired_unknown_or_malformed_token_reads_as_none(): void
    {
        $rec = $this->store->create('ds1', 'ws_a', self::COPY, self::NOW, 90);
        $this->assertNull($this->store->live($rec['token'], self::NOW + 90 * 86400 + 1), 'expired');
        $this->assertNotNull($this->store->live($rec['token'], self::NOW + 90 * 86400 - 1));
        $this->assertTrue($this->store->revoke($rec['token'], 'ws_a', 'ds1', self::NOW + 5));
        $this->assertNull($this->store->live($rec['token'], self::NOW + 6), 'revoked');
        $this->assertSame([], $this->store->forDataset('ds1', 'ws_a', self::NOW + 6), 'a revoked link leaves the list');
        foreach (['', 'nope', str_repeat('A', 21), str_repeat('A', 23), '../../etc/passwd', 'AAAAAAAAAAAAAAAAAAAA/.', str_repeat('A', 21) . '.'] as $bad) {
            $this->assertFalse(ShareStore::validToken($bad), $bad);
            $this->assertNull($this->store->live($bad, self::NOW), $bad);
        }
        $this->assertNull($this->store->live(ShareStore::newToken(), self::NOW), 'unknown');
    }

    public function test_only_the_search_s_own_workspace_updates_or_revokes_a_link(): void
    {
        $rec = $this->store->create('ds1', 'ws_a', self::COPY, self::NOW, 90);
        $this->assertNull($this->store->update($rec['token'], 'ws_b', 'ds1', ['request' => 'other'], self::NOW + 10, 90));
        $this->assertNull($this->store->update($rec['token'], 'ws_a', 'ds2', ['request' => 'other'], self::NOW + 10, 90), 'another search of the same workspace');
        $this->assertFalse($this->store->revoke($rec['token'], 'ws_b', 'ds1', self::NOW + 10));
        $this->assertSame(self::COPY, $this->store->live($rec['token'], self::NOW + 10)['copy']);

        $up = $this->store->update($rec['token'], 'ws_a', 'ds1', ['request' => 'Bakeries in Porto, again'], self::NOW + 100, 90);
        $this->assertSame($rec['token'], $up['token'], 'Update keeps the link');
        $this->assertSame('Bakeries in Porto, again', $this->store->live($rec['token'], self::NOW + 100)['copy']['request']);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW + 100 + 90 * 86400), $up['expires'], 'Update renews the expiry');
        $this->store->revoke($rec['token'], 'ws_a', 'ds1', self::NOW + 200);
        $this->assertNull($this->store->update($rec['token'], 'ws_a', 'ds1', self::COPY, self::NOW + 300, 90), 'a revoked link stays revoked');
    }

    public function test_views_are_a_count_and_the_last_time_and_no_address(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $rec = $this->store->create('ds1', 'ws_a', self::COPY, self::NOW, 90);
        $this->store->view($rec['token'], self::NOW + 1);
        $this->store->view($rec['token'], self::NOW + 2);
        $this->assertSame(['count' => 2, 'last' => gmdate('Y-m-d\TH:i:s\Z', self::NOW + 2)], $this->store->views($rec['token']));
        $this->assertSame(2, $this->store->forDataset('ds1', 'ws_a', self::NOW)[0]['views']['count']);
        $all = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS)) as $f) { $all .= (string) file_get_contents((string) $f); }
        $this->assertStringNotContainsString('203.0.113.9', $all);
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function test_the_limits_count_creations_per_workspace_a_day_and_views_per_client_a_minute(): void
    {
        $limits = new ShareLimits($this->dir . '/shares/limits', 2, 3);
        $this->assertTrue($limits->mayCreate('ws_a'));
        $limits->created('ws_a');
        $limits->created('ws_a');
        $this->assertFalse($limits->mayCreate('ws_a'));
        $this->assertTrue($limits->mayCreate('ws_b'));
        $this->assertSame(0, $limits->viewWait('198.51.100.1'));
        $this->assertSame(0, $limits->viewWait('198.51.100.1'));
        $this->assertSame(0, $limits->viewWait('198.51.100.1'));
        $this->assertGreaterThan(0, $limits->viewWait('198.51.100.1'), 'the fourth view in a minute waits');
        $this->assertSame(0, $limits->viewWait('198.51.100.2'));
    }
}
