<?php
/**
 * Plugin Name: UOP Testseite – Mail-Abfang
 * Description: Nur für Testseiten. Hält jede E-Mail dieser WordPress-Installation zurück und zeigt sie unter Werkzeuge → Abgefangene Mails. Nichts verlässt den Server.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Author: OrgaVela
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: false
 *
 * @package UOP_Testseite_Mailabfang
 */

defined( 'ABSPATH' ) || exit;

const UOP_MAILABFANG_OPTION = 'uop_testseite_mailabfang';
const UOP_MAILABFANG_LIMIT  = 50;

/*
 * WordPress asks this filter before it hands a mail to the server. Any answer other than null ends the
 * sending there. "true" tells the caller the mail was accepted, so the site behaves as with real delivery.
 */
add_filter(
	'pre_wp_mail',
	static function ( $result, $mail ) {
		unset( $result );
		$mail    = is_array( $mail ) ? $mail : array();
		$to      = $mail['to'] ?? '';
		$entries = get_option( UOP_MAILABFANG_OPTION, array() );
		$entries = is_array( $entries ) ? $entries : array();
		array_unshift(
			$entries,
			array(
				'time'    => gmdate( 'Y-m-d H:i:s' ),
				'to'      => implode( ', ', array_map( 'strval', is_array( $to ) ? $to : array( $to ) ) ),
				'subject' => (string) ( $mail['subject'] ?? '' ),
				'message' => mb_substr( (string) ( $mail['message'] ?? '' ), 0, 4000 ),
			)
		);
		update_option( UOP_MAILABFANG_OPTION, array_slice( $entries, 0, UOP_MAILABFANG_LIMIT ), false );
		return true;
	},
	PHP_INT_MAX,
	2
);

add_action(
	'admin_notices',
	static function (): void {
		if ( current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p><strong>Mail-Abfang aktiv:</strong> Diese Website versendet keine E-Mails. ';
			echo '<a href="' . esc_url( admin_url( 'tools.php?page=uop-mailabfang' ) ) . '">Abgefangene Mails ansehen</a></p></div>';
		}
	}
);

add_action(
	'admin_menu',
	static function (): void {
		add_management_page( 'Abgefangene Mails', 'Abgefangene Mails', 'manage_options', 'uop-mailabfang', 'uop_mailabfang_page' );
	}
);

add_action(
	'admin_post_uop_mailabfang',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nicht erlaubt.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'uop_mailabfang' );
		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		if ( 'test' === $task ) {
			// The address cannot exist: the ending ".invalid" is reserved for this purpose.
			wp_mail( 'testmail@example.invalid', 'Testmail vom Mail-Abfang', 'Diese Mail wurde am ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC ausgelöst und darf den Server nicht verlassen.' );
		} elseif ( 'clear' === $task ) {
			delete_option( UOP_MAILABFANG_OPTION );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=uop-mailabfang' ) );
		exit;
	}
);

/**
 * Page under Tools: what was held back, newest first.
 */
function uop_mailabfang_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$entries = get_option( UOP_MAILABFANG_OPTION, array() );
	$entries = is_array( $entries ) ? $entries : array();
	echo '<div class="wrap"><h1>Abgefangene Mails</h1>';
	echo '<p>Jede E-Mail dieser Website wird hier festgehalten und nicht versendet. Gezeigt werden die letzten ' . (int) UOP_MAILABFANG_LIMIT . ' Mails, die neueste zuerst. Zeiten in UTC.</p>';
	foreach ( array(
		'test'  => 'Testmail auslösen',
		'clear' => 'Liste leeren',
	) as $task => $label ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( 'uop_mailabfang' );
		echo '<input type="hidden" name="action" value="uop_mailabfang"><input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
		submit_button( $label, 'test' === $task ? 'primary' : 'secondary', 'submit', false );
		echo '</form>';
	}
	if ( array() === $entries ) {
		echo '<p><em>Noch keine Mail abgefangen.</em></p></div>';
		return;
	}
	echo '<table class="widefat striped" style="margin-top:16px"><thead><tr><th scope="col">Zeit (UTC)</th><th scope="col">An</th><th scope="col">Betreff</th><th scope="col">Text</th></tr></thead><tbody>';
	foreach ( $entries as $entry ) {
		echo '<tr><td>' . esc_html( (string) ( $entry['time'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $entry['to'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $entry['subject'] ?? '' ) ) . '</td>';
		echo '<td><pre style="white-space:pre-wrap;margin:0">' . esc_html( (string) ( $entry['message'] ?? '' ) ) . '</pre></td></tr>';
	}
	echo '</tbody></table></div>';
}

register_uninstall_hook( __FILE__, 'uop_mailabfang_uninstall' );

/**
 * Deleting the plugin removes what it stored.
 */
function uop_mailabfang_uninstall(): void {
	delete_option( UOP_MAILABFANG_OPTION );
}
