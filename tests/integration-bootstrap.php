<?php
// Only use a disposable, explicitly opted-in WordPress database.
if (getenv('UOP_TEST_ALLOW_DATABASE') !== '1') {
    throw new RuntimeException('Set UOP_TEST_ALLOW_DATABASE=1 for a disposable integration database.');
}
$root = getenv('WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) {
    throw new RuntimeException('WP_ROOT must point to an installed disposable WordPress.');
}
require dirname(__DIR__) . '/vendor/autoload.php';
// The plugin is not active while these tests run. Load its queue library at the point
// where the plugin's entry file would, so the tests use the real library and no stand-in.
$GLOBALS['wp_filter']['plugins_loaded'][-100]['uop_test_queue'] = [
    'function' => static function (): void { require_once dirname(__DIR__) . '/vendor/woocommerce/action-scheduler/action-scheduler.php'; },
    'accepted_args' => 0,
];
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
