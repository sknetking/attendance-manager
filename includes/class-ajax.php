<?php
/**
 * Secure AJAX Handlers
 *
 * Handles check-in (with selfie), check-out (with selfie),
 * leave submission (date range), and admin leave approve/reject.
 *
 * @package AttendanceManager
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATM_Ajax {

	private static ?ATM_Ajax $instance = null;

	public static function get_instance(): ATM_Ajax {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_atm_check_in',     array( $this, 'handle_check_in' ) );
		add_action( 'wp_ajax_atm_check_out',    array( $this, 'handle_check_out' ) );
		add_action( 'wp_ajax_atm_submit_leave', array( $this, 'handle_submit_leave' ) );
		add_action( 'wp_ajax_atm_update_leave', array( $this, 'handle_update_leave_status' ) );
	}

	private function send_success( string $message, array $data = array() ): void {
		wp_send_json_success( array_merge( array( 'message' => $message ), $data ) );
	}

	private function send_error( string $message, int $code = 400 ): void {
		wp_send_json_error( array( 'message' => $message ), $code );
	}

	private function now(): DateTime {
		return new DateTime( 'now', wp_timezone() );
	}

	private function process_selfie( int $user_id, string $type ): string {
		$field = ( 'in' === $type ) ? 'selfie_in' : 'selfie_out';

		if ( empty( $_POST[ $field ] ) ) {
			return '';
		}

		$raw = wp_unslash( $_POST[ $field ] );

		if ( strlen( $raw ) < 500 ) {
			return '';
		}

		$path = ATM_DB::save_selfie( $raw, $user_id, $type );
		return $path ?: '';
	}

	public function handle_check_in(): void {
		check_ajax_referer( 'atm_checkin_nonce', 'nonce' );

		if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			$this->send_error( __( 'You are not authorised to perform this action.', 'attendance-manager' ), 403 );
		}

		$user_id = get_current_user_id();
		$now = $this->now();
		$today = $now->format( 'Y-m-d' );
		$time_now = $now->format( 'H:i:s' );

		$daily_limit = get_option( 'atm_daily_punch_limit', 2 );
		$today_punch_count = ATM_DB::get_today_punch_count( $user_id, $today );

		if ( $today_punch_count >= $daily_limit ) {
			$this->send_error(
				sprintf(
					__( 'You have reached your daily punch limit of %d punches. Cannot punch in again today.', 'attendance-manager' ),
					$daily_limit
				)
			);
		}

		$active_shift = ATM_DB::get_active_shift( $user_id, $today );
		if ( $active_shift && empty( $active_shift->check_out_time ) ) {
			$this->send_error( __( 'You have an active shift. Please punch out before starting a new shift.', 'attendance-manager' ) );
		}

		$latitude  = isset( $_POST['latitude'] )  ? sanitize_text_field( wp_unslash( $_POST['latitude'] ) )  : '';
		$longitude = isset( $_POST['longitude'] ) ? sanitize_text_field( wp_unslash( $_POST['longitude'] ) ) : '';

		if ( $latitude  && ! preg_match( '/^-?\d{1,3}(\.\d+)?$/', $latitude ) )  { $latitude  = ''; }
		if ( $longitude && ! preg_match( '/^-?\d{1,3}(\.\d+)?$/', $longitude ) ) { $longitude = ''; }

		$selfie_path = $this->process_selfie( $user_id, 'in' );

		if ( empty( $selfie_path ) ) {
			$this->send_error( __( 'A selfie photo is required to punch in. Please allow camera access and try again.', 'attendance-manager' ) );
		}

		$shift_number = ATM_DB::get_next_shift_number( $user_id, $today );
		$log_id = ATM_DB::create_check_in( $user_id, $today, $time_now, $latitude, $longitude, $selfie_path, $shift_number );

		if ( ! $log_id ) {
			$this->send_error( __( 'Could not record punch-in. Please try again.', 'attendance-manager' ) );
		}

		$this->send_success(
			sprintf(
				__( 'Punched in successfully at %s (Shift #%d of %d).', 'attendance-manager' ),
				esc_html( $time_now ),
				$shift_number,
				$daily_limit
			),
			array(
				'log_id'             => $log_id,
				'time'               => $time_now,
				'selfie_url'         => ATM_DB::get_selfie_url( $selfie_path ),
				'latitude'           => $latitude,
				'longitude'          => $longitude,
				'shift_number'       => $shift_number,
				'punches_remaining'  => $daily_limit - ( $today_punch_count + 1 ),
			)
		);
	}

	public function handle_check_out(): void {
		check_ajax_referer( 'atm_checkin_nonce', 'nonce' );

		if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			$this->send_error( __( 'You are not authorised to perform this action.', 'attendance-manager' ), 403 );
		}

		$user_id = get_current_user_id();
		$log_id  = isset( $_POST['log_id'] ) ? (int) $_POST['log_id'] : 0;

		if ( $log_id <= 0 ) {
			$this->send_error( __( 'Invalid log ID.', 'attendance-manager' ) );
		}

		$now = $this->now();
		$today = $now->format( 'Y-m-d' );

		global $wpdb;
		$table = $wpdb->prefix . ATM_DB::LOGS_TABLE;
		$log = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d AND user_id = %d",
				$log_id,
				$user_id
			)
		);

		if ( ! $log ) {
			$this->send_error( __( 'Attendance record not found.', 'attendance-manager' ), 404 );
		}

		if ( empty( $log->check_in_time ) ) {
			$this->send_error( __( 'This shift has not been started.', 'attendance-manager' ) );
		}

		if ( ! empty( $log->check_out_time ) ) {
			$this->send_error( __( 'This shift has already been completed.', 'attendance-manager' ) );
		}

		$selfie_path = $this->process_selfie( $user_id, 'out' );

		if ( empty( $selfie_path ) ) {
			$this->send_error( __( 'A selfie photo is required to punch out. Please allow camera access and try again.', 'attendance-manager' ) );
		}

		$check_out_time = $now->format( 'H:i:s' );
		$working_hours  = ATM_DB::calculate_working_hours( $log->check_in_time, $check_out_time );

		$updated = ATM_DB::update_check_out( $log_id, $check_out_time, $working_hours, $selfie_path );

		if ( ! $updated ) {
			$this->send_error( __( 'Could not record punch-out. Please try again.', 'attendance-manager' ) );
		}

		$daily_limit = get_option( 'atm_daily_punch_limit', 2 );
		$punches_used = ATM_DB::get_today_punch_count( $user_id, $today );

		$this->send_success(
			sprintf(
				__( 'Punched out at %1$s. You worked %2$s hours this shift.', 'attendance-manager' ),
				esc_html( $check_out_time ),
				esc_html( number_format( $working_hours, 2 ) )
			),
			array(
				'check_out_time'           => $check_out_time,
				'working_hours'            => $working_hours,
				'selfie_url'               => ATM_DB::get_selfie_url( $selfie_path ),
				'remaining_punches_allowed' => $daily_limit - $punches_used,
			)
		);
	}

	public function handle_submit_leave(): void {
		check_ajax_referer( 'atm_leave_nonce', 'nonce' );

		if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			$this->send_error( __( 'You are not authorised to perform this action.', 'attendance-manager' ), 403 );
		}

		$user_id       = get_current_user_id();
		$leave_date    = isset( $_POST['leave_date'] )    ? sanitize_text_field( wp_unslash( $_POST['leave_date'] ) )    : '';
		$leave_date_to = isset( $_POST['leave_date_to'] ) ? sanitize_text_field( wp_unslash( $_POST['leave_date_to'] ) ) : '';
		$leave_type    = isset( $_POST['leave_type'] )    ? sanitize_text_field( wp_unslash( $_POST['leave_type'] ) )    : '';
		$reason        = isset( $_POST['reason'] )        ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) )    : '';

		$date_from_obj = DateTime::createFromFormat( 'Y-m-d', $leave_date );
		if ( ! $date_from_obj || $date_from_obj->format( 'Y-m-d' ) !== $leave_date ) {
			$this->send_error( __( 'Please provide a valid start date.', 'attendance-manager' ) );
		}

		if ( empty( $leave_date_to ) ) {
			$leave_date_to = $leave_date;
		} else {
			$date_to_obj = DateTime::createFromFormat( 'Y-m-d', $leave_date_to );
			if ( ! $date_to_obj || $date_to_obj->format( 'Y-m-d' ) !== $leave_date_to ) {
				$this->send_error( __( 'Please provide a valid end date.', 'attendance-manager' ) );
			}
			if ( $date_to_obj < $date_from_obj ) {
				$this->send_error( __( 'End date cannot be before start date.', 'attendance-manager' ) );
			}
		}

		$allowed_types = array( 'full_day', 'half_day' );
		if ( ! in_array( $leave_type, $allowed_types, true ) ) {
			$this->send_error( __( 'Invalid leave type selected.', 'attendance-manager' ) );
		}

		$leave_id = ATM_DB::create_leave_request( $user_id, $leave_date, $leave_date_to, $leave_type, $reason );

		if ( ! $leave_id ) {
			$this->send_error( __( 'Could not submit leave request. Please try again.', 'attendance-manager' ) );
		}

		$this->send_success(
			__( 'Your leave request has been submitted and is pending approval.', 'attendance-manager' ),
			array( 'leave_id' => $leave_id )
		);
	}

	public function handle_update_leave_status(): void {
		check_ajax_referer( 'atm_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			$this->send_error( __( 'You are not authorised to perform this action.', 'attendance-manager' ), 403 );
		}

		$leave_id = isset( $_POST['leave_id'] ) ? (int) $_POST['leave_id'] : 0;
		$status   = isset( $_POST['status'] )   ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

		if ( $leave_id <= 0 ) {
			$this->send_error( __( 'Invalid leave request ID.', 'attendance-manager' ) );
		}

		if ( ! in_array( $status, array( 'approved', 'rejected' ), true ) ) {
			$this->send_error( __( 'Invalid status value.', 'attendance-manager' ) );
		}

		$updated = ATM_DB::update_leave_status( $leave_id, $status );

		if ( ! $updated ) {
			$this->send_error( __( 'Could not update leave status. Please try again.', 'attendance-manager' ) );
		}

		$this->send_success(
			sprintf(
				__( 'Leave request has been %s.', 'attendance-manager' ),
				esc_html( $status )
			),
			array(
				'leave_id' => $leave_id,
				'status'   => $status,
			)
		);
	}
}