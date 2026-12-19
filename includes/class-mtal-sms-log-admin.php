<?php
/**
 * Administrator interface for the independent MTAL SMS event log.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MTAL_SMS_Log_Admin {
	const PAGE_TAB = 'sms_logs';
	const PER_PAGE = 25;

	public static function init() {
		add_action( 'admin_post_mtal_sms_logs_bulk_delete', array( __CLASS__, 'delete' ) );
		add_action( 'admin_post_mtal_sms_logs_delete_all', array( __CLASS__, 'delete_all' ) );
	}

	private static function allowed() {
		$user = wp_get_current_user();
		return $user instanceof WP_User && in_array( 'administrator', (array) $user->roles, true ) && current_user_can( 'manage_options' );
	}

	private static function guard() {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'فقط مدیر کل سایت اجازه دسترسی به گزارش پیامک‌ها را دارد.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
		}
	}

	private static function redirect( $result, $count = 0 ) {
		$args = array( 'page' => MTAL_Admin_Menu::SETTINGS_SLUG, 'tab' => self::PAGE_TAB, 'mtal_sms_logs_result' => sanitize_key( $result ) );
		if ( $count > 0 ) {
			$args['count'] = absint( $count );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function delete() {
		self::guard();
		global $wpdb;
		$table = MTAL_SMS_Log_Storage::table_name();

		// A row-level delete is still POST-only and carries its own row-specific nonce.
		if ( isset( $_POST['delete_one'] ) ) {
			$id = absint( wp_unslash( $_POST['delete_one'] ) );
			$nonces = isset( $_POST['single_nonces'] ) && is_array( $_POST['single_nonces'] ) ? wp_unslash( $_POST['single_nonces'] ) : array();
			$nonce = isset( $nonces[ $id ] ) && is_string( $nonces[ $id ] ) ? sanitize_text_field( $nonces[ $id ] ) : '';
			if ( ! $id || ! wp_verify_nonce( $nonce, 'mtal_sms_log_delete_' . $id ) ) {
				wp_die( esc_html__( 'درخواست حذف معتبر نیست.', 'mtal-persian-calendar' ), '', array( 'response' => 403 ) );
			}
			$deleted = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			self::redirect( false === $deleted ? 'delete_failed' : 'deleted_one', absint( $deleted ) );
		}

		check_admin_referer( 'mtal_sms_logs_bulk_delete', 'mtal_sms_logs_nonce' );
		$ids = isset( $_POST['log_ids'] ) && is_array( $_POST['log_ids'] )
			? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['log_ids'] ) ) ) ) )
			: array();
		if ( empty( $ids ) ) {
			self::redirect( 'nothing_selected' );
		}
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$marks})", $ids );
		$deleted = $wpdb->query( $sql );
		self::redirect( false === $deleted ? 'delete_failed' : 'deleted_bulk', absint( $deleted ) );
	}

	public static function delete_all() {
		self::guard();
		check_admin_referer( 'mtal_sms_logs_delete_all', 'mtal_sms_logs_delete_all_nonce' );
		$confirm = isset( $_POST['confirm_delete_all'] ) && is_string( $_POST['confirm_delete_all'] )
			? sanitize_text_field( wp_unslash( $_POST['confirm_delete_all'] ) ) : '';
		if ( 'yes' !== $confirm ) {
			self::redirect( 'delete_failed' );
		}
		global $wpdb;
		// Deliberately clear only the history table, never the notification queue.
		$deleted = $wpdb->query( 'DELETE FROM ' . MTAL_SMS_Log_Storage::table_name() );
		self::redirect( false === $deleted ? 'delete_failed' : 'deleted_all', absint( $deleted ) );
	}

	private static function event_labels() {
		return array(
			'notification_created' => 'ایجاد اعلان',
			'processing_started' => 'شروع پردازش',
			'provider_accepted' => 'پذیرش توسط پیامیتو',
			'provider_failed' => 'خطای ارسال',
			'delivery_checked' => 'استعلام تحویل',
			'delivery_updated' => 'به‌روزرسانی تحویل',
			'notification_uncertain' => 'نتیجه نامشخص',
			'notification_cancelled' => 'لغو اعلان',
		);
	}

	private static function status_labels() {
		return array(
			'queued' => 'در انتظار',
			'processing' => 'در حال پردازش',
			'sent' => 'پذیرفته‌شده',
			'failed' => 'ناموفق',
			'uncertain' => 'نامشخص',
			'cancelled' => 'لغوشده',
			'needs_review' => 'نیازمند بررسی',
		);
	}

	private static function date_value( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}
		$date = DateTime::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d' ) === $value ? $value : '';
	}

	private static function filters() {
		$get = function( $key ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
		};
		$filters = array(
			'order_id' => absint( $get( 'order_id' ) ),
			'notification_id' => absint( $get( 'notification_id' ) ),
			'event_type' => sanitize_key( $get( 'event_type' ) ),
			'notification_status' => sanitize_key( $get( 'notification_status' ) ),
			'recipient_type' => sanitize_key( $get( 'recipient_type' ) ),
			'date_from' => self::date_value( $get( 'date_from' ) ),
			'date_to' => self::date_value( $get( 'date_to' ) ),
		);
		$events = self::event_labels();
		$statuses = self::status_labels();
		if ( ! isset( $events[ $filters['event_type'] ] ) ) {
			$filters['event_type'] = '';
		}
		if ( ! isset( $statuses[ $filters['notification_status'] ] ) ) {
			$filters['notification_status'] = '';
		}
		if ( ! in_array( $filters['recipient_type'], array( 'customer', 'guest_customer', 'manager', 'admin', 'system' ), true ) ) {
			$filters['recipient_type'] = '';
		}
		return $filters;
	}

	private static function query( $filters, $page ) {
		global $wpdb;
		$table = MTAL_SMS_Log_Storage::table_name();
		$where = array( '1=1' );
		$args = array();
		foreach ( array( 'order_id', 'notification_id' ) as $key ) {
			if ( $filters[ $key ] ) {
				$where[] = "{$key} = %d";
				$args[] = $filters[ $key ];
			}
		}
		foreach ( array( 'event_type', 'notification_status', 'recipient_type' ) as $key ) {
			if ( '' !== $filters[ $key ] ) {
				$where[] = "{$key} = %s";
				$args[] = $filters[ $key ];
			}
		}
		if ( '' !== $filters['date_from'] ) {
			$where[] = 'created_at >= %s';
			$args[] = get_gmt_from_date( $filters['date_from'] . ' 00:00:00' );
		}
		if ( '' !== $filters['date_to'] ) {
			$end = DateTime::createFromFormat( '!Y-m-d', $filters['date_to'], wp_timezone() );
			$end->modify( '+1 day' );
			$where[] = 'created_at < %s';
			$args[] = get_gmt_from_date( $end->format( 'Y-m-d' ) . ' 00:00:00' );
		}
		$clause = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$clause}";
		$total = $args ? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : (int) $wpdb->get_var( $count_sql );
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$list_args = $args;
		$list_args[] = self::PER_PAGE;
		$list_args[] = $offset;
		$list_sql = "SELECT id, notification_id, order_id, event_type, recipient_type, notification_status, provider_message_id, provider_ret_message, delivery_status, delivery_code, delivery_message, error_code, error_message, created_at FROM {$table} WHERE {$clause} ORDER BY id DESC LIMIT %d OFFSET %d";
		$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_args ) );
		return array( 'total' => $total, 'rows' => is_array( $rows ) ? $rows : array() );
	}

	private static function recipient_label( $value ) {
		$labels = array( 'customer' => 'مشتری حساب‌دار', 'guest_customer' => 'مشتری مهمان', 'manager' => 'مدیر اقامتگاه', 'admin' => 'مدیر سایت', 'system' => 'سیستم' );
		return isset( $labels[ $value ] ) ? $labels[ $value ] : ( '' !== $value ? $value : '—' );
	}

	public static function render() {
		self::guard();
		$filters = self::filters();
		$page = isset( $_GET['log_page'] ) && is_string( $_GET['log_page'] ) ? max( 1, absint( wp_unslash( $_GET['log_page'] ) ) ) : 1;
		$data = self::query( $filters, $page );
		$pages = max( 1, (int) ceil( $data['total'] / self::PER_PAGE ) );
		if ( $page > $pages ) {
			$page = $pages;
			$data = self::query( $filters, $page );
		}
		$events = self::event_labels();
		$statuses = self::status_labels();

		echo '<h2>گزارش پیامک‌ها</h2>';
		echo '<p>این گزارش از تاریخچه مستقل پیامک خوانده می‌شود. شماره موبایل، متن پیامک، کلید API و پاسخ خام درگاه در این صفحه نمایش داده نمی‌شوند.</p>';

		$get = function( $key ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
		};
		$result = $get( 'mtal_sms_logs_result' );
		$count = isset( $_GET['count'] ) && is_string( $_GET['count'] ) ? absint( wp_unslash( $_GET['count'] ) ) : 0;
		$messages = array(
			'deleted_one' => 'رکورد انتخاب‌شده حذف شد.',
			'deleted_bulk' => 'رکوردهای انتخاب‌شده حذف شدند.',
			'deleted_all' => 'تمام رکوردهای تاریخچه حذف شدند.',
			'nothing_selected' => 'هیچ رکوردی برای حذف انتخاب نشده است.',
			'delete_failed' => 'عملیات حذف انجام نشد یا با خطا روبه‌رو شد.',
		);
		if ( isset( $messages[ $result ] ) ) {
			$class = false !== strpos( $result, 'failed' ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $messages[ $result ] );
			if ( $count ) {
				echo ' تعداد: ' . esc_html( MTAL_Persian_Calendar::format_number_persian( $count ) );
			}
			echo '</p></div>';
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( MTAL_Admin_Menu::SETTINGS_SLUG ) . '"><input type="hidden" name="tab" value="' . esc_attr( self::PAGE_TAB ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th><label for="mtal-log-order">شناسه رزرو</label></th><td><input id="mtal-log-order" type="number" min="1" name="order_id" value="' . esc_attr( $filters['order_id'] ?: '' ) . '"></td><th><label for="mtal-log-notification">شناسه اعلان</label></th><td><input id="mtal-log-notification" type="number" min="1" name="notification_id" value="' . esc_attr( $filters['notification_id'] ?: '' ) . '"></td></tr>';
		echo '<tr><th><label for="mtal-log-event">نوع رخداد</label></th><td><select id="mtal-log-event" name="event_type"><option value="">همه</option>';
		foreach ( $events as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $filters['event_type'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td><th><label for="mtal-log-status">وضعیت اعلان</label></th><td><select id="mtal-log-status" name="notification_status"><option value="">همه</option>';
		foreach ( $statuses as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $filters['notification_status'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr><tr><th><label for="mtal-log-recipient">نوع مخاطب</label></th><td><select id="mtal-log-recipient" name="recipient_type"><option value="">همه</option>';
		foreach ( array( 'customer' => 'مشتری', 'manager' => 'مدیر اقامتگاه', 'admin' => 'مدیر سایت', 'system' => 'سیستم' ) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $filters['recipient_type'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td><th>بازه زمانی</th><td><label>از <input type="date" name="date_from" value="' . esc_attr( $filters['date_from'] ) . '"></label> <label>تا <input type="date" name="date_to" value="' . esc_attr( $filters['date_to'] ) . '"></label></td></tr></tbody></table>';
		submit_button( 'اعمال فیلترها', 'secondary', 'filter_action', false );
		$clear = add_query_arg( array( 'page' => MTAL_Admin_Menu::SETTINGS_SLUG, 'tab' => self::PAGE_TAB ), admin_url( 'admin.php' ) );
		echo ' <a class="button" href="' . esc_url( $clear ) . '">پاک‌کردن فیلترها</a></form>';

		echo '<p>تعداد رکوردهای منطبق: <strong>' . esc_html( MTAL_Persian_Calendar::format_number_persian( $data['total'] ) ) . '</strong> — ' . esc_html( self::PER_PAGE ) . ' رکورد در هر صفحه</p>';
		$endpoint = admin_url( 'admin-post.php' );
		echo '<form method="post" action="' . esc_url( $endpoint ) . '"><input type="hidden" name="action" value="mtal_sms_logs_bulk_delete">';
		wp_nonce_field( 'mtal_sms_logs_bulk_delete', 'mtal_sms_logs_nonce' );
		echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="jQuery(this).closest(\'table\').find(\'tbody input.log-select\').prop(\'checked\', this.checked);"></td><th>زمان رخداد</th><th>نوع رخداد</th><th>شناسه رزرو / اعلان</th><th>مخاطب</th><th>وضعیت اعلان</th><th>شناسه پیامیتو</th><th>توضیح فنی پالایش‌شده</th><th>عملیات</th></tr></thead><tbody>';
		if ( ! $data['rows'] ) {
			echo '<tr><td colspan="9">رکوردی برای نمایش وجود ندارد.</td></tr>';
		}
		foreach ( $data['rows'] as $row ) {
			$event = isset( $events[ $row->event_type ] ) ? $events[ $row->event_type ] : $row->event_type;
			$status = isset( $statuses[ $row->notification_status ] ) ? $statuses[ $row->notification_status ] : ( $row->notification_status ?: '—' );
			$local_time = get_date_from_gmt( $row->created_at, 'Y-m-d H:i:s' );
			$details = array();
			if ( $row->error_code ) { $details[] = 'کد خطا: ' . $row->error_code; }
			if ( $row->error_message ) { $details[] = 'خطا: ' . $row->error_message; }
			if ( $row->provider_ret_message ) { $details[] = 'شرح پاسخ Provider: ' . $row->provider_ret_message; }
			if ( $row->delivery_status || null !== $row->delivery_code ) { $details[] = 'وضعیت تحویل: ' . $row->delivery_status . ( null !== $row->delivery_code ? ' (' . $row->delivery_code . ')' : '' ); }
			if ( $row->delivery_message ) { $details[] = 'شرح تحویل: ' . $row->delivery_message; }
			echo '<tr><th scope="row" class="check-column"><input class="log-select" type="checkbox" name="log_ids[]" value="' . esc_attr( $row->id ) . '"><input type="hidden" name="single_nonces[' . esc_attr( $row->id ) . ']" value="' . esc_attr( wp_create_nonce( 'mtal_sms_log_delete_' . absint( $row->id ) ) ) . '"></th>';
			echo '<td>' . esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $local_time, true ) ) . '</td><td>' . esc_html( $event ) . '</td>';
			echo '<td>رزرو: ' . esc_html( $row->order_id ?: '—' ) . '<br>اعلان: ' . esc_html( $row->notification_id ?: '—' ) . '</td><td>' . esc_html( self::recipient_label( $row->recipient_type ) ) . '</td><td>' . esc_html( $status ) . '</td><td>' . esc_html( $row->provider_message_id ?: '—' ) . '</td>';
			echo '<td>' . ( $details ? nl2br( esc_html( implode( "\n", $details ) ) ) : '—' ) . '</td>';
			echo '<td><button type="submit" class="button button-small" name="delete_one" value="' . esc_attr( $row->id ) . '" onclick="return confirm(\'این رکورد از تاریخچه حذف شود؟\');">حذف تکی</button></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( 'حذف رکوردهای انتخاب‌شده', 'secondary', 'bulk_delete', false );
		echo '</form>';

		if ( $pages > 1 ) {
			$base = add_query_arg( array( 'page' => MTAL_Admin_Menu::SETTINGS_SLUG, 'tab' => self::PAGE_TAB ), admin_url( 'admin.php' ) );
			foreach ( $filters as $key => $value ) {
				if ( '' !== $value && 0 !== $value ) { $base = add_query_arg( $key, $value, $base ); }
			}
			$base .= '&log_page=%#%';
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array( 'base' => $base, 'format' => '', 'current' => $page, 'total' => $pages, 'prev_text' => '« قبلی', 'next_text' => 'بعدی »' ) ) ) . '</div></div>';
		}

		echo '<hr><h3>پاک‌کردن کامل تاریخچه</h3><p>این عملیات فقط رکوردهای جدول تاریخچه پیامک‌ها را حذف می‌کند و هیچ اعلان یا موردی را از صف ارسال پیامک حذف نمی‌کند.</p>';
		echo '<form method="post" action="' . esc_url( $endpoint ) . '" onsubmit="return confirm(\'تمام رکوردهای تاریخچه پیامک حذف شوند؟ این عملیات قابل بازگشت نیست.\');"><input type="hidden" name="action" value="mtal_sms_logs_delete_all"><input type="hidden" name="confirm_delete_all" value="yes">';
		wp_nonce_field( 'mtal_sms_logs_delete_all', 'mtal_sms_logs_delete_all_nonce' );
		submit_button( 'حذف همه رکوردهای تاریخچه', 'delete', 'submit', false );
		echo '</form>';
	}
}

MTAL_SMS_Log_Admin::init();
