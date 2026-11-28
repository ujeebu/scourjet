<?php

require __DIR__ . '/../vendor/autoload.php';

// ── Framework constants ───────────────────────────────────────────────────────
// Guard all defines so the bootstrap is safe to require multiple times
// (e.g. when the test suite is run via different entry points).

if (!defined('SEP')) {
    define('SEP', DIRECTORY_SEPARATOR);
}
if (!defined('APP_PATH')) {
    define('APP_PATH', realpath(__DIR__ . '/../app'));
}
if (!defined('APP_HANDLE')) {
    define('APP_HANDLE', basename(APP_PATH));
}
if (!defined('TPHR_PATH')) {
    define('TPHR_PATH', realpath(__DIR__ . '/../vendor/taphra/taphra/taphra'));
}
if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', realpath(__DIR__ . '/..'));
}
if (!defined('TPHR_PRODUCTION')) {
    define('TPHR_PRODUCTION',  'prod');
    define('TPHR_STAGING',     'stg');
    define('TPHR_DEVELOPMENT', 'dev');
    define('DEFAULT_CACHING_METHOD', 'file');
    define('DEFAULT_MODE', TPHR_DEVELOPMENT);
}
if (!defined('APP_CONFIG_PATH')) {
    define('APP_CONFIG_PATH',    APP_PATH . SEP . 'Config');
    define('APP_CTRL_PATH',      APP_PATH . SEP . 'Controllers');
    define('APP_MDL_PATH',       APP_PATH . SEP . 'Models');
    define('APP_LYT_PATH',       APP_PATH . SEP . 'Layouts');
    define('APP_TR_PATH',        APP_PATH . SEP . 'Translations');
    define('APP_VIEW_PATH',      APP_PATH . SEP . 'Views');
    define('APP_EMAIL_PATH',     APP_PATH . SEP . 'Views' . SEP . 'Emails');
    define('APP_ELEMENT_PATH',   APP_PATH . SEP . 'Elements');
    define('APP_TMP_PATH',       APP_PATH . SEP . 'tmp');
    define('APP_FILECACHE_PATH', APP_PATH . SEP . 'tmp' . SEP . 'Filecache');
}

// ── Taphra framework bootstrap ────────────────────────────────────────────────
if (TPHR_PATH && file_exists(TPHR_PATH . '/bootstrap.php')) {
    require_once TPHR_PATH . '/bootstrap.php';
}

// ── The overlay, when this tree has one: its classes and its tests' classes can be named (its tests run in the same
// suite). It is still loaded as an edition only while a test makes the edition hosted (App\Lib\Edition\OverlayLoader).
\App\Lib\Edition\OverlayLoader::autoload(true);

// ── App bootstrap ─────────────────────────────────────────────────────────────
if (APP_PATH && file_exists(APP_PATH . '/bootstrap.php')) {
    require_once APP_PATH . '/bootstrap.php';
}

// ── Hosted edition: no test reaches the real Ujeebu partner credentials ──────
// PartnerCredentials refuses any file outside the temp directory while SCOURJET_TESTS is set, and
// the variables that would point at the real file (or carry the secret) are cleared here.
if (!defined('SCOURJET_TESTS')) {
    define('SCOURJET_TESTS', true);
}
foreach (['SCOURJET_UJEEBU_PARTNER_ENV', 'UJEEBU_PARTNER_SECRET', 'UJEEBU_PARTNER_BASE', 'UJEEBU_PARTNER_AUTHORIZE', 'UJEEBU_PARTNER_CLIENT_ID'] as $k) {
    putenv($k);
    unset($_ENV[$k], $_SERVER[$k]);
}
// Hosted tests run against the dev stand-in (hosted.json ships `ujeebu`); a test of the real client injects it.
putenv('SCOURJET_ACCOUNT_PROVIDER=fake');
// The key vault's key for this test process only (random, never a real one).
putenv('SCOURJET_KEY_VAULT_KEY=' . base64_encode(random_bytes(32)));
// The health check reads a healthy disk (50 GB free of 100 GB) in every test, never the build machine's own: a full host
// disk must not fail unrelated tests. HealthCheck honours this only with SCOURJET_TESTS=1 and outside production; a test of
// the low-disk paths gives its own reading. Child processes get both from the test that starts them (they are not inherited).
putenv('SCOURJET_TESTS=1');
putenv('SCOURJET_TEST_DISK=51200/102400');
