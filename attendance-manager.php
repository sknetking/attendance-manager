<?php
/**
 * Plugin Name:       Employee Manager
 * Plugin URI:        https://example.com/attendance-manager
 * Description:       A professional, production-ready plugin for managing employee attendance check-in/check-out with geolocation, leave applications, and admin reporting.
 * Version:           1.0.0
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
}

// Boot the plugin.
Attendance_Manager::get_instance();



function upp_enqueue_media_uploader($hook_suffix) {
    // Only load on user management screens
    if ('profile.php' !== $hook_suffix && 'user-edit.php' !== $hook_suffix && 'user-new.php' !== $hook_suffix) {
        return;
    }

    // Enqueue core WordPress media features
    wp_enqueue_media();

    // 1. Tell WordPress to load its built-in jQuery
    wp_enqueue_script('jquery');

    // 2. Define your JavaScript logic as a string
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

    // 3. Attach your script directly to jQuery so it waits its turn
    wp_add_inline_script('jquery', $custom_js);
}
// Load the media uploader script in the admin
add_action('admin_enqueue_scripts', 'upp_enqueue_media_uploader');

// Add the media picker to the user profile page (Edit and Create)
function upp_add_media_picker($user) {
    // $user can be a string ('add-new-user') on the creation screen, check accordingly
    $user_id = (is_object($user)) ? $user->ID : 0;
    $pic_id  = $user_id ? get_user_meta($user_id, 'profile_picture', true) : '';
    $pic_url = $user_id ? get_user_meta($user_id, 'profile_picture_url', true) : '';
    
    // Fallback/Placeholder if no image is set yet
    $display_style = empty($pic_url) ? 'display:none;' : '';
    ?>
    <h3><?php _e('Profile Picture', 'user-profile-picture'); ?></h3>
    <table class="form-table">
        <tr>
            <th><label for="profile_picture"><?php _e('Profile Picture', 'user-profile-picture'); ?></label></th>
            <td class="custom-profile-pic">
                <input type="hidden" name="profile_picture" id="profile_picture" value="<?php echo esc_attr($pic_id); ?>" />
                <img id="profile-picture-preview" src="<?php echo esc_url($pic_url); ?>" style="max-width: 150px; <?php echo $display_style; ?>" />
                <input type="button" id="upload-profile-picture-button" class="button" value="<?php _e('Upload Profile Picture', 'user-profile-picture'); ?>" />
            </td>
        </tr>
    </table>
    <style>
        tr.user-profile-picture { display: none; }
        td.custom-profile-pic { display: inline-grid; gap: 10px; }
    </style>
    <?php
}
// Show the media picker on edit profile screens
add_action('show_user_profile', 'upp_add_media_picker');
add_action('edit_user_profile', 'upp_add_media_picker');

// ALSO show the media picker on the "Add New User" screen
add_action('user_new_form', 'upp_add_media_picker');

// Save the profile picture
function upp_save_profile_picture($user_id) {
    if (isset($_POST['profile_picture']) && !empty($_POST['profile_picture'])) {
        $attachment_id = absint($_POST['profile_picture']);
        update_user_meta($user_id, 'profile_picture', $attachment_id);
        update_user_meta($user_id, 'profile_picture_url', wp_get_attachment_url($attachment_id));
    }
}
// Save profile picture on profile updates
add_action('personal_options_update', 'upp_save_profile_picture');
add_action('edit_user_profile_update', 'upp_save_profile_picture');

// ALSO save profile picture when a completely new user is created
add_action('user_register', 'upp_save_profile_picture');

// Filter the default avatar
function upp_custom_user_avatar($avatar, $id_or_email, $size, $default, $alt) {
    $user = false;

    if (is_numeric($id_or_email)) {
        $user = get_user_by('id', $id_or_email);
    } elseif (is_string($id_or_email)) {
        $user = get_user_by('email', $id_or_email);
    } elseif (is_object($id_or_email)) {
        if (!empty($id_or_email->user_id)) {
            $user = get_user_by('id', $id_or_email->user_id);
        }
    }

    if ($user && is_object($user)) {
        $profile_picture_url = get_user_meta($user->ID, 'profile_picture_url', true);
        if ($profile_picture_url) {
            $avatar = '<img src="' . esc_url($profile_picture_url) . '" alt="' . esc_attr($alt) . '" class="avatar avatar-' . esc_attr($size) . ' photo" width="' . esc_attr($size) . '" height="' . esc_attr($size) . '" />';
        }
    }

    return $avatar;
}
add_filter('get_avatar', 'upp_custom_user_avatar', 10, 5);