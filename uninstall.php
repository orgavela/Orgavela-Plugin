<?php
/**
 * Runs when WordPress deletes the plugin.
 *
 * Deleting the plugin keeps everything it stored. Only while a full removal is prepared on the
 * Plugins page, the data goes with the plugin. User accounts are never deleted.
 *
 * @package UOP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The plugin never ran on an older PHP, and its classes cannot be read there. Nothing is removed.
if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
	return;
}

// The plugin is switched off in this request, so nothing has loaded its classes. No library is needed for this.
spl_autoload_register(
	static function ( $name ) {
		if ( 0 === strpos( $name, 'UOP\\' ) ) {
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $name, 4 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

\UOP\Core\DataRemoval::on_plugin_deletion( class_exists( 'ActionScheduler', false ) );
