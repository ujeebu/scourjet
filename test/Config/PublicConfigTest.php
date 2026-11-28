<?php
namespace App\Test\Config;

use PHPUnit\Framework\TestCase;

/**
 * The development setup's providers (providers.dev.yml, the QA gateway) are read over the public catalog when they are
 * there, and left out of the public tree (app/Config/public-exclude.txt) with the export's own tooling. The hosted
 * service's settings (hosted.json, with its admins) go with the hosted overlay.
 */
class PublicConfigTest extends TestCase
{
    private string $config;

    protected function setUp(): void
    {
        $this->config = dirname(__DIR__, 2) . '/app/Config';
    }

    public function test_the_public_exclude_list_leaves_out_the_dev_overlay_and_its_own_tooling(): void
    {
        if (!is_file($this->config . '/public-exclude.txt')) {
            $this->markTestSkipped('the export list is the private repository\'s, not in the public tree');
        }
        $list = (string) file_get_contents($this->config . '/public-exclude.txt');
        foreach (['app/Config/providers.dev.yml', 'docs/internal/', 'app/Config/public-exclude.txt'] as $path) {
            $this->assertMatchesRegularExpression('#^/' . preg_quote($path, '#') . '$#m', $list, $path);
        }
    }
}
