<?php
/**
 * Employee Frontend Portal
 *
 * Registers the [employee_attendance_portal] shortcode.
 * Includes: Punch In/Out with live selfie camera, Flatpickr date-range leave form,
 * and personal attendance + leave history tables inside a modern tabbed layout.
 *
 * @package AttendanceManager
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATM_Employee {

	private static ?ATM_Employee $instance = null;

	public static function get_instance(): ATM_Employee {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_shortcode( 'employee_attendance_portal', array( $this, 'render_portal' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	public function enqueue_assets(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		// Flatpickr (date-range picker).
		wp_enqueue_style(
			'flatpickr',
			'https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css',
			array(),
			'4.6.13'
		);
		wp_enqueue_script(
			'flatpickr',
			'https://cdn.jsdelivr.net/npm/flatpickr',
			array(),
			'4.6.13',
			true
		);

		wp_enqueue_style(
			'atm-frontend-style',
			ATM_PLUGIN_URL . 'assets/css/style.css',
			array( 'flatpickr' ),
			ATM_VERSION
		);

		wp_enqueue_script(
			'atm-frontend-script',
			ATM_PLUGIN_URL . 'assets/js/script.js',
			array( 'jquery', 'flatpickr' ),
			ATM_VERSION,
			true
		);

		wp_localize_script(
			'atm-frontend-script',
			'atm_frontend',
			array(
				'ajax_url'      => admin_url( 'admin-ajax.php' ),
				'checkin_nonce' => wp_create_nonce( 'atm_checkin_nonce' ),
				'leave_nonce'   => wp_create_nonce( 'atm_leave_nonce' ),
				'i18n'          => array(
					'punching_in'               => __( 'Opening camera…', 'attendance-manager' ),
					'punching_out'              => __( 'Opening camera…', 'attendance-manager' ),
					'geo_denied'                => __( 'Location access denied. Proceeding without coordinates.', 'attendance-manager' ),
					'geo_unavailable'           => __( 'Geolocation not supported by your browser.', 'attendance-manager' ),
					'submitting'                => __( 'Submitting…', 'attendance-manager' ),
					'error'                     => __( 'An error occurred. Please try again.', 'attendance-manager' ),
					'camera_denied'             => __( 'Camera access was denied.', 'attendance-manager' ),
					'camera_unavailable'        => __( 'Camera is not available on this device.', 'attendance-manager' ),
					'camera_permission_title'   => __( 'Camera Access Needed', 'attendance-manager' ),
					'camera_permission_heading' => __( 'Allow Camera Access', 'attendance-manager' ),
					'camera_permission_body'    => __( 'This app needs your camera to take a selfie for attendance verification. Click <strong>Allow</strong> when your browser asks for permission.', 'attendance-manager' ),
					'camera_waiting'            => __( 'Waiting for your response…', 'attendance-manager' ),
					'take_selfie'               => __( 'Take Selfie', 'attendance-manager' ),
					'retake'                    => __( 'Retake', 'attendance-manager' ),
					'confirm_punch_in'          => __( 'Confirm Punch In', 'attendance-manager' ),
					'confirm_punch_out'         => __( 'Confirm Punch Out', 'attendance-manager' ),
					'processing'                => __( 'Processing…', 'attendance-manager' ),
					'cancel'                    => __( 'Cancel', 'attendance-manager' ),
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Shortcode
	// -------------------------------------------------------------------------

	public function render_portal(): string {
		if ( ! is_user_logged_in() ) {
			return $this->render_login_prompt();
		}

		$user_id    = get_current_user_id();
		$tz         = wp_timezone();
		$now        = new DateTime( 'now', $tz );
		$today      = $now->format( 'Y-m-d' );

		$today_log   = ATM_DB::get_log_for_date( $user_id, $today );
		$checked_in  = ! empty( $today_log->check_in_time );
		$checked_out = ! empty( $today_log->check_out_time );

		$personal_logs  = ATM_DB::get_logs_by_user( $user_id, 30 );
		$leave_requests = ATM_DB::get_leave_requests_by_user( $user_id );

		ob_start();
		?>
<style>
        .container {
        max-width: 100% !important;
    }
</style>
          <div class="max-w-7xl mx-auto">
			<div class="grid grid-cols-1 md:grid-cols-[280px_1fr] mb-12 min-h-[650px] bg-slate-50 border border-slate-200 rounded-2xl overflow-hidden font-sans antialiased" id="atm-portal">
			
			<!-- ── SIDEBAR NAVIGATION LEFT ──────────────────────────── -->
			<aside class="bg-white border-b md:border-b-0 md:border-r border-slate-200 flex flex-col p-6">
				<!-- Brand Header Display -->
				<div class="flex items-center gap-4 pb-6 border-b border-slate-100 mb-6">
					<div class="relative w-12 h-12 shrink-0">
						<?php echo get_avatar( $user_id, 48, '', '', array( 'class' => 'rounded-xl object-cover border-2 border-slate-100 shadow-sm' ) ); ?>
					</div>
					<div class="min-w-0">
						<h3 class="text-sm font-bold text-slate-800 truncate leading-snug"><?php echo esc_html( wp_get_current_user()->display_name ); ?></h3>
						<p class="text-xs text-slate-400 font-medium tracking-wide mt-0.5"><?php esc_html_e( 'Prime Pest Control', 'attendance-manager' ); ?></p>
					</div>
				</div>

				<!-- Navigation Actions -->
				<nav class="flex flex-col gap-1 flex-1">
					<button class="atm-tab-trigger flex items-center gap-3 w-full px-4 py-3 text-sm font-semibold rounded-xl text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-all active-tab" data-target="tab-attendance">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-[18px] h-[18px]">
							<path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
						</svg>
						<?php esc_html_e( 'Time Tracking', 'attendance-manager' ); ?>
					</button>
					
					<button class="atm-tab-trigger flex items-center gap-3 w-full px-4 py-3 text-sm font-semibold rounded-xl text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-all" data-target="tab-leave">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-[18px] h-[18px]">
							<path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" />
						</svg>
						<?php esc_html_e( 'Request Leave', 'attendance-manager' ); ?>
					</button>

					<button class="atm-tab-trigger flex items-center gap-3 w-full px-4 py-3 text-sm font-semibold rounded-xl text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-all" data-target="tab-history">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-[18px] h-[18px]">
							<path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2Z" />
						</svg>
						<?php esc_html_e( 'Attendance History', 'attendance-manager' ); ?>
					</button>

					<button class="atm-tab-trigger flex items-center gap-3 w-full px-4 py-3 text-sm font-semibold rounded-xl text-slate-600 hover:bg-slate-50 hover:text-slate-900 transition-all" data-target="tab-leave-status">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-[18px] h-[18px]">
							<path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
						</svg>
						<?php esc_html_e( 'Leave Requests', 'attendance-manager' ); ?>
					</button>
				</nav>

				<!-- Sidebar Action Log Out Layout Element -->
				<div class="pt-4 border-t border-slate-100 mt-auto">
					<a href="<?php echo esc_url( wp_logout_url( get_permalink() ) ); ?>" class="flex items-center gap-3 px-4 py-3 text-sm font-semibold text-[#d7361b] hover:bg-red-50 rounded-xl transition-colors duration-150">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-[18px] h-[18px]">
							<path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
						</svg>
						<?php esc_html_e( 'Log Out', 'attendance-manager' ); ?>
					</a>
				</div>
			</aside>

			<!-- ── MAIN DISPLAY RIGHT CANVAS ───────────────────────── -->
			<main class="p-6 md:p-8 flex flex-col overflow-hidden">
				
				<!-- Canvas Dynamic Floating Header Display Meta Bar -->
				<header class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-5 border-b border-slate-200 mb-6 p-4">
					<div>
						<p class="text-xs font-bold text-slate-400 uppercase tracking-widest"><?php esc_html_e( 'Current Date & Time', 'attendance-manager' ); ?></p>
						 <p class="text-sm font-semibold text-slate-700 mt-0.5">
							<?php 
							// Fix: Use DateTime format directly or current_time()
							echo esc_html( $now->format( get_option( 'date_format' ) . ' — ' . get_option( 'time_format' ) ) ); 
							?>
						</p>
					</div>
					
					<!-- Live Header Operational State Badge Indicator Elements -->
					<div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-white border border-slate-200 shadow-sm self-start sm:self-auto">
						<?php if ( $checked_in && ! $checked_out ) : ?>
							<span class="w-2 h-2 rounded-full bg-[#d7361b] animate-pulse"></span>
							<span class="text-xs font-bold text-slate-700"><?php esc_html_e( 'On Duty', 'attendance-manager' ); ?></span>
						<?php elseif ( $checked_in && $checked_out ) : ?>
							<span class="w-2 h-2 rounded-full bg-[#a2d149]"></span>
							<span class="text-xs font-bold text-slate-700"><?php esc_html_e( 'Shift Completed', 'attendance-manager' ); ?></span>
						<?php else : ?>
							<span class="w-2 h-2 rounded-full bg-slate-300"></span>
							<span class="text-xs font-bold text-slate-500"><?php esc_html_e( 'Off Duty', 'attendance-manager' ); ?></span>
						<?php endif; ?>
					</div>
				</header>

				<!-- Global Async Alert Notification Output Node Context Wrapper -->
				<div id="atm-message" class="p-4 mb-6 text-sm font-semibold rounded-xl bg-white border border-slate-200 hidden" role="alert"></div>

				<!-- ── TAB CONTENT PAGE #1: ATTENDANCE SYSTEM CONTROLLER ── -->
				<div id="tab-attendance" class="atm-tab-panel">
					<div class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
						<div class="mb-6">
							<h3 class="text-lg font-bold text-slate-800"><?php esc_html_e( 'Daily Attendance', 'attendance-manager' ); ?></h3>
							<p class="text-xs font-medium text-slate-400 mt-0.5"><?php esc_html_e( 'Punch in and out with photo verification.', 'attendance-manager' ); ?></p>
						</div>

						<?php if ( $checked_in && $checked_out ) : ?>
							<!-- State: Complete Operational Parameters Logged Out -->
							<div class="grid grid-cols-1 sm:grid-cols-3 gap-4 p-4 rounded-xl bg-slate-50 border border-slate-100 mb-6">
								<div class="flex flex-col gap-1">
									<span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider"><?php esc_html_e( 'Punch In', 'attendance-manager' ); ?></span>
									<span class="text-sm font-bold text-slate-700"><?php echo esc_html( $today_log->check_in_time ); ?></span>
								</div>
								<div class="flex flex-col gap-1">
									<span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider"><?php esc_html_e( 'Punch Out', 'attendance-manager' ); ?></span>
									<span class="text-sm font-bold text-slate-700"><?php echo esc_html( $today_log->check_out_time ); ?></span>
								</div>
								<div class="flex flex-col gap-1">
									<span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider"><?php esc_html_e( 'Total Hours', 'attendance-manager' ); ?></span>
									<span class="text-sm font-bold text-slate-800"><?php echo esc_html( number_format( (float) $today_log->working_hours, 2 ) ); ?> hrs</span>
								</div>
							</div>

							<!-- Display Saved Static Snapshots -->
							<div class="flex flex-wrap gap-4 mb-6">
								<?php if ( $today_log->punch_in_selfie ) : ?>
									<div class="flex flex-col gap-1.5">
										<span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider"><?php esc_html_e( 'Punch In Photo', 'attendance-manager' ); ?></span>
										<a href="<?php echo esc_url( ATM_DB::get_selfie_url( $today_log->punch_in_selfie ) ); ?>" target="_blank" rel="noopener" class="block w-24 h-24 rounded-lg overflow-hidden border border-slate-200 hover:opacity-90 transition-opacity">
											<img src="<?php echo esc_url( ATM_DB::get_selfie_url( $today_log->punch_in_selfie ) ); ?>" class="w-full h-full object-cover" alt="Punch In Snapshot">
										</a>
									</div>
								<?php endif; ?>
								<?php if ( $today_log->punch_out_selfie ) : ?>
									<div class="flex flex-col gap-1.5">
										<span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider"><?php esc_html_e( 'Punch Out Photo', 'attendance-manager' ); ?></span>
										<a href="<?php echo esc_url( ATM_DB::get_selfie_url( $today_log->punch_out_selfie ) ); ?>" target="_blank" rel="noopener" class="block w-24 h-24 rounded-lg overflow-hidden border border-slate-200 hover:opacity-90 transition-opacity">
											<img src="<?php echo esc_url( ATM_DB::get_selfie_url( $today_log->punch_out_selfie ) ); ?>" class="w-full h-full object-cover" alt="Punch Out Snapshot">
										</a>
									</div>
								<?php endif; ?>
							</div>
							<p class="text-sm font-semibold text-[#a2d149] bg-green-50/50 border border-green-100 px-4 py-3 rounded-xl inline-flex items-center gap-2"><?php esc_html_e( '✓ Today\'s attendance has been recorded.', 'attendance-manager' ); ?></p>

						<?php elseif ( $checked_in ) : ?>
							<!-- State: Active Operational Parameters Frame Waiting Logout -->
							<div class="p-4 rounded-xl bg-slate-50 border border-slate-100 mb-6 inline-flex flex-col gap-1">
								<span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider"><?php esc_html_e( 'Punch In At', 'attendance-manager' ); ?></span>
								<span class="text-sm font-bold text-slate-700"><?php echo esc_html( $today_log->check_in_time ); ?></span>
							</div>
							
							<?php if ( $today_log->punch_in_selfie ) : ?>
								<div class="mb-6 flex flex-col gap-1.5">
									<span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider"><?php esc_html_e( 'Punch In Photo', 'attendance-manager' ); ?></span>
									<a href="<?php echo esc_url( ATM_DB::get_selfie_url( $today_log->punch_in_selfie ) ); ?>" target="_blank" rel="noopener" class="block w-24 h-24 rounded-lg overflow-hidden border border-slate-200">
										<img src="<?php echo esc_url( ATM_DB::get_selfie_url( $today_log->punch_in_selfie ) ); ?>" class="w-full h-full object-cover" alt="Session Tracking">
									</a>
								</div>
							<?php endif; ?>

							<p class="text-xs font-semibold text-slate-400 mb-4"><?php esc_html_e( 'Please take a selfie to clock out and complete your shift.', 'attendance-manager' ); ?></p>
							<button id="atm-action-btn" class="inline-flex items-center gap-2 justify-center px-5 py-3 text-sm font-bold text-white bg-[#d7361b] hover:bg-[#c02f16] shadow-sm rounded-xl transition-all" data-action="checkout" data-log-id="<?php echo esc_attr( $today_log->id ); ?>">
								<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-4 h-4"><path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316A2.192 2.192 0 0 0 14.502 4h-5.004c-.53 0-1.024.195-1.408.531l-.822 1.316ZM12 10.5a3.75 3.75 0 1 0 0 7.5 3.75 3.75 0 0 0 0-7.5ZM19.5 10.5h.008v.008h-.008V10.5Z" /></svg>
								<?php esc_html_e( 'Punch Out', 'attendance-manager' ); ?>
							</button>

						<?php else : ?>
							<!-- State: System Offline Missing Core Logs Frame Matrix -->
							<p class="text-xs font-semibold text-slate-400 mb-4"><?php esc_html_e( 'Please take a selfie and allow location access to clock in.', 'attendance-manager' ); ?></p>
							<button id="atm-action-btn" class="inline-flex items-center gap-2 justify-center px-5 py-3 text-sm font-bold text-white bg-[#a2d149] hover:bg-[#92be40] shadow-sm rounded-xl transition-all" data-action="checkin">
								<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-4 h-4"><path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316A2.192 2.192 0 0 0 14.502 4h-5.004c-.53 0-1.024.195-1.408.531l-.822 1.316ZM12 10.5a3.75 3.75 0 1 0 0 7.5 3.75 3.75 0 0 0 0-7.5ZM19.5 10.5h.008v.008h-.008V10.5Z" /></svg>
								<?php esc_html_e( 'Punch In', 'attendance-manager' ); ?>
							</button>
						<?php endif; ?>
					</div>
				</div>

				<!-- ── TAB CONTENT PAGE #2: LEAVE ALLOCATION MANAGEMENT ── -->
				<div id="tab-leave" class="atm-tab-panel hidden">
					<div class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
						<div class="mb-6">
							<h3 class="text-lg font-bold text-slate-800"><?php esc_html_e( 'Request Leave', 'attendance-manager' ); ?></h3>
							<p class="text-xs font-medium text-slate-400 mt-0.5"><?php esc_html_e( 'Submit a request for paid time off or absence.', 'attendance-manager' ); ?></p>
						</div>
						
						<form id="atm-leave-form" class="space-y-5" novalidate>
							<div>
								<label class="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-2"><?php esc_html_e( 'Date Range', 'attendance-manager' ); ?></label>
								<div class="flex items-center gap-2 max-w-xl">
									<input type="text" id="atm-leave-date-from" name="leave_date" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 text-sm font-medium text-slate-700 outline-none focus:border-[#a2d149] focus:bg-white transition-colors" placeholder="<?php esc_attr_e( 'Start Date', 'attendance-manager' ); ?>" readonly required>
									<span class="text-slate-400 font-bold px-1">→</span>
									<input type="text" id="atm-leave-date-to" name="leave_date_to" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 text-sm font-medium text-slate-700 outline-none focus:border-[#a2d149] focus:bg-white transition-colors" placeholder="<?php esc_attr_e( 'End Date', 'attendance-manager' ); ?>" readonly>
								</div>
								<p class="text-[11px] font-medium text-slate-400 mt-1.5"><?php esc_html_e( 'Select a single day or a date range for your request.', 'attendance-manager' ); ?></p>
							</div>

							<div>
								<label for="atm-leave-type" class="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-2"><?php esc_html_e( 'Leave Type', 'attendance-manager' ); ?></label>
								<select id="atm-leave-type" name="leave_type" class="w-full max-w-xl bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 text-sm font-semibold text-slate-700 outline-none focus:border-[#a2d149] focus:bg-white transition-colors">
									<option value="full_day"><?php esc_html_e( 'Full Day', 'attendance-manager' ); ?></option>
									<option value="half_day"><?php esc_html_e( 'Half Day', 'attendance-manager' ); ?></option>
								</select>
							</div>

							<div>
								<label for="atm-leave-reason" class="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-2"><?php esc_html_e( 'Reason', 'attendance-manager' ); ?></label>
								<textarea id="atm-leave-reason" name="reason" rows="4" class="w-full max-w-xl bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 text-sm font-medium text-slate-700 outline-none focus:border-[#a2d149] focus:bg-white transition-colors" placeholder="<?php esc_attr_e( 'Please provide a reason for your time off request…', 'attendance-manager' ); ?>"></textarea>
							</div>

							<div id="atm-leave-message" class="p-4 text-sm font-semibold rounded-xl bg-white border border-slate-200 hidden"></div>
							
							<button type="submit" class="px-5 py-3 text-sm font-bold text-white bg-[#a2d149] hover:bg-[#92be40] shadow-sm rounded-xl transition-colors">
								<?php esc_html_e( 'Submit Request', 'attendance-manager' ); ?>
							</button>
						</form>
					</div>
				</div>

				<!-- ── TAB CONTENT PAGE #3: DETAILED ATTENDANCE HISTORY LIST ── -->
				<div id="tab-history" class="atm-tab-panel hidden">
					<div class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
						<div class="mb-6">
							<h3 class="text-lg font-bold text-slate-800"><?php esc_html_e( 'Attendance History', 'attendance-manager' ); ?></h3>
							<p class="text-xs font-medium text-slate-400 mt-0.5"><?php esc_html_e( 'Your clock in/out records from the past 30 days.', 'attendance-manager' ); ?></p>
						</div>

						<?php if ( empty( $personal_logs ) ) : ?>
							<p class="text-sm font-semibold text-slate-400 py-6 text-center bg-slate-50/50 rounded-xl border border-dashed border-slate-200"><?php esc_html_e( 'No attendance records found.', 'attendance-manager' ); ?></p>
						<?php else : ?>
							<div class="w-full overflow-x-auto border border-slate-200 rounded-xl">
								<table class="w-full border-collapse text-left text-xs font-medium text-slate-500">
									<thead>
										<tr class="bg-slate-50 border-b border-slate-200 font-bold text-slate-700 uppercase tracking-wider text-[10px]">
											<th class="px-4 py-3"><?php esc_html_e( 'Date', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'Status', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'Punch In', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'Punch Out', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'Total Hours', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3 text-center"><?php esc_html_e( 'Photos', 'attendance-manager' ); ?></th>
										</tr>
									</thead>
									<tbody class="divide-y divide-slate-100">
									<?php foreach ( $personal_logs as $log ) : ?>
										<tr class="hover:bg-slate-50/70 transition-colors">
											<td class="px-4 py-3.5 font-bold text-slate-800 whitespace-nowrap"><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $log->log_date ) ) ); ?></td>
											<td class="px-4 py-3.5 whitespace-nowrap">
												<?php if ( $log->check_in_time ) : ?>
													<span class="inline-flex items-center px-2 py-0.5 text-[10px] font-extrabold uppercase rounded-md bg-green-50 text-[#a2d149] border border-green-100/50"><?php esc_html_e( 'Present', 'attendance-manager' ); ?></span>
												<?php else : ?>
													<span class="inline-flex items-center px-2 py-0.5 text-[10px] font-extrabold uppercase rounded-md bg-red-50 text-[#d7361b] border border-red-100/50"><?php esc_html_e( 'Absent', 'attendance-manager' ); ?></span>
												<?php endif; ?>
											</td>
											<td class="px-4 py-3.5 whitespace-nowrap font-mono text-slate-600"><?php echo $log->check_in_time ? esc_html( $log->check_in_time ) : '<span class="text-slate-300">—</span>'; ?></td>
											<td class="px-4 py-3.5 whitespace-nowrap font-mono text-slate-600"><?php echo $log->check_out_time ? esc_html( $log->check_out_time ) : '<span class="text-slate-300">—</span>'; ?></td>
											<td class="px-4 py-3.5 whitespace-nowrap font-semibold text-slate-700">
												<?php echo null !== $log->working_hours
													? esc_html( number_format( (float) $log->working_hours, 2 ) ) . ' hrs'
													: '<span class="text-slate-300">—</span>'; ?>
											</td>
											<td class="px-4 py-3.5 whitespace-nowrap">
												<div class="flex items-center justify-center gap-1.5">
													<?php if ( $log->punch_in_selfie ) : ?>
														<a href="<?php echo esc_url( ATM_DB::get_selfie_url( $log->punch_in_selfie ) ); ?>" target="_blank" rel="noopener" class="w-7 h-7 rounded-md overflow-hidden border border-slate-200 block shrink-0 hover:scale-105 transition-transform" title="<?php esc_attr_e( 'Punch In Photo', 'attendance-manager' ); ?>">
															<img src="<?php echo esc_url( ATM_DB::get_selfie_url( $log->punch_in_selfie ) ); ?>" class="w-full h-full object-cover" alt="IN">
														</a>
													<?php endif; ?>
													<?php if ( $log->punch_out_selfie ) : ?>
														<a href="<?php echo esc_url( ATM_DB::get_selfie_url( $log->punch_out_selfie ) ); ?>" target="_blank" rel="noopener" class="w-7 h-7 rounded-md overflow-hidden border border-slate-200 block shrink-0 hover:scale-105 transition-transform" title="<?php esc_attr_e( 'Punch Out Photo', 'attendance-manager' ); ?>">
															<img src="<?php echo esc_url( ATM_DB::get_selfie_url( $log->punch_out_selfie ) ); ?>" class="w-full h-full object-cover" alt="OUT">
														</a>
													<?php endif; ?>
													<?php if ( ! $log->punch_in_selfie && ! $log->punch_out_selfie ) : ?>
														<span class="text-slate-300 font-mono">—</span>
													<?php endif; ?>
												</div>
											</td>
										</table>
									<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php endif; ?>
					</div>
				</div>

				<!-- ── TAB CONTENT PAGE #4: HISTORICAL LEAVE DATA INDEX ── -->
				<div id="tab-leave-status" class="atm-tab-panel hidden">
					<div class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
						<div class="mb-6">
							<h3 class="text-lg font-bold text-slate-800"><?php esc_html_e( 'Leave Requests', 'attendance-manager' ); ?></h3>
							<p class="text-xs font-medium text-slate-400 mt-0.5"><?php esc_html_e( 'Review the status of your submitted leave requests.', 'attendance-manager' ); ?></p>
						</div>

						<?php if ( empty( $leave_requests ) ) : ?>
							<p class="text-sm font-semibold text-slate-400 py-6 text-center bg-slate-50/50 rounded-xl border border-dashed border-slate-200"><?php esc_html_e( 'No leave found.', 'attendance-manager' ); ?></p>
						<?php else : ?>
							<div class="w-full overflow-x-auto border border-slate-200 rounded-xl">
								<table class="w-full border-collapse text-left text-xs font-medium text-slate-500">
									<thead>
										<tr class="bg-slate-50 border-b border-slate-200 font-bold text-slate-700 uppercase tracking-wider text-[10px]">
											<th class="px-4 py-3"><?php esc_html_e( 'Start Date', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'End Date', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'Leave Type', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'Reason', 'attendance-manager' ); ?></th>
											<th class="px-4 py-3"><?php esc_html_e( 'Status', 'attendance-manager' ); ?></th>
										</table>
									</thead>
									<tbody class="divide-y divide-slate-100">
									<?php foreach ( $leave_requests as $leave ) : ?>
										<tr class="hover:bg-slate-50/70 transition-colors">
											<td class="px-4 py-3.5 font-bold text-slate-700 whitespace-nowrap"><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $leave->leave_date ) ) ); ?></td>
											<td class="px-4 py-3.5 font-bold text-slate-700 whitespace-nowrap">
												<?php
												$date_to = ! empty( $leave->leave_date_to ) ? $leave->leave_date_to : $leave->leave_date;
												echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $date_to ) ) );
												?>
											</td>
											<td class="px-4 py-3.5 whitespace-nowrap font-semibold text-slate-600"><?php echo esc_html( 'full_day' === $leave->leave_type ? __( 'Full Day', 'attendance-manager' ) : __( 'Half Day', 'attendance-manager' ) ); ?></td>
											<td class="px-4 py-3.5 max-w-[220px] truncate text-slate-500" title="<?php echo esc_attr($leave->reason); ?>"><?php echo esc_html( $leave->reason ); ?></td>
											<td class="px-4 py-3.5 whitespace-nowrap">
												<?php 
												$status = strtolower(trim((string)$leave->status));
												$status_classes = 'bg-slate-100 text-slate-600 border-slate-200/60';
												if ( $status === 'approved' ) { $status_classes = 'bg-green-50 text-[#a2d149] border-green-100'; }
												if ( $status === 'pending' ) { $status_classes = 'bg-blue-50 text-[#d7361b] border-blue-100'; }
												?>
												<span class="inline-flex items-center px-2 py-0.5 text-[10px] font-extrabold uppercase rounded-md border <?php echo $status_classes; ?>">
													<?php echo esc_html( $leave->status ); ?>
												</span>
											</td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php endif; ?>
					</div>
				</div>

			</main>

			<!-- ── INDEPENDENT OVERLAY CAM CONTAINER MODAL SYSTEM ───── -->
			<div id="atm-camera-modal" class="fixed inset-0 z-[99999] flex items-center justify-center p-4 overflow-y-auto hidden" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'Take Selfie', 'attendance-manager' ); ?>">
				<!-- Backdrop Canvas mask -->
				<div class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm transition-opacity"></div>
				<!-- Container Framework Box -->
				<div class="relative bg-white w-full max-w-md rounded-2xl border border-slate-200 shadow-xl overflow-hidden p-6 z-10 transform transition-all space-y-4">
					<div class="border-b border-slate-100 pb-3">
						<h3 id="atm-modal-title" class="text-base font-bold text-slate-800"><?php esc_html_e( 'Take Attendance Photo', 'attendance-manager' ); ?></h3>
					</div>
					
					<!-- Live Optical Viewfinder Element Wrapper -->
					<div class="relative aspect-video w-full rounded-xl overflow-hidden bg-slate-950 border border-slate-800">
						<video id="atm-video" class="w-full h-full object-cover" autoplay playsinline muted></video>
						<canvas id="atm-canvas" class="hidden w-full h-full object-cover"></canvas>
						<div id="atm-video-timestamp" class="absolute bottom-2.5 left-2.5 bg-slate-900/80 text-white font-mono text-[10px] py-1 px-2 rounded border border-slate-800 tracking-wide"></div>
					</div>

					<p class="text-[11px] font-medium text-slate-400 leading-normal">
						<?php esc_html_e( 'Position your face clearly in the frame. The timestamp will be added automatically.', 'attendance-manager' ); ?>
					</p>

					<!-- Action Controls -->
					<div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-slate-100">
						<button id="atm-capture-btn" class="px-4 py-2 text-xs font-bold text-white bg-[#a2d149] hover:bg-[#92be40] rounded-lg transition-colors"><?php esc_html_e( 'Take Photo', 'attendance-manager' ); ?></button>
						<button id="atm-retake-btn" class="px-4 py-2 text-xs font-bold text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-lg hidden transition-colors"><?php esc_html_e( 'Retake', 'attendance-manager' ); ?></button>
						<button id="atm-confirm-btn" class="px-4 py-2 text-xs font-bold text-white bg-[#d7361b] hover:bg-[#c02f16] rounded-lg hidden transition-colors"><?php esc_html_e( 'Confirm & Submit', 'attendance-manager' ); ?></button>
						<button id="atm-cancel-camera" class="px-4 py-2 text-xs font-bold text-slate-500 hover:bg-slate-50 border border-slate-200 rounded-lg transition-colors"><?php esc_html_e( 'Cancel', 'attendance-manager' ); ?></button>
					</div>
				</div>
			</div>

		</div>
	</div>
		<!-- Vanilla Interactivity Driver Framework Module Injection -->
		<script>
			document.addEventListener('DOMContentLoaded', function() {
				const triggers = document.querySelectorAll('.atm-tab-trigger');
				const panels = document.querySelectorAll('.atm-tab-panel');

				triggers.forEach(trigger => {
					trigger.addEventListener('click', function() {
						const target = this.getAttribute('data-target');

						// Handle Sidebar Navigation States Configuration
						triggers.forEach(t => {
							t.classList.remove('active-tab');
						});
						this.classList.add('active-tab');

						// Handle Target Visibility Frame Arrays Configuration Switch
						panels.forEach(panel => {
							if (panel.getAttribute('id') === target) {
								panel.classList.remove('hidden');
							} else {
								panel.classList.add('hidden');
							}
						});
					});
				});
			});
		</script>
		<?php
		return ob_get_clean();
	}

	private function render_login_prompt(): string {
		ob_start();
		?>
		<div class="flex items-center justify-center min-h-[500px] bg-slate-50/50 p-6 sm:p-8 rounded-2xl border border-slate-400 shadow-sm max-w-md mx-auto my-8 font-sans antialiased">
			<div class="w-full space-y-6">
				<div class="text-center space-y-2">
					<div class="inline-flex p-3.5 bg-red-50 text-[#d7361b] rounded-2xl mb-2 border border-red-100/50">
						<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-6 h-6">
							<path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
						</svg>
					</div>
					<h2 class="text-lg font-extrabold text-slate-800 tracking-tight">
						<?php esc_html_e( 'Prime Pest Control Portal', 'attendance-manager' ); ?>
					</h2>
					<p class="text-xs font-semibold text-slate-400 max-w-[260px] mx-auto leading-normal">
						<?php esc_html_e( 'Please log in to access your attendance dashboard.', 'attendance-manager' ); ?>
					</p>
				</div>

				<div class="wp-tailwind-form">
					<?php
					wp_login_form( array(
						'redirect'       => get_permalink(),
						'label_username' => __( 'Email or Username', 'attendance-manager' ),
						'label_password' => __( 'Password', 'attendance-manager' ),
						'label_remember' => __( 'Remember Me', 'attendance-manager' ),
						'label_log_in'   => __( 'Log In', 'attendance-manager' ),
						'id_submit'      => 'atm-submit-btn',
						'remember'       => true,
						'value_remember' => true,
					) );
					?>
				</div>
                <style>
                    
.wp-tailwind-form input[type="text"],
.wp-tailwind-form input[type="password"] {
    width: 100%;
    padding: 0.625rem 0.875rem;
    border-radius: 0.75rem;
    border: 1px solid #4CAF50;
    background-color: #f8fafc;
    color: #0f172a;
    font-size: 0.875rem;
    font-weight: 500;
    outline: none;
    transition: all 0.2s ease-in-out;
}

.wp-tailwind-form input[type="text"]:focus,
.wp-tailwind-form input[type="password"]:focus {
    border-color: #a2d149;
    background-color: #ffffff;
    box-shadow: 0 0 0 3px rgba(162, 209, 73, 0.15);
}

.wp-tailwind-form .login-remember {
    flex-direction: row !important;
    align-items: center;
    gap: 0.5rem;
    margin-top: 0.25rem;
}

.wp-tailwind-form .login-remember label {
    display: flex;
    flex-direction: row;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.825rem;
    text-transform: none;
    font-weight: 500;
    color: #64748b;
    cursor: pointer;
	margin-bottom:20px;
    letter-spacing: normal;
}

.wp-tailwind-form input[type="checkbox"] {
    height: 1rem;
    width: 1rem;
    border-radius: 0.25rem;
    border: 1px solid #cbd5e1;
    color: #a2d149;
	
}

.wp-tailwind-form #atm-submit-btn {
    width: 100%;
    display: inline-flex;
    justify-content: center;
    align-items: center;
    padding: 0.75rem 1.25rem;
    font-size: 0.875rem;
    font-weight: 700;
    border-radius: 0.75rem;
    color: #ffffff;
    background-color: #d7361b;
    border: none;
    cursor: pointer;
    box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
    transition: background-color 0.15s ease-in-out;
}

.wp-tailwind-form #atm-submit-btn:hover {
    background-color: #c02f16;
}

/* Hide Entry Header Configurations Elements */
.entry-header { 
    display: none !important; 
}
                    
                  </style>
			</div>
		</div>
 
		<?php
		return ob_get_clean();
	}
}