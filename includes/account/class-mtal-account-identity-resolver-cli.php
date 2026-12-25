<?php
/**
 * Read-only Staging probe for MTAL Account identity resolution.
 *
 * Run:
 * wp mtal account-identity resolve <email-or-mobile> --confirm-staging=f.alachiqh.ir
 *
 * The command never issues OTP, changes users, writes metadata or creates mappings.
 * It suppresses the raw identifier and channel values from its output.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	final class MTAL_Account_Identity_Resolver_CLI {
		public function resolve( $args, $assoc_args ) {
			$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$confirmation = isset( $assoc_args['confirm-staging'] ) ? strtolower( (string) $assoc_args['confirm-staging'] ) : '';
			if ( 'f.alachiqh.ir' !== $host || 'f.alachiqh.ir' !== $confirmation ) {
				WP_CLI::error( 'این فرمان فقط روی f.alachiqh.ir و با --confirm-staging=f.alachiqh.ir مجاز است.' );
			}
			if ( ! class_exists( 'MTAL_Account_Identity_Resolver' ) ) {
				WP_CLI::error( 'Identity Resolver بارگذاری نشده است.' );
			}
			$identifier = isset( $args[0] ) ? (string) $args[0] : '';
			if ( '' === trim( $identifier ) ) {
				WP_CLI::error( 'یک ایمیل یا شماره موبایل آزمایشی لازم است.' );
			}

			$result = MTAL_Account_Identity_Resolver::resolve( $identifier );
			if ( is_wp_error( $result ) ) {
				WP_CLI::log(
					wp_json_encode(
						array(
							'resolved' => false,
							'error'    => $result->get_error_code(),
						)
					)
				);
				return;
			}

			$channels = isset( $result['verified_channels'] ) && is_array( $result['verified_channels'] )
				? $result['verified_channels']
				: array();
			WP_CLI::log(
				wp_json_encode(
					array(
						'resolved'           => true,
						'user_id'            => absint( $result['user_id'] ),
						'principal_type'     => (string) $result['principal_type'],
						'identifier_type'    => (string) $result['identifier']['type'],
						'identifier_verified'=> ! empty( $result['identifier_verified'] ),
						'verified_email'     => isset( $channels['email'] ),
						'verified_mobile'    => isset( $channels['sms'] ),
						'otp_sent'           => false,
						'data_changed'       => false,
					)
				)
			);
		}
	}

	WP_CLI::add_command( 'mtal account-identity', 'MTAL_Account_Identity_Resolver_CLI' );
}
