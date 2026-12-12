<?php
/**
 * Centralized public-facing suite data resolver.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class MTAL_Suite_Display_Resolver {
	public static function get_data( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) { return false; }
		$suite = get_post( $suite_id );
		$source = MTAL_Suite_Registry::get_source_post( $suite_id );
		$display = MTAL_Suite_Registry::get_display_data( $suite_id );
		if ( ! is_array( $display ) ) { return false; }

		$mode = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '';
		$source_type = (string) get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_TYPE, true );
		$source_id = absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID, true ) );
		$source_status = ( $source_type || $source_id ) ? ( $source ? 'valid' : 'missing' ) : ( 'native' === $mode ? 'not_required' : 'none' );
		$description_post = $source ? $source : $suite;
		$is_published = self::is_published( $suite_id );

		return array(
			'suite_id' => $suite_id,
			'title' => (string) $display['title'],
			'description' => $description_post ? (string) $description_post->post_content : '',
			'image_id' => absint( $display['imageId'] ),
			'image_url' => (string) $display['imageUrl'],
			'is_published' => $is_published,
			'permalink' => self::get_permalink( $suite_id ),
			'source_type' => $source_type,
			'source_id' => $source_id,
			'source_status' => $source_status,
			'title_source' => (string) $display['titleSource'],
			'image_source' => (string) $display['imageSource'],
		);
	}

	public static function get_title( $suite_id ) {
		$data = self::get_data( $suite_id );
		return $data ? $data['title'] : '';
	}

	public static function get_description( $suite_id ) {
		$data = self::get_data( $suite_id );
		return $data ? $data['description'] : '';
	}

	public static function get_image( $suite_id ) {
		$data = self::get_data( $suite_id );
		return $data ? $data['image_url'] : '';
	}

	public static function is_published( $suite_id ) {
		if ( ! class_exists( 'MTAL_Suite_Registry' ) || ! MTAL_Suite_Registry::is_suite( $suite_id ) ) { return false; }
		$suite = get_post( absint( $suite_id ) );
		if ( ! $suite || 'publish' !== $suite->post_status || MTAL_Suite_Registry::is_hidden( $suite_id ) ) { return false; }
		$mode = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '';
		if ( 'native' === $mode ) { return true; }
		$source = MTAL_Suite_Registry::get_source_post( $suite_id );
		if ( ! $source || 'publish' !== $source->post_status ) { return false; }
		$configured_type = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_source_post_type() : '';
		return ! $configured_type || $configured_type === $source->post_type;
	}

	public static function get_permalink( $suite_id ) {
		if ( ! self::is_published( $suite_id ) ) { return ''; }
		$mode = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '';
		if ( 'native' !== $mode ) {
			$source = MTAL_Suite_Registry::get_source_post( $suite_id );
			return $source ? (string) get_permalink( $source ) : '';
		}
		$permalink = get_permalink( absint( $suite_id ) );
		return is_string( $permalink ) ? $permalink : '';
	}
}
