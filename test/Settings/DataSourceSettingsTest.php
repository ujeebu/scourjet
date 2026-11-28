<?php
namespace App\Test\Settings;

use App\Lib\Engine\DataApi\{DataApis, InstallSources};
use App\Lib\Settings\{DataSourceSettings, ProviderSetup, SelfHostedBoot, SettingsStore};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Settings > Data sources, as kept (DataSourceSettings): a switch is kept only where it differs from its API's default, so an API
 * with none follows its key; a key is kept in the settings file, never shown back but its last four characters, refused when it
 * does not look like one, removed on request, and a key typed for an API that had none turns it on. At a process's start the
 * keys go to the variables the descriptions name (SJ_GITHUB_TOKEN...) and the choice is put in force (SelfHostedBoot), a worker
 * it starts reading Settings again.
 */
final class DataSourceSettingsTest extends TestCase
{
    private const ENV = ['SJ_GITHUB_TOKEN', 'SJ_YOUTUBE_API_KEY', 'SJ_OPENALEX_API_KEY', 'SJ_SETTINGS_ENV', 'SCOURJET_EDITION'];

    private string $dir;
    /** @var array<string, string|false> */
    private array $was = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $n) { $this->was[$n] = getenv($n); putenv($n); }
        putenv('SCOURJET_EDITION=self-hosted');
        $this->dir = TestDir::make('sj_sources_');
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $n => $v) { putenv($v === false ? $n : $n . '=' . $v); }
        SelfHostedBoot::use(null);
        TestDir::remove($this->dir, 'sj_sources_');
    }

    private function settings(): DataSourceSettings
    {
        return new DataSourceSettings(new SettingsStore($this->dir));
    }

    private function stored(): array
    {
        return (array) ((new SettingsStore($this->dir))->stored('default')['data_sources'] ?? []);
    }

    public function test_a_switch_is_kept_only_where_it_differs_from_its_default(): void
    {
        $all = DataApis::installed();
        $ids = array_keys($all->all());
        $s = $this->settings();
        $this->assertSame([true, false, true], [$s->on($all->get('ted')), $s->on($all->get('github')), $s->on($all->get('openalex'))]);

        // Every source shown, all left as they were but TED unchecked.
        $on = array_values(array_diff($ids, ['ted', 'github', 'youtube']));
        $this->assertSame([], $s->save($all, $ids, $on, []));
        $this->assertSame(['ted' => ['on' => false]], $this->stored(), 'only what differs from the default');
        $this->assertFalse($s->on($all->get('ted')));
        $this->assertFalse($s->choice()->offers($all->get('ted')));

        // Checked again: back to its default, nothing kept.
        $this->assertSame([], $s->save($all, ['ted'], ['ted'], []));
        $this->assertSame([], $this->stored());
    }

    public function test_a_key_is_kept_never_shown_turns_its_source_on_and_goes_to_its_variable_at_a_start(): void
    {
        $all = DataApis::installed();
        $github = $all->get('github');
        $s = $this->settings();
        $this->assertSame(['github' => 'That does not look like a valid key.'], $s->save($all, ['github'], [], ['github' => 'short']));
        $this->assertSame([], $this->stored(), 'nothing of it saved');
        $this->assertSame(['github' => 'That does not look like a valid key.'], $s->save($all, ['github'], [], ['github' => 'has a space inside']));

        $key = 'github_pat_made_up_for_the_test_9z8y';
        $this->assertSame([], $s->save($all, ['github', 'ted'], ['ted'], ['github' => $key, 'ted' => 'a-key-for-an-api-that-takes-none']));
        $this->assertSame(['github' => ['key' => $key]], $this->stored(), 'a key typed for one that had none turns it on (its default once the key is set); TED takes no key');
        $this->assertSame(['settings', '…9z8y', true], [$s->keySource($github), $s->keyPreview($github), $s->on($github)]);

        // At a process's start: the key in SJ_GITHUB_TOKEN, named among Settings' values, and the choice in force.
        $setup = SelfHostedBoot::apply($this->dir);
        $this->assertSame($key, getenv('SJ_GITHUB_TOKEN'));
        $this->assertContains('SJ_GITHUB_TOKEN', explode(',', (string) getenv(ProviderSetup::SETTINGS_ENV)));
        $this->assertSame(['SJ_GITHUB_TOKEN' => $key], array_intersect_key($setup->env(), ['SJ_GITHUB_TOKEN' => 1]));
        $this->assertTrue(InstallSources::current()?->offers($github), 'its key set: GitHub is offered');
        $this->assertSame('settings', $s->keySource($github), 'a value a start took from Settings is never read as the environment\'s');

        // Turned off with its key kept; then its key removed: a worker's start unsets the variable.
        $this->assertSame([], $s->save($all, ['github'], [], []));
        $this->assertSame(['github' => ['key' => $key, 'on' => false]], $this->stored());
        $this->assertSame([], $s->save($all, ['github'], [], [], ['github']));
        $this->assertSame([], $this->stored(), 'no key: off is its default again');
        SelfHostedBoot::apply($this->dir);
        $this->assertFalse(getenv('SJ_GITHUB_TOKEN'), 'the start unset what an earlier one took from Settings');
        $this->assertFalse(InstallSources::current()?->offers($github));
    }

    public function test_a_key_set_by_hand_in_its_variable_counts_and_one_typed_in_settings_wins(): void
    {
        $all = DataApis::installed();
        $youtube = $all->get('youtube');
        putenv('SJ_YOUTUBE_API_KEY=AIza-made-up-by-hand-0000');
        $s = $this->settings();
        $this->assertSame(['env', '', true], [$s->keySource($youtube), $s->keyPreview($youtube), $s->on($youtube)]);
        $this->assertSame([], $s->save($all, ['youtube'], ['youtube'], ['youtube' => 'AIza-made-up-in-settings-1111']));
        $this->assertSame(['SJ_YOUTUBE_API_KEY' => 'AIza-made-up-in-settings-1111'], DataSourceSettings::env((new SettingsStore($this->dir))->stored('default')));
        $this->assertSame('AIza-made-up-in-settings-1111', ProviderSetup::forInstall($this->dir, ['SJ_YOUTUBE_API_KEY' => 'AIza-made-up-by-hand-0000'])->env()['SJ_YOUTUBE_API_KEY']);
    }
}
