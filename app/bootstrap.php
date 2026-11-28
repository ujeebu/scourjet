<?php

// The app mode comes from the environment (SCOURJET_MODE, else APP_ENV, else IS_PRODUCTION): see
// App\Lib\Production\AppMode. Nothing set is dev, as before; production names read as prod.
$GLOBALS['APP_MODE'] = \App\Lib\Production\AppMode::fromEnvironment();

// The text helpers t(), th() and ta() (App\Lib\I18n\Text): English source text as the key, French and Spanish catalogs in
// app/Translations. English is the source language, so an English string is never reported as missing.
require_once __DIR__ . '/Lib/I18n/functions.php';
\Taphra\L10n::setSourceLocale(\App\Lib\I18n\Lang::SOURCE);

// An edition's controllers (the hosted overlay's, through Edition\Pages) are found by the names its routes give them, while
// the edition is hosted (App\Lib\Edition\ControllerAliases). Self-hosted it finds none.
\App\Lib\Edition\ControllerAliases::register();
