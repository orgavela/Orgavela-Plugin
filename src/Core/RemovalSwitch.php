<?php
/**
 * The switch on the Plugins page that prepares a full removal.
 *
 * @package UOP
 */

namespace UOP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only place where a person decides that deleting the plugin also deletes its data (ADR 316).
 *
 * Whoever may delete plugins on the site may use it. Asking shows a question and changes nothing;
 * the change needs the signed form. Without the right the answer is the same for every request.
 */
final class RemovalSwitch {
	public const ACTION = 'uop_core_removal';
	/**
	 * WordPress right needed to prepare the removal: the right needed to delete the plugin itself.
	 */
	public const RIGHT = 'delete_plugins';

	/**
	 * Register the switch for the administration.
	 *
	 * @param string $plugin Plugin file relative to the plugins directory.
	 */
	public static function register( string $plugin ): void {
		add_filter( 'plugin_action_links_' . $plugin, array( self::class, 'links' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Add the link to the plugin's row.
	 *
	 * @param mixed $links Links of the row.
	 * @return mixed
	 */
	public static function links( $links ) {
		if ( is_array( $links ) && current_user_can( self::RIGHT ) ) {
			$links[ self::ACTION ] = '<a href="' . esc_url( add_query_arg( self::ACTION, 'ask', admin_url( 'plugins.php' ) ) ) . '">' . esc_html__( 'Full removal', 'uop-core' ) . '</a>';
		}
		return $links;
	}

	/** Show the state of the switch, or the question before it is used, on the Plugins page. */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( self::RIGHT ) ) {
			return;
		}
		$until = DataRemoval::for_site()->prepared_until();
		if ( $until > 0 ) {
			$text = sprintf(
				/* translators: %s: time of day at which the preparation ends. */
				__( 'The full removal of UOP Core is prepared until %s. If the plugin is deactivated and deleted before that time, everything it has stored on this website is deleted with it and cannot be restored. After that time, deleting the plugin keeps the data again.', 'uop-core' ),
				wp_date( (string) get_option( 'time_format', 'H:i' ), $until )
			);
			self::render( array( $text ), 'take_back', __( 'Take back', 'uop-core' ), false );
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows the question; nothing changes without the signed form.
		if ( ! isset( $_GET[ self::ACTION ] ) || 'ask' !== $_GET[ self::ACTION ] ) {
			return;
		}
		self::render(
			array(
				__( 'Deleting UOP Core keeps all of its data: the plugin can be installed again and goes on where it stopped.', 'uop-core' ),
				__( 'A full removal also deletes everything UOP Core has stored on this website: its database tables with people, registrations, consents and the audit log, its events with their texts, its settings, its roles and rights and its background jobs. User accounts stay. This cannot be undone. Make a backup first if the data may still be needed.', 'uop-core' ),
				sprintf(
					/* translators: %d: number of minutes. */
					__( 'After the confirmation the plugin has to be deactivated and deleted within %d minutes. Nothing is removed before that, and nothing once the time has passed.', 'uop-core' ),
					(int) ( DataRemoval::WINDOW / 60 )
				),
			),
			'prepare',
			__( 'Prepare the full removal', 'uop-core' ),
			true
		);
	}

	/** Receive the form, switch, and return to the Plugins page. */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in decide(), after the right.
		self::decide( isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '' );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Check the right, then the signature of the form, then switch.
	 *
	 * @param string           $step    Either prepare or take_back.
	 * @param DataRemoval|null $removal Removal of the current site by default.
	 * @return int Unix time until which the removal is prepared; 0 when it is not.
	 */
	public static function decide( string $step, ?DataRemoval $removal = null ): int {
		if ( ! current_user_can( self::RIGHT ) ) {
			wp_die( esc_html__( 'You are not allowed to prepare the removal of the data of UOP Core.', 'uop-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$removal ??= DataRemoval::for_site();
		if ( 'prepare' === $step ) {
			return $removal->prepare();
		}
		$removal->take_back();
		return 0;
	}

	/**
	 * Print a notice with one signed button.
	 *
	 * @param array  $paragraphs Plain texts.
	 * @param string $step       What the button does.
	 * @param string $button     Label of the button.
	 * @param bool   $cancel     Whether a way back without a change is offered.
	 * @phpstan-param list<string> $paragraphs
	 */
	private static function render( array $paragraphs, string $step, string $button, bool $cancel ): void {
		echo '<div class="notice notice-warning">';
		foreach ( $paragraphs as $paragraph ) {
			echo '<p>' . esc_html( $paragraph ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<p><button type="submit" class="button' . ( $cancel ? ' button-primary' : '' ) . '">' . esc_html( $button ) . '</button>';
		if ( $cancel ) {
			echo ' <a class="button" href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Cancel', 'uop-core' ) . '</a>';
		}
		echo '</p></form></div>';
	}
}
