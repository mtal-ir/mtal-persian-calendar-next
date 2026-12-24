<?php
/**
 * WordPress wp_mail adapter. This is the only email route enabled by default.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Account_WP_Mail_Provider implements MTAL_Account_Communication_Provider_Interface {
	public function is_available() {
		return function_exists( 'wp_mail' );
	}

	public function send( $recipient, $message, $context = array() ) {
		$recipient = is_string( $recipient ) ? sanitize_email( $recipient ) : '';
		$message   = is_string( $message ) ? trim( $message ) : '';
		$subject   = isset( $context['subject'] ) && is_string( $context['subject'] )
			? sanitize_text_field( $context['subject'] )
			: 'کد یک‌بارمصرف MTAL';

		if ( ! is_email( $recipient ) || '' === $message ) {
			return new WP_Error( 'mtal_account_email_invalid', 'مقصد یا محتوای ایمیل معتبر نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		if ( ! $this->is_available() ) {
			return new WP_Error( 'mtal_account_email_unavailable', 'زیرساخت wp_mail در دسترس نیست.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}

		$accepted = wp_mail( $recipient, $subject, $message, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		if ( true !== $accepted ) {
			return new WP_Error( 'mtal_account_email_rejected', 'WordPress درخواست ارسال ایمیل را نپذیرفت.', array( 'delivery_state' => 'not_sent', 'retryable' => false ) );
		}
		return array( 'delivery_state' => 'accepted', 'provider' => 'wp_mail' );
	}
}
