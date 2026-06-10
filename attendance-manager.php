<?php
/**
 * Plugin Name:       Employee Manager
 * Plugin URI:        https://example.com/attendance-manager
 * Description:       A professional, production-ready plugin for managing employee attendance check-in/check-out with geolocation, leave applications, and admin reporting.
 * Version:           1.10.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Your Name
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       attendance-manager
 * Domain Path:       /languages
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants.
define( 'ATM_VERSION', '1.10.0' );
define( 'ATM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ATM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ATM_PLUGIN_FILE', __FILE__ );

/**
 * Main plugin bootstrap class.
 *
 * Loads all required classes and initialises the plugin.
 *
 * @since 1.0.0
 */
final class Attendance_Manager {

	/**
	 * Singleton instance.
	 *
	 * @var Attendance_Manager|null
	 */
	private static ?Attendance_Manager $instance = null;

	/**
	 * Returns the singleton instance.
	 *
	 * @return Attendance_Manager
	 */
	public static function get_instance(): Attendance_Manager {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — loads includes and fires hooks.
	 */
	private function __construct() {
		$this->load_dependencies();
		$this->init_hooks();
	}

	/**
	 * Include required class files.
	 */
	private function load_dependencies(): void {
		require_once ATM_PLUGIN_DIR . 'includes/class-db.php';
		require_once ATM_PLUGIN_DIR . 'includes/class-admin.php';
		require_once ATM_PLUGIN_DIR . 'includes/class-employee.php';
		require_once ATM_PLUGIN_DIR . 'includes/class-ajax.php';
	}

	/**
	 * Register activation/deactivation hooks and bootstrap each module.
	 */
	private function init_hooks(): void {
		register_activation_hook( ATM_PLUGIN_FILE, array( 'ATM_DB', 'install' ) );
		register_deactivation_hook( ATM_PLUGIN_FILE, array( 'ATM_DB', 'deactivate' ) );

		add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
		add_action( 'plugins_loaded', array( $this, 'check_db_upgrade' ) );
	//	add_action( 'admin_menu', array( $this, 'add_settings_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// Initialise modules.
		ATM_Admin::get_instance();
		ATM_Employee::get_instance();
		ATM_Ajax::get_instance();
	}

	/**
	 * Load plugin text domain for translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'attendance-manager',
			false,
			dirname( plugin_basename( ATM_PLUGIN_FILE ) ) . '/languages/'
		);
	}

	/**
	 * Check and run database upgrades if needed.
	 */
	public function check_db_upgrade(): void {
		$current_version = get_option( 'atm_db_version', '1.0' );
		if ( version_compare( $current_version, '1.1', '<' ) ) {
			ATM_DB::install();
		}
	}

	/**
	 * Add settings menu.
	 */
	public function add_settings_menu(): void {
		add_submenu_page(
			'attendance-manager',
			__( 'Attendance Settings', 'attendance-manager' ),
			__( 'Settings', 'attendance-manager' ),
			'manage_options',
			'atm-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register plugin settings.
	 */
	public function register_settings(): void {
		register_setting( 'atm_settings_group', 'atm_daily_punch_limit', array(
			'type'              => 'integer',
			'default'           => 2,
			'sanitize_callback' => 'absint',
		) );
	}

	/**
	 * Render settings page.
	 */
	public function render_settings_page(): void {
		$punch_limit = get_option( 'atm_daily_punch_limit', 2 );
		?>
		<div class="wrap">
			<h1><?php _e( 'Attendance Manager Settings', 'attendance-manager' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'atm_settings_group' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="atm_daily_punch_limit">
								<?php _e( 'Daily Punch Limit', 'attendance-manager' ); ?>
							</label>
						</th>
						<td>
							<input type="number" 
								   id="atm_daily_punch_limit" 
								   name="atm_daily_punch_limit" 
								   value="<?php echo esc_attr( $punch_limit ); ?>" 
								   min="1" 
								   max="10" 
								   step="1" 
								   class="small-text" />
							<p class="description">
								<?php _e( 'Maximum number of punch-in/punch-out pairs allowed per day (1-10).', 'attendance-manager' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}

// Boot the plugin.
Attendance_Manager::get_instance();

// Profile picture functionality
function upp_enqueue_media_uploader( $hook_suffix ) {
	if ( 'profile.php' !== $hook_suffix && 'user-edit.php' !== $hook_suffix && 'user-new.php' !== $hook_suffix ) {
		return;
	}

	wp_enqueue_media();
	wp_enqueue_script( 'jquery' );

	$custom_js = "
		jQuery(document).ready(function($){
			var image_frame;

			$(document).on('click', '#upload-profile-picture-button', function(e) {
				e.preventDefault();

				if (image_frame) {
					image_frame.open();
					return;
				}

				image_frame = wp.media({
					title: 'Select Profile Picture',
					multiple : false,
					library : {
						type : 'image',
					}
				});

				image_frame.on('select', function() {
					var attachment = image_frame.state().get('selection').first().toJSON();
					$('#profile_picture').val(attachment.id);
					$('#profile-picture-preview').attr('src', attachment.url).show();
				});

				image_frame.open();
			});
		});
	";

	wp_add_inline_script( 'jquery', $custom_js );
}
add_action( 'admin_enqueue_scripts', 'upp_enqueue_media_uploader' );

function upp_add_media_picker( $user ) {
	$user_id = ( is_object( $user ) ) ? $user->ID : 0;
	$pic_id  = $user_id ? get_user_meta( $user_id, 'profile_picture', true ) : '';
	$pic_url = $user_id ? get_user_meta( $user_id, 'profile_picture_url', true ) : '';
	
	$display_style = empty( $pic_url ) ? 'display:none;' : '';
	?>
	<h3><?php _e( 'Profile Picture', 'user-profile-picture' ); ?></h3>
	<table class="form-table">
		<tr>
			<th><label for="profile_picture"><?php _e( 'Profile Picture', 'user-profile-picture' ); ?></label></th>
			<td class="custom-profile-pic">
				<input type="hidden" name="profile_picture" id="profile_picture" value="<?php echo esc_attr( $pic_id ); ?>" />
				<img id="profile-picture-preview" src="<?php echo esc_url( $pic_url ); ?>" style="max-width: 150px; <?php echo $display_style; ?>" />
				<input type="button" id="upload-profile-picture-button" class="button" value="<?php _e( 'Upload Profile Picture', 'user-profile-picture' ); ?>" />
			</td>
		</tr>
	</table>
	<style>
		tr.user-profile-picture { display: none; }
		td.custom-profile-pic { display: inline-grid; gap: 10px; }
	</style>
	<?php
}
add_action( 'show_user_profile', 'upp_add_media_picker' );
add_action( 'edit_user_profile', 'upp_add_media_picker' );
add_action( 'user_new_form', 'upp_add_media_picker' );

function upp_save_profile_picture( $user_id ) {
	if ( isset( $_POST['profile_picture'] ) && ! empty( $_POST['profile_picture'] ) ) {
		$attachment_id = absint( $_POST['profile_picture'] );
		update_user_meta( $user_id, 'profile_picture', $attachment_id );
		update_user_meta( $user_id, 'profile_picture_url', wp_get_attachment_url( $attachment_id ) );
	}
}
add_action( 'personal_options_update', 'upp_save_profile_picture' );
add_action( 'edit_user_profile_update', 'upp_save_profile_picture' );
add_action( 'user_register', 'upp_save_profile_picture' );

function upp_custom_user_avatar( $avatar, $id_or_email, $size, $default, $alt ) {
	$user = false;

	if ( is_numeric( $id_or_email ) ) {
		$user = get_user_by( 'id', $id_or_email );
	} elseif ( is_string( $id_or_email ) ) {
		$user = get_user_by( 'email', $id_or_email );
	} elseif ( is_object( $id_or_email ) ) {
		if ( ! empty( $id_or_email->user_id ) ) {
			$user = get_user_by( 'id', $id_or_email->user_id );
		}
	}

	if ( $user && is_object( $user ) ) {
		$profile_picture_url = get_user_meta( $user->ID, 'profile_picture_url', true );
		if ( $profile_picture_url ) {
			$avatar = '<img src="' . esc_url( $profile_picture_url ) . '" alt="' . esc_attr( $alt ) . '" class="avatar avatar-' . esc_attr( $size ) . ' photo" width="' . esc_attr( $size ) . '" height="' . esc_attr( $size ) . '" />';
		}
	}

	return $avatar;
}
add_filter( 'get_avatar', 'upp_custom_user_avatar', 10, 5 );