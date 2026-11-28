<?php
namespace App\Test\Http;

use App\Lib\Settings\SettingsStore;

/** Settings, Exports: each value's own page as a column of its own in exports, off by default, saved per workspace. */
class ExportSettingTest extends ScourjetHttpTestCase
{
    public function test_the_value_sources_setting_is_off_by_default_and_saved_from_the_settings_page(): void
    {
        $settings = new SettingsStore($this->tmpDir);
        $this->assertFalse($settings->get('default')['export']['value_sources']);
        $page = $this->get('/settings?tab=notifications')->getBody();
        $this->assertStringContainsString('Add each value\'s own page to exports', $page);
        $this->assertStringNotContainsString('name="value_sources" value="1" checked', $page);

        $this->post('/settings/export', ['value_sources' => '1'])->assertStatus(302);
        $this->assertTrue($settings->get('default')['export']['value_sources']);
        $this->assertStringContainsString('name="value_sources" value="1" checked', $this->get('/settings?tab=notifications')->getBody());

        $this->post('/settings/export', [])->assertStatus(302);
        $this->assertFalse($settings->get('default')['export']['value_sources']);
    }
}
