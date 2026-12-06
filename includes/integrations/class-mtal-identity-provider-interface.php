<?php
/**
 * Contract for MTAL identity providers.
 *
 * Provider implementations must return only a mobile number whose ownership
 * has already been verified by the connected identity service.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface MTAL_Identity_Provider_Interface {

	/**
	 * Whether the provider's required integration functions are available.
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * Get the verified mobile number for a WordPress user.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string|WP_Error Normalized mobile number or a controlled error.
	 */
	public function get_verified_mobile( $user_id );
}
