<?php
/**
 * Must-use plugin of the disposable browser test site: no request leaves the site.
 *
 * WordPress looks for updates whenever the Plugins page opens, also on the request that activates a plugin.
 * When api.wordpress.org does not answer over TLS, WordPress raises a warning; WP_DEBUG prints it, the headers
 * are gone, and the redirect after the activation never happens. The tests would then judge the network.
 */

declare(strict_types=1);

add_filter(
	'pre_http_request',
	static function ( $response, array $args, string $url ) {
		if ( ! preg_match( '~^https?://api\.wordpress\.org/(?:core/version-check|plugins/update-check|themes/update-check)/~', $url ) ) {
			return new WP_Error( 'uop_browser_test_offline', 'Outgoing requests are switched off in the browser tests.' );
		}
		return array(
			'headers'  => array(),
			'body'     => '{"offers":[],"plugins":[],"themes":[],"no_update":[],"translations":[]}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
