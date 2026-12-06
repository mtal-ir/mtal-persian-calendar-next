<?php
/**
 * Provider contract for MTAL notifications.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface MTAL_Notification_Provider_Interface {

	/**
	 * Whether the provider is configured and ready to send.
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * Send a template-based notification.
	 *
	 * @param string $pattern_id Provider template identifier.
	 * @param array  $params     Template parameters.
	 * @param string $recipient  Normalized recipient mobile.
	 * @return true|WP_Error
	 */
	public function send( $pattern_id, $params, $recipient );
}
