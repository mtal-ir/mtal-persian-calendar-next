<?php
/**
 * Internal data model for MTAL suites.
 *
 * A MTAL suite is an independent plugin entity. Its source WordPress post
 * supplies fallback content only; it is not the suite's identity.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_Suite_Registry {

	const POST_TYPE = 'mtal_suite';
	const CONTENT_CAPABILITY = 'manage_mtal_suite_content';
	const REWRITE_VERSION = '1';

	const META_SOURCE_POST_TYPE = '_mtal_suite_source_post_type';
	const META_SOURCE_POST_ID   = '_mtal_suite_source_post_id';
	const META_TITLE_OVERRIDE  = '_mtal_suite_title_override';
	const META_IMAGE_OVERRIDE  = '_mtal_suite_image_override_id';
	const META_HIDDEN          = '_mtal_suite_hidden';
	const META_MANAGER_IDS     = '_mtal_suite_manager_ids';

	/**
	 * Register suite rewrite rules once on activation.
	 * The uninstall preference is created disabled and never overwrites an existing choice.
	 */
	public static function activate() {
		add_option( 'mtal_delete_tables_on_uninstall', 'no', '', false );
		self::register_post_type();
		flush_rewrite_rules( false );
		update_option( '_mtal_suite_rewrite_version', self::REWRITE_VERSION, false );
	}

	/**
	 * Register the internal suite entity.
	 *
	 * The post type intentionally has no public URL or built-in admin screen.
	 * A dedicated management interface can be added without exposing these
	 * records as ordinary website content.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'grant_native_content_capability' ), 0 );
		add_action( 'init', array( __CLASS__, 'register_post_type' ), 5 );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite_rules' ), 99 );
		add_action( 'admin_init', array( __CLASS__, 'migrate_legacy_calendar_data' ), 20 );
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'migrate_native_content_meta' ), 20, 3 );
	}

	/**
	 * Grant native suite content editing to site administrators through a
	 * dedicated capability, independent of manage_options filters used by
	 * hosting/security integrations.
	 */
	public static function grant_native_content_capability() {
		if (
			! class_exists( 'MTAL_Suite_Source_Settings' ) ||
			'native' !== MTAL_Suite_Source_Settings::get_mode()
		) {
			return;
		}

		$administrator = get_role( 'administrator' );
		if ( ! $administrator ) {
			return;
		}

		// Keep the menu gate separate from WordPress's per-post-type capabilities.
		$administrator->add_cap( self::CONTENT_CAPABILITY );

		foreach ( self::get_native_content_capabilities() as $capability ) {
			$administrator->add_cap( $capability );
		}
	}

	/**
	 * Primitive capabilities used by the native MTAL suite post type.
	 *
	 * These are granted only to site administrators in Native mode. The
	 * dedicated CONTENT_CAPABILITY remains the menu/feature gate.
	 *
	 * @return string[]
	 */
	private static function get_native_content_capabilities() {
		return array(
			'edit_mtal_suite',
			'read_mtal_suite',
			'delete_mtal_suite',
			'edit_mtal_suites',
			'edit_others_mtal_suites',
			'publish_mtal_suites',
			'read_private_mtal_suites',
			'delete_mtal_suites',
			'delete_private_mtal_suites',
			'delete_published_mtal_suites',
			'delete_others_mtal_suites',
			'edit_private_mtal_suites',
			'edit_published_mtal_suites',
		);
	}

	public static function register_post_type() {
		if ( post_type_exists( self::POST_TYPE ) ) {
			return;
		}

		$native_mode = class_exists( 'MTAL_Suite_Source_Settings' )
			&& 'native' === MTAL_Suite_Source_Settings::get_mode();

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'                  => 'سوئیت‌های MTAL',
					'singular_name'         => 'سوئیت MTAL',
					'menu_name'             => 'محتوای سوئیت‌ها',
					'name_admin_bar'        => 'سوئیت MTAL',
					'add_new'               => 'افزودن',
					'add_new_item'          => 'افزودن سوئیت جدید',
					'new_item'              => 'سوئیت جدید',
					'edit_item'             => 'ویرایش محتوای سوئیت',
					'view_item'             => 'مشاهده سوئیت',
					'all_items'             => 'همه سوئیت‌ها',
				'search_items'           => 'جست‌وجوی سوئیت‌ها',
				'not_found'              => 'سوئیتی پیدا نشد.',
				'not_found_in_trash'     => 'سوئیتی در زباله‌دان نیست.',
				'featured_image'         => 'تصویر شاخص سوئیت',
				'set_featured_image'     => 'انتخاب تصویر شاخص',
				'remove_featured_image'  => 'حذف تصویر شاخص',
				'use_featured_image'     => 'استفاده به‌عنوان تصویر شاخص',
				'archives'               => 'بایگانی سوئیت‌ها',
				'insert_into_item'       => 'افزودن به سوئیت',
				'uploaded_to_this_item'  => 'بارگذاری‌شده برای این سوئیت',
				'filter_items_list'      => 'فیلتر فهرست سوئیت‌ها',
				'items_list_navigation'  => 'پیمایش فهرست سوئیت‌ها',
				'items_list'             => 'فهرست سوئیت‌ها',
				'parent_item_colon'      => 'سوئیت مادر:',
				'update_item'            => 'به‌روزرسانی سوئیت',
				'view_items'             => 'مشاهده سوئیت‌ها',
				'attributes'             => 'ویژگی‌های سوئیت',
				'item_published'         => 'سوئیت منتشر شد.',
				'item_updated'           => 'سوئیت به‌روزرسانی شد.',
				'item_reverted_to_draft' => 'سوئیت به پیش‌نویس برگشت.',
				'item_scheduled'         => 'انتشار سوئیت زمان‌بندی شد.',
				'item_published_privately' => 'سوئیت به‌صورت خصوصی منتشر شد.',
			),
				'public'              => $native_mode,
				'publicly_queryable'  => $native_mode,
				'exclude_from_search' => ! $native_mode,
				'show_ui'             => $native_mode,
				'show_in_menu'        => false,
				'show_in_rest'        => $native_mode,
				'query_var'           => $native_mode,
				'rewrite'             => $native_mode ? array( 'slug' => 'mtal-suite', 'with_front' => false ) : false,
				'has_archive'         => false,
				'can_export'          => false,
				'delete_with_user'    => false,
				'supports'            => $native_mode ? array( 'title', 'editor', 'thumbnail', 'custom-fields' ) : array( 'title' ),
				// Use a dedicated capability namespace so WordPress can map
				// edit_post/read_post meta capabilities to the correct primitives.
				'capability_type'     => array( 'mtal_suite', 'mtal_suites' ),
				'map_meta_cap'        => true,
			)
		);

	}

	/**
	 * Move legacy native-mode content overrides into the canonical post fields.
	 *
	 * Older suite-management forms stored title/image overrides even though
	 * native suites now have their own title and featured-image fields. Migrate
	 * the image only when no featured image exists, then remove the override so
	 * future edits in WordPress/Elementor remain authoritative.
	 */
	public static function migrate_native_content_meta( $post_id, $post, $update ) {
		if (
			! ( $post instanceof WP_Post ) ||
			self::POST_TYPE !== $post->post_type ||
			wp_is_post_revision( $post_id ) ||
			wp_is_post_autosave( $post_id ) ||
			! current_user_can( self::CONTENT_CAPABILITY ) ||
			! class_exists( 'MTAL_Suite_Source_Settings' ) ||
			'native' !== MTAL_Suite_Source_Settings::get_mode()
		) {
			return;
		}

		$image_override_id = absint( get_post_meta( $post_id, self::META_IMAGE_OVERRIDE, true ) );
		if (
			$image_override_id &&
			! has_post_thumbnail( $post_id ) &&
			wp_attachment_is_image( $image_override_id )
		) {
			set_post_thumbnail( $post_id, $image_override_id );
		}
		delete_post_meta( $post_id, self::META_IMAGE_OVERRIDE );
		delete_post_meta( $post_id, self::META_TITLE_OVERRIDE );
	}

	/** Flush rewrites after all registered post types have completed init. */
	public static function maybe_flush_rewrite_rules() {
		$stored_version = (string) get_option( '_mtal_suite_rewrite_version', '' );
		$flush_pending = get_option( '_mtal_suite_rewrite_flush_pending' );
		if ( $flush_pending || self::REWRITE_VERSION !== $stored_version ) {
			flush_rewrite_rules( false );
			update_option( '_mtal_suite_rewrite_version', self::REWRITE_VERSION, false );
			delete_option( '_mtal_suite_rewrite_flush_pending' );
		}
	}

	/** Determine whether an independent suite is hidden from management and booking entry points. */
	public static function is_hidden( $suite_id ) {
		return '1' === (string) get_post_meta( absint( $suite_id ), self::META_HIDDEN, true );
	}

	/**
	 * Find the first existing independent suite without a valid source post.
	 * Hidden suites are intentionally included so hiding cannot bypass the
	 * one-unlinked-suite limit.
	 *
	 * @return int Suite ID, or 0 when none exists.
	 */
	public static function get_unlinked_suite_id() {
		if ( class_exists( 'MTAL_Suite_Source_Settings' ) && 'native' === MTAL_Suite_Source_Settings::get_mode() ) {
			return 0;
		}

		$offset = 0;
		$batch_size = 200;
		$statuses = array( 'publish', 'private', 'draft', 'pending', 'future' );

		do {
			$query = new WP_Query(
				array(
					'post_type'              => self::POST_TYPE,
					'post_status'            => $statuses,
					'posts_per_page'         => $batch_size,
					'offset'                 => $offset,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			foreach ( $query->posts as $suite_id ) {
				if ( ! self::get_source_post( $suite_id ) ) {
					return absint( $suite_id );
				}
			}

			$found = count( $query->posts );
			$offset += $found;
		} while ( $found === $batch_size );

		return 0;
	}

	/** Hiding is an independent visibility setting and does not depend on source linkage. */
	public static function can_hide( $suite_id ) {
		return self::is_suite( $suite_id );
	}

	/**
	 * Check whether an ID belongs to an MTAL suite entity.
	 */
	public static function is_suite( $suite_id ) {
		$suite = get_post( absint( $suite_id ) );
		return $suite && self::POST_TYPE === $suite->post_type;
	}


	/**
	 * Return the accommodation-manager user IDs assigned to one suite.
	 *
	 * @return int[]
	 */
	public static function get_manager_ids( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! self::is_suite( $suite_id ) ) {
			return array();
		}

		$raw_ids = get_post_meta( $suite_id, self::META_MANAGER_IDS, true );
		if ( ! is_array( $raw_ids ) ) {
			return array();
		}

		$manager_role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		$manager_ids = array();
		foreach ( $raw_ids as $raw_id ) {
			$user_id = absint( $raw_id );
			$user = $user_id ? get_userdata( $user_id ) : false;
			if ( $user && in_array( $manager_role, (array) $user->roles, true ) ) {
				$manager_ids[] = $user_id;
			}
		}

		return array_values( array_unique( $manager_ids ) );
	}

	/**
	 * Return all suites assigned to one accommodation manager.
	 *
	 * @param int $user_id User ID. Defaults to the current user.
	 * @return int[]
	 */
	public static function get_assigned_suite_ids( $user_id = 0 ) {
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! $user_id ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array(
					array(
						'key'     => self::META_MANAGER_IDS,
						'value'   => 'i:' . $user_id . ';',
					'compare' => 'LIKE',
					),
				),
			)
		);

		$assigned_ids = array();
		foreach ( $query->posts as $suite_id ) {
			if ( in_array( $user_id, self::get_manager_ids( $suite_id ), true ) ) {
				$assigned_ids[] = absint( $suite_id );
			}
		}
		return $assigned_ids;
	}

	/**
	 * Save a suite's manager assignments after validating every selected user.
	 *
	 * @param int   $suite_id Suite ID.
	 * @param array $user_ids Submitted user IDs.
	 * @return bool
	 */
	public static function set_manager_ids( $suite_id, $user_ids ) {
		$suite_id = absint( $suite_id );
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || ! self::is_suite( $suite_id ) || ! is_array( $user_ids ) ) {
			return false;
		}

		$manager_role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		$manager_ids = array();
		foreach ( $user_ids as $raw_id ) {
			if ( ! is_scalar( $raw_id ) ) {
				continue;
			}
			$user_id = absint( $raw_id );
			$user = $user_id ? get_userdata( $user_id ) : false;
			if ( $user && in_array( $manager_role, (array) $user->roles, true ) ) {
				$manager_ids[] = $user_id;
			}
		}

		$manager_ids = array_values( array_unique( $manager_ids ) );
		if ( empty( $manager_ids ) ) {
			delete_post_meta( $suite_id, self::META_MANAGER_IDS );
		} else {
			update_post_meta( $suite_id, self::META_MANAGER_IDS, $manager_ids );
		}
		return true;
	}

	/**
	 * Check whether the current user is an administrator or an assigned
	 * accommodation manager for this suite.
	 */
	public static function current_user_can_manage_suite( $suite_id ) {
		$suite_id = absint( $suite_id );
		if ( ! self::is_suite( $suite_id ) ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$user_id = get_current_user_id();
		$user = $user_id ? get_userdata( $user_id ) : false;
		$manager_role = class_exists( 'MTAL_Accommodation_Manager_Role' )
			? MTAL_Accommodation_Manager_Role::ROLE
			: 'mtal_accommodation_manager';
		return $user
			&& in_array( $manager_role, (array) $user->roles, true )
			&& in_array( $user_id, self::get_manager_ids( $suite_id ), true );
	}

	/**
	 * Calendar settings stored on legacy display posts before the independent
	 * suite model was introduced.
	 */
	private static function get_legacy_calendar_meta_keys() {
		return array(
			'_mtal_blocked_dates',
			'_mtal_holiday_dates',
			'_mtal_manual_prices',
			'_mtal_regular_price',
			'_mtal_weekend_price',
			'_mtal_base_capacity',
			'_mtal_extra_guest_price',
		);
	}

	/**
	 * Find the MTAL suite linked to one display post.
	 */
	public static function get_suite_by_source( $source_post_id, $source_post_type = '' ) {
		$source_post_id = absint( $source_post_id );
		$source_post = $source_post_id ? get_post( $source_post_id ) : null;
		if ( ! $source_post ) {
			return 0;
		}

		$source_post_type = $source_post_type ? sanitize_key( $source_post_type ) : $source_post->post_type;
		if ( $source_post_type !== $source_post->post_type || self::POST_TYPE === $source_post_type ) {
			return 0;
		}

		// Avoid meta_query here: direct metadata reads are more reliable on
		// installations where WP_Query's meta EXISTS/AND clauses miss records.
		$offset = 0;
		$batch_size = 200;
		do {
			$query = new WP_Query(
				array(
					'post_type'              => self::POST_TYPE,
					'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page'         => $batch_size,
					'offset'                 => $offset,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			foreach ( $query->posts as $suite_id ) {
				$linked_type = (string) get_post_meta( $suite_id, self::META_SOURCE_POST_TYPE, true );
				$linked_id = absint( get_post_meta( $suite_id, self::META_SOURCE_POST_ID, true ) );
				if ( $source_post_type === $linked_type && $source_post_id === $linked_id ) {
					return absint( $suite_id );
				}
			}

			$found = count( $query->posts );
			$offset += $found;
		} while ( $found === $batch_size );

		return 0;
	}

	/**
	 * Copy legacy settings without overwriting values already on the MTAL suite.
	 */
	public static function migrate_calendar_settings( $source_post_id, $suite_id ) {
		$source_post_id = absint( $source_post_id );
		$suite_id = absint( $suite_id );
		if ( ! $source_post_id || ! self::is_suite( $suite_id ) ) {
			return false;
		}

		foreach ( self::get_legacy_calendar_meta_keys() as $meta_key ) {
			if ( metadata_exists( 'post', $suite_id, $meta_key ) ) {
				continue;
			}
			if ( metadata_exists( 'post', $source_post_id, $meta_key ) ) {
				update_post_meta( $suite_id, $meta_key, get_post_meta( $source_post_id, $meta_key, true ) );
			}
		}
		update_post_meta( $suite_id, '_mtal_calendar_settings_migrated_from', $source_post_id );
		return true;
	}

	/**
	 * Return the linked suite, creating it only when no relationship exists.
	 */
	public static function get_or_create_for_source( $source_post_id ) {
		$source_post_id = absint( $source_post_id );
		$source_post = $source_post_id ? get_post( $source_post_id ) : null;
		if ( ! $source_post || self::POST_TYPE === $source_post->post_type || in_array( $source_post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return 0;
		}

		$suite_id = self::get_suite_by_source( $source_post_id, $source_post->post_type );
		if ( ! $suite_id ) {
			$suite_id = wp_insert_post(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'publish' === $source_post->post_status ? 'publish' : 'draft',
					'post_title'  => wp_strip_all_tags( get_the_title( $source_post ) ),
				),
				true
			);
			if ( is_wp_error( $suite_id ) || ! $suite_id ) {
				return 0;
			}
			update_post_meta( $suite_id, self::META_SOURCE_POST_TYPE, $source_post->post_type );
			update_post_meta( $suite_id, self::META_SOURCE_POST_ID, $source_post_id );
		}

		self::migrate_calendar_settings( $source_post_id, $suite_id );
		return absint( $suite_id );
	}

	/**
	 * Migrate existing posts with MTAL calendar metadata in small admin batches.
	 * Legacy values remain on source posts; existing MTAL values take precedence.
	 */
	public static function migrate_legacy_calendar_data() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$option_key = '_mtal_suite_calendar_migration_v3';
		$state = get_option( $option_key, array() );
		if ( ! empty( $state['complete'] ) ) {
			return;
		}

		$source_post_types = class_exists( 'MTAL_Suite_Source_Settings' )
			? MTAL_Suite_Source_Settings::get_migration_source_post_types()
			: array();
		if ( empty( $source_post_types ) ) {
			return;
		}

		$batch_size = 50;
		$offset = isset( $state['offset'] ) ? absint( $state['offset'] ) : 0;
		$processed = isset( $state['processed'] ) ? absint( $state['processed'] ) : 0;
		$query = new WP_Query(
			array(
				'post_type'              => array_values( $source_post_types ),
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page'         => $batch_size,
				'offset'                 => $offset,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$matched = 0;
		$meta_keys = self::get_legacy_calendar_meta_keys();
		foreach ( $query->posts as $source_post_id ) {
			$has_calendar_data = false;
			foreach ( $meta_keys as $meta_key ) {
				if ( metadata_exists( 'post', $source_post_id, $meta_key ) ) {
					$has_calendar_data = true;
					break;
				}
			}
			if ( ! $has_calendar_data ) {
				continue;
			}

			$matched++;
			if ( self::get_or_create_for_source( $source_post_id ) ) {
				$processed++;
			}
		}

		$scanned = $offset + count( $query->posts );
		if ( count( $query->posts ) < $batch_size ) {
			update_option(
				$option_key,
				array(
					'complete'     => true,
					'processed'    => $processed,
					'scanned'      => $scanned,
				'completed_at' => current_time( 'mysql', true ),
				),
				false
			);
		} else {
			update_option(
				$option_key,
				array(
					'complete'  => false,
					'offset'    => $scanned,
					'processed' => $processed,
				'scanned'   => $scanned,
				),
				false
			);
		}
	}

	/**
	 * Resolve the optional source post connected to a suite.
	 *
	 * The source post type is stored per suite, so installations are not tied
	 * to a hard-coded host post type such as "suites".
	 *
	 * @return WP_Post|null
	 */
	public static function get_source_post( $suite_id ) {
		if ( ! self::is_suite( $suite_id ) ) {
			return null;
		}

		$source_post_type = sanitize_key(
			(string) get_post_meta( absint( $suite_id ), self::META_SOURCE_POST_TYPE, true )
		);
		$source_post_id = absint(
			get_post_meta( absint( $suite_id ), self::META_SOURCE_POST_ID, true )
		);

		if (
			! $source_post_type ||
			self::POST_TYPE === $source_post_type ||
			! post_type_exists( $source_post_type ) ||
			! $source_post_id
		) {
			return null;
		}

		$source_post = get_post( $source_post_id );
		if (
			! $source_post ||
			$source_post_type !== $source_post->post_type ||
			in_array( $source_post->post_status, array( 'trash', 'auto-draft' ), true )
		) {
			return null;
		}

		return $source_post;
	}

	/**
	 * Return the effective title and image for a suite.
	 *
	 * Explicit overrides take precedence. Empty overrides fall back to the
	 * connected source post, and finally to the internal suite record.
	 *
	 * @return array|false
	 */
	public static function get_display_data( $suite_id ) {
		$suite_id = absint( $suite_id );
		$suite    = get_post( $suite_id );

		if ( ! $suite || self::POST_TYPE !== $suite->post_type ) {
			return false;
		}

		$source_post = self::get_source_post( $suite_id );
		$title_override = trim(
			(string) get_post_meta( $suite_id, self::META_TITLE_OVERRIDE, true )
		);
		$image_override_id = absint(
			get_post_meta( $suite_id, self::META_IMAGE_OVERRIDE, true )
		);

		$title = $title_override;
		$title_source = 'override';
		if ( '' === $title && $source_post ) {
			$title = get_the_title( $source_post );
			$title_source = 'source';
		}
		if ( '' === $title ) {
			$title = get_the_title( $suite_id );
			$title_source = 'suite';
		}

		$image_id = 0;
		$image_source = 'none';
		if ( $image_override_id && wp_attachment_is_image( $image_override_id ) ) {
			$image_id = $image_override_id;
			$image_source = 'override';
		} elseif ( $source_post ) {
			$source_image_id = get_post_thumbnail_id( $source_post->ID );
			if ( $source_image_id ) {
				$image_id = absint( $source_image_id );
				$image_source = 'source';
			}
		} else {
			// Independent MTAL suites own their featured image directly.
			$suite_image_id = get_post_thumbnail_id( $suite_id );
			if ( $suite_image_id ) {
				$image_id = absint( $suite_image_id );
				$image_source = 'suite';
			}
		}

		return array(
			'suiteId'        => $suite_id,
			'sourcePostType' => $source_post ? $source_post->post_type : '',
			'sourcePostId'   => $source_post ? absint( $source_post->ID ) : 0,
			'title'          => $title,
			'titleSource'    => $title_source,
			'imageId'        => $image_id,
			'imageUrl'       => $image_id ? wp_get_attachment_image_url( $image_id, 'full' ) : '',
			'imageSource'    => $image_source,
		);
	}
}
