<?php
// Uncommitted probe helper (E4 security review): the disposable harness does not
// load Action Scheduler when the plugin is inactive; readiness only checks existence.
if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	function as_enqueue_async_action( ...$args ): int {
		return 0;
	}
}
