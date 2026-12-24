<?php
/**
 * Delivery contract shared by MTAL Account and booking notifications.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface MTAL_Account_Communication_Provider_Interface {
	public function is_available();
	/**
	 * @param string $recipient Validated destination.
	 * @param string $message Rendered message.
	 * @param array  $context Delivery context; must not be logged.
	 * @return array|WP_Error
	 */
	public function send( $recipient, $message, $context = array() );
}
