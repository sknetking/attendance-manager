<?php
/**
 * Database Schema and CRUD Operations
 *
 * @package AttendanceManager
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATM_DB {

	const LOGS_TABLE           = 'attendance_logs';
	const LEAVES_TABLE         = 'attendance_leaves';
	const SCHEMA_VERSION_OPTION = 'atm_db_version';
	const SCHEMA_VERSION       = '1.1';

	// -------------------------------------------------------------------------
	// Activation / Deactivation
	// -------------------------------------------------------------------------

	public static function install(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$logs_table      = $wpdb->prefix . self::LOGS_TABLE;
		$leaves_table    = $wpdb->prefix . self::LEAVES_TABLE;

		$extra_log_columns    = '';
		$extra_log_cols_array = apply_filters( 'atm_attendance_logs_extra_columns', array() );
		if ( ! empty( $extra_log_cols_array ) ) {
			$extra_log_columns = ',  ' . implode( ',  ', array_map( 'sanitize_text_field', $extra_log_cols_array ) );
		}

		/*
		 * wp_attendance_logs
		 * punch_in_selfie / punch_out_selfie store relative paths under wp-content/uploads/atm-selfies/.
		 */
		$sql_logs = "CREATE TABLE {$logs_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			log_date DATE NOT NULL,
			check_in_time TIME NULL DEFAULT NULL,
			check_out_time TIME NULL DEFAULT NULL,
			latitude VARCHAR(50) NULL DEFAULT NULL,
			longitude VARCHAR(50) NULL DEFAULT NULL,
			working_hours DECIMAL(5,2) NULL DEFAULT NULL,
			punch_in_selfie VARCHAR(255) NULL DEFAULT NULL,
			punch_out_selfie VARCHAR(255) NULL DEFAULT NULL{$extra_log_columns},
			PRIMARY KEY (id),
			KEY user_id (user_id),
			KEY log_date (log_date)
		) {$charset_collate};";

		/*
		 * wp_attendance_leaves
		 * leave_date_to allows date-range leave requests.
		 */
		$sql_leaves = "CREATE TABLE {$leaves_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			leave_date DATE NOT NULL,
			leave_date_to DATE NULL DEFAULT NULL,
			leave_type VARCHAR(50) NOT NULL DEFAULT 'full_day',
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			reason TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY user_id (user_id),
			KEY status (status)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_logs );
		dbDelta( $sql_leaves );

		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION );

		if ( ! get_role( 'employee' ) ) {
			add_role( 'employee', __( 'Employee', 'attendance-manager' ), array( 'read' => true ) );
		}
	}

	public static function deactivate(): void {}

	// -------------------------------------------------------------------------
	// Attendance Logs — CRUD
	// -------------------------------------------------------------------------

	public static function get_log_for_date( int $user_id, string $date ): ?object {
		global $wpdb;
		$table = $wpdb->prefix . self::LOGS_TABLE;

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d AND log_date = %s LIMIT 1",
				$user_id,
				$date
			)
		);
	}

	/**
	 * Creates a new punch-in record.
	 *
	 * @param int    $user_id         WordPress user ID.
	 * @param string $date            'Y-m-d'.
	 * @param string $time            'H:i:s'.
	 * @param string $latitude        Optional GPS latitude.
	 * @param string $longitude       Optional GPS longitude.
	 * @param string $selfie_filename Relative selfie path (year/month/file.jpg).
	 * @return int|false
	 */
	public static function create_check_in( int $user_id, string $date, string $time, string $latitude = '', string $longitude = '', string $selfie_filename = '' ) {
		global $wpdb;
		$table = $wpdb->prefix . self::LOGS_TABLE;

		$result = $wpdb->insert(
			$table,
			array(
				'user_id'         => $user_id,
				'log_date'        => $date,
				'check_in_time'   => $time,
				'latitude'        => sanitize_text_field( $latitude ),
				'longitude'       => sanitize_text_field( $longitude ),
				'punch_in_selfie' => sanitize_file_name( $selfie_filename ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return $result ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Updates punch-out time, working hours, and selfie.
	 *
	 * @param int    $log_id          Row ID.
	 * @param string $check_out       'H:i:s'.
	 * @param float  $working_hours   Decimal hours.
	 * @param string $selfie_filename Relative selfie path.
	 * @return bool
	 */
	public static function update_check_out( int $log_id, string $check_out, float $working_hours, string $selfie_filename = '' ): bool {
		global $wpdb;
		$table = $wpdb->prefix . self::LOGS_TABLE;

		$result = $wpdb->update(
			$table,
			array(
				'check_out_time'   => $check_out,
				'working_hours'    => $working_hours,
				'punch_out_selfie' => sanitize_file_name( $selfie_filename ),
			),
			array( 'id' => $log_id ),
			array( '%s', '%f', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	public static function get_logs_by_user( int $user_id, int $limit = 30 ): array {
		global $wpdb;
		$table = $wpdb->prefix . self::LOGS_TABLE;

		if ( $limit > 0 ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE user_id = %d ORDER BY log_date DESC LIMIT %d",
					$user_id,
					$limit
				)
			);
		}

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d ORDER BY log_date DESC",
				$user_id
			)
		);
	}

	public static function count_days_present( int $user_id, string $date_from, string $date_to ): int {
		global $wpdb;
		$table = $wpdb->prefix . self::LOGS_TABLE;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table}
				 WHERE user_id = %d AND log_date BETWEEN %s AND %s AND check_in_time IS NOT NULL",
				$user_id,
				$date_from,
				$date_to
			)
		);
	}

	public static function get_all_logs_for_range( string $date_from, string $date_to ): array {
		global $wpdb;
		$table = $wpdb->prefix . self::LOGS_TABLE;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE log_date BETWEEN %s AND %s ORDER BY user_id ASC, log_date DESC",
				$date_from,
				$date_to
			)
		);
	}

	// -------------------------------------------------------------------------
	// Leave Requests — CRUD
	// -------------------------------------------------------------------------

	/**
	 * Creates a leave request with optional date range.
	 *
	 * @param int    $user_id      WP user ID.
	 * @param string $leave_date   Start date 'Y-m-d'.
	 * @param string $leave_date_to End date 'Y-m-d' (same as start for single day).
	 * @param string $leave_type   'full_day'|'half_day'.
	 * @param string $reason       Reason text.
	 * @return int|false
	 */
	public static function create_leave_request( int $user_id, string $leave_date, string $leave_date_to, string $leave_type, string $reason ) {
		global $wpdb;
		$table = $wpdb->prefix . self::LEAVES_TABLE;

		$result = $wpdb->insert(
			$table,
			array(
				'user_id'       => $user_id,
				'leave_date'    => $leave_date,
				'leave_date_to' => $leave_date_to ?: $leave_date,
				'leave_type'    => sanitize_text_field( $leave_type ),
				'status'        => 'pending',
				'reason'        => sanitize_textarea_field( $reason ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return $result ? (int) $wpdb->insert_id : false;
	}

	public static function update_leave_status( int $leave_id, string $status ): bool {
		global $wpdb;
		$table   = $wpdb->prefix . self::LEAVES_TABLE;
		$allowed = array( 'pending', 'approved', 'rejected' );

		if ( ! in_array( $status, $allowed, true ) ) {
			return false;
		}

		$result = $wpdb->update(
			$table,
			array( 'status' => $status ),
			array( 'id'     => $leave_id ),
			array( '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	public static function get_all_leave_requests( string $status = '' ): array {
		global $wpdb;
		$table = $wpdb->prefix . self::LEAVES_TABLE;

		if ( ! empty( $status ) ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE status = %s ORDER BY created_at DESC",
					$status
				)
			);
		}

		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC" );
	}

	public static function get_leave_requests_by_user( int $user_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . self::LEAVES_TABLE;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d ORDER BY leave_date DESC",
				$user_id
			)
		);
	}

	// -------------------------------------------------------------------------
	// Selfie Image Helpers
	// -------------------------------------------------------------------------

	/**
	 * Saves a base64 selfie data URI to uploads/atm-selfies/YYYY/MM/.
	 *
	 * @param string $base64_data Full data URI from canvas.toDataURL().
	 * @param int    $user_id     WP user ID.
	 * @param string $type        'in' or 'out'.
	 * @return string|false       Relative path on success, false on failure.
	 */
	public static function save_selfie( string $base64_data, int $user_id, string $type ) {
		if ( ! preg_match( '/^data:(image\/(jpeg|png));base64,(.+)$/s', $base64_data, $matches ) ) {
			return false;
		}

		$mime_type = $matches[1];
		$extension = ( 'image/png' === $mime_type ) ? 'png' : 'jpg';
		$raw_data  = base64_decode( $matches[3], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

		if ( false === $raw_data || strlen( $raw_data ) < 100 ) {
			return false;
		}

		// Cap at 5 MB.
		if ( strlen( $raw_data ) > 5 * 1024 * 1024 ) {
			return false;
		}

		$upload_dir = wp_upload_dir();
		$base_dir   = trailingslashit( $upload_dir['basedir'] ) . 'atm-selfies';
		$dated_dir  = $base_dir . DIRECTORY_SEPARATOR . gmdate( 'Y' ) . DIRECTORY_SEPARATOR . gmdate( 'm' );

		if ( ! wp_mkdir_p( $dated_dir ) ) {
			return false;
		}

		// Security: prevent PHP execution inside upload folder.
		$htaccess = $base_dir . DIRECTORY_SEPARATOR . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "<FilesMatch \"\\.php$\">\n  Deny from all\n</FilesMatch>\n" ); // phpcs:ignore
		}

		$filename = sprintf( 'uid_%d_%s_%s.%s', $user_id, sanitize_key( $type ), gmdate( 'YmdHis' ), $extension );
		$filepath = $dated_dir . DIRECTORY_SEPARATOR . $filename;
		$written  = file_put_contents( $filepath, $raw_data ); // phpcs:ignore

		if ( false === $written || 0 === $written ) {
			return false;
		}

		return gmdate( 'Y' ) . '/' . gmdate( 'm' ) . '/' . $filename;
	}

	/**
 * Returns the root-relative URL of a stored selfie.
 *
 * @param string $relative_path e.g. '2024/06/uid_1_in_20240601120000.jpg'.
 * @return string
 */
/**
 * Returns the root-relative URL of a stored selfie with forced date slashes.
 *
 * @param string $relative_path e.g. '202605uid_1...' or '2026/05/uid_1...'
 * @return string
 */
		public static function get_selfie_url( string $relative_path ): string {
			if ( empty( $relative_path ) ) {
				return '';
			}

			// 1. If slashes are missing (e.g., 202605uid_), fix them to become 2026/05/uid_
			if ( preg_match( '/^(\d{4})(\d{2})/', $relative_path, $matches ) ) {
				// Only fix it if it doesn't already have a slash after the year
				if ( ! str_contains( $relative_path, '/' ) ) {
					$relative_path = $matches[1] . '/' . $matches[2] . '/' . substr( $relative_path, 6 );
				}
			}

			$upload_dir = wp_upload_dir();

			// 2. Build the full URL safely
			$full_url = trailingslashit( $upload_dir['baseurl'] ) . 'atm-selfies/' . ltrim( $relative_path, '/' );

			// 3. Convert to root-relative format (/wp-content/...)
			return wp_make_link_relative( $full_url );
		}

	// -------------------------------------------------------------------------
	// Helper Utilities
	// -------------------------------------------------------------------------

	public static function calculate_working_hours( string $check_in, string $check_out ): float {
		$tz     = wp_timezone();
		$date   = ( new DateTime( 'today', $tz ) )->format( 'Y-m-d' );
		$in_dt  = new DateTime( "{$date} {$check_in}", $tz );
		$out_dt = new DateTime( "{$date} {$check_out}", $tz );

		if ( $out_dt <= $in_dt ) {
			$out_dt->modify( '+1 day' );
		}

		$diff_seconds = $out_dt->getTimestamp() - $in_dt->getTimestamp();
		return round( $diff_seconds / 3600, 2 );
	}

	public static function count_working_days_this_month(): int {
		$tz    = wp_timezone();
		$today = new DateTime( 'now', $tz );
		$start = new DateTime( $today->format( 'Y-m-01' ), $tz );
		$count = 0;

		while ( $start <= $today ) {
			$dow        = (int) $start->format( 'N' );
			$is_workday = ( $dow < 6 );

			/** @param bool $is_workday @param DateTime $date */
			$is_workday = apply_filters( 'atm_is_working_day', $is_workday, clone $start );

			if ( $is_workday ) {
				$count++;
			}
			$start->modify( '+1 day' );
		}

		return $count;
	}
}