<?php
/**
 * Admin Dashboard — Attendance Manager
 *
 * Registers the top-level admin menu, renders the reporting dashboard,
 * and provides leave management actions (approve / reject).
 *
 * @package AttendanceManager
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ATM_Admin
 */
class ATM_Admin {

	/**
	 * Singleton instance.
	 *
	 * @var ATM_Admin|null
	 */
	private static ?ATM_Admin $instance = null;

	/**
	 * Returns the singleton instance.
	 *
	 * @return ATM_Admin
	 */
	public static function get_instance(): ATM_Admin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — wire up admin hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	// -------------------------------------------------------------------------
	// Menu Registration
	// -------------------------------------------------------------------------

	/**
	 * Register the top-level "Attendance Manager" menu and sub-pages.
	 */
	public function register_admin_menu(): void {
		// Top-level page — dashboard / reporting.
		add_menu_page(
			__( 'Attendance Manager', 'attendance-manager' ),
			__( 'Attendance', 'attendance-manager' ),
			'manage_options',
			'attendance-manager',
			array( $this, 'render_dashboard_page' ),
			'dashicons-groups',
			30
		);

		// Sub-page: Reporting (same as top-level).
		add_submenu_page(
			'attendance-manager',
			__( 'Dashboard', 'attendance-manager' ),
			__( 'Dashboard', 'attendance-manager' ),
			'manage_options',
			'attendance-manager',
			array( $this, 'render_dashboard_page' )
		);

		// Sub-page: Leave Management.
		add_submenu_page(
			'attendance-manager',
			__( 'Leave Requests', 'attendance-manager' ),
			__( 'Leave Requests', 'attendance-manager' ),
			'manage_options',
			'atm-leave-requests',
			array( $this, 'render_leave_requests_page' )
		);

		// Sub-page: Employee Management (link to user list filtered by role).
		add_submenu_page(
			'attendance-manager',
			__( 'Employees', 'attendance-manager' ),
			__( 'Employees', 'attendance-manager' ),
			'manage_options',
			'atm-employees',
			array( $this, 'render_employees_page' )
		);
	}

	// -------------------------------------------------------------------------
	// Asset Enqueuing
	// -------------------------------------------------------------------------

	/**
	 * Enqueue admin-specific styles and scripts only on plugin pages.
	 *
	 * @param string $hook The current admin page hook.
	 */
	public function enqueue_assets( string $hook ): void {
		$plugin_pages = array(
			'toplevel_page_attendance-manager',
			'attendance_page_atm-leave-requests',
			'attendance_page_atm-employees',
		);

		if ( ! in_array( $hook, $plugin_pages, true ) ) {
			return;
		}

		wp_enqueue_style(
			'flatpickr',
			'https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css',
			array(),
			'4.6.13'
		);
		wp_enqueue_style(
			'atm-admin-style',
			ATM_PLUGIN_URL . 'assets/css/style.css',
			array( 'flatpickr' ),
			ATM_VERSION
		);

		wp_enqueue_script(
			'flatpickr',
			'https://cdn.jsdelivr.net/npm/flatpickr',
			array(),
			'4.6.13',
			true
		);
		wp_enqueue_script(
			'atm-admin-script',
			ATM_PLUGIN_URL . 'assets/js/script.js',
			array( 'jquery', 'flatpickr' ),
			ATM_VERSION,
			true
		);

		wp_localize_script(
			'atm-admin-script',
			'atm_admin',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'atm_admin_nonce' ),
				'i18n'     => array(
					'confirm_approve' => __( 'Approve this leave request?', 'attendance-manager' ),
					'confirm_reject'  => __( 'Reject this leave request?', 'attendance-manager' ),
					'processing'      => __( 'Processing…', 'attendance-manager' ),
					'error'           => __( 'An error occurred. Please try again.', 'attendance-manager' ),
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Dashboard / Reporting Page
	// -------------------------------------------------------------------------

	/**
	 * Renders the main admin dashboard showing per-employee attendance summaries.
	 */
	public function render_dashboard_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'attendance-manager' ) );
		}

		$tz        = wp_timezone();
		$today     = new DateTime( 'now', $tz );
		$month_str = $today->format( 'Y-m' );

		// Date range: 1st of current month → today.
		$date_from       = $today->format( 'Y-m-01' );
		$date_to         = $today->format( 'Y-m-d' );
		$working_days    = ATM_DB::count_working_days_this_month();
		$all_logs        = ATM_DB::get_all_logs_for_range( $date_from, $date_to );

		// Build a keyed lookup: [ user_id => [ 'Y-m-d' => log_object ] ].
		$logs_by_user = array();
		foreach ( $all_logs as $log ) {
			$logs_by_user[ (int) $log->user_id ][ $log->log_date ] = $log;
		}

		// Fetch all users with the 'employee' role.
		$employees = get_users( array( 'role' => 'employee', 'orderby' => 'display_name' ) );

		?>
		<div class="wrap atm-admin-wrap">
			<h1 class="wp-heading-inline">
				<?php esc_html_e( 'Attendance Manager — Dashboard', 'attendance-manager' ); ?>
			</h1>
			<a href="<?php echo esc_url( admin_url( 'user-new.php' ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Add Employee', 'attendance-manager' ); ?>
			</a>
			<hr class="wp-header-end">

			<div class="atm-stats-bar">
				<div class="atm-stat-card">
					<span class="atm-stat-number"><?php echo esc_html( count( $employees ) ); ?></span>
					<span class="atm-stat-label"><?php esc_html_e( 'Total Employees', 'attendance-manager' ); ?></span>
				</div>
				<div class="atm-stat-card">
					<span class="atm-stat-number"><?php echo esc_html( $working_days ); ?></span>
					<span class="atm-stat-label"><?php esc_html_e( 'Working Days This Month', 'attendance-manager' ); ?></span>
				</div>
				<div class="atm-stat-card">
					<span class="atm-stat-number"><?php echo esc_html( $today->format( 'F Y' ) ); ?></span>
					<span class="atm-stat-label"><?php esc_html_e( 'Reporting Period', 'attendance-manager' ); ?></span>
				</div>
			</div>

			<?php if ( empty( $employees ) ) : ?>
				<div class="atm-notice atm-notice-info">
					<p>
						<?php
						printf(
							/* translators: %s: URL to add new user */
							wp_kses(
								__( 'No employees found. <a href="%s">Add users</a> and assign them the <strong>Employee</strong> role to see reports here.', 'attendance-manager' ),
								array( 'a' => array( 'href' => array() ), 'strong' => array() )
							),
							esc_url( admin_url( 'user-new.php' ) )
						);
						?>
					</p>
				</div>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped atm-report-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Employee', 'attendance-manager' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Days Present', 'attendance-manager' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Days Absent', 'attendance-manager' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Attendance %', 'attendance-manager' ); ?></th>
							<?php
							/**
							 * Action to add extra header columns to the admin dashboard table.
							 *
							 * @since 1.0.0
							 */
							do_action( 'attendance_admin_dashboard_columns' );
							?>
							<th scope="col"><?php esc_html_e( 'Details', 'attendance-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $employees as $employee ) :
						$uid          = (int) $employee->ID;
						$user_logs    = $logs_by_user[ $uid ] ?? array();
						$days_present = count( array_filter( $user_logs, fn( $l ) => ! empty( $l->check_in_time ) ) );
						$days_absent  = max( 0, $working_days - $days_present );
						$pct          = $working_days > 0 ? round( ( $days_present / $working_days ) * 100 ) : 0;
					?>
						<tr class="atm-employee-row">
							<td>
								<strong><?php echo esc_html( $employee->display_name ); ?></strong>
								<div class="row-actions">
									<span>
										<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $uid ) ); ?>">
											<?php esc_html_e( 'Edit Profile', 'attendance-manager' ); ?>
										</a>
									</span>
								</div>
							</td>
							<td>
								<span class="atm-badge atm-badge-present"><?php echo esc_html( $days_present ); ?></span>
							</td>
							<td>
								<span class="atm-badge atm-badge-absent"><?php echo esc_html( $days_absent ); ?></span>
							</td>
							<td>
								<div class="atm-progress-wrap">
									<div class="atm-progress-bar" style="width:<?php echo esc_attr( $pct ); ?>%"></div>
									<span><?php echo esc_html( $pct ); ?>%</span>
								</div>
							</td>
							<?php
							/**
							 * Action to add extra data cells matching dashboard column headers.
							 *
							 * @since 1.0.0
							 * @param WP_User $employee The current employee object.
							 * @param array   $user_logs Associative array [ 'Y-m-d' => log_object ].
							 */
							do_action( 'attendance_admin_dashboard_row_data', $employee, $user_logs );
							?>
							<td>
								<button
									class="button atm-toggle-details"
									data-uid="<?php echo esc_attr( $uid ); ?>"
									aria-expanded="false"
								>
									<?php esc_html_e( 'View Logs ▼', 'attendance-manager' ); ?>
								</button>
							</td>
						</tr>
						<tr class="atm-log-details" id="atm-log-<?php echo esc_attr( $uid ); ?>" style="display:none;">
							<td colspan="5">
								<?php $this->render_employee_log_table( $user_logs ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the expandable per-employee daily log table.
	 *
	 * @param array $user_logs Associative array [ 'Y-m-d' => log_object ].
	 */
	private function render_employee_log_table( array $user_logs ): void {
		if ( empty( $user_logs ) ) {
			echo '<p class="atm-no-logs">' . esc_html__( 'No logs recorded this month.', 'attendance-manager' ) . '</p>';
			return;
		}
		?>
		<table class="atm-log-inner-table widefat">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'attendance-manager' ); ?></th>
					<th><?php esc_html_e( 'Punch In', 'attendance-manager' ); ?></th>
					<th><?php esc_html_e( 'Punch In Photo', 'attendance-manager' ); ?></th>
					<th><?php esc_html_e( 'Punch Out', 'attendance-manager' ); ?></th>
					<th><?php esc_html_e( 'Punch Out Photo', 'attendance-manager' ); ?></th>
					<th><?php esc_html_e( 'Coordinates', 'attendance-manager' ); ?></th>
					<th><?php esc_html_e( 'Hours Worked', 'attendance-manager' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $user_logs as $log ) : ?>
				<tr>
					<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $log->log_date ) ) ); ?></td>
					<td><?php echo $log->check_in_time ? esc_html( $log->check_in_time ) : '<em>—</em>'; ?></td>
					<td>
						<?php if ( ! empty( $log->punch_in_selfie ) ) :
							$in_url = ATM_DB::get_selfie_url( $log->punch_in_selfie );
						?>
							<a href="<?php echo esc_url( $in_url ); ?>" target="_blank" rel="noopener noreferrer">
								<img src="<?php echo esc_url( $in_url ); ?>" class="atm-admin-selfie-thumb" alt="<?php esc_attr_e( 'Punch In', 'attendance-manager' ); ?>">
							</a>
						<?php else : ?>
							<em>—</em>
						<?php endif; ?>
					</td>
					<td><?php echo $log->check_out_time ? esc_html( $log->check_out_time ) : '<em>—</em>'; ?></td>
					<td>
						<?php if ( ! empty( $log->punch_out_selfie ) ) :
							$out_url = ATM_DB::get_selfie_url( $log->punch_out_selfie );
						?>
							<a href="<?php echo esc_url( $out_url ); ?>" target="_blank" rel="noopener noreferrer">
								<img src="<?php echo esc_url( $out_url ); ?>" class="atm-admin-selfie-thumb" alt="<?php esc_attr_e( 'Punch Out', 'attendance-manager' ); ?>">
							</a>
						<?php else : ?>
							<em>—</em>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $log->latitude && $log->longitude ) : ?>
							<a href="https://maps.google.com/?q=<?php echo esc_attr( $log->latitude ); ?>,<?php echo esc_attr( $log->longitude ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html( $log->latitude ) . ', ' . esc_html( $log->longitude ); ?>
							</a>
						<?php else : ?>
							<em><?php esc_html_e( 'Not recorded', 'attendance-manager' ); ?></em>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( null !== $log->working_hours ) :
							printf( esc_html__( '%s hrs', 'attendance-manager' ), esc_html( number_format( (float) $log->working_hours, 2 ) ) );
						else : ?>
							<em>—</em>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	// -------------------------------------------------------------------------
	// Leave Requests Page
	// -------------------------------------------------------------------------

	/**
	 * Renders the leave requests management page.
	 */
	public function render_leave_requests_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'attendance-manager' ) );
		}

		// Tab-based filtering.
		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'pending'; // phpcs:ignore WordPress.Security.NonceVerification
		$valid_tabs  = array( 'all', 'pending', 'approved', 'rejected' );
		if ( ! in_array( $current_tab, $valid_tabs, true ) ) {
			$current_tab = 'pending';
		}

		$filter    = ( 'all' === $current_tab ) ? '' : $current_tab;
		$leaves    = ATM_DB::get_all_leave_requests( $filter );

		?>
		<div class="wrap atm-admin-wrap">
			<h1><?php esc_html_e( 'Leave Requests', 'attendance-manager' ); ?></h1>

			<nav class="nav-tab-wrapper atm-tab-nav">
				<?php foreach ( $valid_tabs as $tab ) : ?>
					<a
						href="<?php echo esc_url( add_query_arg( array( 'page' => 'atm-leave-requests', 'tab' => $tab ), admin_url( 'admin.php' ) ) ); ?>"
						class="nav-tab <?php echo ( $tab === $current_tab ) ? 'nav-tab-active' : ''; ?>"
					>
						<?php echo esc_html( ucfirst( $tab ) ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div id="atm-leave-message"></div>

			<?php if ( empty( $leaves ) ) : ?>
				<p class="atm-empty-state"><?php esc_html_e( 'No leave requests found.', 'attendance-manager' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Employee', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'From Date', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'To Date', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Type', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Submitted', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Status', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'attendance-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $leaves as $leave ) :
						$user      = get_userdata( (int) $leave->user_id );
						$user_name = $user ? esc_html( $user->display_name ) : esc_html__( 'Unknown', 'attendance-manager' );
						$date_to   = ! empty( $leave->leave_date_to ) ? $leave->leave_date_to : $leave->leave_date;
					?>
						<tr id="atm-leave-row-<?php echo esc_attr( $leave->id ); ?>">
							<td><?php echo $user_name; ?></td>
							<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $leave->leave_date ) ) ); ?></td>
							<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $date_to ) ) ); ?></td>
							<td>
								<?php
								$type_labels = array(
									'full_day' => __( 'Full Day', 'attendance-manager' ),
									'half_day' => __( 'Half Day', 'attendance-manager' ),
								);
								echo esc_html( $type_labels[ $leave->leave_type ] ?? ucfirst( str_replace( '_', ' ', $leave->leave_type ) ) );
								?>
							</td>
							<td><?php echo esc_html( $leave->reason ); ?></td>
							<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $leave->created_at ) ) ); ?></td>
							<td>
								<span class="atm-status-badge atm-status-<?php echo esc_attr( $leave->status ); ?>">
									<?php echo esc_html( ucfirst( $leave->status ) ); ?>
								</span>
							</td>
							<td>
								<?php if ( 'pending' === $leave->status ) : ?>
									<button
										class="button button-primary atm-approve-leave"
										data-id="<?php echo esc_attr( $leave->id ); ?>"
									>
										<?php esc_html_e( 'Approve', 'attendance-manager' ); ?>
									</button>
									<button
										class="button atm-reject-leave"
										data-id="<?php echo esc_attr( $leave->id ); ?>"
									>
										<?php esc_html_e( 'Reject', 'attendance-manager' ); ?>
									</button>
								<?php else : ?>
									<em><?php esc_html_e( 'No actions available', 'attendance-manager' ); ?></em>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Employee Management Page
	// -------------------------------------------------------------------------

	/**
	 * Renders the employee management overview page with quick links.
	 */
	public function render_employees_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'attendance-manager' ) );
		}

		$employees = get_users( array( 'role' => 'employee', 'orderby' => 'display_name' ) );

		?>
		<div class="wrap atm-admin-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Employee Management', 'attendance-manager' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'user-new.php' ) ); ?>" class="page-title-action">
				<?php esc_html_e( '+ Add New Employee', 'attendance-manager' ); ?>
			</a>
			<hr class="wp-header-end">
			<p class="description">
				<?php esc_html_e( 'Manage users assigned the Employee role. To add a new employee, create a WordPress user and assign the "Employee" role.', 'attendance-manager' ); ?>
			</p>

			<?php if ( empty( $employees ) ) : ?>
				<p><?php esc_html_e( 'No employees found.', 'attendance-manager' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Email', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Registered', 'attendance-manager' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'attendance-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $employees as $emp ) : ?>
						<tr>
							<td><?php echo esc_html( $emp->display_name ); ?></td>
							<td><?php echo esc_html( $emp->user_email ); ?></td>
							<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $emp->user_registered ) ) ); ?></td>
							<td>
								<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $emp->ID ) ); ?>" class="button button-small">
									<?php esc_html_e( 'Edit', 'attendance-manager' ); ?>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=attendance-manager&employee=' . $emp->ID ) ); ?>" class="button button-small">
									<?php esc_html_e( 'View Logs', 'attendance-manager' ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
