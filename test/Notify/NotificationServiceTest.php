<?php
namespace Test\Notify;

use App\Lib\Net\OutboundUrl;
use App\Lib\Notify\{Mailer, NotificationService, NotificationStore};
use App\Lib\Settings\SettingsStore;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

final class NotificationServiceTest extends TestCase
{
    public function test_bell_records_by_event(): void
    {
        $ds = ['id' => 'd1', 'name' => 'Dentists in Rabat, including their name,'];
        $r = static fn(string $e, array $sum) => NotificationService::inappRecord($e, $ds, ['summary' => $sum]);

        $done = $r('run_complete', ['newRows' => 1, 'stopReason' => 'max_rows']);
        $this->assertSame(['finished', 'Your search finished', 'Dentists in Rabat, including their name: Found 1 row. Reached your row limit.', 'd1'],
            [$done['kind'], $done['title'], $done['body'], $done['datasetId']], 'a trailing comma in the name is dropped');
        $this->assertSame('decision', $r('needs_decision', ['newRows' => 6])['kind']);
        $this->assertSame('stopped', $r('cap_halt', ['newRows' => 6, 'stopReason' => 'monthly_cap'])['kind']);
        $this->assertSame('failed', $r('run_failed', ['stopReason' => 'worker_died'])['kind']);
        $this->assertSame('finished', $r('plateau', ['newRows' => 2, 'stopReason' => 'plateau'])['kind']);
        foreach (['run_complete', 'needs_decision', 'cap_halt', 'run_failed', 'plateau'] as $e) {
            $this->assertStringNotContainsString('—', $r($e, ['newRows' => 3])['body'], $e);
        }
    }

    public function test_a_pass_that_read_no_page_says_why_in_plain_words(): void
    {
        $why = 'The 20 searches returned 200 results, none of them readable: 200 are on sites never read as sources (social and video platforms)';
        $r = NotificationService::inappRecord('plateau', ['id' => 'd1', 'name' => 'Channels'], ['summary' => ['newRows' => 0, 'stopReason' => 'unproductive_sources', 'zeroPages' => $why]]);
        $this->assertStringContainsString($why, $r['body']);
        $this->assertStringNotContainsString('plateau', $r['body']);
    }

    public function test_a_column_no_row_has_a_value_in_is_said_with_the_finish(): void
    {
        $r = static fn(string $e, array $cols): array => NotificationService::inappRecord($e, ['id' => 'd1', 'name' => 'Bike shops'], ['summary' => ['newRows' => 8, 'stopReason' => 'max_rows', 'emptyColumns' => $cols]]);
        $this->assertSame('Bike shops: Found 8 rows. Reached your row limit. No row has a value for Independent.', $r('run_complete', ['Independent'])['body']);
        $this->assertSame('Bike shops: Found 8 rows. Reached your row limit. No row has a value for Independent or Opening hours.', $r('run_complete', ['Independent', 'Opening hours'])['body']);
        $this->assertSame('Bike shops: Found 8 rows. Reached your row limit.', $r('run_complete', [])['body']);
        $this->assertStringNotContainsString('No row has', $r('needs_decision', ['Independent'])['body'], 'a decision asks its question alone');
    }

    public function test_records_written_before_kind_existed_still_present(): void
    {
        $p = NotificationStore::present(['id' => 'x', 'event' => 'cap_halt', 'title' => 'Budget cap reached', 'body' => 'b', 'datasetId' => 'd 1']);
        $this->assertSame(['stopped', 'Stopped', 'stopped', '/datasets/d%201'], [$p['kind'], $p['pill'], $p['pillClass'], $p['url']]);
        $this->assertSame(['need', 'Needs you'], [NotificationStore::present(['kind' => 'decision'])['pillClass'], NotificationStore::present(['kind' => 'decision'])['pill']]);
        $this->assertSame('', NotificationStore::present(['kind' => 'finished'])['url']);
    }

    /**
     * The webhook is checked again when it is called, not only when it was saved: a name that resolved to a public
     * address at save and to a private one now (DNS rebinding) is not called at all; an allowed one is called pinned to
     * the addresses just checked, with no redirect and no proxy. The log never holds the address (it is a secret).
     */
    public function test_the_webhook_is_checked_again_at_send_and_pinned(): void
    {
        $dir = TestDir::make('sj_notify_hook_');
        $answers = ['hook.example.org' => [['93.184.215.14'], ['10.0.0.7'], ['93.184.215.14']]];
        $asked = 0;
        OutboundUrl::resolveWith(function (string $host) use (&$answers, &$asked): array { $asked++; return array_shift($answers[$host]) ?? []; });
        OutboundUrl::ownAddresses(['127.0.0.1']);
        $phpLog = (string) ini_get('error_log');
        ini_set('error_log', $dir . '/php.log');
        try {
            $url = 'https://hook.example.org/services/T0/B0/s3cr3tPath';
            $this->assertNull(OutboundUrl::refusal($url), 'public when saved');
            $store = new SettingsStore($dir);
            $store->save('w1', ['notifications' => ['events' => ['run_complete' => ['slack']], 'webhook' => $url]]);
            $sent = [];
            $svc = new NotificationService($store, new Mailer(), null, function (string $u, array $o) use (&$sent): void { $sent[] = [$u, $o]; });
            $ds = ['id' => 'd1', 'name' => 'Cafes in Lyon', 'workspaceId' => 'w1'];
            $run = ['cycle' => 1, 'status' => 'completed', 'summary' => ['newRows' => 3]];

            $svc->notifyRunEvent('run_complete', $ds, $run);   // the name now answers a private address
            $this->assertSame([], $sent, 'nothing is sent to a name that turned private');
            $log = (string) @file_get_contents($dir . '/php.log');
            $this->assertStringContainsString('SJ notify: the notification webhook was not called: ' . OutboundUrl::PRIVATE, $log);
            $this->assertStringNotContainsString('s3cr3tPath', $log);
            $this->assertStringNotContainsString('hook.example.org', $log);

            $svc->notifyRunEvent('run_complete', $ds, $run);   // public again: sent, pinned to that address
            $this->assertCount(1, $sent);
            [$u, $o] = $sent[0];
            $this->assertSame($url, $u);
            $this->assertSame(['hook.example.org:443:93.184.215.14'], $o[CURLOPT_RESOLVE]);
            $this->assertFalse($o[CURLOPT_FOLLOWLOCATION]);
            $this->assertSame('', $o[CURLOPT_PROXY]);
            $this->assertTrue($o[CURLOPT_POST]);
            $this->assertSame('run_complete', json_decode((string) $o[CURLOPT_POSTFIELDS], true)['event']);
            $this->assertSame(3, $asked, 'looked up at save and at each call');

            // One saved before the check existed (a loopback address): never called.
            $store->save('w1', ['notifications' => ['webhook' => 'http://127.0.0.1:8097/v1/embed']]);
            $svc->notifyRunEvent('run_complete', $ds, $run);
            $this->assertCount(1, $sent);
        } finally {
            ini_set('error_log', $phpLog);
            OutboundUrl::resolveWith(null);
            OutboundUrl::ownAddresses(null);
            TestDir::remove($dir, 'sj_notify_hook_');
        }
    }
}
