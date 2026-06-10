<?php
/**
 * Admin Dashboard — Attendance Manager
 *
 * @package AttendanceManager
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ATM_Admin {

	private static ?ATM_Admin $instance = null;

	public static function get_instance(): ATM_Admin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_admin_menu(): void {
		add_menu_page(
			__( 'Attendance Manager', 'attendance-manager' ),
			__( 'Attendance', 'attendance-manager' ),
			'manage_options',
			'attendance-manager',
			array( $this, 'render_dashboard_page' ),
			'dashicons-groups',
			30
		);

		add_submenu_page(
			'attendance-manager',
			__( 'Dashboard', 'attendance-manager' ),
			__( 'Dashboard', 'attendance-manager' ),
			'manage_options',
			'attendance-manager',
			array( $this, 'render_dashboard_page' )
		);

		add_submenu_page(
			'attendance-manager',
			__( 'Leave Requests', 'attendance-manager' ),
			__( 'Leave Requests', 'attendance-manager' ),
			'manage_options',
			'atm-leave-requests',
			array( $this, 'render_leave_requests_page' )
		);

		add_submenu_page(
			'attendance-manager',
			__( 'Employees', 'attendance-manager' ),
			__( 'Employees', 'attendance-manager' ),
			'manage_options',
			'atm-employees',
			array( $this, 'render_employees_page' )
		);

		// Hidden page for employee logs (not shown in menu)
		add_submenu_page(
			null, // This hides it from the menu
			__( 'Employee Logs', 'attendance-manager' ),
			__( 'Employee Logs', 'attendance-manager' ),
			'manage_options',
			'atm-employee-logs',
			array( $this, 'render_employee_logs_page' )
		);
	}

	public function enqueue_assets( string $hook ): void {
		$plugin_pages = array(
			'toplevel_page_attendance-manager',
			'attendance_page_atm-leave-requests',
			'attendance_page_atm-employees',
			'admin_page_atm-employee-logs',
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

	public function render_dashboard_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'attendance-manager' ) );
		}

		$tz        = wp_timezone();
		$today     = new DateTime( 'now', $tz );
		$month_str = $today->format( 'Y-m' );

		$date_from       = $today->format( 'Y-m-01' );
		$date_to         = $today->format( 'Y-m-d' );
		$working_days    = ATM_DB::count_working_days_this_month();
		$all_logs        = ATM_DB::get_all_logs_for_range( $date_from, $date_to );

		$logs_by_user = array();
		foreach ( $all_logs as $log ) {
			$logs_by_user[ (int) $log->user_id ][ $log->log_date ] = $log;
		}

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
							<th scope="col"><?php esc_html_e( 'Actions', 'attendance-manager' ); ?></th>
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
								<td>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=atm-employee-logs&user_id=' . $uid ) ); ?>" class="button button-primary button-small">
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

	/**
	 * Render Employee Logs Page with Pagination
	 */

/**
 * Render Employee Logs Page with Pagination
 */
public function render_employee_logs_page(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to view this page.', 'attendance-manager' ) );
    }

    $user_id = isset( $_GET['user_id'] ) ? (int) $_GET['user_id'] : 0;
    
    // If no user_id is provided, show employee selector
    if ( $user_id === 0 ) {
        $this->render_employee_selector();
        return;
    }
    
    $employee = get_userdata( $user_id );

    if ( ! $employee ) {
        $this->render_employee_selector( __( 'Invalid employee selected. Please choose an employee below.', 'attendance-manager' ) );
        return;
    }

    // Pagination setup
    $current_page = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
    $per_page = 25;
    $offset = ( $current_page - 1 ) * $per_page;

    global $wpdb;
    $table = $wpdb->prefix . ATM_DB::LOGS_TABLE;

    $total_records = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE user_id = %d",
            $user_id
        )
    );

    $logs = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM {$table} WHERE user_id = %d ORDER BY log_date DESC, shift_number ASC LIMIT %d OFFSET %d",
            $user_id,
            $per_page,
            $offset
        )
    );

    $total_pages = ceil( $total_records / $per_page );
    
    // Get employee name safely
    $employee_name = ! empty( $employee->display_name ) ? $employee->display_name : ( ! empty( $employee->user_login ) ? $employee->user_login : __( 'Employee', 'attendance-manager' ) );

    ?>
    <div class="wrap atm-admin-wrap">
        <h1>
            <?php echo esc_html__( 'Employee Logs', 'attendance-manager' ); ?>: 
            <?php echo esc_html( $employee_name ); ?>
        </h1>
        
        <div class="tablenav top">
            <div class="alignleft actions">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=atm-employee-logs' ) ); ?>" class="button">
                    <?php esc_html_e( '← Select Different Employee', 'attendance-manager' ); ?>
                </a>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=attendance-manager' ) ); ?>" class="button">
                    <?php esc_html_e( '← Back to Dashboard', 'attendance-manager' ); ?>
                </a>
            </div>
            <div class="tablenav-pages">
                <?php
                if ( $total_pages > 1 ) {
                    echo paginate_links( array(
                        'base'      => add_query_arg( 'paged', '%#%' ),
                        'format'    => '',
                        'prev_text' => '&laquo;',
                        'next_text' => '&raquo;',
                        'total'     => $total_pages,
                        'current'   => $current_page,
                    ) );
                }
                ?>
            </div>
        </div>

        <?php if ( empty( $logs ) ) : ?>
            <div class="notice notice-warning">
                <p><?php esc_html_e( 'No attendance records found for this employee.', 'attendance-manager' ); ?></p>
            </div>
        <?php else : ?>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Date', 'attendance-manager' ); ?></th>
                        <th><?php esc_html_e( 'Shift #', 'attendance-manager' ); ?></th>
                        <th><?php esc_html_e( 'Punch In', 'attendance-manager' ); ?></th>
                        <th><?php esc_html_e( 'Punch In Photo', 'attendance-manager' ); ?></th>
                        <th><?php esc_html_e( 'Punch Out', 'attendance-manager' ); ?></th>
                        <th><?php esc_html_e( 'Punch Out Photo', 'attendance-manager' ); ?></th>
                        <th><?php esc_html_e( 'Coordinates', 'attendance-manager' ); ?></th>
                        <th><?php esc_html_e( 'Hours Worked', 'attendance-manager' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $logs as $log ) : 
                    // Safely get log data with null checks
                    $log_date = ! empty( $log->log_date ) ? date_i18n( get_option( 'date_format' ), strtotime( $log->log_date ) ) : '—';
                    $shift_number = ! empty( $log->shift_number ) ? (int) $log->shift_number : 0;
                    $check_in_time = ! empty( $log->check_in_time ) ? esc_html( $log->check_in_time ) : '—';
                    $check_out_time = ! empty( $log->check_out_time ) ? esc_html( $log->check_out_time ) : '—';
                    $working_hours = ! empty( $log->working_hours ) ? number_format( (float) $log->working_hours, 2 ) . ' hrs' : '—';
                    
                    // Coordinates
                    $coordinates = '—';
                    if ( ! empty( $log->latitude ) && ! empty( $log->longitude ) ) {
                        $coordinates = '<a href="https://maps.google.com/?q=' . esc_attr( $log->latitude ) . ',' . esc_attr( $log->longitude ) . '" target="_blank" rel="noopener noreferrer">' 
                                     . esc_html( $log->latitude ) . ', ' . esc_html( $log->longitude ) . '</a>';
                    }
                    
                    // Selfie images
                    $punch_in_photo = '—';
                    if ( ! empty( $log->punch_in_selfie ) ) {
                        $in_url = ATM_DB::get_selfie_url( $log->punch_in_selfie );
                        if ( ! empty( $in_url ) ) {
                            $punch_in_photo = '<a href="' . esc_url( $in_url ) . '" target="_blank" rel="noopener noreferrer">
                                                <img src="' . esc_url( $in_url ) . '" class="atm-admin-selfie-thumb" alt="' . esc_attr__( 'Punch In', 'attendance-manager' ) . '" style="width:40px;height:40px;object-fit:cover;border-radius:4px;">
                                              </a>';
                        }
                    }
                    
                    $punch_out_photo = '—';
                    if ( ! empty( $log->punch_out_selfie ) ) {
                        $out_url = ATM_DB::get_selfie_url( $log->punch_out_selfie );
                        if ( ! empty( $out_url ) ) {
                            $punch_out_photo = '<a href="' . esc_url( $out_url ) . '" target="_blank" rel="noopener noreferrer">
                                                <img src="' . esc_url( $out_url ) . '" class="atm-admin-selfie-thumb" alt="' . esc_attr__( 'Punch Out', 'attendance-manager' ) . '" style="width:40px;height:40px;object-fit:cover;border-radius:4px;">
                                              </a>';
                        }
                    }
                ?>
                    <tr>
                        <td><?php echo esc_html( $log_date ); ?></td>
                        <td>#<?php echo esc_html( $shift_number ); ?></td>
                        <td><?php echo $check_in_time; ?></td>
                        <td><?php echo $punch_in_photo; ?></td>
                        <td><?php echo $check_out_time; ?></td>
                        <td><?php echo $punch_out_photo; ?></td>
                        <td><?php echo $coordinates; ?></td>
                        <td><?php echo esc_html( $working_hours ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <div class="tablenav bottom">
                <div class="tablenav-pages">
                    <?php
                    if ( $total_pages > 1 ) {
                        echo paginate_links( array(
                            'base'      => add_query_arg( 'paged', '%#%' ),
                            'format'    => '',
                            'prev_text' => '&laquo;',
                            'next_text' => '&raquo;',
                            'total'     => $total_pages,
                            'current'   => $current_page,
                        ) );
                    }
                    ?>
                </div>
            </div>

            <p class="description">
                <?php 
                $start_record = ( ( $current_page - 1 ) * $per_page ) + 1;
                $end_record = min( $current_page * $per_page, $total_records );
                echo sprintf( 
                    esc_html__( 'Showing %d to %d of %d records', 'attendance-manager' ), 
                    $start_record,
                    $end_record,
                    $total_records
                ); 
                ?>
            </p>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * Render employee selector for logs page
 */
private function render_employee_selector( $error_message = '' ): void {
    $employees = get_users( array( 'role' => 'employee', 'orderby' => 'display_name' ) );
    
    ?>
    <div class="wrap atm-admin-wrap">
        <h1><?php esc_html_e( 'Employee Logs', 'attendance-manager' ); ?></h1>
        
        <?php if ( ! empty( $error_message ) ) : ?>
            <div class="notice notice-error">
                <p><?php echo esc_html( $error_message ); ?></p>
            </div>
        <?php endif; ?>
        
        <div class="card" style="max-width: 500px; margin-top: 20px;">
            <h2><?php esc_html_e( 'Select Employee', 'attendance-manager' ); ?></h2>
            <p><?php esc_html_e( 'Please choose an employee to view their attendance logs.', 'attendance-manager' ); ?></p>
            
            <form method="get" action="">
                <input type="hidden" name="page" value="atm-employee-logs">
                <select name="user_id" id="employee-select" style="width: 100%; padding: 8px; margin-bottom: 15px;" required>
                    <option value=""><?php esc_html_e( '— Select Employee —', 'attendance-manager' ); ?></option>
                    <?php foreach ( $employees as $employee ) : 
                        $display_name = ! empty( $employee->display_name ) ? $employee->display_name : $employee->user_login;
                    ?>
                        <option value="<?php echo esc_attr( $employee->ID ); ?>">
                            <?php echo esc_html( $display_name ); ?> (<?php echo esc_html( $employee->user_email ); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <?php if ( empty( $employees ) ) : ?>
                    <div class="notice notice-warning">
                        <p><?php esc_html_e( 'No employees found. Please add users with the Employee role.', 'attendance-manager' ); ?></p>
                    </div>
                    <a href="<?php echo esc_url( admin_url( 'user-new.php' ) ); ?>" class="button button-primary">
                        <?php esc_html_e( 'Add Employee', 'attendance-manager' ); ?>
                    </a>
                <?php else : ?>
                    <button type="submit" class="button button-primary"><?php esc_html_e( 'View Logs', 'attendance-manager' ); ?></button>
                <?php endif; ?>
                
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=attendance-manager' ) ); ?>" class="button">
                    <?php esc_html_e( 'Cancel', 'attendance-manager' ); ?>
                </a>
            </form>
        </div>
        
        <style>
            .card {
                background: #fff;
                border: 1px solid #ccd0d4;
                border-radius: 4px;
                padding: 20px;
                margin: 20px 0;
                box-shadow: 0 1px 1px rgba(0,0,0,.04);
            }
            #employee-select {
                font-size: 14px;
                height: auto;
            }
        </style>
    </div>
    <?php
}


	/**
	 * Render employee selector for logs page
	 */

	public function render_leave_requests_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'attendance-manager' ) );
		}

		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'pending';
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
									<button class="button button-primary atm-approve-leave" data-id="<?php echo esc_attr( $leave->id ); ?>">
										<?php esc_html_e( 'Approve', 'attendance-manager' ); ?>
									</button>
									<button class="button atm-reject-leave" data-id="<?php echo esc_attr( $leave->id ); ?>">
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
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=atm-employee-logs&user_id=' . $emp->ID ) ); ?>" class="button button-small">
									<?php esc_html_e( 'View Logs', 'attendance-manager' ); ?>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=attendance-manager&employee=' . $emp->ID ) ); ?>" class="button button-small">
									<?php esc_html_e( 'Dashboard', 'attendance-manager' ); ?>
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