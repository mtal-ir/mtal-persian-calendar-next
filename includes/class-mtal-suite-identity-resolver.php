<?php
/**
 * Resolve all supported suite references to the canonical MTAL suite ID.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class MTAL_Suite_Identity_Resolver {
	public static function resolve( $id, $source_post_type = '' ) {
		$id = absint( $id );
		if ( ! $id || ! class_exists( 'MTAL_Suite_Registry' ) ) { return 0; }
		$post = get_post( $id );
		if ( $post && MTAL_Suite_Registry::POST_TYPE === $post->post_type ) { return $id; }
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) { return 0; }

		$actual_type = $post->post_type;
		$requested_type = $source_post_type ? sanitize_key( $source_post_type ) : $actual_type;
		if ( $requested_type !== $actual_type || MTAL_Suite_Registry::POST_TYPE === $requested_type ) { return 0; }
		if ( class_exists( 'MTAL_Suite_Source_Settings' ) && 'native' === MTAL_Suite_Source_Settings::get_mode() ) { return 0; }
		$configured_type = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_source_post_type() : '';
		if ( $configured_type && $configured_type !== $requested_type ) { return 0; }
		return self::get_by_source( $requested_type, $id );
	}

	public static function get_canonical_id( $id ) {
		return self::resolve( $id );
	}

	public static function get_by_source( $post_type, $post_id ) {
		$post_type = sanitize_key( (string) $post_type );
		$post_id = absint( $post_id );
		if ( ! $post_type || ! $post_id || ! class_exists( 'MTAL_Suite_Registry' ) || MTAL_Suite_Registry::POST_TYPE === $post_type ) { return 0; }
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== $post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) { return 0; }
		if ( class_exists( 'MTAL_Suite_Source_Settings' ) && 'native' === MTAL_Suite_Source_Settings::get_mode() ) { return 0; }
		$configured_type = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_source_post_type() : '';
		if ( $configured_type && $configured_type !== $post_type ) { return 0; }
		return absint( MTAL_Suite_Registry::get_suite_by_source( $post_id, $post_type ) );
	}

	public static function is_valid_suite( $suite_id ) {
		return class_exists( 'MTAL_Suite_Registry' ) && MTAL_Suite_Registry::is_suite( absint( $suite_id ) );
	}
}
