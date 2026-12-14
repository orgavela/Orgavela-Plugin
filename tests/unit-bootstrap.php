<?php
// Unit tests run without WordPress. Class files refuse to load outside WordPress,
// so the constant that marks a WordPress request is defined for this process only.
if (!defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir() . '/uop-unit-without-wordpress/');
}
require dirname(__DIR__) . '/vendor/autoload.php';
