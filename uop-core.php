<?php
/**
 * Plugin Name: UOP Core
 * Plugin URI: https://github.com/orgavela/Orgavela-Plugin
 * Description: Foundation for organization-owned participant operations.
 * Version: 0.3.0-alpha.1
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Author: OrgaVela
 * Author URI: https://github.com/orgavela
 * Text Domain: uop-core
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: false
 *
 * @package UOP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The German translation ships with the plugin. For an active plugin WordPress finds it through the header;
// the request that activates the plugin needs the path too, so that a refusal is shown in the site's language.
load_plugin_textdomain( 'uop-core', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
// One German file serves every German locale (Austria, Switzerland, formal variants) that has no file of its own.
add_filter(
	'load_textdomain_mofile',
	static function ( $mofile, $domain ) {
		if ( 'uop-core' !== $domain || ! is_string( $mofile ) || 1 !== preg_match( '/[\\\\\/]uop-core-de_[A-Za-z_]+\.mo$/D', $mofile ) ) {
			return $mofile;
		}
		if ( is_readable( $mofile ) || is_readable( substr( $mofile, 0, -3 ) . '.l10n.php' ) ) {
			return $mofile;
		}
		return __DIR__ . '/languages/uop-core-de_DE.mo';
	},
	10,
	2
);

// Keep this entrypoint parseable on older PHP; load modern code only after the gate.
if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
	register_activation_hook(
		__FILE__,
		static function () {
			wp_die( esc_html__( 'UOP Core requires PHP 8.3 or newer.', 'uop-core' ) );
		}
	);
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'UOP Core requires PHP 8.3 or newer.', 'uop-core' ) . '</p></div>';
		}
	);
	return;
}

if ( ! file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'UOP Core dependencies are missing. Install the complete release package.', 'uop-core' ) . '</p></div>';
		}
	);
	register_activation_hook(
		__FILE__,
		static function () {
			wp_die( esc_html__( 'UOP Core dependencies are missing.', 'uop-core' ) );
		}
	);
	return;
}

define( 'UOP_CORE_VERSION', '0.3.0-alpha.1' );
define( 'UOP_CORE_FILE', __FILE__ );
require_once __DIR__ . '/vendor/autoload.php';
// Background queue. The library registers itself; when several plugins ship it, WordPress runs the newest copy.
if ( file_exists( __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
}

register_activation_hook( __FILE__, array( \UOP\Core\Bootstrap::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \UOP\Core\Bootstrap::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( \UOP\Core\Bootstrap::class, 'boot' ), -20 );
