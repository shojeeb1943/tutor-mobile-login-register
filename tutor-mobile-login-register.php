<?php
/**
 * Plugin Name: Tutor LMS Mobile Registration + Login - Bytesis
 * Plugin URI: https://bytesis.com/
 * Description: Bytesis addon for Tutor LMS: adds a Mobile Number field on registration and allows login using Username, Email, or Mobile Number.
 * Version: 1.0.0
 * Author: Bytesis
 * Author URI: https://bytesis.com/
 * Text Domain: Bytesis-tutor-mobile-login
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tutor_Mobile_Login_Register {
	const META_KEY   = 'tutor_mobile_number';
	const FIELD_NAME = 'mobile_number';

	private static $instance = null;
	private $field_rendered  = false;
	private $login_hint_done = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init' ) );
	}

	public function init() {
		if ( ! $this->is_tutor_active() ) {
			add_action( 'admin_notices', array( $this, 'admin_notice_tutor_inactive' ) );
		}

		add_action( 'tutor_student_reg_form_middle', array( $this, 'render_field' ) );
		add_action( 'tutor_instructor_reg_form_middle', array( $this, 'render_field' ) );
		add_action( 'register_form', array( $this, 'render_field' ) );

		add_filter( 'registration_errors', array( $this, 'registration_errors' ), 10, 3 );
		add_action( 'user_register', array( $this, 'save_mobile_number' ), 10, 1 );

		add_filter( 'tutor_login_credentials', array( $this, 'filter_login_credentials' ) );
		add_filter( 'authenticate', array( $this, 'authenticate_with_mobile' ), 30, 3 );

		add_action( 'tutor_login_form_middle', array( $this, 'inject_login_hint' ) );
		add_action( 'login_form', array( $this, 'inject_login_hint' ) );
		add_action( 'wp_footer', array( $this, 'inject_login_hint_footer' ) );

		add_action( 'show_user_profile', array( $this, 'render_profile_field' ) );
		add_action( 'edit_user_profile', array( $this, 'render_profile_field' ) );
		add_filter( 'user_profile_update_errors', array( $this, 'profile_update_errors' ), 10, 3 );
		add_action( 'personal_options_update', array( $this, 'save_profile_mobile' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_profile_mobile' ) );
	}

	private function is_tutor_active() {
		return defined( 'TUTOR_VERSION' ) || class_exists( '\\TUTOR\\Tutor' ) || function_exists( 'tutor' );
	}

	public function admin_notice_tutor_inactive() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'Tutor LMS Mobile Registration + Login is active, but Tutor LMS is not detected. Tutor-specific registration fields will not render until Tutor LMS is active.', 'tutor-mobile-login-register' );
		echo '</p></div>';
	}

	public function render_field() {
		if ( $this->field_rendered ) {
			return;
		}
		$this->field_rendered = true;

		$value = '';
		if ( function_exists( 'tutor_utils' ) ) {
			$value = tutor_utils()->input_old( self::FIELD_NAME );
		}
		if ( '' === $value ) {
			$value = $this->get_posted_value( self::FIELD_NAME );
		}

		echo '<label>' . esc_html__( 'Mobile Number', 'tutor-mobile-login-register' ) . '</label>';
		echo '<input type="text" id="tutor-mobile-number-field" name="' . esc_attr( self::FIELD_NAME ) . '" value="' . esc_attr( $value ) . '" placeholder="01XXXXXXXXX" required autocomplete="tel">';
		echo '<script>(function(){var field=document.getElementById("tutor-mobile-number-field");if(!field){return;}var row=field.closest?field.closest(".tutor-form-row"):null;var email=document.querySelector("#tutor-registration-form input[name=\\"email\\"]");if(!row||!email||!email.closest){return;}var emailRow=email.closest(".tutor-form-row");if(emailRow&&emailRow.parentNode&&row!==emailRow){emailRow.parentNode.insertBefore(row,emailRow.nextSibling);}})();</script>';
	}

	public function registration_errors( $errors, $sanitized_user_login, $user_email ) {
		if ( ! $this->is_registration_request() ) {
			return $errors;
		}

		$raw = $this->get_posted_value( self::FIELD_NAME );
		if ( '' === $raw ) {
			$errors->add( 'tutor_mobile_number_required', __( 'Mobile number is required.', 'tutor-mobile-login-register' ) );
			return $errors;
		}

		$sanitized = $this->sanitize_mobile( $raw );
		if ( '' === $sanitized || ! $this->is_mobile_format_valid( $sanitized ) ) {
			$errors->add( 'tutor_mobile_number_invalid', __( 'Please enter a valid mobile number.', 'tutor-mobile-login-register' ) );
			return $errors;
		}

		$normalized = $this->normalize_mobile( $sanitized );
		if ( '' === $normalized ) {
			$errors->add( 'tutor_mobile_number_invalid', __( 'Please enter a valid mobile number.', 'tutor-mobile-login-register' ) );
			return $errors;
		}

		$existing = $this->get_user_id_by_mobile( $normalized );
		if ( $existing ) {
			$errors->add( 'tutor_mobile_number_duplicate', __( 'Mobile number already in use.', 'tutor-mobile-login-register' ) );
		}

		return $errors;
	}

	public function save_mobile_number( $user_id ) {
		if ( ! isset( $_POST[ self::FIELD_NAME ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		$raw = $this->get_posted_value( self::FIELD_NAME );
		if ( '' === $raw ) {
			return;
		}

		$sanitized  = $this->sanitize_mobile( $raw );
		$normalized = $this->normalize_mobile( $sanitized );
		if ( '' === $normalized ) {
			return;
		}

		update_user_meta( $user_id, self::META_KEY, $normalized );
	}

	public function authenticate_with_mobile( $user, $username, $password ) {
		if ( $user instanceof WP_User || is_wp_error( $user ) ) {
			return $user;
		}
		if ( '' === $username || null === $username ) {
			return $user;
		}

		if ( is_email( $username ) ) {
			return $user;
		}
		if ( get_user_by( 'login', $username ) ) {
			return $user;
		}

		$sanitized  = $this->sanitize_mobile( $username );
		$normalized = $this->normalize_mobile( $sanitized );
		if ( '' === $normalized ) {
			return $user;
		}

		$user_id = $this->get_user_id_by_mobile( $normalized );
		if ( ! $user_id ) {
			return $user;
		}

		$found_user = get_user_by( 'id', $user_id );
		if ( ! $found_user ) {
			return $user;
		}

		return wp_authenticate_username_password( null, $found_user->user_login, $password );
	}

	public function filter_login_credentials( $creds ) {
		if ( empty( $creds['user_login'] ) ) {
			return $creds;
		}

		$login      = $creds['user_login'];
		$sanitized  = $this->sanitize_mobile( $login );
		$normalized = $this->normalize_mobile( $sanitized );
		if ( '' === $normalized ) {
			return $creds;
		}

		$user_id = $this->get_user_id_by_mobile( $normalized );
		if ( ! $user_id ) {
			return $creds;
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return $creds;
		}

		$creds['user_login'] = $user->user_login;
		return $creds;
	}

	public function inject_login_hint() {
		if ( $this->login_hint_done ) {
			return;
		}
		$this->login_hint_done = true;
		$label = esc_js( __( 'Number, Username or Email Address', 'tutor-mobile-login-register' ) );
		$hint  = esc_js( __( 'You can sign in with your mobile number too.', 'tutor-mobile-login-register' ) );
		echo '<script>(function(){var apply=function(){var inputs=document.querySelectorAll(\"#tutor-login-form input[name=\\\\\"log\\\\\"],#loginform input[name=\\\\\"log\\\\\"],#loginform input[name=\\\\\"user_login\\\\\"]\");if(!inputs.length){return;}for(var i=0;i<inputs.length;i++){inputs[i].setAttribute(\"placeholder\",\"' . $label . '\");}var target=document.querySelector(\"#tutor-login-form input[name=\\\\\"log\\\\\"]\");if(target&&target.parentNode&&!document.getElementById(\"tutor-mobile-login-hint\")){var hint=document.createElement(\"div\");hint.id=\"tutor-mobile-login-hint\";hint.style.marginTop=\"8px\";hint.style.fontSize=\"12px\";hint.style.color=\"#6b7280\";hint.textContent=\"' . $hint . '\";target.parentNode.appendChild(hint);}};if(document.readyState===\"loading\"){document.addEventListener(\"DOMContentLoaded\",apply);}else{apply();}})();</script>';
	}

	public function inject_login_hint_footer() {
		if ( $this->login_hint_done ) {
			return;
		}
		$this->inject_login_hint();
	}

	public function render_profile_field( $user ) {
		$mobile = get_user_meta( $user->ID, self::META_KEY, true );
		?>
		<h2><?php esc_html_e( 'Mobile Number', 'tutor-mobile-login-register' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="tutor-mobile-number"><?php esc_html_e( 'Mobile Number', 'tutor-mobile-login-register' ); ?></label></th>
				<td>
					<input type="text" name="<?php echo esc_attr( self::FIELD_NAME ); ?>" id="tutor-mobile-number" value="<?php echo esc_attr( $mobile ); ?>" class="regular-text" placeholder="01XXXXXXXXX" autocomplete="tel">
					<p class="description"><?php esc_html_e( 'Stored as +8801XXXXXXXXX for Bangladesh numbers.', 'tutor-mobile-login-register' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	public function profile_update_errors( $errors, $update, $user ) {
		if ( ! isset( $_POST[ self::FIELD_NAME ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		$raw = $this->get_posted_value( self::FIELD_NAME );
		if ( '' === $raw ) {
			return;
		}

		$sanitized = $this->sanitize_mobile( $raw );
		if ( '' === $sanitized || ! $this->is_mobile_format_valid( $sanitized ) ) {
			$errors->add( 'tutor_mobile_number_invalid', __( 'Please enter a valid mobile number.', 'tutor-mobile-login-register' ) );
			return;
		}

		$normalized = $this->normalize_mobile( $sanitized );
		if ( '' === $normalized ) {
			$errors->add( 'tutor_mobile_number_invalid', __( 'Please enter a valid mobile number.', 'tutor-mobile-login-register' ) );
			return;
		}

		$existing = $this->get_user_id_by_mobile( $normalized, (int) $user->ID );
		if ( $existing ) {
			$errors->add( 'tutor_mobile_number_duplicate', __( 'Mobile number already in use.', 'tutor-mobile-login-register' ) );
		}
	}

	public function save_profile_mobile( $user_id ) {
		if ( ! isset( $_POST[ self::FIELD_NAME ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		$raw = $this->get_posted_value( self::FIELD_NAME );
		if ( '' === $raw ) {
			delete_user_meta( $user_id, self::META_KEY );
			return;
		}

		$sanitized  = $this->sanitize_mobile( $raw );
		$normalized = $this->normalize_mobile( $sanitized );
		if ( '' === $normalized ) {
			return;
		}

		update_user_meta( $user_id, self::META_KEY, $normalized );
	}

	private function get_user_id_by_mobile( $normalized, $exclude_user_id = 0 ) {
		if ( '' === $normalized ) {
			return 0;
		}

		$args = array(
			'fields'     => 'ids',
			'number'     => 1,
			'meta_key'   => self::META_KEY,
			'meta_value' => $normalized,
		);
		if ( $exclude_user_id ) {
			$args['exclude'] = array( (int) $exclude_user_id );
		}

		$query = new WP_User_Query( $args );
		$ids   = $query->get_results();
		return $ids ? (int) $ids[0] : 0;
	}

	private function is_registration_request() {
		$tutor_action = isset( $_POST['tutor_action'] ) ? wp_unslash( $_POST['tutor_action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( in_array( $tutor_action, array( 'tutor_register_student', 'tutor_register_instructor' ), true ) ) {
			return true;
		}

		$wp_action = isset( $_POST['action'] ) ? wp_unslash( $_POST['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return 'register' === $wp_action;
	}

	private function get_posted_value( $key ) {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return '';
		}
		return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
	}

	private function sanitize_mobile( $raw ) {
		$raw       = (string) $raw;
		$sanitized = preg_replace( '/[^\d+]/', '', $raw );
		if ( '' === $sanitized ) {
			return '';
		}

		if ( 0 !== strpos( $sanitized, '+' ) ) {
			$sanitized = str_replace( '+', '', $sanitized );
			return $sanitized;
		}

		$sanitized = '+' . str_replace( '+', '', substr( $sanitized, 1 ) );
		return $sanitized;
	}

	private function normalize_mobile( $sanitized ) {
		if ( '' === $sanitized ) {
			return '';
		}

		if ( preg_match( '/^01\d{9}$/', $sanitized ) ) {
			return '+88' . $sanitized;
		}
		if ( preg_match( '/^\+8801\d{9}$/', $sanitized ) ) {
			return $sanitized;
		}

		return $sanitized;
	}

	private function is_mobile_format_valid( $sanitized ) {
		if ( preg_match( '/^01\d{9}$/', $sanitized ) ) {
			return true;
		}
		if ( preg_match( '/^\+8801\d{9}$/', $sanitized ) ) {
			return true;
		}
		return (bool) preg_match( '/^\+\d{7,15}$/', $sanitized );
	}
}

Tutor_Mobile_Login_Register::instance();
