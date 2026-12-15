<?php
/**
 * Standalone section: players sign in with an email code, never a password.
 *
 * The section's logged-out My account shows one email form. A known address is
 * sent a 6-digit code; an address with no account first ticks 18+ and the terms
 * (plus whatever a registration plugin adds through `woocommerce_register_form`,
 * checked through `woocommerce_process_registration_errors`) and gets its account
 * once the code is right. Sending, limits, the code check and the login itself
 * are Nera_SAW_Free_Signup's: the pending record carries `mode` = MODE, which
 * skips the free rules tick and sends the player back to where they came from.
 *
 * In standalone mode a password login is refused for accounts that cannot edit
 * content (wp-login.php, the WooCommerce login form, XML-RPC): staff keep their
 * password, players use the code.
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Code_Login
 */
class Nera_SAW_Code_Login {

	/**
	 * Pending-record mode of a sign-in (the free sign-up has none).
	 */
	const MODE = 'login';

	/**
	 * Query var that shows the code step on My account.
	 */
	const STEP_PARAM = 'saw_login';

	/**
	 * What a plain form post left for the template.
	 *
	 * @var array{values:array,errors:array,notice:string,new:bool,code_error:string,code_notice:string}
	 */
	private static $state = array(
		'values'      => array(),
		'errors'      => array(),
		'notice'      => '',
		'new'         => false,
		'code_error'  => '',
		'code_notice' => '',
	);

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle' ), 5 );
		// Late, so the refusal comes after every other check on the account.
		add_filter( 'wp_authenticate_user', array( __CLASS__, 'refuse_password' ), 99, 2 );
	}

	/**
	 * Refuse a password login by a player while the section runs standalone. The
	 * code login passes an empty password through the same filter and goes on.
	 *
	 * @param WP_User|WP_Error $user     Account found for the login.
	 * @param string           $password Password given.
	 * @return WP_User|WP_Error
	 */
	public static function refuse_password( $user, $password ) {
		if ( ! $user instanceof WP_User || '' === (string) $password || ! Nera_SAW_Mode::is_standalone() || user_can( $user, 'edit_posts' ) ) {
			return $user;
		}
		return new WP_Error( 'saw_code_login_only', Nera_SAW_I18n::t( 'Player accounts sign in with an email code on My account.' ) );
	}

	/**
	 * Whether this request is the section's My account for a logged-out visitor.
	 *
	 * @return bool
	 */
	public static function on_screen() {
		return ! is_user_logged_in()
			&& class_exists( 'Nera_SAW_Standalone_Basket' )
			&& 'saw' === Nera_SAW_Standalone_Basket::context()
			&& function_exists( 'is_account_page' )
			&& is_account_page();
	}

	/**
	 * Never cached; plain form posts of both steps.
	 */
	public static function handle() {
		if ( ! self::on_screen() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();

		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
			return;
		}
		$post  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked below.
		$nonce = isset( $post['_wpnonce'] ) ? sanitize_text_field( (string) $post['_wpnonce'] ) : '';
		if ( isset( $post['saw_login_send'] ) ) {
			if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				self::$state['errors'] = array( 'email' => Nera_SAW_I18n::t( 'This page has expired. Reload it and try again.' ) );
				return;
			}
			self::send( $post );
		} elseif ( isset( $post['saw_login_code'] ) ) {
			if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				self::$state['code_error'] = Nera_SAW_I18n::t( 'This page has expired. Reload it and try again.' );
				return;
			}
			self::check( $post );
		}
	}

	/**
	 * Email step: send a code, or ask an address with no account for its ticks.
	 *
	 * @param array $post Unslashed form fields.
	 */
	private static function send( array $post ) {
		$email  = strtolower( trim( sanitize_email( (string) ( $post['email'] ?? '' ) ) ) );
		$return = self::return_from( $post );

		self::$state['values'] = array(
			'email'            => $email,
			'return'           => $return,
			'age_confirm'      => ! empty( $post['age_confirm'] ),
			'terms_conditions' => ! empty( $post['terms_conditions'] ),
		);
		if ( '' === $email || ! is_email( $email ) ) {
			self::$state['errors'] = array( 'email' => Nera_SAW_I18n::t( 'Enter a valid email address.' ) );
			return;
		}

		$fields = array(
			'email'          => $email,
			'mode'           => self::MODE,
			'competition_id' => 0,
			'return'         => $return,
		);
		if ( ! get_user_by( 'email', $email ) ) {
			self::$state['new'] = true;
			// The ticks were not on the form yet: show them first.
			if ( empty( $post['saw_login_new'] ) ) {
				self::$state['notice'] = Nera_SAW_I18n::t( 'No account uses this email yet. Tick both boxes to create one.' );
				return;
			}
			$errors = self::registration_errors( $email, $post );
			if ( $errors ) {
				self::$state['errors'] = $errors;
				return;
			}
			$fields['register'] = self::registration_fields( $post );
		}

		$sent = Nera_SAW_Free_Signup::issue_code( $fields );
		if ( true !== $sent ) {
			self::$state['errors'] = Nera_SAW_Free_Signup::field_errors( $sent );
			return;
		}
		Nera_SAW_Free_Signup::remember( $email );
		wp_safe_redirect( self::code_url() );
		exit;
	}

	/**
	 * The ticks, then the registration checks other plugins add (date of birth…).
	 * No full name is asked here, so a theme's name check is dropped, with the
	 * theme's own copies of the two ticks checked above.
	 *
	 * @param string $email Address.
	 * @param array  $post  Unslashed form fields (the checks read `$_POST`).
	 * @return array Field => message.
	 */
	private static function registration_errors( $email, array $post ) {
		$fields = array();
		if ( empty( $post['age_confirm'] ) ) {
			$fields['age_confirm'] = Nera_SAW_I18n::t( 'Tick this box to continue.' );
		}
		if ( empty( $post['terms_conditions'] ) ) {
			$fields['terms_conditions'] = Nera_SAW_I18n::t( 'Tick this box to continue.' );
		}
		$error = apply_filters( 'woocommerce_process_registration_errors', new WP_Error(), '', '', $email );
		if ( is_wp_error( $error ) ) {
			foreach ( array( 'name_required', 'password_mismatch', 'terms_required', 'age_required' ) as $code ) {
				$error->remove( $code );
			}
			if ( $error->has_errors() ) {
				$fields['register'] = implode( ' ', $error->get_error_messages() );
			}
		}
		return $fields;
	}

	/**
	 * The registration fields to put back into the request when the account is
	 * created, where registration plugins save them from.
	 *
	 * @param array $post Unslashed form fields.
	 * @return array
	 */
	private static function registration_fields( array $post ) {
		$keep = array();
		foreach ( $post as $key => $value ) {
			$key = (string) $key;
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			if ( 0 === strpos( $key, 'nera_dob_' ) || 'nera_phone' === $key || 'age_confirm' === $key || 'terms_conditions' === $key ) {
				$keep[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		return $keep;
	}

	/**
	 * Code step posted without script: the code, "Resend code" or "Change email".
	 *
	 * @param array $post Unslashed form fields.
	 */
	private static function check( array $post ) {
		$pending = self::pending();
		$email   = Nera_SAW_Free_Signup::session_email();

		if ( isset( $post['saw_login_change'] ) || ! $pending ) {
			$return = $pending ? (string) ( $pending['fields']['return'] ?? '' ) : '';
			wp_safe_redirect( Nera_SAW_Standalone_Account::login_url( $return ) );
			exit;
		}
		if ( isset( $post['saw_login_resend'] ) ) {
			$sent = Nera_SAW_Free_Signup::resend( $email );
			if ( true === $sent ) {
				self::$state['code_notice'] = Nera_SAW_I18n::t( 'New code sent to {e}', array( 'e' => $email ) );
			} else {
				self::$state['code_error'] = $sent->get_error_message();
			}
			return;
		}

		$code = $post['code'] ?? '';
		$code = is_array( $code ) ? implode( '', array_map( 'strval', $code ) ) : (string) $code;
		$done = Nera_SAW_Free_Signup::verify( $email, $code );
		if ( is_wp_error( $done ) ) {
			self::$state['code_error'] = $done->get_error_message();
			return;
		}
		wp_safe_redirect( Nera_SAW_Free_Signup::done_url( $pending ) );
		exit;
	}

	/**
	 * This browser's pending sign-in, or null (none, or a free sign-up).
	 *
	 * @return array|null
	 */
	public static function pending() {
		$pending = Nera_SAW_Free_Signup::pending();
		return $pending && self::MODE === ( $pending['fields']['mode'] ?? '' ) ? $pending : null;
	}

	/**
	 * A return address from request fields, kept only when inside the section.
	 *
	 * @param array $source Unslashed request fields.
	 * @return string
	 */
	private static function return_from( array $source ) {
		$to = isset( $source[ Nera_SAW_Standalone_Account::RETURN_PARAM ] ) && is_string( $source[ Nera_SAW_Standalone_Account::RETURN_PARAM ] )
			? esc_url_raw( $source[ Nera_SAW_Standalone_Account::RETURN_PARAM ] )
			: '';
		return '' !== $to && Nera_SAW_Standalone_Account::url_is_section( $to ) ? $to : '';
	}

	/**
	 * Where a signed-in player goes: the return address, else My account.
	 *
	 * @param string $return_to Return address from the pending record.
	 * @return string
	 */
	public static function return_url( $return_to ) {
		$return_to = (string) $return_to;
		if ( '' !== $return_to && Nera_SAW_Standalone_Account::url_is_section( $return_to ) ) {
			return $return_to;
		}
		return self::account_url();
	}

	/**
	 * The section's My account, in the current language.
	 *
	 * @return string
	 */
	public static function account_url() {
		$url = class_exists( 'Nera_SAW_Standalone_Pages' ) ? (string) Nera_SAW_Standalone_Pages::url( 'my-account' ) : '';
		$url = '' !== $url ? $url : (string) wc_get_page_permalink( 'myaccount' );
		return class_exists( 'Nera_SAW_Language' ) ? Nera_SAW_Language::carry_current_language( $url ) : $url;
	}

	/**
	 * My account showing the code step.
	 *
	 * @return string
	 */
	public static function code_url() {
		return add_query_arg( self::STEP_PARAM, 'code', self::account_url() );
	}

	/**
	 * What the form shows.
	 *
	 * @return array step ('email' or 'code'), email, values, errors, notice, new,
	 *               return, code_error, code_notice, terms_url, action, nonce,
	 *               rest_verify, rest_resend.
	 */
	public static function view() {
		$pending = self::pending();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which step to show.
		$code   = $pending && isset( $_GET[ self::STEP_PARAM ] ) && 'code' === sanitize_key( wp_unslash( $_GET[ self::STEP_PARAM ] ) );
		$values = self::$state['values'];
		$terms  = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'terms' ) : 0;

		return array(
			'step'        => $code ? 'code' : 'email',
			'email'       => $code ? (string) $pending['email'] : (string) ( $values['email'] ?? '' ),
			'values'      => $values,
			'errors'      => self::$state['errors'],
			'notice'      => self::$state['notice'],
			'new'         => self::$state['new'],
			'return'      => isset( $values['return'] ) ? (string) $values['return'] : self::return_from( wp_unslash( $_GET ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'code_error'  => self::$state['code_error'],
			'code_notice' => self::$state['code_notice'],
			'terms_url'   => $terms > 0 ? (string) get_permalink( $terms ) : '',
			'action'      => $code ? self::code_url() : self::account_url(),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'rest_verify' => rest_url( Nera_SAW_Rest::NS . '/free/verify' ),
			'rest_resend' => rest_url( Nera_SAW_Rest::NS . '/free/resend' ),
		);
	}
}
