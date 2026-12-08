<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStage, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use App\Lib\Settings\SettingsStore;

/**
 * On-screen notifications end to end: a search driven through SearchLoop by a fake executor
 * (no network, no paid calls) records a notification; the bell shows its count, the panel lists
 * it with a link to the search, GET /notifications serves the same feed to the page poller, and
 * Mark all as read marks it read.
 */
class NotificationsTest extends ScourjetHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_STORAGE');
        parent::tearDown();
    }

    /** A search with an approved plan, on the real file-backed service, run inline by $passes fake passes. */
    private function search(int $rowsPerPass): array
    {
        $exec = new class($rowsPerPass) implements RunExecutor {
            public int $calls = 0;
            public function __construct(private int $rows) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $this->calls++;
                $onEvent(RunStage::Search, 'progress', 'searching', 10.0, []);
                for ($i = 0; $i < $this->rows; $i++) {
                    $onRow(['name' => "Clinic {$this->calls}-{$i}"], ['url' => "https://h{$this->calls}.example/{$i}"]);
                }
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, false, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Rabat', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $plans = new FilePlanVersionRepository($this->tmpDir . '/plans');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        $plans->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    public function test_a_finished_search_reaches_the_bell_the_panel_and_the_feed(): void
    {
        // Routing as an existing install has it: email only, no in-app channel anywhere.
        (new SettingsStore($this->tmpDir))->save('default', ['notifications' => ['events' => ['run_complete' => ['email']]]]);
        /** @var RunService $svc */
        [$svc, $id] = $this->search(2);

        $svc->searchLoop()->begin($id, ['max_passes' => 2]);

        $page = $this->get('/searches')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#aria-label="Notifications, 1 new"#', $page, 'the bell says it');
        $this->assertMatchesRegularExpression('#<span class="badge n" data-menu-badge>1</span>#', $page);
        $this->assertMatchesRegularExpression(
            '#<a class="nitem unread" href="/datasets/' . $id . '" data-id="[0-9a-f]+" data-new aria-label="Unread: Your search finished\. Dentists in Rabat: Found 4 rows, all confirmed\. Reached the run limit\. just now\."><i class="ndot" aria-hidden="true"></i><span class="st done">Done</span><b>Your search finished</b><span>Dentists in Rabat: Found 4 rows, all confirmed\. Reached the run limit\.</span><time class="nwhen" datetime="\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ" title="[A-Z][a-z]{2} \d{1,2}, \d{4}, \d\d:\d\d UTC">just now</time></a>#',
            $page,
            'the panel lists it, linked to the search, with when it happened',
        );

        $feed = json_decode($this->get('/notifications')->assertOk()->getBody(), true);
        $this->assertSame([1, 1], [$feed['unseen'], $feed['unread']]);
        $this->assertCount(1, $feed['items']);
        $this->assertSame('/datasets/' . $id, $feed['items'][0]['url']);
        $this->assertSame('finished', $feed['items'][0]['kind']);
        $this->assertSame([false, false], [$feed['items'][0]['seen'], $feed['items'][0]['read']]);

        // Mark all as read (as a page from before sent it, with no ids): the count goes, the record stays.
        $this->post('/notifications/read', [])->assertStatus(204);
        $after = $this->get('/searches')->assertOk()->getBody();
        $this->assertStringNotContainsString('data-menu-badge', $after);
        $this->assertStringContainsString('<a class="nitem" href="/datasets/' . $id . '"', $after);
        $this->assertSame(0, json_decode($this->get('/notifications')->getBody(), true)['unread']);
    }

    public function test_a_search_that_needs_a_decision_shows_with_the_decision_pill(): void
    {
        [$svc, $id] = $this->search(3);
        $svc->searchLoop()->begin($id, ['ask_credits' => 25]);

        $feed = json_decode($this->get('/notifications')->assertOk()->getBody(), true);
        $this->assertSame(1, $feed['unread']);
        $this->assertSame('decision', $feed['items'][0]['kind']);
        $this->assertSame('need', $feed['items'][0]['pillClass']);
        $this->assertSame('Your search needs a decision', $feed['items'][0]['title']);
        $this->get('/')->assertOk()->assertSee('<span class="st need">Needs you</span>');
    }

    public function test_the_page_carries_the_poller_hooks(): void
    {
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringContainsString('<span class="mw bell" data-notif-feed="/notifications" data-unseen="0" data-unread="0">', $body);
        $this->assertStringContainsString('id="sj-ntoasts"', $body);
        $this->assertStringContainsString('id="bellList"', $body);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/js/sj.js');
        $this->assertStringContainsString("querySelector('[data-notif-feed]')", $js);
        $this->assertStringContainsString("location.hash === '#notifications'", $js);
    }
}
