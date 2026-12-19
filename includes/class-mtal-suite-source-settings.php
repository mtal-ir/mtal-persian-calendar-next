<?php
/**
 * Per-site configuration for the MTAL suite content source.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class MTAL_Suite_Source_Settings {
	const OPTION_KEY = 'mtal_suite_source_settings';
	const SCHEMA_VERSION = 1;
	const NONCE_ACTION = 'mtal_suite_source_settings';
	private static $legacy_settings = null;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate_legacy_settings' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_enable_elementor_support' ), 10 );
	}

	/**
	 * Keep the canonical native suite post type enabled in Elementor without
	 * overwriting the site's existing supported post types.
	 *
	 * Elementor stores this preference in `elementor_cpt_support`. Older MTAL
	 * installations may still have the legacy `suites` post type selected;
	 * native mode must additionally enable `mtal_suite` so suite content can
	 * be edited with Elementor.
	 */
	public static function maybe_enable_elementor_support() {
		if ( 'native' !== self::get_mode() ) {
			return;
		}

		$supported_types = get_option( 'elementor_cpt_support', array( 'post', 'page' ) );
		if ( ! is_array( $supported_types ) ) {
			$supported_types = array( 'post', 'page' );
		}

		if ( ! in_array( MTAL_Suite_Registry::POST_TYPE, $supported_types, true ) ) {
			$supported_types[] = MTAL_Suite_Registry::POST_TYPE;
			update_option( 'elementor_cpt_support', array_values( array_unique( $supported_types ) ) );
		}
	}

	public static function get_defaults() {
		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'mode' => '',
			'source_post_type' => '',
			'setup_completed' => false,
			'updated_at' => '',
		);
	}

	public static function get_settings() {
		$stored = get_option( self::OPTION_KEY, false );
		if ( is_array( $stored ) ) {
			return wp_parse_args( $stored, self::get_defaults() );
		}
		if ( null === self::$legacy_settings ) {
			self::$legacy_settings = self::infer_legacy_settings();
		}
		return self::$legacy_settings ? self::$legacy_settings : self::get_defaults();
	}

	private static function infer_legacy_settings() {
		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) { return false; }
		$suite_ids = get_posts( array(
			'post_type' => MTAL_Suite_Registry::POST_TYPE,
			'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => -1,
			'fields' => 'ids',
			'no_found_rows' => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );
		$source_types = array();
		foreach ( $suite_ids as $suite_id ) {
			$type = sanitize_key( (string) get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_TYPE, true ) );
			$id = absint( get_post_meta( $suite_id, MTAL_Suite_Registry::META_SOURCE_POST_ID, true ) );
			if ( $type && $id && MTAL_Suite_Registry::POST_TYPE !== $type ) { $source_types[ $type ] = true; }
		}
		if ( 1 !== count( $source_types ) ) { return false; }
		$type = (string) key( $source_types );
		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'mode' => 'external',
			'source_post_type' => $type,
			'setup_completed' => true,
			'updated_at' => '',
		);
	}

	public static function maybe_migrate_legacy_settings() {
		if ( ! current_user_can( 'manage_options' ) || false !== get_option( self::OPTION_KEY, false ) ) { return; }
		$legacy = self::infer_legacy_settings();
		if ( ! is_array( $legacy ) ) { return; }
		$legacy['updated_at'] = current_time( 'mysql', true );
		add_option( self::OPTION_KEY, $legacy, '', false );
		self::$legacy_settings = $legacy;
	}

	public static function get_mode() {
		$settings = self::get_settings();
		return in_array( $settings['mode'], array( 'external', 'native' ), true ) ? $settings['mode'] : '';
	}

	public static function get_source_post_type() {
		$settings = self::get_settings();
		return 'external' === $settings['mode'] ? sanitize_key( $settings['source_post_type'] ) : '';
	}

	public static function is_configured() {
		$settings = self::get_settings();
		if ( empty( $settings['setup_completed'] ) ) { return false; }
		if ( 'native' === $settings['mode'] ) { return true; }
		return 'external' === $settings['mode'] && '' !== self::get_source_post_type();
	}

	public static function get_available_post_types() {
		$types = get_post_types( array( '_builtin' => false, 'public' => true, 'show_ui' => true ), 'objects' );
		foreach ( $types as $name => $object ) {
			if ( MTAL_Suite_Registry::POST_TYPE === $name ||
				in_array( $name, array( 'attachment', 'revision', 'nav_menu_item' ), true ) ||
				empty( $object->public ) || empty( $object->show_ui ) ) {
				unset( $types[ $name ] );
			}
		}
		return $types;
	}

	public static function is_valid_source_post_type( $post_type ) {
		$post_type = sanitize_key( (string) $post_type );
		$available = self::get_available_post_types();
		return $post_type && isset( $available[ $post_type ] );
	}

	public static function validate_settings( $settings ) {
		if ( ! is_array( $settings ) ) { return new WP_Error( 'mtal_invalid_settings', 'ساختار تنظیمات منبع سوئیت‌ها معتبر نیست.' ); }
		$mode = isset( $settings['mode'] ) ? sanitize_key( $settings['mode'] ) : '';
		$type = isset( $settings['source_post_type'] ) ? sanitize_key( $settings['source_post_type'] ) : '';
		if ( 'native' === $mode ) {
			if ( '' !== $type ) { return new WP_Error( 'mtal_native_source_mismatch', 'در حالت مستقل MTAL نباید نوع نوشته منبع خارجی تعیین شود.' ); }
			return true;
		}
		if ( 'external' !== $mode ) { return new WP_Error( 'mtal_invalid_source_mode', 'حالت منبع سوئیت‌ها معتبر نیست.' ); }
		if ( ! self::is_valid_source_post_type( $type ) ) { return new WP_Error( 'mtal_invalid_source_post_type', 'نوع نوشته انتخاب‌شده وجود ندارد یا برای منبع محتوایی MTAL معتبر نیست.' ); }
		return true;
	}

	public static function save_settings( $settings, $nonce, $allow_reconfiguration = false ) {
		if ( ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'mtal_forbidden', 'شما اجازه تغییر تنظیمات منبع سوئیت‌ها را ندارید.' ); }
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) { return new WP_Error( 'mtal_invalid_nonce', 'اعتبار امنیتی درخواست منقضی یا نامعتبر است.' ); }
		$valid = self::validate_settings( $settings );
		if ( is_wp_error( $valid ) ) { return $valid; }

		$current = self::get_settings();
		$new_mode = sanitize_key( $settings['mode'] );
		$new_type = isset( $settings['source_post_type'] ) ? sanitize_key( $settings['source_post_type'] ) : '';
		$changed = self::is_configured() && ( $current['mode'] !== $new_mode || self::get_source_post_type() !== $new_type );
		if ( $changed && ! $allow_reconfiguration ) {
			return new WP_Error( 'mtal_reconfiguration_confirmation_required', 'تغییر منبع سوئیت‌های موجود نیازمند تأیید صریح و بررسی ارتباطات فعلی است.' );
		}

		$option = array(
			'schema_version' => self::SCHEMA_VERSION,
			'mode' => $new_mode,
			'source_post_type' => $new_type,
			'setup_completed' => true,
			'updated_at' => current_time( 'mysql', true ),
		);
		if ( $current['mode'] !== $new_mode ) {
			update_option( '_mtal_suite_rewrite_flush_pending', 1, false );
		}
		update_option( self::OPTION_KEY, $option, false );
		self::$legacy_settings = $option;
		return true;
	}

	public static function get_migration_source_post_types() {
		if ( ! self::is_configured() || 'external' !== self::get_mode() ) { return array(); }
		$type = self::get_source_post_type();
		return $type && post_type_exists( $type ) ? array( $type ) : array();
	}

	public static function get_setup_status() {
		$settings = self::get_settings();
		if ( empty( $settings['setup_completed'] ) ) {
			return array( 'status' => 'incomplete', 'mode' => '', 'message' => 'منبع محتوایی سوئیت‌ها هنوز انتخاب نشده است.', 'settings' => $settings );
		}
		if ( 'native' === $settings['mode'] ) {
			return array( 'status' => 'configured', 'mode' => 'native', 'message' => 'سوئیت‌ها به‌صورت مستقل توسط MTAL مدیریت می‌شوند.', 'settings' => $settings );
		}
		$type = sanitize_key( (string) $settings['source_post_type'] );
		if ( 'external' !== $settings['mode'] || ! post_type_exists( $type ) ) {
			return array( 'status' => 'needs_attention', 'mode' => 'external', 'message' => 'نوع نوشته منبع انتخاب‌شده حذف یا غیرفعال شده است؛ ارتباط‌ها و داده‌های MTAL حفظ شده‌اند.', 'settings' => $settings );
		}
		if ( ! self::is_valid_source_post_type( $type ) ) {
			return array( 'status' => 'needs_attention', 'mode' => 'external', 'message' => 'نوع نوشته منبع دیگر شرایط لازم برای استفاده عمومی را ندارد.', 'settings' => $settings );
		}
		return array( 'status' => 'configured', 'mode' => 'external', 'message' => 'منبع محتوایی سوئیت‌ها معتبر و در دسترس است.', 'settings' => $settings );
	}
}

MTAL_Suite_Source_Settings::init();
