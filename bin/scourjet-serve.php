#!/usr/bin/env php
<?php
/**
 * The self-hosted container's main process (the image's default command, under tini): checks the storage, writes the
 * web workers' environment file, reconciles the runs a stop left, then supervises PHP-FPM, nginx and the scheduler until
 * docker stop (App\Lib\Local\Container\Serve, Supervisor). Not for bare metal: there, run php -S and cron (docs/self-hosted/install.md).
 */
require __DIR__ . '/../vendor/autoload.php';
exit(\App\Lib\Local\Container\Serve::main());
