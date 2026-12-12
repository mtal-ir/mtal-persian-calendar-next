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
		$mode = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_mode() : '';
		$source = 'native' === $mode ? null : MTAL_Suite_Registry::get_source_post( $suite_id );
		$source_type = (string) get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_TYPE, true );
		$source_id = absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID, true ) );
		$configured_type = class_exists( 'MTAL_Suite_Source_Settings' ) ? MTAL_Suite_Source_Settings::get_source_post_type() : '';
		$source_type_mismatch = $source && $configured_type && $source->post_type !== $configured_type;
		if ( $source_type_mismatch ) {
			$source = null;
		}
		$display = MTAL_Suite_Registry::get_display_data( $suite_id );
		if ( ! is_array( $display ) ) { return false; }

		$source_status = 'native' === $mode
			? ( $source_type || $source_id ? 'ignored_in_native_mode' : 'not_required' )
			: ( ! ( $source_type || $source_id ) ? 'none' : ( $source_type_mismatch ? 'source_type_mismatch' : ( $source ? 'valid' : 'missing' ) ) );
		$description_post = $source ? $source : $suite;
		if ( 'native' === $mode ) {
			// The native WordPress post is the single source of truth for content.
			// Keep the legacy image override as a fallback until it is migrated
			// into the featured-image field by the registry save hook.
			$title = get_the_title( $suite_id );
			$image_id = absint( get_post_thumbnail_id( $suite_id ) );
			$image_source = $image_id ? 'suite' : 'none';
			if ( ! $image_id ) {
				$legacy_image_id = absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_IMAGE_OVERRIDE, true ) );
				if ( $legacy_image_id && wp_attachment_is_image( $legacy_image_id ) ) {
					$image_id = $legacy_image_id;
					$image_source = 'override';
				}
			}
			$display['title'] = $title;
			$display['imageId'] = $image_id;
			$display['imageUrl'] = $image_id ? (string) wp_get_attachment_image_url( $image_id, 'full' ) : '';
			$display['titleSource'] = 'suite';
			$display['imageSource'] = $image_source;
		} elseif ( $source_type_mismatch ) {
			$title_override = trim( (string) get_post_meta( $suite_id, MTAL_Suite_Registry::META_TITLE_OVERRIDE, true ) );
			$display['title'] = '' !== $title_override ? $title_override : get_the_title( $suite_id );
			$image_override_id = absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_IMAGE_OVERRIDE, true ) );
			$image_id = $image_override_id && wp_attachment_is_image( $image_override_id ) ? $image_override_id : absint( get_post_thumbnail_id( $suite_id ) );
			$display['imageId'] = $image_id;
			$display['imageUrl'] = $image_id ? (string) wp_get_attachment_image_url( $image_id, 'full' ) : '';
			$display['titleSource'] = '' !== $title_override ? 'override' : 'suite';
			$display['imageSource'] = $image_id ? ( $image_override_id ? 'override' : 'suite' ) : 'none';
		}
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
		if ( class_exists( 'MTAL_Suite_Source_Settings' ) && 'configured' !== MTAL_Suite_Source_Settings::get_setup_status()['status'] ) { return false; }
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
