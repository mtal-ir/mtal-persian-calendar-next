<?php
/**
 * Central menu and responsive shell for the MTAL WooCommerce account area.
 *
 * Existing WooCommerce endpoints remain responsible for their own rendering
 * and authorization. This class only provides navigation and presentation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_My_Account_Panel {

	/**
	 * Register account-menu normalization and the account presentation shell.
	 */
	public static function init() {
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'normalize_account_menu' ), 999 );
		add_filter( 'get_avatar_data', array( __CLASS__, 'filter_wordpress_avatar_data' ), 20, 2 );
		add_action( 'wp', array( __CLASS__, 'replace_account_navigation' ), 20 );
		add_filter( 'woocommerce_locate_template', array( __CLASS__, 'locate_account_dashboard_template' ), 10, 3 );
		add_filter( 'woocommerce_locate_template', array( __CLASS__, 'locate_account_address_template' ), 10, 3 );
		add_filter( 'woocommerce_locate_template', array( __CLASS__, 'locate_account_address_form_template' ), 10, 3 );
		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'filter_account_billing_address_fields' ), 999, 2 );
		add_filter( 'woocommerce_my_account_edit_address_title', array( __CLASS__, 'filter_account_address_title' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 30 );
		add_action( 'admin_post_mtal_update_profile_avatar', array( __CLASS__, 'handle_profile_avatar_upload' ) );
	}

	/**
	 * Use a minimal dashboard template so WooCommerce's default welcome text
	 * does not appear alongside the MTAL dashboard greeting.
	 *
	 * @param string $template      Located template path.
	 * @param string $template_name Requested template name.
	 * @param string $template_path Template path.
	 * @return string
	 */
	public static function locate_account_dashboard_template( $template, $template_name, $template_path ) {
		if (
			'myaccount/dashboard.php' === $template_name
			&& function_exists( 'is_account_page' )
			&& is_account_page()
			&& is_user_logged_in()
		) {
			$custom_template = MTAL_PC_PATH . 'templates/myaccount/dashboard.php';
			if ( file_exists( $custom_template ) ) {
				return $custom_template;
			}
		}

		return $template;
	}


	/**
	 * Replace WooCommerce's address overview with the single MTAL customer address form.
	 *
	 * @param string $template      Located template path.
	 * @param string $template_name Requested template name.
	 * @param string $template_path Template path.
	 * @return string
	 */
	public static function locate_account_address_template( $template, $template_name, $template_path ) {
		if (
			'myaccount/my-address.php' === $template_name
			&& function_exists( 'is_account_page' )
			&& is_account_page()
			&& function_exists( 'is_wc_endpoint_url' )
			&& is_wc_endpoint_url( 'edit-address' )
			&& is_user_logged_in()
		) {
			$custom_template = MTAL_PC_PATH . 'templates/myaccount/my-address.php';
			if ( file_exists( $custom_template ) ) {
				return $custom_template;
			}
		}

		return $template;
	}


	/**
	 * Keep the standard WooCommerce address form while directing its POST to the
	 * billing endpoint, where WooCommerce can identify the address type reliably.
	 *
	 * @param string $template      Located template path.
	 * @param string $template_name Requested template name.
	 * @param string $template_path Template path.
	 * @return string
	 */
	public static function locate_account_address_form_template( $template, $template_name, $template_path ) {
		if (
			'myaccount/form-edit-address.php' === $template_name
			&& function_exists( 'is_account_page' )
			&& is_account_page()
			&& function_exists( 'is_wc_endpoint_url' )
			&& is_wc_endpoint_url( 'edit-address' )
			&& is_user_logged_in()
		) {
			$custom_template = MTAL_PC_PATH . 'templates/myaccount/form-edit-address.php';
			if ( file_exists( $custom_template ) ) {
				return $custom_template;
			}
		}

		return $template;
	}

	/**
	 * Limit the account address form to one optional billing address.
	 *
	 * This filter is deliberately scoped to the edit-address account endpoint;
	 * checkout and other WooCommerce address forms retain their normal fields.
	 *
	 * @param array  $fields Billing fields.
	 * @param string $country Current address country.
	 * @return array
	 */
	public static function filter_account_billing_address_fields( $fields, $country ) {
		if (
			! function_exists( 'is_account_page' )
			|| ! is_account_page()
			|| ! function_exists( 'is_wc_endpoint_url' )
			|| ! is_wc_endpoint_url( 'edit-address' )
			|| ! is_array( $fields )
		) {
			return $fields;
		}

		$allowed_fields = array(
			'billing_country',
			'billing_address_1',
			'billing_address_2',
			'billing_city',
			'billing_state',
			'billing_postcode',
		);

		foreach ( array_keys( $fields ) as $key ) {
			if ( ! in_array( $key, $allowed_fields, true ) ) {
				unset( $fields[ $key ] );
			}
		}

		$field_labels = array(
			'billing_country'   => 'کشور',
			'billing_address_1' => 'نشانی',
			'billing_address_2' => 'نشانی تکمیلی',
			'billing_city'      => 'شهر',
			'billing_state'     => 'استان',
			'billing_postcode'  => 'کد پستی',
		);

		if ( ! isset( $fields['billing_address_2'] ) ) {
			$fields['billing_address_2'] = array(
				'type'         => 'text',
				'label'        => $field_labels['billing_address_2'],
				'placeholder'  => 'اطلاعات تکمیلی نشانی (اختیاری)',
				'required'     => false,
				'class'        => array( 'form-row-wide', 'address-field' ),
				'autocomplete' => 'section-billing billing address-line2',
				'priority'     => 60,
			);
		}

		foreach ( $fields as $key => $field ) {
			// Preserve WooCommerce's configured required/optional state and validation messages.
			if ( isset( $field_labels[ $key ] ) ) {
				$fields[ $key ]['label'] = $field_labels[ $key ];
			}
		}

		if ( isset( $fields['billing_address_1'] ) ) {
			$fields['billing_address_1']['placeholder'] = 'خیابان، کوچه، پلاک و واحد';
		}

		return $fields;
	}



	/**
	 * Use an MTAL label for the single customer address form.
	 *
	 * @param string $title       Default address title.
	 * @param string $load_address Address type.
	 * @return string
	 */
	public static function filter_account_address_title( $title, $load_address ) {
		if (
			'billing' === $load_address
			&& function_exists( 'is_account_page' )
			&& is_account_page()
			&& function_exists( 'is_wc_endpoint_url' )
			&& is_wc_endpoint_url( 'edit-address' )
		) {
			return 'اطلاعات نشانی';
		}

		return $title;
	}

	/**
	 * Replace the default WooCommerce navigation only on the account page.
	 */
	public static function replace_account_navigation() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || ! is_user_logged_in() ) {
			return;
		}

		// The MTAL account has one optional billing address, not separate billing and shipping forms.
		// WooCommerce passes an empty endpoint value for /edit-address/, which would otherwise
		// create address fields with an "_" prefix and bypass the billing-field whitelist.
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'edit-address' ) ) {
			remove_action( 'woocommerce_account_edit-address_endpoint', 'woocommerce_account_edit_address', 10 );
			add_action( 'woocommerce_account_edit-address_endpoint', array( __CLASS__, 'render_account_edit_address_endpoint' ), 10, 1 );
		}

		remove_action( 'woocommerce_account_navigation', 'woocommerce_account_navigation' );
		remove_action( 'woocommerce_account_dashboard', 'woocommerce_account_dashboard' );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'render_dashboard' ), 5 );
		add_action( 'woocommerce_account_navigation', array( __CLASS__, 'render_account_shell_navigation' ), 10 );
		add_action( 'woocommerce_account_content', array( __CLASS__, 'render_content_open' ), 1 );
		add_action( 'woocommerce_account_content', array( __CLASS__, 'render_content_close' ), 9999 );
	}

	/**
	 * Render the single MTAL account address form as a billing address.
	 *
	 * The core endpoint callback passes an empty type for /edit-address/.
	 * Always normalize this account-only endpoint to billing so WooCommerce
	 * builds billing_* field names and its standard save handler stores them
	 * under the matching billing user-meta keys.
	 *
	 * @param string $type Requested address type from the endpoint.
	 */
	public static function render_account_edit_address_endpoint( $type ) {
		if ( class_exists( 'WC_Shortcode_My_Account' ) ) {
			WC_Shortcode_My_Account::edit_address( 'billing' );
		}
	}

	/**
	 * Load the shell assets only on the WooCommerce account page.
	 */
	public static function enqueue_assets() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || ! is_user_logged_in() ) {
			return;
		}

		$css_path = MTAL_PC_PATH . 'assets/css/mtal-my-account-panel.css';
		$js_path  = MTAL_PC_PATH . 'assets/js/mtal-my-account-panel.js';

		wp_enqueue_style(
			'mtal-my-account-panel',
			MTAL_PC_URL . 'assets/css/mtal-my-account-panel.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : MTAL_PC_VERSION
		);

		wp_enqueue_script(
			'mtal-my-account-panel',
			MTAL_PC_URL . 'assets/js/mtal-my-account-panel.js',
			array( 'mtal-persian-calendar-engine' ),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : MTAL_PC_VERSION,
			true
		);
	}

	/**
	 * Check whether the current account has the accommodation-manager role.
	 *
	 * @return bool
	 */
	private static function is_accommodation_manager() {
		if ( class_exists( 'MTAL_Accommodation_Manager_Role' ) ) {
			return MTAL_Accommodation_Manager_Role::is_role_user();
		}

		$user = wp_get_current_user();
		return $user && $user->exists() && in_array( 'mtal_accommodation_manager', (array) $user->roles, true );
	}

	/**
	 * Normalize known MTAL/WooCommerce items without discarding other plugins'
	 * account endpoints.
	 *
	 * @param array $items Current WooCommerce account menu items.
	 * @return array
	 */
	public static function normalize_account_menu( $items ) {
		if ( ! is_user_logged_in() || ! is_array( $items ) ) {
			return $items;
		}

		unset( $items['downloads'] );

		$is_site_admin = current_user_can( 'manage_options' );
		$is_manager    = self::is_accommodation_manager();


		if ( class_exists( 'MTAL_Customer_Account_Bookings' ) ) {
			$items['mtal-customer-bookings'] = isset( $items['mtal-customer-bookings'] ) ? $items['mtal-customer-bookings'] : 'رزروها';
		}

		if ( class_exists( 'MTAL_Suite_Reviews' ) ) {
			$items['mtal-customer-reviews'] = isset( $items['mtal-customer-reviews'] ) ? $items['mtal-customer-reviews'] : 'نظرات من';
		}

		if ( class_exists( 'MTAL_My_Account_Bookings' ) && ( MTAL_My_Account_Bookings::can_manage_bookings() || $is_manager ) ) {
			$items['mtal-bookings'] = isset( $items['mtal-bookings'] ) ? $items['mtal-bookings'] : 'مدیریت رزروها';
		} else {
			unset( $items['mtal-bookings'] );
		}

		if ( class_exists( 'MTAL_Manual_Booking_Repository' ) && class_exists( 'MTAL_My_Account_Bookings' ) && ( MTAL_My_Account_Bookings::can_manage_bookings() || $is_manager ) ) {
			$items['mtal-manual-bookings'] = isset( $items['mtal-manual-bookings'] ) ? $items['mtal-manual-bookings'] : 'رزرو دستی و سوابق';
		} else {
			unset( $items['mtal-manual-bookings'] );
		}

		if (
			class_exists( 'MTAL_My_Account_Suites' )
			&& class_exists( 'MTAL_My_Account_Bookings' )
			&& ( MTAL_My_Account_Bookings::can_manage_bookings() || $is_manager )
		) {
			$items['mtal-suites'] = isset( $items['mtal-suites'] ) ? $items['mtal-suites'] : 'مدیریت سوئیت‌ها';
		} else {
			unset( $items['mtal-suites'] );
		}

		$can_manage_reviews = $is_site_admin || $is_manager;
		if ( $can_manage_reviews && class_exists( 'MTAL_Suite_Review_Management' ) ) {
			$items['mtal-suite-review-management'] = isset( $items['mtal-suite-review-management'] ) ? $items['mtal-suite-review-management'] : 'مدیریت نظرات';
		} else {
			unset( $items['mtal-suite-review-management'] );
		}

		$preferred_order = array(
			'dashboard',
			'orders',
			'mtal-customer-bookings',
			'mtal-customer-reviews',
			'mtal-bookings',
			'mtal-manual-bookings',
			'mtal-suites',
			'mtal-suite-review-management',
			'edit-address',
			'edit-account',
		);

		$ordered = array();
		foreach ( $preferred_order as $key ) {
			if ( isset( $items[ $key ] ) ) {
				$ordered[ $key ] = $items[ $key ];
				unset( $items[ $key ] );
			}
		}

		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );

		foreach ( $items as $key => $label ) {
			$ordered[ $key ] = $label;
		}

		if ( null !== $logout ) {
			$ordered['customer-logout'] = $logout;
		}

		return $ordered;
	}

	/**
	 * Return a small inline icon for a known account destination.
	 *
	 * @param string $endpoint Endpoint key.
	 * @return string
	 */
	private static function get_menu_icon( $endpoint ) {
		$icons = array(
			'dashboard'                    => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/>',
			'orders'                       => '<path d="M7 3h10l3 4v14H4V7l3-4Z"/><path d="M4 7h16M9 11h6M9 15h6"/>',
			'mtal-customer-bookings'       => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-13 4h3m-3 3h7"/>',
			'mtal-customer-reviews'        => '<path d="m12 3 2.7 5.5 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1-4.4-4.3 6.1-.9L12 3Z"/>',
			'mtal-bookings'                => '<path d="M4 5h16v15H4zM8 3v4m8-4v4M4 10h16"/><path d="m8 15 2 2 5-5"/>',
			'mtal-manual-bookings'          => '<path d="M4 4h16v16H4zM8 8h8M8 12h5M8 16h3"/><path d="m16 14 2 2 3-4"/>',
			'mtal-suites'                  => '<path d="M3 21V5l9-3 9 3v16M3 9h18M8 21v-6h8v6M8 7h.01M16 7h.01"/>',
			'mtal-suite-review-management' => '<path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h4"/><path d="m16 16 1.5 1.5L21 14"/>',
			'edit-address'                => '<path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/>',
			'edit-account'                => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
			'customer-logout'             => '<path d="M10 17l5-5-5-5m5 5H3"/><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/>',
		);

		$paths = isset( $icons[ $endpoint ] ) ? $icons[ $endpoint ] : '<circle cx="12" cy="12" r="8"/><path d="M12 8v8m-4-4h8"/>';

		return '<svg class="mtal-account-menu__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</svg>';
	}

	/**
	 * Determine whether a menu endpoint is currently active.
	 *
	 * @param string $endpoint Endpoint key.
	 * @return bool
	 */
	private static function is_active_endpoint( $endpoint ) {
		if ( 'dashboard' === $endpoint ) {
			$has_active_endpoint = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url();

			if ( ! $has_active_endpoint && isset( $GLOBALS['wp']->query_vars ) && is_array( $GLOBALS['wp']->query_vars ) ) {
				foreach ( array_keys( wc_get_account_menu_items() ) as $menu_endpoint ) {
					if ( in_array( $menu_endpoint, array( 'dashboard', 'customer-logout' ), true ) ) {
						continue;
					}

					if ( array_key_exists( $menu_endpoint, $GLOBALS['wp']->query_vars ) ) {
						$has_active_endpoint = true;
						break;
					}
				}
			}

			$active = is_account_page() && ! $has_active_endpoint;
			return (bool) apply_filters( 'woocommerce_account_menu_item_is_active', $active, $endpoint );
		}

		$active = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( $endpoint );

		if ( ! $active && isset( $GLOBALS['wp']->query_vars ) && is_array( $GLOBALS['wp']->query_vars ) ) {
			$active = array_key_exists( $endpoint, $GLOBALS['wp']->query_vars );
		}

		return (bool) apply_filters( 'woocommerce_account_menu_item_is_active', $active, $endpoint );
	}

	/**
	 * Render the single navigation element used for desktop and mobile.
	 */
	public static function render_account_shell_navigation() {
		$items = wc_get_account_menu_items();
		if ( ! is_array( $items ) ) {
			$items = array();
		}

		$is_grouped_navigation = current_user_can( 'manage_options' ) || self::is_accommodation_manager();
		$management_endpoints  = array( 'mtal-bookings', 'mtal-manual-bookings', 'mtal-suites', 'mtal-suite-review-management' );
		$personal_items        = array();
		$management_items      = array();
		$logout_item           = null;

		foreach ( $items as $endpoint => $label ) {
			if ( 'customer-logout' === $endpoint ) {
				$logout_item = array( $endpoint, $label );
			} elseif ( $is_grouped_navigation && in_array( $endpoint, $management_endpoints, true ) ) {
				$management_items[ $endpoint ] = $label;
			} else {
				$personal_items[ $endpoint ] = $label;
			}
		}

		echo '<div class="mtal-account-shell" data-mtal-account-shell>';
		echo '<button class="mtal-account-backdrop" type="button" aria-label="بستن منوی حساب کاربری" data-mtal-drawer-close tabindex="-1"></button>';
		$active_label = 'منوی حساب کاربری';
		foreach ( $items as $menu_endpoint => $menu_label ) {
			if ( self::is_active_endpoint( $menu_endpoint ) ) {
				$active_label = wp_strip_all_tags( (string) $menu_label );
				break;
			}
		}

		echo '<button class="mtal-account-mobile-trigger" type="button" aria-label="' . esc_attr( 'باز کردن منو؛ بخش فعال: ' . $active_label ) . '" aria-expanded="false" aria-controls="mtal-account-sidebar" data-mtal-drawer-open>';
		echo '<svg class="mtal-account-mobile-trigger__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';
		echo '<span>' . esc_html( $active_label ) . '</span>';
		echo '</button>';
		echo '<aside class="mtal-account-sidebar" id="mtal-account-sidebar" aria-label="منوی حساب کاربری" data-mtal-sidebar>';
		echo '<div class="mtal-account-sidebar__top">';
		echo '<button class="mtal-account-toggle" type="button" aria-label="باز یا بسته کردن منو" aria-expanded="false" aria-controls="mtal-account-sidebar" data-mtal-toggle><span aria-hidden="true">‹</span></button>';
		echo '<button class="mtal-account-drawer-close" type="button" aria-label="بستن منو" data-mtal-drawer-close><span aria-hidden="true">×</span></button>';
		echo '</div>';
		echo '<nav class="mtal-account-menu" aria-label="بخش‌های حساب کاربری">';

		if ( $is_grouped_navigation ) {
			if ( isset( $personal_items['dashboard'] ) ) {
				echo '<ul class="mtal-account-menu__dashboard">';
				self::render_account_menu_item( 'dashboard', $personal_items['dashboard'] );
				echo '</ul>';
				unset( $personal_items['dashboard'] );
			}

			if ( ! empty( $management_items ) ) {
				echo '<ul class="mtal-account-menu__management">';
				foreach ( $management_items as $endpoint => $label ) {
					self::render_account_menu_item( $endpoint, $label );
				}
				echo '</ul>';
			}

			echo '<details class="mtal-account-menu__group mtal-account-menu__group--personal">';
			echo '<summary class="mtal-account-menu__group-title"><span>حساب شخصی</span><span class="mtal-account-menu__group-chevron" aria-hidden="true">⌄</span></summary>';
			echo '<ul>';
			foreach ( $personal_items as $endpoint => $label ) {
				self::render_account_menu_item( $endpoint, $label );
			}
			echo '</ul></details>';
		} else {
			echo '<ul>';
			foreach ( $personal_items as $endpoint => $label ) {
				self::render_account_menu_item( $endpoint, $label );
			}
			echo '</ul>';
		}

		if ( null !== $logout_item ) {
			echo '<ul class="mtal-account-menu__logout">';
			self::render_account_menu_item( $logout_item[0], $logout_item[1] );
			echo '</ul>';
		}
		echo '</nav>';
		echo '</aside>';
		echo '<div class="mtal-account-access-modal" data-mtal-access-modal hidden aria-hidden="true">';
		echo '<button class="mtal-account-access-modal__backdrop" type="button" data-mtal-access-close aria-label="بستن پیام"></button>';
		echo '<section class="mtal-account-access-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="mtal-account-access-modal-title" tabindex="-1">';
		echo '<button class="mtal-account-access-modal__close" type="button" data-mtal-access-close aria-label="بستن">×</button>';
		echo '<span class="mtal-account-access-modal__icon" aria-hidden="true">!</span>';
		echo '<h3 id="mtal-account-access-modal-title">دسترسی به این بخش فعال نیست</h3>';
		echo '<p>برای دسترسی به بخش‌های مدیریتی، لازم است حداقل یک سوئیت به حساب شما اختصاص داده شده باشد. پس از تخصیص سوئیت، امکان ورود به این بخش‌ها فعال می‌شود.</p>';
		echo '<button class="mtal-account-access-modal__confirm" type="button" data-mtal-access-close>متوجه شدم</button>';
		echo '</section></div>';
	}

	/**
	 * Render one account-menu link.
	 *
	 * @param string $endpoint Endpoint key.
	 * @param string $label    Menu label.
	 */
	private static function is_locked_management_endpoint( $endpoint ) {
		$management_endpoints = array( 'mtal-bookings', 'mtal-manual-bookings', 'mtal-suites', 'mtal-suite-review-management' );
		if ( ! in_array( $endpoint, $management_endpoints, true ) || ! self::is_accommodation_manager() ) {
			return false;
		}
		return ! class_exists( 'MTAL_My_Account_Bookings' ) || ! MTAL_My_Account_Bookings::can_manage_bookings();
	}

	private static function render_account_menu_item( $endpoint, $label ) {
		$locked   = self::is_locked_management_endpoint( $endpoint );
		$url      = $locked ? '#mtal-manager-access-denied' : ( 'dashboard' === $endpoint ? wc_get_page_permalink( 'myaccount' ) : wc_get_account_endpoint_url( $endpoint ) );
		$active   = self::is_active_endpoint( $endpoint );
		$classes  = 'mtal-account-menu__item';
		$classes .= $active ? ' is-active' : '';
		$classes .= $locked ? ' is-locked' : '';
		$classes .= 'customer-logout' === $endpoint ? ' is-logout' : '';
		$label    = wp_strip_all_tags( (string) $label );
		$title    = $locked ? 'برای دسترسی، حداقل یک سوئیت باید به حساب شما اختصاص داده شود.' : $label;

		echo '<li class="' . esc_attr( $classes ) . '">';
		echo '<a class="mtal-account-menu__link" href="' . esc_url( $url ) . '" title="' . esc_attr( $title ) . '"' . ( $locked ? ' aria-disabled="true" aria-haspopup="dialog" data-mtal-access-denied' : ( $active ? ' aria-current="page"' : '' ) ) . '>';
		echo self::get_menu_icon( $endpoint ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static, internally defined SVG paths.
		echo '<span class="mtal-account-menu__label">' . esc_html( $label ) . '</span>';
		echo '</a></li>';
	}

	/**
	 * Fetch booking orders using the existing MTAL order metadata and scope.
	 *
	 * @param int[]|null $suite_ids Null for site-wide scope, otherwise assigned suites.
	 * @param string[]  $statuses WooCommerce order statuses.
	 * @param int       $limit Maximum number of orders; -1 for all.
	 * @param int       $customer_id Optional customer ID.
	 * @return WC_Order[]
	 */
	private static function get_dashboard_orders( $suite_ids, $statuses, $limit = -1, $customer_id = 0 ) {
		if ( is_array( $suite_ids ) && empty( $suite_ids ) ) {
			return array();
		}

		$meta_query = array(
			array(
				'key'     => '_mtal_booking_suite_id',
				'compare' => 'EXISTS',
			),
		);

		if ( is_array( $suite_ids ) ) {
			$meta_query[] = array(
				'key'     => '_mtal_booking_suite_id',
				'value'   => array_map( 'absint', $suite_ids ),
				'compare' => 'IN',
				'type'    => 'NUMERIC',
			);
		}

		$args = array(
			'type'       => 'shop_order',
			'status'     => $statuses,
			'limit'      => $limit,
			'orderby'    => 'date',
			'order'      => 'DESC',
			'meta_query' => $meta_query,
			'return'     => 'objects',
		);

		if ( $customer_id ) {
			$args['customer_id'] = absint( $customer_id );
		}

		$orders = wc_get_orders( $args );
		if ( ! is_array( $orders ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$orders,
				static function ( $order ) {
					return $order instanceof WC_Order
						&& ( ! class_exists( 'MTAL_Booking_Lifecycle' )
							|| MTAL_Booking_Lifecycle::STATUS_CANCELLED !== MTAL_Booking_Lifecycle::get_status( $order ) );
				}
			)
		);
	}

	/**
	 * Count held suite reviews within the current dashboard's suite scope.
	 *
	 * @param int[]|null $suite_ids Null for site-wide scope.
	 * @return int
	 */
	private static function get_dashboard_pending_reviews_count( $suite_ids ) {
		if ( ! class_exists( 'MTAL_Suite_Reviews' ) || ( is_array( $suite_ids ) && empty( $suite_ids ) ) ) {
			return 0;
		}
		$args = array(
			'type'     => MTAL_Suite_Reviews::COMMENT_TYPE,
			'status'   => array( 'hold', 'approve' ),
			'number'   => 200,
			'orderby'  => 'comment_date',
			'order'    => 'DESC',
		);
		if ( is_array( $suite_ids ) ) {
			$args['meta_query'] = array(
				array(
					'key'     => MTAL_Suite_Reviews::META_SUITE_ID,
					'value'   => array_map( 'absint', $suite_ids ),
					'compare' => 'IN',
					'type'    => 'NUMERIC',
				),
			);
		}
		$count = 0;
		$offset = 0;
		do {
			$args['offset'] = $offset;
			$comments = get_comments( $args );
			foreach ( $comments as $comment ) {
				if ( self::is_dashboard_pending_review( $comment ) ) {
					++$count;
				}
			}
			$batch_count = count( $comments );
			$offset += $batch_count;
		} while ( 200 === $batch_count );
		return $count;
	}

	/**
	 * Count MTAL suite records in the requested scope.
	 *
	 * @param int[]|null $suite_ids Null for site-wide scope.
	 * @return int
	 */
	private static function get_dashboard_suite_count( $suite_ids ) {
		if ( is_array( $suite_ids ) ) {
			return count( array_unique( array_map( 'absint', $suite_ids ) ) );
		}

		$query = new WP_Query(
			array(
				'post_type'              => MTAL_Suite_Registry::POST_TYPE,
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Return a small inline SVG icon for a dashboard statistic.
	 *
	 * @param string $icon Icon key.
	 * @return string
	 */
	private static function get_dashboard_stat_icon( $icon ) {
		$icons = array(
			'active-bookings' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18M9 15l2 2 4-4"/>',
			'pending-bookings' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
			'membership' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-12 4h6m-6 3h4"/>',
			'reviews' => '<path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8A8.5 8.5 0 0 1 8.7 3.9a8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5Z"/><path d="M8 10h8M8 14h5"/>',
		);

		if ( ! isset( $icons[ $icon ] ) ) {
			return '';
		}

		return '<svg class="mtal-dashboard-stat__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $icons[ $icon ] . '</svg>';
	}


	/**
	 * Resolve the administrator dashboard date range in the WordPress site timezone.
	 *
	 * @return array{start:DateTimeImmutable,end:DateTimeImmutable,key:string,custom_start:string,custom_end:string}
	 */
	private static function get_dashboard_analytics_range() {
		$timezone = wp_timezone();
		$today = new DateTimeImmutable( 'today', $timezone );
		$range = isset( $_GET['mtal_dashboard_range'] ) ? sanitize_key( wp_unslash( $_GET['mtal_dashboard_range'] ) ) : '30d';
		$start = $today->modify( '-29 days' );
		$end = $today;

		switch ( $range ) {
			case 'today':
				$start = $today;
				break;
			case '7d':
				$start = $today->modify( '-6 days' );
				break;
			case '30d':
				break;
			case 'this_month':
				$start = $today->modify( 'first day of this month' );
				break;
			case 'last_month':
				$start = $today->modify( 'first day of last month' );
				$end = $today->modify( 'first day of this month' )->modify( '-1 day' );
				break;
			case 'this_year':
				$start = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
				break;
			case 'custom':
				$raw_start = isset( $_GET['mtal_dashboard_start'] ) ? sanitize_text_field( wp_unslash( $_GET['mtal_dashboard_start'] ) ) : '';
				$raw_end = isset( $_GET['mtal_dashboard_end'] ) ? sanitize_text_field( wp_unslash( $_GET['mtal_dashboard_end'] ) ) : '';
				$custom_start = DateTimeImmutable::createFromFormat( '!Y-m-d', $raw_start, $timezone );
				$custom_end = DateTimeImmutable::createFromFormat( '!Y-m-d', $raw_end, $timezone );
				$start_errors = DateTimeImmutable::getLastErrors();
				$valid_start = $custom_start && ( false === $start_errors || ( 0 === $start_errors['warning_count'] && 0 === $start_errors['error_count'] ) ) && $custom_start->format( 'Y-m-d' ) === $raw_start;
				$end_errors = DateTimeImmutable::getLastErrors();
				$valid_end = $custom_end && ( false === $end_errors || ( 0 === $end_errors['warning_count'] && 0 === $end_errors['error_count'] ) ) && $custom_end->format( 'Y-m-d' ) === $raw_end;
				if ( $valid_start && $valid_end && $custom_end >= $custom_start && $custom_start->diff( $custom_end )->days <= 729 ) {
					$start = $custom_start;
					$end = $custom_end;
				} else {
					$range = '30d';
				}
				break;
			default:
				$range = '30d';
				break;
		}

		return array(
			'start'        => $start->setTime( 0, 0, 0 ),
			'end'          => $end->setTime( 23, 59, 59 ),
			'key'          => $range,
			'custom_start' => isset( $raw_start ) && 'custom' === $range ? $raw_start : '',
			'custom_end'   => isset( $raw_end ) && 'custom' === $range ? $raw_end : '',
		);
	}

	/**
	 * Get all registered MTAL suite IDs for the administrator chart.
	 *
	 * @return int[]
	 */
	private static function get_dashboard_analytics_suite_ids() {
		$query = new WP_Query(
			array(
				'post_type'              => MTAL_Suite_Registry::POST_TYPE,
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'menu_order title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return array_values( array_unique( array_filter( array_map( 'absint', $query->posts ) ) ) );
	}

	/**
	 * Aggregate primary booking orders by creation date, excluding separate
	 * delta-payment orders so an edit payment is never counted as a new booking.
	 *
	 * @param DateTimeImmutable $start Range start.
	 * @param DateTimeImmutable $end Range end.
	 * @param int[]             $suite_ids Registered suites.
	 * @return array
	 */
	private static function get_dashboard_period_summary( $start, $end, $suite_ids ) {
		$cache_key = 'mtal_admin_dashboard_period_' . md5( $start->format( 'Y-m-d' ) . '|' . $end->format( 'Y-m-d' ) . '|' . implode( ',', $suite_ids ) );
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$days = (int) $start->diff( $end )->days + 1;
		$bucket_mode = $days <= 31 ? 'day' : ( $days <= 120 ? 'week' : 'month' );
		$suites = array();
		foreach ( $suite_ids as $suite_id ) {
			$suites[ $suite_id ] = array(
				'title' => get_the_title( $suite_id ) ? get_the_title( $suite_id ) : 'سوئیت #' . $suite_id,
				'total' => 0,
			);
		}
		$buckets = array();
		$cursor = $start->setTime( 0, 0, 0 );
		$last_day = $end->setTime( 0, 0, 0 );
		while ( $cursor <= $last_day ) {
			$bucket_start = 'day' === $bucket_mode
				? $cursor
				: ( 'week' === $bucket_mode ? $cursor->modify( 'monday this week' ) : $cursor->modify( 'first day of this month' ) );
			$bucket_key = 'day' === $bucket_mode ? $bucket_start->format( 'Y-m-d' ) : ( 'week' === $bucket_mode ? $bucket_start->format( 'o-W' ) : $bucket_start->format( 'Y-m' ) );
			if ( ! isset( $buckets[ $bucket_key ] ) ) {
				$buckets[ $bucket_key ] = array(
					'label'  => wp_date( 'j M', $bucket_start->getTimestamp(), wp_timezone() ),
					'date'   => $bucket_start->format( 'Y-m-d' ),
					'total'  => 0,
					'suites' => array_fill_keys( array_keys( $suites ), 0 ),
				);
			}
			$cursor = $cursor->modify( '+1 day' );
		}

		$statuses = array();
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			$statuses[] = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
		}
		$page = 1;
		$max_pages = 1;
		$created_total = 0;
		$approved_total = 0;
		$cancelled_total = 0;
		$completed_total = 0;
		$date_query = $start->format( 'Y-m-d' ) . '...' . $end->format( 'Y-m-d' );

		do {
			$results = wc_get_orders(
				array(
					'type'       => 'shop_order',
					'status'     => $statuses,
					'limit'      => 200,
					'page'       => $page,
					'paginate'   => true,
					'orderby'    => 'date',
					'order'      => 'ASC',
					'date_created' => $date_query,
					'return'     => 'objects',
					'meta_query' => array(
						'relation' => 'AND',
						array(
							'key'     => '_mtal_booking_suite_id',
							'compare' => 'EXISTS',
						),
						array(
							'key'     => '_mtal_booking_edit_delta_for',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
			if ( ! is_object( $results ) || ! isset( $results->orders ) || ! is_array( $results->orders ) ) {
				break;
			}
			$max_pages = isset( $results->max_num_pages ) ? max( 1, absint( $results->max_num_pages ) ) : 1;
			foreach ( $results->orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
				if ( ! $suite_id ) {
					continue;
				}
				++$created_total;
				if ( ! isset( $suites[ $suite_id ] ) ) {
					$suites[ $suite_id ] = array( 'title' => 'سوئیت #' . $suite_id, 'total' => 0 );
				}
				++$suites[ $suite_id ]['total'];

				$order_status = $order->get_status();
				$lifecycle_status = class_exists( 'MTAL_Booking_Lifecycle' ) ? MTAL_Booking_Lifecycle::get_status( $order ) : '';
				$is_cancelled = in_array( $order_status, array( 'cancelled', 'failed', 'refunded', 'trash' ), true )
					|| ( class_exists( 'MTAL_Booking_Lifecycle' ) && MTAL_Booking_Lifecycle::STATUS_CANCELLED === $lifecycle_status );
				if ( $is_cancelled ) {
					++$cancelled_total;
				} elseif ( in_array( $order_status, array( 'pending', 'on-hold', 'processing', 'completed' ), true ) ) {
					// These are the WooCommerce states reached after manager approval.
					++$approved_total;
				}
				if ( in_array( $lifecycle_status, array( 'checked_out', 'review_ready', 'review_expired' ), true ) ) {
					++$completed_total;
				}

				$created = $order->get_date_created();
				if ( ! $created ) {
					continue;
				}
				$created_day = ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( wp_timezone() );
				$bucket_start = 'day' === $bucket_mode
					? $created_day->setTime( 0, 0, 0 )
					: ( 'week' === $bucket_mode ? $created_day->modify( 'monday this week' )->setTime( 0, 0, 0 ) : $created_day->modify( 'first day of this month' )->setTime( 0, 0, 0 ) );
				$bucket_key = 'day' === $bucket_mode ? $bucket_start->format( 'Y-m-d' ) : ( 'week' === $bucket_mode ? $bucket_start->format( 'o-W' ) : $bucket_start->format( 'Y-m' ) );
				if ( ! isset( $buckets[ $bucket_key ] ) ) {
					$buckets[ $bucket_key ] = array( 'label' => wp_date( 'j M', $bucket_start->getTimestamp(), wp_timezone() ), 'date' => $bucket_start->format( 'Y-m-d' ), 'total' => 0, 'suites' => array_fill_keys( array_keys( $suites ), 0 ) );
				}
				if ( ! isset( $buckets[ $bucket_key ]['suites'][ $suite_id ] ) ) {
					$buckets[ $bucket_key ]['suites'][ $suite_id ] = 0;
				}
				++$buckets[ $bucket_key ]['total'];
				++$buckets[ $bucket_key ]['suites'][ $suite_id ];
			}
			++$page;
		} while ( $page <= $max_pages );

		ksort( $buckets );
		$summary = array(
			'created'   => $created_total,
			'approved'  => $approved_total,
			'cancelled' => $cancelled_total,
			'completed' => $completed_total,
			'suites'    => $suites,
			'buckets'   => array_values( $buckets ),
			'bucket_mode' => $bucket_mode,
		);
		set_transient( $cache_key, $summary, 5 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * Count a live operational queue using the WooCommerce order query API.
	 *
	 * @param string $status WooCommerce status, or empty for all statuses.
	 * @param string $lifecycle Lifecycle status, or empty for no lifecycle filter.
	 * @return int
	 */
	private static function get_dashboard_live_order_count( $status = '', $lifecycle = '' ) {
		$cache_key = 'mtal_admin_dashboard_live_' . md5( $status . '|' . $lifecycle );
		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return absint( $cached );
		}
		$all_statuses = array();
		foreach ( array_keys( wc_get_order_statuses() ) as $registered_status ) {
			$all_statuses[] = 0 === strpos( $registered_status, 'wc-' ) ? substr( $registered_status, 3 ) : $registered_status;
		}
		$meta_query = array(
			'relation' => 'AND',
			array( 'key' => '_mtal_booking_suite_id', 'compare' => 'EXISTS' ),
			array( 'key' => '_mtal_booking_edit_delta_for', 'compare' => 'NOT EXISTS' ),
		);
		if ( $lifecycle && class_exists( 'MTAL_Booking_Lifecycle' ) ) {
			$meta_query[] = array(
				'key'     => MTAL_Booking_Lifecycle::META_STATUS,
				'value'   => $lifecycle,
				'compare' => '=',
			);
		}
		$args = array(
			'type'       => 'shop_order',
			'status'     => $status ? array( $status ) : $all_statuses,
			'limit'      => 1,
			'page'       => 1,
			'paginate'   => true,
			'return'     => 'ids',
			'meta_query' => $meta_query,
		);
		$results = wc_get_orders( $args );
		$count = is_object( $results ) && isset( $results->total ) ? absint( $results->total ) : 0;
		set_transient( $cache_key, $count, MINUTE_IN_SECONDS );
		return $count;
	}

	/**
	 * Render one period statistic with its previous-period comparison.
	 */
	private static function render_dashboard_analytics_stat( $label, $value, $previous, $description = '' ) {
		$delta = '';
		if ( $previous > 0 ) {
			$change = ( ( $value - $previous ) / $previous ) * 100;
			$delta = ( $change > 0 ? '+' : '' ) . MTAL_Persian_Calendar::format_number_persian( $change, 1 ) . '٪ نسبت به دوره قبل';
		} elseif ( $value > 0 ) {
			$delta = 'شروع از صفر در دوره قبل';
		} else {
			$delta = 'بدون تغییر';
		}
		echo '<article class="mtal-dashboard-stat mtal-dashboard-analytics-stat">';
		echo '<span class="mtal-dashboard-stat__label-text">' . esc_html( $label ) . '</span>';
		echo '<strong class="mtal-dashboard-stat__value">' . esc_html( MTAL_Persian_Calendar::format_number_persian( (int) $value ) ) . '</strong>';
		if ( '' !== $description ) {
			echo '<span class="mtal-dashboard-stat__description">' . esc_html( $description ) . '</span>';
		}
		echo '<span class="mtal-dashboard-analytics-stat__comparison">' . esc_html( $delta ) . '</span>';
		echo '</article>';
	}

	/**
	 * Render administrator-only analytics for the current booking-creation period.
	 */
	private static function render_dashboard_analytics( $admin_context = false ) {
		if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return;
		}
		$range = self::get_dashboard_analytics_range();
		$suite_ids = self::get_dashboard_analytics_suite_ids();
		$current = self::get_dashboard_period_summary( $range['start'], $range['end'], $suite_ids );
		$period_days = (int) $range['start']->diff( $range['end'] )->days;
		$previous_end = $range['start']->modify( '-1 day' )->setTime( 23, 59, 59 );
		$previous_start = $previous_end->modify( '-' . $period_days . ' days' )->setTime( 0, 0, 0 );
		$previous = self::get_dashboard_period_summary( $previous_start, $previous_end, $suite_ids );

		$live = array(
			'در انتظار تأیید مدیر' => self::get_dashboard_live_order_count( 'mtal-pending' ),
			'در انتظار پرداخت' => self::get_dashboard_live_order_count( 'pending' ),
			'در انتظار ورود' => self::get_dashboard_live_order_count( '', 'awaiting_checkin' ),
			'در حال اقامت' => self::get_dashboard_live_order_count( '', 'in_stay' ),
			'نظرات در انتظار بررسی' => self::get_dashboard_pending_reviews_count( null ),
			'مجموع سوئیت‌ها' => self::get_dashboard_suite_count( null ),
		);
		$options = array(
			'today'      => 'امروز',
			'7d'         => '۷ روز اخیر',
			'30d'        => '۳۰ روز اخیر',
			'this_month' => 'ماه جاری',
			'last_month' => 'ماه قبل',
			'this_year'  => 'سال جاری',
			'custom'     => 'بازه دلخواه',
		);
		$range_url = $admin_context ? admin_url( 'admin.php' ) : wc_get_page_permalink( 'myaccount' );
		echo '<section class="mtal-dashboard-analytics" aria-label="گزارش تحلیلی رزروها">';
		echo '<div class="mtal-dashboard-section__heading"><h3>تحلیل رزروها</h3><span>مبنای محاسبه: تاریخ ثبت رزرو</span></div>';
		echo '<form class="mtal-dashboard-analytics__filters" method="get" action="' . esc_url( $range_url ) . '">';
		if ( $admin_context ) {
			echo '<input type="hidden" name="page" value="' . esc_attr( MTAL_Admin_Menu::PAGE_SLUG ) . '">';
		}
		echo '<label for="mtal-dashboard-range">بازه گزارش</label><select id="mtal-dashboard-range" name="mtal_dashboard_range">';
		foreach ( $options as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $range['key'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label for="mtal-dashboard-start-trigger">از تاریخ</label><div class="mtal-dashboard-jalali-picker" data-mtal-jalali-picker data-date-role="start"><input type="hidden" id="mtal-dashboard-start" name="mtal_dashboard_start" value="' . esc_attr( $range['custom_start'] ) . '" data-mtal-date-value><button type="button" id="mtal-dashboard-start-trigger" class="mtal-dashboard-jalali-picker__trigger" data-mtal-date-trigger aria-haspopup="dialog" aria-expanded="false">انتخاب تاریخ شمسی</button></div>';
		echo '<label for="mtal-dashboard-end-trigger">تا تاریخ</label><div class="mtal-dashboard-jalali-picker" data-mtal-jalali-picker data-date-role="end"><input type="hidden" id="mtal-dashboard-end" name="mtal_dashboard_end" value="' . esc_attr( $range['custom_end'] ) . '" data-mtal-date-value><button type="button" id="mtal-dashboard-end-trigger" class="mtal-dashboard-jalali-picker__trigger" data-mtal-date-trigger aria-haspopup="dialog" aria-expanded="false">انتخاب تاریخ شمسی</button></div>';
		echo '<button type="submit">اعمال بازه</button></form>';
		echo '<p class="mtal-dashboard-analytics__period">از <span data-mtal-gregorian-date="' . esc_attr( $range['start']->format( 'Y-m-d' ) ) . '">' . esc_html( $range['start']->format( 'Y-m-d' ) ) . '</span> تا <span data-mtal-gregorian-date="' . esc_attr( $range['end']->format( 'Y-m-d' ) ) . '">' . esc_html( $range['end']->format( 'Y-m-d' ) ) . '</span>؛ مقایسه با بازه هم‌طول قبلی</p>';

		echo '<h4 class="mtal-dashboard-analytics__subheading">عملکرد در بازه انتخاب‌شده</h4><div class="mtal-dashboard-stats mtal-dashboard-analytics__stats">';
		self::render_dashboard_analytics_stat( 'رزروهای ثبت‌شده', $current['created'], $previous['created'] );
		self::render_dashboard_analytics_stat( 'رزروهای تأییدشده', $current['approved'], $previous['approved'], 'شامل رزروهای در انتظار پرداخت و پرداخت‌شده' );
		self::render_dashboard_analytics_stat( 'رزروهای لغوشده یا ناموفق', $current['cancelled'], $previous['cancelled'] );
		self::render_dashboard_analytics_stat( 'اقامت‌های پایان‌یافته', $current['completed'], $previous['completed'] );
		echo '</div>';

		echo '<h4 class="mtal-dashboard-analytics__subheading">وضعیت عملیاتی اکنون</h4><div class="mtal-dashboard-stats mtal-dashboard-analytics__stats mtal-dashboard-analytics__live">';
		foreach ( $live as $label => $value ) {
			self::render_dashboard_stat( $label, $value, 'مستقل از بازه انتخاب‌شده' );
		}
		echo '</div>';

		echo '<div class="mtal-dashboard-analytics__chart-section"><div class="mtal-dashboard-section__heading"><h4>روند ثبت رزرو به تفکیک سوئیت</h4><span>' . esc_html( 'نمایش ' . ( 'day' === $current['bucket_mode'] ? 'روزانه' : ( 'week' === $current['bucket_mode'] ? 'هفتگی' : 'ماهانه' ) ) ) . '</span></div>';
		$max_total = 0;
		foreach ( $current['buckets'] as $bucket ) {
			$max_total = max( $max_total, absint( $bucket['total'] ) );
		}
		if ( $max_total < 1 ) {
			echo '<p class="mtal-dashboard-empty">در بازه انتخاب‌شده رزروی ثبت نشده است.</p>';
		} else {
			echo '<div class="mtal-dashboard-analytics__chart" role="img" aria-label="نمودار تعداد رزروهای ثبت‌شده به تفکیک سوئیت">';
			foreach ( $current['buckets'] as $bucket ) {
				$height = ( (float) $bucket['total'] / $max_total ) * 100;
				echo '<div class="mtal-dashboard-analytics__column"><div class="mtal-dashboard-analytics__bar" data-mtal-chart-date="' . esc_attr( isset( $bucket['date'] ) ? $bucket['date'] : '' ) . '" data-mtal-chart-total="' . absint( $bucket['total'] ) . '" style="height:' . esc_attr( number_format( $height, 2, '.', '' ) ) . '%">';
				foreach ( $current['suites'] as $suite_id => $suite ) {
					$count = isset( $bucket['suites'][ $suite_id ] ) ? absint( $bucket['suites'][ $suite_id ] ) : 0;
					if ( $count > 0 ) {
						$segment_height = ( (float) $count / max( 1, $bucket['total'] ) ) * 100;
						echo '<span class="mtal-dashboard-analytics__segment" data-suite-index="' . absint( array_search( $suite_id, array_keys( $current['suites'] ), true ) ) . '" style="height:' . esc_attr( number_format( $segment_height, 2, '.', '' ) ) . '%" aria-hidden="true"></span>';
					}
				}
				echo '</div><span class="mtal-dashboard-analytics__axis-label" data-mtal-gregorian-date="' . esc_attr( isset( $bucket['date'] ) ? $bucket['date'] : '' ) . '" data-mtal-date-format="' . esc_attr( $current['bucket_mode'] ) . '">' . esc_html( $bucket['label'] ) . '</span><span class="mtal-dashboard-analytics__axis-value">' . esc_html( MTAL_Persian_Calendar::format_number_persian( $bucket['total'] ) ) . '</span></div>';
			}
			echo '</div>';
		}
		echo '<div class="mtal-dashboard-analytics__legend">';
		foreach ( $current['suites'] as $suite_id => $suite ) {
			$index = absint( array_search( $suite_id, array_keys( $current['suites'] ), true ) );
			echo '<span><i data-suite-index="' . $index . '"></i>' . esc_html( $suite['title'] ) . '</span>';
		}
		echo '</div></div></section>';
	}

	/**
	 * Render a compact dashboard statistic card.
	 *
	 * @param string $label Label text.
	 * @param int    $value Statistic value.
	 * @param string $description Optional supporting text.
	 * @param string $icon Optional icon key.
	 */
	private static function render_dashboard_stat( $label, $value, $description = '', $icon = '' ) {
		echo '<article class="mtal-dashboard-stat">';
		echo '<span class="mtal-dashboard-stat__label">';
		if ( '' !== $icon ) {
			echo '<span class="mtal-dashboard-stat__icon-wrap">' . self::get_dashboard_stat_icon( $icon ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG is selected from the internal static icon map.
		}
		echo '<span class="mtal-dashboard-stat__label-text">' . esc_html( $label ) . '</span>';
		echo '</span>';
		echo '<strong class="mtal-dashboard-stat__value">' . esc_html( MTAL_Persian_Calendar::format_number_persian( (int) $value ) ) . '</strong>';
		if ( '' !== $description ) {
			echo '<span class="mtal-dashboard-stat__description">' . esc_html( $description ) . '</span>';
		}
		echo '</article>';
	}


	/**
	 * Render horizontal suite shortcuts for a manager or site administrator.
	 *
	 * @param int[]|null $suite_ids Null means all registered suites.
	 */
	private static function render_dashboard_suite_shortcuts( $suite_ids ) {
		if ( ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return;
		}
		if ( null === $suite_ids ) {
			$query = new WP_Query( array(
				'post_type'              => MTAL_Suite_Registry::POST_TYPE,
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'menu_order title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
			) );
			$suite_ids = $query->posts;
		}
		$suite_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $suite_ids ) ) ) );
		echo '<section class="mtal-dashboard-suites" aria-label="سوئیت‌های قابل مدیریت"><h4>سوئیت‌های من</h4>';
		if ( empty( $suite_ids ) ) {
			echo '<p class="mtal-dashboard-empty">سوئیتی برای نمایش وجود ندارد.</p>';
		} else {
			echo '<div class="mtal-dashboard-suites__list">';
			foreach ( $suite_ids as $suite_id ) {
				$title = get_the_title( $suite_id );
				if ( $title && MTAL_Suite_Registry::current_user_can_manage_suite( $suite_id ) ) {
					echo '<button type="button" data-mtal-dashboard-suite-open data-suite-id="' . absint( $suite_id ) . '" aria-haspopup="dialog" aria-controls="mtal-dashboard-calendar-modal">' . esc_html( $title ) . '</button>';
				}
			}
			echo '</div>';
		}
		echo '</section>';
		echo '<div class="mtal-dashboard-calendar-modal" id="mtal-dashboard-calendar-modal" data-mtal-dashboard-calendar-modal data-ajax-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'mtal_dashboard_suite_calendar' ) ) . '" aria-hidden="true">';
		echo '<div class="mtal-dashboard-calendar-modal__backdrop" data-mtal-dashboard-calendar-close></div>';
		echo '<section class="mtal-dashboard-calendar-modal__panel" role="dialog" aria-modal="true" aria-label="مدیریت تقویم سوئیت" tabindex="-1" aria-busy="false">';
		echo '<p class="mtal-dashboard-calendar-modal__status" data-mtal-dashboard-calendar-status role="status" aria-live="polite" hidden></p>';
		echo '<div class="mtal-dashboard-calendar-modal__content" data-mtal-dashboard-calendar-content></div>';
		echo '</section></div>';
	}

	/**
	 * Apply the exact dashboard review-queue eligibility rules to one comment.
	 *
	 * @param WP_Comment $comment Review comment.
	 * @return bool
	 */
	private static function is_dashboard_pending_review( $comment ) {
		if ( ! $comment instanceof WP_Comment || ! class_exists( 'MTAL_Suite_Reviews' ) ) {
			return false;
		}
		$suite_id = absint( get_comment_meta( $comment->comment_ID, MTAL_Suite_Reviews::META_SUITE_ID, true ) );
		if ( ! $suite_id || absint( $comment->comment_post_ID ) !== $suite_id || ! MTAL_Suite_Reviews::can_manage_suite_reviews( $suite_id ) ) {
			return false;
		}
		$revision = get_comment_meta( $comment->comment_ID, '_mtal_review_pending_revision', true );
		$has_revision = is_array( $revision ) && isset( $revision['content'] );
		$rejected = '1' === (string) get_comment_meta( $comment->comment_ID, '_mtal_review_rejected', true );
		$is_pending = in_array( (string) $comment->comment_approved, array( '0', 'hold' ), true );
		return ! in_array( $comment->comment_approved, array( 'spam', 'trash' ), true )
			&& ! ( $is_pending && $rejected )
			&& ( $is_pending || $has_revision );
	}

	/**
	 * Return pending reviews in the current manager/admin scope.
	 *
	 * @param int[]|null $suite_ids Null for site-wide scope.
	 * @return WP_Comment[]
	 */
	private static function get_dashboard_pending_reviews( $suite_ids ) {
		if ( ! class_exists( 'MTAL_Suite_Reviews' ) || ( is_array( $suite_ids ) && empty( $suite_ids ) ) ) {
			return array();
		}
		$args = array(
			'type'    => MTAL_Suite_Reviews::COMMENT_TYPE,
			'status'  => array( 'hold', 'approve' ),
			'number'  => 100,
			'orderby' => 'comment_date',
			'order'   => 'DESC',
		);
		if ( is_array( $suite_ids ) ) {
			$args['meta_query'] = array(
				array(
					'key'     => MTAL_Suite_Reviews::META_SUITE_ID,
					'value'   => array_map( 'absint', $suite_ids ),
					'compare' => 'IN',
					'type'    => 'NUMERIC',
				),
			);
		}
		$comments = get_comments( $args );
		$pending = array();
		foreach ( $comments as $comment ) {
			if ( self::is_dashboard_pending_review( $comment ) ) {
				$pending[] = $comment;
			}
		}
		return $pending;
	}

	/**
	 * Render dashboard pending reviews with full-content modal and existing moderation handler.
	 *
	 * @param int[]|null $suite_ids Null for site-wide scope.
	 */
	private static function render_dashboard_pending_reviews( $suite_ids ) {
		if ( ! class_exists( 'MTAL_Suite_Reviews' ) || ! class_exists( 'MTAL_Suite_Review_Management' ) || ! class_exists( 'MTAL_Suite_Registry' ) ) {
			return;
		}
		$reviews = self::get_dashboard_pending_reviews( $suite_ids );
		echo '<section class="mtal-dashboard-section mtal-dashboard-reviews"><div class="mtal-dashboard-section__heading"><h3>آخرین نظرات در انتظار بررسی</h3>';
		self::render_dashboard_management_link( 'mtal-suite-review-management', 'مدیریت همه نظرات' );
		echo '</div>';
		if ( empty( $reviews ) ) {
			echo '<p class="mtal-dashboard-empty">نظر در انتظار بررسی وجود ندارد.</p></section>';
			return;
		}
		echo '<div class="mtal-dashboard-bookings"><div class="mtal-dashboard-bookings__head"><span>سوئیت</span><span>عنوان نظر</span><span>ثبت‌کننده</span><span>عملیات</span></div>';
		foreach ( $reviews as $review ) {
			$id = absint( $review->comment_ID );
			$suite_id = absint( get_comment_meta( $id, MTAL_Suite_Reviews::META_SUITE_ID, true ) );
			$suite = MTAL_Suite_Registry::get_display_data( $suite_id );
			$suite_title = is_array( $suite ) && ! empty( $suite['title'] ) ? $suite['title'] : 'سوئیت #' . $suite_id;
			$revision = get_comment_meta( $id, '_mtal_review_pending_revision', true );
			$has_revision = is_array( $revision ) && isset( $revision['content'] );
			$title = $has_revision && isset( $revision['title'] ) ? (string) $revision['title'] : (string) get_comment_meta( $id, '_mtal_review_title', true );
			$content = $has_revision ? (string) $revision['content'] : (string) $review->comment_content;
			$ratings = $has_revision && isset( $revision['ratings'] ) && is_array( $revision['ratings'] ) ? $revision['ratings'] : get_comment_meta( $id, MTAL_Suite_Reviews::META_RATINGS, true );
			$modal_id = 'mtal-dashboard-review-' . $id;
			echo '<div class="mtal-dashboard-bookings__row"><strong>' . esc_html( $suite_title ) . '</strong><span>' . esc_html( $title ? $title : 'بدون عنوان' ) . '</span><span>' . esc_html( $review->comment_author ) . '</span><button type="button" class="mtal-dashboard-action" data-mtal-review-open="' . esc_attr( $modal_id ) . '">مشاهده نظر</button></div>';
			echo '<div class="mtal-dashboard-modal" id="' . esc_attr( $modal_id ) . '" aria-hidden="true" data-mtal-review-modal><div class="mtal-dashboard-modal__backdrop" data-mtal-review-close></div><section class="mtal-dashboard-modal__panel" role="dialog" aria-modal="true" aria-labelledby="' . esc_attr( $modal_id . '-title' ) . '"><button type="button" class="mtal-dashboard-modal__close" aria-label="بستن" data-mtal-review-close>×</button><h3 id="' . esc_attr( $modal_id . '-title' ) . '">' . esc_html( $title ? $title : 'نظر ثبت‌شده' ) . '</h3><p class="mtal-dashboard-modal__meta">' . esc_html( $suite_title . ' · ' . $review->comment_author . ' · ' . MTAL_Suite_Reviews::format_review_date( $review ) ) . '</p><div class="mtal-dashboard-modal__content">' . wp_kses_post( wpautop( $content ) ) . '</div>';
			if ( is_array( $ratings ) ) {
				echo '<div class="mtal-dashboard-modal__ratings">';
				foreach ( MTAL_Suite_Reviews::rating_criteria() as $key => $label ) {
					if ( isset( $ratings[ $key ] ) ) {
						echo '<span><strong>' . esc_html( $label ) . '</strong> ' . esc_html( MTAL_Persian_Calendar::format_number_persian( (float) $ratings[ $key ], 1 ) ) . ' از ۵</span>';
					}
				}
				echo '</div>';
			}
			echo '<div class="mtal-dashboard-modal__actions">';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mtal_moderate_suite_review"><input type="hidden" name="comment_id" value="' . $id . '"><input type="hidden" name="decision" value="approve">';
			wp_nonce_field( 'mtal_moderate_suite_review_' . $id . '_approve', 'mtal_review_moderation_nonce' );
			echo '<button type="submit" class="mtal-dashboard-action is-primary">تأیید نظر</button></form>';
			echo '<a class="mtal-dashboard-action" href="' . esc_url( wc_get_account_endpoint_url( 'mtal-suite-review-management' ) ) . '">مدیریت نظر و ثبت دلیل رد</a>';
			echo '</div></section></div>';
		}
		echo '</div></section>';
	}

	/**
	 * Render a dashboard shortcut using the same access-denied modal as the account sidebar.
	 *
	 * @param string $endpoint Account endpoint.
	 * @param string $label Link label.
	 */
	private static function render_dashboard_management_link( $endpoint, $label ) {
		$locked = self::is_locked_management_endpoint( $endpoint );
		$url = $locked ? '#mtal-manager-access-denied' : wc_get_account_endpoint_url( $endpoint );
		$attributes = $locked ? ' aria-disabled="true" aria-haspopup="dialog" data-mtal-access-denied' : '';
		echo '<a href="' . esc_url( $url ) . '"' . $attributes . '>' . esc_html( $label ) . '</a>';
	}

	/**
	 * Render a short list of booking orders without cancelled/failed/refunded items.
	 *
	 * @param WC_Order[] $orders Booking orders.
	 */
	private static function render_dashboard_recent_bookings( $orders, $endpoint = 'mtal-customer-bookings', $link_label = 'مشاهده همه رزروهای من', $detail_endpoint = 'mtal-customer-bookings' ) {
		echo '<section class="mtal-dashboard-section">';
		echo '<div class="mtal-dashboard-section__heading"><h3>آخرین رزروها</h3>';
		self::render_dashboard_management_link( $endpoint, $link_label );
		echo '</div>';

		if ( empty( $orders ) ) {
			echo '<p class="mtal-dashboard-empty">هنوز رزروی برای نمایش وجود ندارد.</p>';
			echo '</section>';
			return;
		}

		echo '<div class="mtal-dashboard-bookings"><div class="mtal-dashboard-bookings__head"><span>سوئیت</span><span>تاریخ اقامت</span><span>وضعیت</span><span></span></div>';
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			if ( class_exists( 'MTAL_Booking_Lifecycle' ) && MTAL_Booking_Lifecycle::STATUS_CANCELLED === MTAL_Booking_Lifecycle::get_status( $order ) ) {
				continue;
			}
			$suite_id = absint( $order->get_meta( '_mtal_booking_suite_id' ) );
			$suite = class_exists( 'MTAL_Suite_Registry' ) ? MTAL_Suite_Registry::get_display_data( $suite_id ) : false;
			$suite_title = is_array( $suite ) && ! empty( $suite['title'] ) ? $suite['title'] : 'سوئیت #' . $suite_id;
			$check_in = (string) $order->get_meta( '_mtal_booking_check_in' );
			$check_out = (string) $order->get_meta( '_mtal_booking_check_out' );
			$lifecycle = class_exists( 'MTAL_Booking_Lifecycle' ) ? MTAL_Booking_Lifecycle::get_status_label( $order ) : '';
			$status_label = $lifecycle ? $lifecycle : wc_get_order_status_name( $order->get_status() );
			$detail_url = $detail_endpoint ? wc_get_endpoint_url( $detail_endpoint, $order->get_id(), wc_get_page_permalink( 'myaccount' ) ) : '';
			$modal_id = 'mtal-dashboard-booking-' . absint( $order->get_id() );

			if ( ! $detail_url ) {
				echo '<div class="mtal-dashboard-bookings__row mtal-dashboard-bookings__row--interactive" data-mtal-booking-row="' . esc_attr( $modal_id ) . '" tabindex="0" role="button" aria-label="' . esc_attr( 'مشاهده جزئیات رزرو شماره ' . $order->get_order_number() ) . '">';
			} else {
				echo '<div class="mtal-dashboard-bookings__row">';
			}
			echo '<strong>' . esc_html( $suite_title ) . '</strong>';
			echo '<span>' . esc_html( ( $check_in ? $check_in : '—' ) . ' تا ' . ( $check_out ? $check_out : '—' ) ) . '</span>';
			echo '<span>' . esc_html( $status_label ) . '</span>';
			if ( $detail_url ) {
				echo '<a href="' . esc_url( $detail_url ) . '">جزئیات</a>';
			} else {
				echo '<button type="button" class="mtal-dashboard-action" data-mtal-booking-open="' . esc_attr( $modal_id ) . '">جزئیات</button>';
				echo '<div class="mtal-dashboard-modal" id="' . esc_attr( $modal_id ) . '" aria-hidden="true" data-mtal-booking-modal><div class="mtal-dashboard-modal__backdrop" data-mtal-booking-close></div><section class="mtal-dashboard-modal__panel" role="dialog" aria-modal="true" aria-labelledby="' . esc_attr( $modal_id . '-title' ) . '"><button type="button" class="mtal-dashboard-modal__close" aria-label="بستن" data-mtal-booking-close>×</button><h3 id="' . esc_attr( $modal_id . '-title' ) . '">جزئیات رزرو شماره ' . esc_html( $order->get_order_number() ) . '</h3>';
				echo '<div class="mtal-dashboard-modal__details">';
				echo '<p><strong>سوئیت:</strong> ' . esc_html( $suite_title ) . '</p>';
				echo '<p><strong>تاریخ اقامت:</strong> ' . esc_html( ( $check_in ? $check_in : '—' ) . ' تا ' . ( $check_out ? $check_out : '—' ) ) . '</p>';
				echo '<p><strong>وضعیت رزرو:</strong> ' . esc_html( $status_label ) . '</p>';
				echo '<p><strong>نام رزروکننده:</strong> ' . esc_html( $order->get_formatted_billing_full_name() ? $order->get_formatted_billing_full_name() : '—' ) . '</p>';
				echo '<p><strong>شماره تماس:</strong> ' . esc_html( $order->get_billing_phone() ? $order->get_billing_phone() : '—' ) . '</p>';
				echo '<p><strong>مبلغ سفارش:</strong> ' . wp_kses_post( $order->get_formatted_order_total() ) . '</p>';
				echo '<p><strong>تاریخ ثبت:</strong> ' . esc_html( wc_format_datetime( $order->get_date_created() ) ) . '</p>';
				echo '</div>';
				if ( 'mtal-pending' === $order->get_status() && ! $order->is_paid() && ! $order->get_meta( '_mtal_booking_cancelled_at' ) && class_exists( 'MTAL_Booking_Admin' ) && MTAL_Booking_Admin::current_user_can_manage_bookings( $suite_id ) ) {
					echo '<div class="mtal-dashboard-modal__actions mtal-dashboard-booking-decisions">';
					foreach ( array( 'approve' => 'تأیید رزرو', 'reject' => 'رد رزرو' ) as $decision => $label ) {
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-mtal-booking-decision-form="' . esc_attr( $decision ) . '">';
						echo '<input type="hidden" name="action" value="mtal_my_account_booking_decision"><input type="hidden" name="order_id" value="' . absint( $order->get_id() ) . '"><input type="hidden" name="decision" value="' . esc_attr( $decision ) . '">';
						wp_nonce_field( 'mtal_my_account_booking_decision_' . absint( $order->get_id() ) );
						echo '<button type="submit" class="mtal-dashboard-action' . ( 'approve' === $decision ? ' is-primary' : ' is-danger' ) . '">' . esc_html( $label ) . '</button></form>';
					}
					echo '</div>';
				}
				echo '</section></div>';
			}
			echo '</div>';
		}
		echo '</div></section>';
	}

	/**
	 * Render role-aware dashboard content. Existing endpoints retain their
	 * own handlers and authorization; this output is read-only.
	 */
	public static function render_dashboard() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$is_site_admin = current_user_can( 'manage_options' );
		$is_manager = self::is_accommodation_manager();
		$user_id = get_current_user_id();
		$is_customer = ! $is_site_admin && ! $is_manager;

		if ( $is_customer ) {
			$personal_statuses = array( 'mtal-pending', 'pending', 'processing', 'completed', 'on-hold' );
			$personal_orders = self::get_dashboard_orders( null, $personal_statuses, 5, $user_id );
			$personal_all = self::get_dashboard_orders( null, $personal_statuses, -1, $user_id );
			$active_count = 0;
			$pending_count = 0;

			foreach ( $personal_all as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				$order_status = $order->get_status();
				if ( in_array( $order_status, array( 'mtal-pending', 'pending' ), true ) ) {
					++$pending_count;
					continue;
				}
				$lifecycle_status = class_exists( 'MTAL_Booking_Lifecycle' ) ? MTAL_Booking_Lifecycle::get_status( $order ) : '';
				if ( in_array( $lifecycle_status, array( 'awaiting_checkin', 'in_stay' ), true ) ) {
					++$active_count;
				}
			}
		}

		echo '<div class="mtal-dashboard">';
		$user = wp_get_current_user();
		echo '<header class="mtal-dashboard-header"><h2>' . esc_html( sprintf( 'سلام %s عزیز 👋', $user->display_name ) ) . '</h2></header>';

		if ( $is_customer ) {
			echo '<section class="mtal-dashboard-personal" aria-label="اطلاعات رزروهای شخصی">';
			echo '<div class="mtal-dashboard-stats">';
			self::render_dashboard_stat( 'رزروهای فعال', $active_count, 'در انتظار ورود یا در حال اقامت', 'active-bookings' );
			self::render_dashboard_stat( 'رزروهای در انتظار', $pending_count, 'در انتظار تأیید یا پرداخت', 'pending-bookings' );
			$registered = get_userdata( $user_id );
			$registered_timestamp = $registered ? strtotime( $registered->user_registered . ' UTC' ) : false;
			$membership_days = $registered_timestamp ? max( 0, (int) floor( ( current_time( 'timestamp', true ) - $registered_timestamp ) / DAY_IN_SECONDS ) ) : 0;
			self::render_dashboard_stat( 'مدت عضویت', $membership_days, 'روز همراهی', 'membership' );
			$review_count = class_exists( 'MTAL_Suite_Reviews' ) ? (int) get_comments(
				array(
					'type'   => MTAL_Suite_Reviews::COMMENT_TYPE,
					'status' => array( 'approve', 'hold' ),
					'user_id' => $user_id,
					'count'  => true,
				)
			) : 0;
			self::render_dashboard_stat( 'نظرات ثبت‌شده', $review_count, 'تعداد نظرات شما', 'reviews' );
			echo '</div>';
			self::render_dashboard_recent_bookings( $personal_orders );
			echo '<nav class="mtal-dashboard-quick-links" aria-label="دسترسی سریع مسافر">';
			echo '<a href="' . esc_url( wc_get_account_endpoint_url( 'mtal-customer-bookings' ) ) . '">رزروهای من</a>';
			echo '<a href="' . esc_url( wc_get_account_endpoint_url( 'edit-address' ) ) . '">نشانی</a>';
			echo '<a href="' . esc_url( wc_get_account_endpoint_url( 'edit-account' ) ) . '">جزئیات حساب</a>';
			echo '<a href="' . esc_url( wc_get_account_endpoint_url( 'mtal-customer-reviews' ) ) . '">نظرات من</a>';
			echo '</nav></section>';
		}

		if ( $is_manager && ! $is_site_admin && class_exists( 'MTAL_Suite_Registry' ) ) {
			$suite_ids = MTAL_Suite_Registry::get_assigned_suite_ids( $user_id );
			$manager_orders = self::get_dashboard_orders( $suite_ids, array( 'mtal-pending', 'pending', 'processing', 'completed', 'on-hold' ), 5 );
			$pending_requests = self::get_dashboard_orders( $suite_ids, array( 'mtal-pending' ), -1 );
			echo '<section class="mtal-dashboard-role-section" aria-label="اطلاعات مدیریتی مدیر اقامتگاه">';
			echo '<div class="mtal-dashboard-stats">';
			self::render_dashboard_stat( 'سوئیت‌های تخصیص‌یافته', self::get_dashboard_suite_count( $suite_ids ) );
			self::render_dashboard_stat( 'درخواست‌های جدید', count( $pending_requests ), 'در انتظار بررسی شما' );
			self::render_dashboard_stat( 'نظرات در انتظار بررسی', self::get_dashboard_pending_reviews_count( $suite_ids ) );
			self::render_dashboard_stat( 'رزروهای اخیر', count( $manager_orders ), 'آخرین رزروهای غیرلغوشده' );
			echo '</div>';
			self::render_dashboard_suite_shortcuts( $suite_ids );
			echo '<nav class="mtal-dashboard-quick-links" aria-label="دسترسی سریع مدیر اقامتگاه">';
			self::render_dashboard_management_link( 'mtal-bookings', 'مدیریت رزروها' );
			self::render_dashboard_management_link( 'mtal-suites', 'مدیریت سوئیت‌ها و تقویم' );
			self::render_dashboard_management_link( 'mtal-suite-review-management', 'مدیریت نظرات' );
			echo '</nav>';
			self::render_dashboard_recent_bookings( $manager_orders, 'mtal-bookings', 'رفتن به مدیریت رزروها', '' );
			self::render_dashboard_pending_reviews( $suite_ids );
			echo '</section>';
		}

		if ( $is_site_admin && class_exists( 'MTAL_Suite_Registry' ) ) {
			$admin_orders = self::get_dashboard_orders( null, array( 'mtal-pending', 'pending', 'processing', 'completed', 'on-hold' ), 5 );
			echo '<section class="mtal-dashboard-role-section" aria-label="اطلاعات مدیریتی مدیر کل سایت">';
			self::render_dashboard_analytics();
			self::render_dashboard_suite_shortcuts( null );
			echo '<nav class="mtal-dashboard-quick-links" aria-label="دسترسی سریع مدیر سایت">';
			self::render_dashboard_management_link( 'mtal-bookings', 'مدیریت رزروها' );
			self::render_dashboard_management_link( 'mtal-suites', 'مدیریت سوئیت‌ها' );
			self::render_dashboard_management_link( 'mtal-suite-review-management', 'مدیریت نظرات' );
			echo '<a href="' . esc_url( wc_get_account_endpoint_url( 'orders' ) ) . '">سفارش‌های ووکامرس</a>';
			echo '</nav>';
			self::render_dashboard_recent_bookings( $admin_orders, 'mtal-bookings', 'رفتن به مدیریت رزروها', '' );
			self::render_dashboard_pending_reviews( null );
			echo '</section>';
		}

		echo '</div>';
	}

	/**
	 * Render the role-aware dashboard inside the WordPress MTAL Booking admin page.
	 * Reuses the same reporting, booking, review and suite helpers as My Account.
	 */
	public static function render_wordpress_admin_dashboard() {
		if ( ! is_user_logged_in() || ( ! current_user_can( 'manage_options' ) && ( ! class_exists( 'MTAL_Booking_Admin' ) || ! MTAL_Booking_Admin::current_user_can_manage_bookings() ) ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		$is_site_admin = current_user_can( 'manage_options' );
		$user_id = get_current_user_id();
		$suite_ids = $is_site_admin ? null : MTAL_Suite_Registry::get_assigned_suite_ids( $user_id );
		$orders = self::get_dashboard_orders( $suite_ids, array( 'mtal-pending', 'pending', 'processing', 'completed', 'on-hold' ), 5 );

		echo '<div class="wrap mtal-wp-admin-dashboard"><h1>پیشخوان MTAL Booking</h1>';
		echo '<div class="mtal-dashboard"><header class="mtal-dashboard-header"><h2>' . esc_html( sprintf( 'سلام %s عزیز 👋', wp_get_current_user()->display_name ) ) . '</h2></header>';

		if ( $is_site_admin ) {
			echo '<section class="mtal-dashboard-role-section" aria-label="داشبورد تحلیلی مدیر کل">';
			self::render_dashboard_analytics( true );
			self::render_dashboard_suite_shortcuts( null );
			echo '<nav class="mtal-dashboard-quick-links" aria-label="دسترسی سریع مدیر کل">';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mtal-booking-management' ) ) . '">مدیریت رزروها</a>';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mtal-suite-management' ) ) . '">مدیریت سوئیت‌ها</a>';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mtal-suite-review-management' ) ) . '">مدیریت نظرات</a>';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=wc-orders' ) ) . '">سفارش‌های ووکامرس</a>';
			echo '</nav>';
			self::render_dashboard_recent_bookings( $orders, 'mtal-bookings', 'رفتن به مدیریت رزروها', '' );
			self::render_dashboard_pending_reviews( null );
			echo '</section>';
		} else {
			$pending_requests = self::get_dashboard_orders( $suite_ids, array( 'mtal-pending' ), -1 );
			echo '<section class="mtal-dashboard-role-section" aria-label="داشبورد مدیر اقامتگاه">';
			echo '<div class="mtal-dashboard-stats">';
			self::render_dashboard_stat( 'سوئیت‌های تخصیص‌یافته', self::get_dashboard_suite_count( $suite_ids ) );
			self::render_dashboard_stat( 'درخواست‌های جدید', count( $pending_requests ), 'در انتظار بررسی شما' );
			self::render_dashboard_stat( 'نظرات در انتظار بررسی', self::get_dashboard_pending_reviews_count( $suite_ids ) );
			self::render_dashboard_stat( 'رزروهای اخیر', count( $orders ), 'آخرین رزروهای غیرلغوشده' );
			echo '</div>';
			self::render_dashboard_suite_shortcuts( $suite_ids );
			echo '<nav class="mtal-dashboard-quick-links" aria-label="دسترسی سریع مدیر اقامتگاه">';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mtal-booking-management' ) ) . '">مدیریت رزروها</a>';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mtal-suite-management' ) ) . '">مدیریت سوئیت‌ها و تقویم</a>';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=mtal-suite-review-management' ) ) . '">مدیریت نظرات</a>';
			echo '</nav>';
			self::render_dashboard_recent_bookings( $orders, 'mtal-bookings', 'رفتن به مدیریت رزروها', '' );
			self::render_dashboard_pending_reviews( $suite_ids );
			echo '</section>';
		}

		echo '</div></div>';
	}

	/**
	 * Open the content column before WooCommerce renders the active endpoint.
	 */
	public static function render_content_open() {
		echo '<main class="mtal-account-content" id="mtal-account-content">';
		self::render_account_toolbar();
	}

	/**
	 * Resolve a WordPress avatar identifier to a registered user ID.
	 *
	 * @param mixed $id_or_email WordPress avatar identifier.
	 * @return int
	 */
	private static function get_avatar_user_id( $id_or_email ) {
		if ( $id_or_email instanceof WP_User ) {
			return absint( $id_or_email->ID );
		}

		if ( $id_or_email instanceof WP_Post ) {
			return absint( $id_or_email->post_author );
		}

		if ( $id_or_email instanceof WP_Comment ) {
			return absint( $id_or_email->user_id );
		}

		if ( is_numeric( $id_or_email ) ) {
			return absint( $id_or_email );
		}

		if ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$user = get_user_by( 'email', sanitize_email( $id_or_email ) );
			return $user ? absint( $user->ID ) : 0;
		}

		return 0;
	}

	/**
	 * Return the validated MTAL avatar URL for a user, or the branded default.
	 *
	 * @param int $user_id User ID.
	 * @param int $size    Requested avatar size.
	 * @return string
	 */
	private static function get_user_custom_avatar_url( $user_id, $size = 160 ) {
		$user_id = absint( $user_id );
		$size    = max( 1, absint( $size ) );
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return false;
		}

		$attachment_id = absint( get_user_meta( $user_id, '_mtal_profile_avatar_attachment_id', true ) );
		if ( $attachment_id && 'attachment' === get_post_type( $attachment_id ) ) {
			$owner_id = absint( get_post_meta( $attachment_id, '_mtal_mtal_profile_avatar_owner', true ) );
			if ( $user_id === $owner_id ) {
				$image = wp_get_attachment_image_url( $attachment_id, array( $size, $size ) );
				if ( $image ) {
					return $image;
				}
			}
		}

		return false;
	}

	/**
	 * Return the validated MTAL avatar URL for a user, or the branded default.
	 *
	 * @param int $user_id User ID.
	 * @param int $size    Requested size.
	 * @return string
	 */
	private static function get_user_avatar_url( $user_id, $size = 160 ) {
		$custom_avatar_url = self::get_user_custom_avatar_url( $user_id, $size );
		return $custom_avatar_url ? $custom_avatar_url : MTAL_PC_URL . 'assets/images/mtal-default-avatar.svg';
	}

	/**
	 * Make the MTAL profile image the site's standard WordPress avatar.
	 *
	 * Users without a custom image receive the gender-neutral MTAL default.
	 *
	 * @param array $args        Avatar data.
	 * @param mixed $id_or_email WordPress avatar identifier.
	 * @return array
	 */
	public static function filter_wordpress_avatar_data( $args, $id_or_email ) {
		if ( ! is_array( $args ) || ! empty( $args['force_default'] ) ) {
			return $args;
		}

		$user_id = self::get_avatar_user_id( $id_or_email );
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return $args;
		}

		$size = isset( $args['size'] ) ? absint( $args['size'] ) : 96;
		$custom_avatar_url = self::get_user_custom_avatar_url( $user_id, $size );

		if ( $custom_avatar_url ) {
			$args['url'] = esc_url_raw( $custom_avatar_url );
			$args['found_avatar'] = true;
		} elseif ( empty( $args['found_avatar'] ) ) {
			$args['url'] = esc_url_raw( MTAL_PC_URL . 'assets/images/mtal-default-avatar.svg' );
			$args['found_avatar'] = true;
		}

		return $args;
	}

	/**
	 * Return the current user's profile image for the account toolbar.
	 *
	 * @return string
	 */
	private static function get_profile_avatar_url() {
		return self::get_user_avatar_url( get_current_user_id(), 160 );
	}

	/**
	 * Render the shared toolbar and profile-image modal on every account endpoint.
	 */
	private static function render_account_toolbar() {
		$user = wp_get_current_user();
		$avatar_url = self::get_profile_avatar_url();
		$home_url = home_url( '/' );
		$upload_url = admin_url( 'admin-post.php' );

		echo '<div class="mtal-account-toolbar" aria-label="ابزارهای حساب کاربری">';
		$is_toolbar_admin   = current_user_can( 'manage_options' );
		$is_toolbar_manager = self::is_accommodation_manager();
		$toolbar_role_label = $is_toolbar_admin ? 'مدیر کل سایت' : ( $is_toolbar_manager ? 'مدیر اقامتگاه' : 'میهمان' );
		if ( $is_toolbar_admin || $is_toolbar_manager ) {
			echo '<div class="mtal-account-toolbar__identity">';
			echo '<span class="mtal-account-toolbar__role-badge">' . esc_html( $toolbar_role_label ) . '</span>';
			echo '<span class="mtal-account-toolbar__username" title="نام نمایشی حساب">نام نمایشی: <bdi>' . esc_html( $user->display_name ) . '</bdi></span>';
			echo '</div>';
		} else {
			echo '<span class="mtal-account-toolbar__role-badge">' . esc_html( $toolbar_role_label ) . '</span>';
		}
		echo '<button class="mtal-account-avatar" type="button" data-mtal-avatar-open aria-label="مشاهده یا تغییر تصویر پروفایل">';
		echo '<img src="' . esc_url( $avatar_url ) . '" alt="' . esc_attr( 'تصویر پروفایل ' . $user->display_name ) . '" loading="lazy">';
		echo '</button>';
		echo '<a class="mtal-account-toolbar__home" href="' . esc_url( $home_url ) . '" aria-label="صفحه اصلی" title="صفحه اصلی">';
		echo '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1V10Z"/></svg></a>';
		echo '<div class="mtal-account-support" data-mtal-support>';
		echo '<button class="mtal-account-toolbar__support" type="button" aria-expanded="false" aria-controls="mtal-account-support-panel" data-mtal-support-toggle>پشتیبانی</button>';
		echo '<div class="mtal-account-support__panel" id="mtal-account-support-panel" hidden>';
		echo '<a href="tel:+989366757131">تماس مستقیم (ایرانسل)</a>';
		echo '<a href="tel:+989120132501">تماس مستقیم (همراه اول)</a>';
		echo '<a href="https://wa.me/989366757131?text=%D8%B3%D9%84%D8%A7%D9%85%20%D8%A7%DB%8C%D9%86%20%D9%BE%DB%8C%D8%A7%D9%85%20%D8%B1%D9%88%20%D8%A8%D8%B1%D8%A7%D9%85%D9%88%D9%86%20%D8%A8%D9%81%D8%B1%D8%B3%D8%AA%20%D8%AA%D8%A7%20%D8%B3%D8%B1%DB%8C%D8%B9%20%D8%A8%D9%87%D8%AA%D9%88%D9%86%20%D9%BE%D8%A7%D8%B3%D8%AE%20%D8%A8%D8%AF%DB%8C%D9%85.%D8%A7%D9%82%D8%A7%D9%85%D8%AA%DA%AF%D8%A7%D9%87%20%D8%A2%D9%84%D8%A7%DA%86%DB%8C%D9%82" target="_blank" rel="noopener noreferrer">واتساپ</a>';
		echo '<a href="https://t.me/eghamtgah_alachigh" target="_blank" rel="noopener noreferrer">تلگرام</a>';
		echo '<a href="https://ble.ir/eghamatgah_alachigh" target="_blank" rel="noopener noreferrer">بله</a>';
		echo '</div></div></div>';

		echo '<div class="mtal-account-avatar-modal" data-mtal-avatar-modal aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="mtal-avatar-modal-title">';
		echo '<button class="mtal-account-avatar-modal__backdrop" type="button" data-mtal-avatar-close aria-label="بستن پنجره"></button>';
		echo '<div class="mtal-account-avatar-modal__dialog">';
		echo '<button class="mtal-account-avatar-modal__close" type="button" data-mtal-avatar-close aria-label="بستن">×</button>';
		echo '<h2 id="mtal-avatar-modal-title">تصویر پروفایل</h2>';
		echo '<img class="mtal-account-avatar-modal__preview" src="' . esc_url( $avatar_url ) . '" alt="برای انتخاب تصویر جدید کلیک کنید" role="button" tabindex="0" aria-label="انتخاب تصویر جدید" data-mtal-avatar-preview>';
		echo '<form class="mtal-account-avatar-form" method="post" action="' . esc_url( $upload_url ) . '" enctype="multipart/form-data">';
		echo '<input type="hidden" name="action" value="mtal_update_profile_avatar">';
		wp_nonce_field( 'mtal_update_profile_avatar', 'mtal_avatar_nonce' );
		echo '<label class="mtal-avatar-upload-control" for="mtal-profile-avatar-file">';
		echo '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 16V4m0 0L7 9m5-5 5 5"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>';
		echo '<span>آپلود تصویر</span>';
		echo '<input class="mtal-avatar-file-input" id="mtal-profile-avatar-file" type="file" name="mtal_profile_avatar" accept="image/jpeg,image/png,image/webp,image/gif" required>';
		echo '</label>';
		echo '<p>حداکثر حجم ۵ مگابایت؛ تصویر برای نمایش پروفایل بهینه می‌شود.</p>';
		echo '<button type="submit">ذخیره تصویر</button>';
		echo '</form></div></div>';
		if ( isset( $_GET['mtal_avatar'] ) && 'updated' === sanitize_key( wp_unslash( $_GET['mtal_avatar'] ) ) ) {
			echo '<p class="mtal-account-avatar-notice" role="status">تصویر پروفایل با موفقیت به‌روزرسانی شد.</p>';
		}
	}

	/**
	 * Validate, optimize and replace the current user's profile image.
	 * The old attachment is deleted only after the new image is safely stored.
	 */
	public static function handle_profile_avatar_upload() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'برای انجام این کار باید وارد حساب کاربری شوید.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'mtal_update_profile_avatar', 'mtal_avatar_nonce' );

		$user_id = get_current_user_id();
		if ( empty( $_FILES['mtal_profile_avatar'] ) || ! isset( $_FILES['mtal_profile_avatar']['tmp_name'] ) ) {
			wp_die( esc_html__( 'فایلی برای بارگذاری انتخاب نشده است.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}

		$file = $_FILES['mtal_profile_avatar'];
		if ( ! empty( $file['size'] ) && (int) $file['size'] > 5 * MB_IN_BYTES ) {
			wp_die( esc_html__( 'حجم تصویر نباید بیشتر از ۵ مگابایت باشد.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$allowed_mimes = array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
			'gif'          => 'image/gif',
		);
		$checked = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $allowed_mimes );
		if ( empty( $checked['type'] ) || ! in_array( $checked['type'], array_values( $allowed_mimes ), true ) ) {
			wp_die( esc_html__( 'فرمت تصویر انتخاب‌شده مجاز نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 400 ) );
		}

		$upload = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => $allowed_mimes,
			)
		);
		if ( isset( $upload['error'] ) || empty( $upload['file'] ) ) {
			wp_die( esc_html( isset( $upload['error'] ) ? $upload['error'] : 'بارگذاری تصویر انجام نشد.' ), '', array( 'response' => 400 ) );
		}

		$file_path = $upload['file'];
		$file_type = $upload['type'];
		$editor = wp_get_image_editor( $file_path );
		if ( ! is_wp_error( $editor ) ) {
			$editor->resize( 512, 512, false );
			if ( method_exists( $editor, 'set_quality' ) ) {
				$editor->set_quality( 82 );
			}

			$webp_path = trailingslashit( dirname( $file_path ) ) . wp_unique_filename( dirname( $file_path ), pathinfo( $file_path, PATHINFO_FILENAME ) . '.webp' );
			$webp_result = $editor->save( $webp_path, 'image/webp' );
			if ( ! is_wp_error( $webp_result ) && ! empty( $webp_result['path'] ) ) {
				if ( $webp_result['path'] !== $file_path && file_exists( $file_path ) ) {
					wp_delete_file( $file_path );
				}
				$file_path = $webp_result['path'];
				$file_type = 'image/webp';
			} else {
				$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
				$optimized_path = trailingslashit( dirname( $file_path ) ) . wp_unique_filename(
					dirname( $file_path ),
					pathinfo( $file_path, PATHINFO_FILENAME ) . '-optimized.' . $extension
				);
				$optimized_result = $editor->save( $optimized_path, $file_type );
				if ( ! is_wp_error( $optimized_result ) && ! empty( $optimized_result['path'] ) ) {
					if ( file_exists( $file_path ) ) {
						wp_delete_file( $file_path );
					}
					$file_path = $optimized_result['path'];
				}
			}
		}

		$attachment = array(
			'post_mime_type' => $file_type,
			'post_title'     => sanitize_file_name( 'mtal-profile-' . $user_id . '-' . wp_date( 'YmdHis' ) ),
			'post_content'   => '',
			'post_status'    => 'private',
			'post_author'    => $user_id,
		);
		$attachment_id = wp_insert_attachment( $attachment, $file_path );
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			wp_delete_file( $file_path );
			wp_die( esc_html__( 'ثبت تصویر پروفایل انجام نشد.', 'mtal-persian-calendar' ), '', array( 'response' => 500 ) );
		}

		$metadata = wp_generate_attachment_metadata( $attachment_id, $file_path );
		if ( is_array( $metadata ) ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}
		update_post_meta( $attachment_id, '_mtal_mtal_profile_avatar_owner', $user_id );

		$old_attachment_id = absint( get_user_meta( $user_id, '_mtal_profile_avatar_attachment_id', true ) );
		update_user_meta( $user_id, '_mtal_profile_avatar_attachment_id', $attachment_id );

		if ( $old_attachment_id && $old_attachment_id !== $attachment_id ) {
			$old_owner_id = absint( get_post_meta( $old_attachment_id, '_mtal_mtal_profile_avatar_owner', true ) );
			if ( 'attachment' === get_post_type( $old_attachment_id ) && $old_owner_id === $user_id ) {
				wp_delete_attachment( $old_attachment_id, true );
			}
		}

		$redirect = wp_get_referer();
		$redirect_host = $redirect ? wp_parse_url( $redirect, PHP_URL_HOST ) : '';
		$home_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( ! $redirect || ! $redirect_host || ! $home_host || strtolower( $redirect_host ) !== strtolower( $home_host ) ) {
			$redirect = wc_get_page_permalink( 'myaccount' );
		}
		wp_safe_redirect( add_query_arg( 'mtal_avatar', 'updated', $redirect ) );
		exit;
	}

	/**
	 * Close the content column and account shell after endpoint output.
	 */
	public static function render_content_close() {
		echo '</main></div>';
	}
}
