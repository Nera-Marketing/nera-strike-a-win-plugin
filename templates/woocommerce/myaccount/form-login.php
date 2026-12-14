<?php
/**
 * Standalone section: sign in with an email code (Nera_SAW_Code_Login).
 *
 * Email step: one address field and the send button. An address with no account
 * comes back with the 18+ and terms ticks and the fields registration plugins add
 * through `woocommerce_register_form` (date of birth…). Code step: the six code
 * boxes of the free verify screen; the theme's free-signup.js moves between them
 * and sends the code by REST, and without it the form posts to the page itself.
 *
 * Override by copying to `nera-strikeawin/woocommerce/myaccount/form-login.php`
 * in a theme (see Nera_SAW_Standalone_Chrome::unoverride_template()).
 *
 * @package Nera_Strikeawin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

$saw_view = Nera_SAW_Code_Login::view();
$saw_err  = $saw_view['errors'];
$saw_val  = $saw_view['values'];

do_action( 'woocommerce_before_customer_login_form' ); ?>

<div class="saw-loginreg" id="customer_login">

<?php if ( 'code' === $saw_view['step'] ) : ?>
	<?php $saw_code = Nera_SAW_I18n::t( 'Verification code' ); ?>
	<div class="saw-verify">
		<h2 class="saw-verify__title"><?php echo esc_html( Nera_SAW_I18n::t( 'Enter your unlock code' ) ); ?></h2>
		<p class="saw-verify__sub">
			<?php
			echo wp_kses(
				Nera_SAW_I18n::t( 'Enter the 6-digit code we sent to {e}.', array( 'e' => '<b>' . esc_html( $saw_view['email'] ) . '</b>' ) ),
				array( 'b' => array() )
			);
			?>
		</p>

		<form class="saw-verify__form" method="post" action="<?php echo esc_url( $saw_view['action'] ); ?>" novalidate data-saw-free-verify data-rest="<?php echo esc_url( $saw_view['rest_verify'] ); ?>" data-resend="<?php echo esc_url( $saw_view['rest_resend'] ); ?>" data-saw-empty="<?php echo esc_attr( Nera_SAW_I18n::t( 'Enter the 6 digits from the email.' ) ); ?>" data-saw-fail="<?php echo esc_attr( Nera_SAW_I18n::t( "We couldn't send your code. Please try again." ) ); ?>">
			<input type="hidden" name="saw_login_code" value="1">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $saw_view['nonce'] ); ?>">
			<input type="hidden" name="saw_lang" value="<?php echo esc_attr( Nera_SAW_Language::current() ); ?>">

			<div class="saw-verify__otp" role="group" aria-label="<?php echo esc_attr( $saw_code ); ?>">
				<?php for ( $saw_n = 1; $saw_n <= 6; $saw_n++ ) : ?>
					<input class="saw-verify__box" name="code[]" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" size="1" aria-label="<?php echo esc_attr( $saw_code . ' ' . $saw_n ); ?>" aria-describedby="saw-verify-code-err"<?php echo 1 === $saw_n ? ' autocomplete="one-time-code"' : ' autocomplete="off"'; ?><?php echo '' !== $saw_view['code_error'] ? ' aria-invalid="true"' : ''; ?>>
				<?php endfor; ?>
			</div>
			<span class="saw-join__err" id="saw-verify-code-err" data-saw-err="code" role="alert"<?php echo '' !== $saw_view['code_error'] ? '' : ' hidden'; ?>><?php echo esc_html( $saw_view['code_error'] ); ?></span>

			<div class="saw-join__acts saw-verify__acts"><span class="saw-ctawrap"><button type="submit" class="saw-go saw-verify__go"><?php esc_html_e( 'Log in', 'woocommerce' ); ?></button></span></div>
			<div class="saw-verify__links">
				<button type="submit" class="saw-verify__link" name="saw_login_resend" value="1" data-saw-resend><?php echo esc_html( Nera_SAW_I18n::t( 'Resend code' ) ); ?></button>
				<span aria-hidden="true">·</span>
				<button type="submit" class="saw-verify__link" name="saw_login_change" value="1" data-saw-change><?php echo esc_html( Nera_SAW_I18n::t( 'Change email' ) ); ?></button>
			</div>
			<p class="saw-verify__note" role="status" data-saw-notice<?php echo '' === $saw_view['code_notice'] ? ' hidden' : ''; ?>><?php echo esc_html( $saw_view['code_notice'] ); ?></p>
		</form>
	</div>

<?php else : ?>
	<?php
	$saw_error = static function ( $field ) use ( $saw_err ) {
		if ( isset( $saw_err[ $field ] ) ) {
			printf( '<span class="saw-join__err" id="saw-login-%1$s-err" role="alert">%2$s</span>', esc_attr( $field ), esc_html( $saw_err[ $field ] ) );
		}
	};
	?>
	<form class="saw-join saw-loginreg__form" method="post" action="<?php echo esc_url( $saw_view['action'] ); ?>" novalidate>
		<input type="hidden" name="saw_login_send" value="1">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $saw_view['nonce'] ); ?>">
		<input type="hidden" name="saw_lang" value="<?php echo esc_attr( Nera_SAW_Language::current() ); ?>">
		<?php if ( '' !== $saw_view['return'] ) : ?>
			<input type="hidden" name="<?php echo esc_attr( Nera_SAW_Standalone_Account::RETURN_PARAM ); ?>" value="<?php echo esc_attr( $saw_view['return'] ); ?>">
		<?php endif; ?>
		<?php if ( $saw_view['new'] ) : ?>
			<input type="hidden" name="saw_login_new" value="1">
		<?php endif; ?>

		<label class="saw-join__field" for="saw-login-email"><?php esc_html_e( 'Email address', 'woocommerce' ); ?><input id="saw-login-email" name="email" type="email" inputmode="email" autocomplete="email" value="<?php echo esc_attr( $saw_view['email'] ); ?>"<?php echo isset( $saw_err['email'] ) ? ' aria-invalid="true" aria-describedby="saw-login-email-err"' : ''; ?>></label>
		<?php $saw_error( 'email' ); ?>

		<?php if ( '' !== $saw_view['notice'] ) : ?>
			<p class="saw-verify__note saw-loginreg__notice" role="status"><?php echo esc_html( $saw_view['notice'] ); ?></p>
		<?php endif; ?>

		<?php if ( $saw_view['new'] ) : ?>
			<div class="saw-loginreg__register">
				<?php do_action( 'woocommerce_register_form' ); ?>
			</div>
			<?php $saw_error( 'register' ); ?>

			<label class="saw-join__ack" for="saw-login-age"><input type="checkbox" id="saw-login-age" name="age_confirm" value="1"<?php checked( ! empty( $saw_val['age_confirm'] ) ); ?><?php echo isset( $saw_err['age_confirm'] ) ? ' aria-invalid="true" aria-describedby="saw-login-age_confirm-err"' : ''; ?>><span><?php esc_html_e( 'I am over the age of 18', 'woocommerce' ); ?></span></label>
			<?php $saw_error( 'age_confirm' ); ?>

			<label class="saw-join__ack" for="saw-login-terms"><input type="checkbox" id="saw-login-terms" name="terms_conditions" value="1"<?php checked( ! empty( $saw_val['terms_conditions'] ) ); ?><?php echo isset( $saw_err['terms_conditions'] ) ? ' aria-invalid="true" aria-describedby="saw-login-terms_conditions-err"' : ''; ?>><span>
				<?php
				printf(
					/* translators: %s: terms and conditions page link */
					esc_html__( 'I agree to the %s', 'woocommerce' ),
					'<a class="saw-join__inl" href="' . esc_url( '' !== $saw_view['terms_url'] ? $saw_view['terms_url'] : '#' ) . '" target="_blank">' . esc_html__( 'Terms &amp; Conditions', 'woocommerce' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				);
				?>
			</span></label>
			<?php $saw_error( 'terms_conditions' ); ?>
		<?php endif; ?>

		<div class="saw-join__acts"><span class="saw-ctawrap"><button type="submit" class="saw-go saw-join__go"><?php echo esc_html( Nera_SAW_I18n::t( 'Send my unlock code' ) ); ?></button></span></div>
		<p class="saw-join__priv"><?php echo esc_html( Nera_SAW_I18n::t( 'We’ll email you a 6-digit code. Your details are used as described in our Privacy policy.' ) ); ?></p>
	</form>
<?php endif; ?>

</div>

<?php do_action( 'woocommerce_after_customer_login_form' ); ?>
