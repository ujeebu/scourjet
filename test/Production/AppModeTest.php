<?php

namespace App\Test\Production;

use App\Lib\Production\AppMode;
use PHPUnit\Framework\TestCase;

/** The app mode comes from the environment, never from a constant in the code. */
class AppModeTest extends TestCase
{
    public function test_nothing_set_is_dev_as_before(): void
    {
        $this->assertSame('dev', AppMode::fromEnvironment([], []));
        $this->assertNull(AppMode::unknownValue([], []));
    }

    public function test_production_names_read_as_prod_and_scourjet_mode_wins_over_app_env(): void
    {
        foreach (['production', 'prod', 'PROD', 'live', ' Production '] as $v) {
            $this->assertSame('prod', AppMode::fromEnvironment(['SCOURJET_MODE' => $v], []), $v);
        }
        $this->assertSame('prod', AppMode::fromEnvironment(['APP_ENV' => 'production'], []));
        $this->assertSame('stg', AppMode::fromEnvironment(['APP_ENV' => 'staging'], []));
        $this->assertSame('dev', AppMode::fromEnvironment(['APP_ENV' => 'development'], []), 'the dev compose file sets APP_ENV=development');
        $this->assertSame('dev', AppMode::fromEnvironment(['SCOURJET_MODE' => 'dev', 'APP_ENV' => 'production'], []));
        $this->assertSame('prod', AppMode::fromEnvironment([], ['IS_PRODUCTION' => '1']));
    }

    public function test_an_unknown_value_is_treated_as_production_and_named(): void
    {
        $this->assertSame('prod', AppMode::fromEnvironment(['SCOURJET_MODE' => 'prd'], []));
        $this->assertSame('prd', AppMode::unknownValue(['SCOURJET_MODE' => 'prd'], []));
    }

    public function test_the_process_mode_is_the_one_the_bootstrap_set(): void
    {
        $prev = $GLOBALS['APP_MODE'] ?? null;
        try {
            $this->assertSame('dev', $GLOBALS['APP_MODE'], 'the test bootstrap runs app/bootstrap.php with no mode set');
            $this->assertFalse(AppMode::isProduction());
            $GLOBALS['APP_MODE'] = 'prod';
            $this->assertTrue(AppMode::isProduction());
            $GLOBALS['APP_MODE'] = 'stg';
            $this->assertTrue(AppMode::isProduction(), 'staging is hardened like production');
        } finally {
            $GLOBALS['APP_MODE'] = $prev;
        }
    }

    public function test_no_entry_point_hard_codes_the_mode(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertDoesNotMatchRegularExpression("/define\\('DEFAULT_MODE',\\s*TPHR_/", (string) file_get_contents($root . '/app/Static/indexcommon.php'));
        $this->assertStringContainsString('AppMode::fromEnvironment()', (string) file_get_contents($root . '/app/bootstrap.php'));
    }
}
