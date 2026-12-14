<?php
// Review probe: real parallel runner processes (disposable only).
if (!defined('WP_CLI') || getenv('UOP_TEST_ALLOW_DATABASE') !== '1') { throw new RuntimeException('disposable only'); }
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
time_sleep_until((float) $args[0]);
$t = microtime(true);
try { \UOP\Infrastructure\Database\Installer::runner()->run(); echo 'RESULT ok ' . (int) round((microtime(true) - $t) * 1000) . "ms\n"; }
catch (Throwable $e) { echo 'RESULT ' . get_class($e) . ':' . $e->getMessage() . "\n"; }
