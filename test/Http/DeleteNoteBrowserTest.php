<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Notes deleted from the feed (spec item 17, its third part) in a real headless Chrome against the self-hosted router, at 1440
 * and 390 px, on a done search with two notes sent through the router's steering path, the older one stripped of its snapshot
 * as a note saved before this release. "Delete note" on the newest asks first (Delete this note?, Delete, Keep it), then says
 * the profile before it came back; on the older one, that its words leave the row check and its rules stay. Both stay in the
 * feed marked "Deleted", their buttons gone, keyboard focus on what the deletion said; a reload shows the same feed, and the
 * search has no note left. No sideways scroll, no dash or exclamation mark.
 */
#[Group('browser')]
final class DeleteNoteBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const OLDER = 'Only keep rows with a website';
    private const NEWEST = 'Skip chains';
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    private const FEED = "document.getElementById('cc-feed').textContent.replace(/\\s+/g, ' ').trim()";
    private const CONFIRM = "[...['sj-confirm-title', 'sj-confirm-ok', 'sj-confirm-cancel']].map(i => document.getElementById(i).textContent.trim())";

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_delete_note_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_delete_note_');
    }

    public function test_notes_are_deleted_from_the_feed_behind_a_confirm_and_stay_marked_deleted(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($storage, null, $exec, $dispatcher);
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->server = $this->serveApp($storage);
        $flows = [];
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage);
            $older = $this->sayThroughTheRouter($id, self::OLDER);
            $newest = $this->sayThroughTheRouter($id, self::NEWEST);
            $this->stripSnapshot($storage, $id, $older);
            $flows[] = ['name' => 'delete', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['probe' => 'buttons-before', 'js' => "[...document.querySelectorAll('#cc-feed [data-note-delete] button')].map(b => b.getAttribute('aria-label'))"],
                ...self::deleteSteps($newest, 'newest', 1),
                ['shot' => 'note-deleted'],
                ...self::deleteSteps($older, 'older', 2),
                ['probe' => 'chips', 'js' => "[...document.querySelectorAll('#cc-feed .cc-chip')].map(c => c.textContent.trim())"],
                ['probe' => 'buttons-after', 'js' => "document.querySelectorAll('#cc-feed [data-note-delete]').length"],
                ['probe' => 'feed-after', 'js' => self::FEED],
                ['probe' => 'scroll', 'js' => self::SCROLL],
                ['copy' => 'copy'],
                ['go' => true],
                ['probe' => 'feed-after-reload', 'js' => self::FEED],
            ]];
        }
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $p["notes-after-$w"] = $svc->steeringNotes($ids[$w]);
            $this->assertSame(['Delete note: ' . self::OLDER, 'Delete note: ' . self::NEWEST], $p["buttons-before-$w"], $at);
            $this->assertSame(['Delete this note?', 'Delete', 'Keep it'], $p["confirm-newest-$w"], $at);
            $this->assertSame("Note deleted. Runs from now on don't use it.", $p["reply-newest-$w"], $at);
            $this->assertSame('Note deleted. Its words leave the row check. A rule it added to the search stays: Start over clears them all.', $p["reply-older-$w"], $at);
            $this->assertSame(['note_deleted', 'note_deleted'], [$p["focus-newest-$w"], $p["focus-older-$w"]], 'keyboard focus on what the deletion said' . $at);
            $this->assertSame(['Deleted', 'Deleted'], $p["chips-$w"], $at);
            $this->assertSame(0, $p["buttons-after-$w"], 'the buttons go' . $at);
            $this->assertSame([], $p["notes-after-$w"], $at);
            $this->assertSame($p["feed-after-$w"], $p["feed-after-reload-$w"], 'a reload shows the same feed' . $at);
            $this->assertStringContainsString(self::OLDER, (string) $p["feed-after-$w"], 'the words stay' . $at);
            $this->assertSame([0, []], [$p["scroll-$w"], $p["copy-$w"]], $at);
        }
    }

    /**
     * The note $noteId's "Delete note" pressed, the confirm read ($name) and answered Delete, then the feed drawn again with
     * the $n-th deletion line: what it said and where keyboard focus went.
     * @return list<array<string, mixed>>
     */
    private static function deleteSteps(string $noteId, string $name, int $n): array
    {
        $chip = "document.querySelector('#cc-feed .cc-chip[data-note-id=\"" . $noteId . "\"]')";
        return [
            ['click' => '#cc-feed form[action$="/notes/' . $noteId . '/delete"] button'],
            ['wait' => "!document.getElementById('sj-confirm').hidden"],
            ['probe' => 'confirm-' . $name, 'js' => self::CONFIRM],
            ['click' => '#sj-confirm-ok'],
            ['wait' => "document.querySelectorAll('#cc-feed [data-cc-reply=\"note_deleted\"]').length === $n && !!$chip && $chip.textContent === 'Deleted' && !document.querySelector('.htmx-request')"],
            ['pause' => 400],
            ['probe' => 'reply-' . $name, 'js' => "[...document.querySelectorAll('#cc-feed [data-cc-reply=\"note_deleted\"]')].pop().textContent.trim()"],
            ['probe' => 'focus-' . $name, 'js' => "(a => a && a.getAttribute('data-cc-reply'))(document.activeElement)"],
        ];
    }

    /** $words sent from the prompt to the running app (its steering path saves them as a note). @return string the note's id */
    private function sayThroughTheRouter(string $id, string $words): string
    {
        $body = http_build_query(['text' => $words]);
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\nHX-Request: true\r\n", 'content' => $body, 'ignore_errors' => true]]);
        $html = (string) file_get_contents($this->server->url('/datasets/' . $id . '/assist'), false, $ctx);
        $this->assertSame(1, preg_match('#<span class="cc-chip" data-note-id="([0-9a-f]+)">#', $html, $m), 'saved as a note: ' . $html);
        return $m[1];
    }

    /** The note $noteId as a note saved before this release has it: no snapshot of the profile before it. */
    private function stripSnapshot(string $storage, string $id, string $noteId): void
    {
        $path = $storage . '/steering/' . $id . '.steering.json';
        $data = json_decode((string) file_get_contents($path), true);
        foreach ($data['notes'] as $k => $n) {
            if ($n['id'] === $noteId) { unset($data['notes'][$k]['before'], $data['notes'][$k]['after']); }
        }
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT));
    }
}
