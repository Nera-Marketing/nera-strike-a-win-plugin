<?php
/**
 * Strike And Win → Settings: global plugin configuration.
 *
 *  - Per-question timer WORKING bounds (min/max) the product field validates
 *    against, themselves fenced by the code-level hard clamp (ADR 0005).
 *  - The global Tier set (key, label, default price/multiplier/ceiling) shown on
 *    every competition's Strike And Win tab and overridable there (ADR 0004).
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Settings_Admin
 */
class Nera_SAW_Settings_Admin {

	const SLUG   = 'nera-saw-settings';
	const ACTION = 'nera_saw_save_settings';
	const NONCE  = 'nera_saw_settings_nonce';

	/**
	 * Hook menu + save handler + assets.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Submenu under the Strike And Win menu.
	 */
	public static function menu() {
		add_submenu_page(
			Nera_SAW_Ladder_Admin::SLUG,
			__( 'Settings', 'nera-strikeawin' ),
			__( 'Settings', 'nera-strikeawin' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Shared admin stylesheet on our settings page.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'nera-saw-admin', NERA_SAW_PLUGIN_URL . 'assets/css/admin.css', array(), NERA_SAW_VERSION );
	}

	/**
	 * Persist settings.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'nera-strikeawin' ) );
		}
		check_admin_referer( self::NONCE );

		$strikeawin_method = Nera_SAW_Mode::sanitize_method( $_POST['strikeawin_method'] ?? '' );
		$quiz_method       = Nera_SAW_Mode::sanitize_quiz_method( $_POST['quiz_method'] ?? '' );
		$language_scope    = Nera_SAW_Mode::sanitize_language_scope( $_POST['language_scope'] ?? '' );
		$resume_policy     = Nera_SAW_Mode::sanitize_resume_policy( $_POST['resume_policy'] ?? '' );
		$policy_before     = Nera_SAW_Mode::resume_policy();

		// Minutes, no upper limit. Blank is stored as '' and means the built-in
		// short window (Nera_SAW_Mode::resume_window_seconds()); it is not "no window".
		// The field is disabled (so not posted) unless "Let the player continue" is chosen:
		// then the stored value is kept, so switching policy back and forth loses nothing.
		if ( isset( $_POST['resume_window_minutes'] ) ) {
			$resume_window_raw = trim( sanitize_text_field( wp_unslash( $_POST['resume_window_minutes'] ) ) );
			$resume_window     = ( '' !== $resume_window_raw && (int) $resume_window_raw >= 1 ) ? (int) $resume_window_raw : '';
		} else {
			$stored_settings = Nera_SAW_Constants::settings();
			$resume_window   = isset( $stored_settings['resume_window_minutes'] ) ? $stored_settings['resume_window_minutes'] : Nera_SAW_Constants::RESUME_WINDOW_DEFAULT_MINUTES;
		}

		$timer_min = isset( $_POST['timer_min'] ) ? (int) $_POST['timer_min'] : Nera_SAW_Constants::TIMER_MIN_SECONDS;
		$timer_max = isset( $_POST['timer_max'] ) ? (int) $_POST['timer_max'] : Nera_SAW_Constants::TIMER_MAX_SECONDS;
		$timer_warn = isset( $_POST['timer_warn_seconds'] ) ? (int) $_POST['timer_warn_seconds'] : 3;
		$timer_min = max( 1, $timer_min );
		$timer_max = max( 1, $timer_max );
		if ( $timer_max < $timer_min ) {
			$timer_max = $timer_min;
		}
		$timer_warn = max( 1, min( $timer_max, $timer_warn ) );
		$timer_seconds = isset( $_POST['timer_seconds'] ) && is_numeric( $_POST['timer_seconds'] ) ? (int) $_POST['timer_seconds'] : Nera_SAW_Constants::TIMER_DEFAULT_SECONDS;
		$timer_seconds = max( $timer_min, min( $timer_max, $timer_seconds ) );

		$feedback_seconds = isset( $_POST['feedback_seconds'] ) ? (int) $_POST['feedback_seconds'] : Nera_SAW_Constants::FEEDBACK_SECONDS_DEFAULT;
		$feedback_seconds = max( Nera_SAW_Constants::FEEDBACK_SECONDS_MIN, min( Nera_SAW_Constants::FEEDBACK_SECONDS_MAX, $feedback_seconds ) );
		// An unticked checkbox posts nothing: that is off.
		$reveal_next_button = ! empty( $_POST['reveal_next_button'] );
		$ask_quiz_language  = ! empty( $_POST['ask_quiz_language'] );

		$brand_name = isset( $_POST['brand_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['brand_name'] ) ) ) : '';
		if ( '' === $brand_name ) {
			$brand_name = Nera_SAW_Brand::DEFAULT;
		}

		// Wallet top-up limits: money, never negative, 0 = no limit.
		$wallet_per_txn = isset( $_POST['wallet_topup_max_per_transaction'] ) ? max( 0, round( (float) wp_unslash( $_POST['wallet_topup_max_per_transaction'] ), 2 ) ) : 100;
		$wallet_page    = ! empty( $_POST['wallet_page_enabled'] );
		$wallet_per_day = isset( $_POST['wallet_topup_max_per_day'] ) ? max( 0, round( (float) wp_unslash( $_POST['wallet_topup_max_per_day'] ), 2 ) ) : 250;

		// Checkout: the ticked payment methods (Wallet if none is), and the coupon prompt.
		$checkout_gateways = array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST['checkout_gateways'] ?? array() ) ) ) );
		if ( empty( $checkout_gateways ) ) {
			$checkout_gateways = array( 'wallet' );
		}
		$checkout_coupon = ! empty( $_POST['checkout_show_coupon'] );
		$checkout_country   = ! empty( $_POST['checkout_show_country'] );
		$checkout_show_last = ! empty( $_POST['checkout_show_last_name'] );
		$checkout_last_name = ! empty( $_POST['checkout_last_name_required'] );
		$checkout_facts     = ! empty( $_POST['checkout_show_summary_facts'] );

		// Whole days, at least one; blank or nonsense falls back to the default.
		$share_link_days = isset( $_POST['share_link_days'] ) ? (int) $_POST['share_link_days'] : Nera_SAW_Share::DEFAULT_DAYS;
		$share_link_days = $share_link_days >= 1 ? $share_link_days : Nera_SAW_Share::DEFAULT_DAYS;

		// Whole friends, at least one; blank or nonsense falls back to the default.
		$referral_cap = isset( $_POST['referral_cap'] ) ? (int) $_POST['referral_cap'] : Nera_SAW_Referral::CAP_DEFAULT;
		$referral_cap = $referral_cap >= 1 ? $referral_cap : Nera_SAW_Referral::CAP_DEFAULT;

		$stored_prices = array();
		foreach ( Nera_SAW_Constants::global_tiers() as $stored_tier ) {
			$stored_prices[ (string) $stored_tier['key'] ] = (float) $stored_tier['price'];
		}
		$price_refused = false;

		$tiers = array();
		foreach ( (array) ( $_POST['tier'] ?? array() ) as $row ) {
			$key = isset( $row['key'] ) ? sanitize_key( $row['key'] ) : '';
			if ( '' === $key ) {
				continue;
			}
			$price  = isset( $row['price'] ) ? (float) $row['price'] : 0;
			$stored = $stored_prices[ $key ] ?? null;
			if ( ! Nera_SAW_Constants::quiz_price_allowed( $price, $stored ) ) {
				$price_refused = true;
				if ( null === $stored ) {
					continue; // A new tier has no previous price to keep.
				}
				$price = $stored;
			}
			$tiers[] = array(
				'key'        => $key,
				'label'      => isset( $row['label'] ) ? sanitize_text_field( wp_unslash( $row['label'] ) ) : ucfirst( $key ),
				'price'      => $price,
				'multiplier' => isset( $row['multiplier'] ) ? max( 1, (int) $row['multiplier'] ) : 1,
				'ceiling'    => isset( $row['ceiling'] ) ? max( 0, (int) $row['ceiling'] ) : 0,
			);
		}
		if ( empty( $tiers ) ) {
			$tiers = Nera_SAW_Constants::default_settings()['tiers'];
		}

		update_option(
			Nera_SAW_Constants::OPTION_SETTINGS,
			array(
				// This is a whole-array write: every key the settings own must be
				// listed here or saving the page deletes it.
				'strikeawin_method'  => $strikeawin_method,
				'quiz_method'        => $quiz_method,
				'language_scope'     => $language_scope,
				'resume_policy'      => $resume_policy,
				'resume_window_minutes' => $resume_window,
				'timer_min'          => $timer_min,
				'timer_max'          => $timer_max,
				'timer_warn_seconds' => $timer_warn,
				'timer_seconds'      => $timer_seconds,
				'feedback_seconds'   => $feedback_seconds,
				'reveal_next_button' => $reveal_next_button,
				'ask_quiz_language'  => $ask_quiz_language,
				'brand_name'                       => $brand_name,
				'wallet_topup_max_per_transaction' => $wallet_per_txn,
				'wallet_topup_max_per_day'         => $wallet_per_day,
				'wallet_page_enabled'              => $wallet_page,
				'checkout_gateways'                => $checkout_gateways,
				'checkout_show_coupon'             => $checkout_coupon,
				'checkout_show_country'            => $checkout_country,
				'checkout_show_last_name'          => $checkout_show_last,
				'checkout_last_name_required'      => $checkout_last_name,
				'checkout_show_summary_facts'      => $checkout_facts,
				// Unticking every box posts nothing: that is an empty list, not the default.
				'result_display'                   => Nera_SAW_Constants::sanitize_result_display( isset( $_POST['result_display'] ) ? (array) wp_unslash( $_POST['result_display'] ) : array() ),
				'share_link_days'                  => $share_link_days,
				'social_instagram_url'             => isset( $_POST['social_instagram_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['social_instagram_url'] ) ) ) : '',
				'social_telegram_url'              => isset( $_POST['social_telegram_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['social_telegram_url'] ) ) ) : '',
				'social_facebook_url'              => isset( $_POST['social_facebook_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['social_facebook_url'] ) ) ) : '',
				'referral_enabled'                 => empty( $_POST['referral_enabled'] ) ? 0 : 1,
				'referral_cap'                     => $referral_cap,
				'tiers'              => $tiers,
			)
		);

		// No feature-flag write here: this form renders none of them. The Answer
		// reveal on/off switch is a feature flag and lives on the demo page.

		// Play page override (0 = revert to auto-created page).
		if ( isset( $_POST['play_page_id'] ) ) {
			Nera_SAW_Play_Page::set_page_id( (int) $_POST['play_page_id'] );
		}

		$args = array( 'page' => self::SLUG, 'saw_saved' => '1' );
		if ( $price_refused ) {
			$args['saw_price_refused'] = '1';
		}

		/*
		 * Switching to "close the run" settles whatever was already stuck, under the
		 * policy those runs were played under. Otherwise the backlog falls between
		 * the two: too old for the new policy to judge fairly, and invisible to the
		 * sweep because it has no clock.
		 */
		if ( Nera_SAW_Mode::RESUME_CLOSE === $resume_policy && Nera_SAW_Mode::RESUME_ALLOW === $policy_before ) {
			$result                = Nera_SAW_Run::settle_legacy_runs();
			$args['saw_settled']   = (int) $result['settled'];
			$args['saw_unsettled'] = (int) $result['remaining'];
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Render the settings page.
	 */
	public static function render() {
		$s     = Nera_SAW_Constants::settings();
		$tiers = ! empty( $s['tiers'] ) ? array_values( $s['tiers'] ) : array();
		// No spare row: use the "Add tier" button to append rows.

		echo '<div class="wrap saw-admin">';
		echo '<h1 class="saw-admin__title">' . esc_html__( 'Strike And Win — Settings', 'nera-strikeawin' ) . '</h1>';

		if ( isset( $_GET['saw_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'nera-strikeawin' ) . '</p></div>';
		}
		if ( isset( $_GET['saw_price_refused'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-error saw-price-refused"><p>' . esc_html( Nera_SAW_Constants::quiz_price_refused_message() ) . '</p></div>';
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['saw_settled'] ) ) {
			$settled   = (int) $_GET['saw_settled'];
			$unsettled = isset( $_GET['saw_unsettled'] ) ? (int) $_GET['saw_unsettled'] : 0;

			if ( $settled > 0 ) {
				printf(
					'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %d: number of runs */
							_n(
								'Settled %d run left over from the previous policy — its tickets have been issued and the run closed.',
								'Settled %d runs left over from the previous policy — their tickets have been issued and the runs closed.',
								$settled,
								'nera-strikeawin'
							),
							$settled
						)
					)
				);
			}
			if ( $unsettled > 0 ) {
				printf(
					'<div class="notice notice-warning"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %d: number of runs */
							__( '%d older run(s) still need settling — too many to finish in one save. Go to Strike And Win → Run Clock and back-fill the rest.', 'nera-strikeawin' ),
							$unsettled
						)
					)
				);
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';

		// --- Behaviour card -------------------------------------------------
		// First on the page because these three gate what the rest of the
		// settings even mean: the play page is a mix-mode concept, and the
		// stage-related copy elsewhere only applies under the ladder.
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Behaviour', 'nera-strikeawin' ) . '</h2>';

		self::radio_field(
			'strikeawin_method',
			__( 'StrikeAWin Method', 'nera-strikeawin' ),
			__( 'Where competitions live. Mix keeps them in the main catalogue alongside every other product. Standalone gives the plugin its own section and removes its products from the main site.', 'nera-strikeawin' ),
			Nera_SAW_Mode::methods(),
			Nera_SAW_Mode::method()
		);

		self::radio_field(
			'quiz_method',
			__( 'Quiz Method', 'nera-strikeawin' ),
			__( 'How a run is ordered. Random mixes the difficulty levels across the run; Ladder walks them in stages, easy to hard. Individual competitions can override this on their Strike And Win tab. The front-end prototype was designed around Ladder — Random is the default so that upgrading changes nothing.', 'nera-strikeawin' ),
			Nera_SAW_Mode::quiz_methods(),
			Nera_SAW_Mode::quiz_method()
		);

		// The hold time belongs to "Let the player continue" alone, so it sits under that
		// choice and is only editable while that choice is selected.
		$window_saved = isset( $s['resume_window_minutes'] ) ? $s['resume_window_minutes'] : Nera_SAW_Constants::RESUME_WINDOW_DEFAULT_MINUTES;
		$allow_on     = Nera_SAW_Mode::RESUME_ALLOW === Nera_SAW_Mode::resume_policy();
		$window_html  = '<span class="saw-radio__extra" data-saw-resume-window' . ( $allow_on ? '' : ' hidden' ) . '>';
		$window_html .= '<label class="saw-field"><span><strong>' . esc_html__( 'Minutes to hold an interrupted run', 'nera-strikeawin' ) . '</strong></span> ';
		$window_html .= sprintf(
			'<input type="number" name="resume_window_minutes" min="1" step="1" value="%1$s" placeholder="%2$d" class="small-text"%3$s>',
			esc_attr( (string) $window_saved ),
			(int) Nera_SAW_Constants::RESUME_WINDOW_BLANK_MINUTES,
			$allow_on ? '' : ' disabled'
		);
		$window_html .= '</label>';
		$window_html .= '<span class="saw-muted">' . esc_html(
			sprintf(
				/* translators: %d: minutes used when the field is blank */
				__( 'How long a player who drops out has to come back, counted from the question that ran out. After that the run is closed for an administrator to restore. No upper limit. Leave blank for %d minutes.', 'nera-strikeawin' ),
				Nera_SAW_Constants::RESUME_WINDOW_BLANK_MINUTES
			)
		) . '</span>';
		$window_html .= '</span>';

		self::radio_field(
			'resume_policy',
			__( 'If a run is interrupted', 'nera-strikeawin' ),
			__( 'What happens when a player loses their connection or closes the browser mid-quiz and comes back. This does not cover the Leave button — using that and confirming it is a choice, and it ends the run either way.', 'nera-strikeawin' ),
			Nera_SAW_Mode::resume_policies(),
			Nera_SAW_Mode::resume_policy(),
			array( Nera_SAW_Mode::RESUME_ALLOW => $window_html )
		);
		?>
		<style>.saw-radio__extra{display:block;margin:4px 0 12px 26px}.saw-radio__extra[hidden]{display:none}.saw-radio__extra .saw-muted{display:block;margin-top:4px}</style>
		<script>
		( function () {
			var radios = document.querySelectorAll( 'input[name="resume_policy"]' );
			var box = document.querySelector( '[data-saw-resume-window]' );
			if ( ! radios.length || ! box ) { return; }
			var input = box.querySelector( 'input' );
			function sync() {
				var on = document.querySelector( 'input[name="resume_policy"]:checked' );
				var allow = !! on && on.value === <?php echo wp_json_encode( Nera_SAW_Mode::RESUME_ALLOW ); ?>;
				box.hidden = ! allow;
				input.disabled = ! allow;
			}
			Array.prototype.forEach.call( radios, function ( r ) { r.addEventListener( 'change', sync ); } );
			sync();
		}() );
		</script>
		<?php

		self::radio_field(
			'language_scope',
			__( 'Language Scope', 'nera-strikeawin' ),
			__( 'How far the language choice reaches. Questions only keeps the interface in one language and lets the player choose the language of the questions when a run starts. Whole standalone section also translates the section\'s own content.', 'nera-strikeawin' ),
			Nera_SAW_Mode::language_scopes(),
			Nera_SAW_Mode::language_scope()
		);

		echo '</div>';

		// --- Play page card ------------------------------------------------
		// Only in mix. Standalone serves the quiz from the plugin's own route, so the
		// card would be pointing at a page nothing loads -- and an administrator who
		// "fixed" it by picking a different page would see no change at all, which is
		// worse than the setting being absent.
		//
		// Hiding it does not clear it: the save above is guarded by isset(), so the
		// stored override survives a switch to standalone and comes back intact.
		if ( ! Nera_SAW_Mode::is_standalone() ) {
			$play_page_id = Nera_SAW_Play_Page::get_page_id();
			echo '<div class="saw-card">';
			echo '<h2 class="saw-card__head">' . esc_html__( 'Quiz play page', 'nera-strikeawin' ) . '</h2>';
			echo '<p class="saw-muted">' . esc_html__( 'The page that hosts the quiz. Auto-created on activation; override here if you want the quiz on a different page. The page must contain the [strikeawin_quiz] shortcode.', 'nera-strikeawin' ) . '</p>';
			echo '<div class="saw-field-row"><label class="saw-field"><span>' . esc_html__( 'Play page', 'nera-strikeawin' ) . '</span>';
			wp_dropdown_pages(
				array(
					'name'              => 'play_page_id',
					'selected'         => (int) $play_page_id,
					'show_option_none' => __( '— Auto (create/adopt) —', 'nera-strikeawin' ),
					'option_none_value' => '0',
				)
			);
			echo '</label>';
			if ( $play_page_id > 0 ) {
				echo '<span class="saw-field"><span>' . esc_html__( 'URL', 'nera-strikeawin' ) . '</span><a href="' . esc_url( get_permalink( $play_page_id ) ) . '" target="_blank" rel="noopener">' . esc_html( get_permalink( $play_page_id ) ) . '</a></span>';
			}
			echo '</div>';
			echo '</div>';
		}

		// --- Timer bounds card ---------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Per-question timer', 'nera-strikeawin' ) . '</h2>';
		echo '<p class="saw-muted">' . esc_html__( 'The time a player has for each question. Every competition uses it. It is kept within the window below: minimum is at least 1 second; maximum must be greater than or equal to the minimum.', 'nera-strikeawin' ) . '</p>';
		echo '<div class="saw-field-row">';
		printf(
			'<label class="saw-field"><span>%s</span><input type="number" name="timer_seconds" min="%d" max="%d" value="%d"></label>',
			esc_html__( 'Seconds per question', 'nera-strikeawin' ),
			(int) Nera_SAW_Constants::timer_min(),
			(int) Nera_SAW_Constants::timer_max(),
			(int) Nera_SAW_Constants::timer_seconds()
		);
		printf(
			'<label class="saw-field"><span>%s</span><input type="number" name="timer_min" min="1" value="%d"></label>',
			esc_html__( 'Minimum (s)', 'nera-strikeawin' ),
			(int) $s['timer_min']
		);
		printf(
			'<label class="saw-field"><span>%s</span><input type="number" name="timer_max" min="1" value="%d"></label>',
			esc_html__( 'Maximum (s)', 'nera-strikeawin' ),
			(int) $s['timer_max']
		);
		printf(
			'<label class="saw-field"><span>%s</span><input type="number" name="timer_warn_seconds" min="1" max="%d" value="%d"></label>',
			esc_html__( 'Turn red below (s)', 'nera-strikeawin' ),
			(int) Nera_SAW_Constants::timer_max(),
			(int) Nera_SAW_Constants::timer_warn_seconds()
		);
		echo '</div>';
		echo '<p class="saw-muted">' . esc_html__( 'When a question has this many seconds or fewer left, the countdown bar and number turn red.', 'nera-strikeawin' ) . '</p>';
		echo '</div>';

		// --- Brand name card -----------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Brand name', 'nera-strikeawin' ) . '</h2>';
		echo '<p class="saw-muted">' . esc_html__( 'The site name players see in the footer, the page titles and the emails. Change it here once the client confirms the new name; nothing else needs editing.', 'nera-strikeawin' ) . '</p>';
		printf(
			'<label class="saw-field"><span>%1$s</span><input type="text" name="brand_name" value="%2$s" maxlength="80"></label>',
			esc_html__( 'Name', 'nera-strikeawin' ),
			esc_attr( Nera_SAW_Brand::name() )
		);
		echo '</div>';

		// --- Follow links card ---------------------------------------------
		$social = Nera_SAW_Constants::social_urls();
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Follow links', 'nera-strikeawin' ) . '</h2>';
		echo '<p class="saw-muted">' . esc_html__( 'Shown on the free quiz result and in My tickets. Leave a field empty to hide its button.', 'nera-strikeawin' ) . '</p>';
		printf(
			'<label class="saw-field"><span>%1$s</span><input type="url" name="social_instagram_url" value="%2$s" placeholder="https://"></label>',
			esc_html__( 'Instagram URL', 'nera-strikeawin' ),
			esc_attr( $social['instagram'] )
		);
		printf(
			'<label class="saw-field"><span>%1$s</span><input type="url" name="social_telegram_url" value="%2$s" placeholder="https://"></label>',
			esc_html__( 'Telegram URL', 'nera-strikeawin' ),
			esc_attr( $social['telegram'] )
		);
		printf(
			'<label class="saw-field"><span>%1$s</span><input type="url" name="social_facebook_url" value="%2$s" placeholder="https://"></label>',
			esc_html__( 'Facebook URL', 'nera-strikeawin' ),
			esc_attr( $social['facebook'] )
		);
		echo '</div>';

		// --- Wallet top-up limits card -------------------------------------
		$wallet_symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '';
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Wallet', 'nera-strikeawin' ) . '</h2>';
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="wallet_page_enabled" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Wallet::page_enabled(), true, false ),
			esc_html__( 'Show the wallet page and top-up', 'nera-strikeawin' )
		);
		echo '<p class="saw-muted">' . esc_html__( 'Off: My account has no Wallet row, the wallet page and its transactions history send players to My account, and no top-up can start. Wallet stays a payment method while it is ticked under Checkout, with the balance players already have.', 'nera-strikeawin' ) . '</p>';
		echo '<h3>' . esc_html__( 'Top-up limits', 'nera-strikeawin' ) . '</h3>';
		echo '<p class="saw-muted">' . esc_html__( 'The most a player may add to their wallet. Checked on every way of topping up (the form, the cart and checkout, and the REST route); credits an administrator adds by hand are not top-ups and are not limited. A day is the calendar day in the site\'s timezone, and counts top-ups that have been paid. 0 means no limit. These two figures are provisional until the client confirms them.', 'nera-strikeawin' ) . '</p>';
		echo '<div class="saw-field-row">';
		printf(
			'<label class="saw-field"><span>%1$s (%2$s)</span><input type="number" name="wallet_topup_max_per_transaction" min="0" step="0.01" value="%3$s"></label>',
			esc_html__( 'Per top-up', 'nera-strikeawin' ),
			esc_html( $wallet_symbol ),
			esc_attr( (string) ( isset( $s['wallet_topup_max_per_transaction'] ) ? $s['wallet_topup_max_per_transaction'] : 100 ) )
		);
		printf(
			'<label class="saw-field"><span>%1$s (%2$s)</span><input type="number" name="wallet_topup_max_per_day" min="0" step="0.01" value="%3$s"></label>',
			esc_html__( 'Per day', 'nera-strikeawin' ),
			esc_html( $wallet_symbol ),
			esc_attr( (string) ( isset( $s['wallet_topup_max_per_day'] ) ? $s['wallet_topup_max_per_day'] : 250 ) )
		);
		echo '</div>';
		echo '</div>';

		// --- Checkout card -------------------------------------------------
		$checkout_on = Nera_SAW_Checkout::enabled_gateways();
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Checkout', 'nera-strikeawin' ) . '</h2>';
		echo '<p class="saw-muted">' . esc_html__( 'The checkout asks for first name, email and mobile number, and a last name and a country (one of the 39 countries the payment provider covers) only when shown below, and nothing else; consent is the tick on Before you pay. Which payment methods it offers is set here: Wallet only until a payment provider is agreed. Tick a provider to bring it back. A wallet top-up is unaffected.', 'nera-strikeawin' ) . '</p>';
		echo '<div class="saw-field-block"><strong>' . esc_html__( 'Payment methods shown', 'nera-strikeawin' ) . '</strong>';
		$choices = array();
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
				$choices[ $gateway->id ] = wp_strip_all_tags( (string) $gateway->get_method_title() ) . ' (' . $gateway->id . ')';
			}
		}
		$choices[ Nera_SAW_Checkout::SPLIT ] = __( 'Part wallet, part card (also needs the card gateway ticked)', 'nera-strikeawin' ) . ' (' . Nera_SAW_Checkout::SPLIT . ')';
		foreach ( $choices as $gateway_id => $gateway_label ) {
			printf(
				'<label class="saw-field saw-field--check"><input type="checkbox" name="checkout_gateways[]" value="%1$s"%2$s> <span>%3$s</span></label>',
				esc_attr( $gateway_id ),
				checked( in_array( $gateway_id, $checkout_on, true ), true, false ),
				esc_html( $gateway_label )
			);
		}
		echo '</div>';
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="checkout_show_coupon" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Checkout::coupon_prompt_enabled(), true, false ),
			esc_html__( 'Show the "Have a coupon?" prompt at checkout. Off by default; it is how a coupon prize from an offline draw is redeemed, so switch it on if you award them.', 'nera-strikeawin' )
		);
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="checkout_show_country" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Checkout::show_country(), true, false ),
			esc_html__( 'Ask for the country (one of the 39 countries the payment provider covers). Off by default: no country field, and the billing country is the United Kingdom. A competition can override this on its Strike And Win tab.', 'nera-strikeawin' )
		);
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="checkout_show_last_name" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Checkout::show_last_name(), true, false ),
			esc_html__( 'Show the last name field. On by default. Off: no last name field, and the order\'s billing last name is left empty (the player\'s saved last name is not changed). A competition can override this on its Strike And Win tab.', 'nera-strikeawin' )
		);
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="checkout_last_name_required" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Checkout::last_name_required(), true, false ),
			esc_html__( 'Require the last name. Off by default: the last name is optional. Has no effect while the last name field is hidden. A competition can override this on its Strike And Win tab.', 'nera-strikeawin' )
		);
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="checkout_show_summary_facts" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Checkout::show_summary_facts(), true, false ),
			esc_html__( 'Show the facts list in the pay sheet summary (questions, timer, most this run, closes). On by default. A competition can override this on its Strike And Win tab.', 'nera-strikeawin' )
		);
		echo '</div>';

		// --- Answer reveal card --------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Answer reveal', 'nera-strikeawin' ) . '</h2>';
		$reveal_next = Nera_SAW_Constants::reveal_next_button();
		echo '<p class="saw-muted">' . esc_html__( 'After a player submits an answer, the question is held on screen with the correct option highlighted green, a wrong pick red, and the ticket total updated.', 'nera-strikeawin' ) . ' '
			. ( $reveal_next
				? esc_html__( 'The player can skip the wait with the Next button.', 'nera-strikeawin' )
				: esc_html__( 'The next question follows by itself when the hold ends.', 'nera-strikeawin' ) )
			. '</p>';
		// The on/off switch lives with the other feature flags on the demo page; this
		// card owns only the duration. If the reveal is not appearing, that switch is
		// the first thing to check.
		if ( ! Nera_SAW_Constants::quiz_feedback_enabled() ) {
			echo '<p class="saw-muted"><strong>' . esc_html__( 'Answer feedback is currently switched off, so this hold does nothing.', 'nera-strikeawin' ) . '</strong> ';
			printf(
				'<a href="%s">%s</a></p>',
				esc_url( admin_url( 'tools.php?page=' . Nera_SAW_Seeder_Admin::SLUG ) ),
				esc_html__( 'Turn it on under Feature flags →', 'nera-strikeawin' )
			);
		}
		echo '<div class="saw-field-row">';
		printf(
			'<label class="saw-field"><span>%s</span><input type="number" name="feedback_seconds" min="%d" max="%d" value="%d"></label>',
			esc_html__( 'Hold for (s)', 'nera-strikeawin' ),
			(int) Nera_SAW_Constants::FEEDBACK_SECONDS_MIN,
			(int) Nera_SAW_Constants::FEEDBACK_SECONDS_MAX,
			(int) Nera_SAW_Constants::feedback_seconds()
		);
		echo '</div>';
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="reveal_next_button" value="1"%1$s> <span>%2$s</span></label>',
			checked( $reveal_next, true, false ),
			esc_html__( 'Show the Next button during the answer reveal', 'nera-strikeawin' )
		);
		echo '<p class="saw-muted">' . esc_html__( 'The next question\'s timer starts when that question is served, so this hold never eats into a player\'s answering time.', 'nera-strikeawin' ) . '</p>';
		echo '</div>';

		// --- Quiz language card --------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Quiz language', 'nera-strikeawin' ) . '</h2>';
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="ask_quiz_language" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Constants::ask_quiz_language(), true, false ),
			esc_html__( 'Ask players to pick the quiz language', 'nera-strikeawin' )
		);
		echo '<p class="saw-muted">' . esc_html__( 'When this is off, questions follow the language the player is browsing the site in.', 'nera-strikeawin' ) . '</p>';
		echo '</div>';

		// --- Share link card -----------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Shared result links', 'nera-strikeawin' ) . '</h2>';
		echo '<p class="saw-muted">' . esc_html__( 'A player can share a link to a finished run\'s result. The link stops working after this many days, or once the competition is drawn, whichever comes first. Each competition can set its own number on its Strike And Win tab.', 'nera-strikeawin' ) . '</p>';
		echo '<div class="saw-field-row">';
		printf(
			'<label class="saw-field"><span>%s</span><input type="number" name="share_link_days" min="1" step="1" value="%d"></label>',
			esc_html__( 'Link lives for (days)', 'nera-strikeawin' ),
			(int) Nera_SAW_Share::days()
		);
		echo '</div>';
		echo '</div>';

		// --- Referral card -------------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Referral', 'nera-strikeawin' ) . '</h2>';
		printf(
			'<label class="saw-field saw-field--check"><input type="checkbox" name="referral_enabled" value="1"%1$s> <span>%2$s</span></label>',
			checked( Nera_SAW_Referral::enabled(), true, false ),
			esc_html__( 'Give players a personal link that rewards friends who join', 'nera-strikeawin' )
		);
		echo '<p class="saw-muted">' . esc_html__( 'A friend counts once they have created an account through the link, verified their email and finished the free quiz. The player and the friend then each get one bonus ticket in that free competition. Off: no link is shown and nothing is rewarded.', 'nera-strikeawin' ) . '</p>';
		echo '<div class="saw-field-row">';
		printf(
			'<label class="saw-field"><span>%s</span><input type="number" name="referral_cap" min="1" step="1" value="%d"></label>',
			esc_html__( 'Most friends rewarded per player in each free competition', 'nera-strikeawin' ),
			(int) Nera_SAW_Referral::cap()
		);
		echo '</div>';
		echo '</div>';

		// --- Result screen card --------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Result screen', 'nera-strikeawin' ) . '</h2>';
		echo '<p class="saw-muted">' . esc_html__( 'Optional blocks on the screen a player sees after a run. The score, tickets earned, the per-question bar, the draw box and the actions always show. Each competition can use its own choice on its Strike And Win tab.', 'nera-strikeawin' ) . '</p>';
		$result_on = Nera_SAW_Constants::result_display();
		foreach ( Nera_SAW_Constants::result_blocks() as $block => $block_label ) {
			printf(
				'<label class="saw-field saw-field--check"><input type="checkbox" name="result_display[]" value="%1$s"%2$s> <span>%3$s</span></label>',
				esc_attr( $block ),
				checked( in_array( $block, $result_on, true ), true, false ),
				esc_html( $block_label )
			);
		}
		echo '</div>';

		// --- Global tiers card ---------------------------------------------
		echo '<div class="saw-card">';
		echo '<h2 class="saw-card__head">' . esc_html__( 'Global tiers', 'nera-strikeawin' ) . '</h2>';
		echo '<p class="saw-muted">' . esc_html__( 'The entry tiers offered on every competition. Each competition can override price / multiplier / ceiling and enable or disable individual tiers on its Strike And Win tab. Multiplier scales tickets won, never chance. Ceiling = max tickets won per tier per competition (0 = no cap).', 'nera-strikeawin' ) . '</p>';
		echo '<table class="saw-table" id="saw-tiers-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Key', 'nera-strikeawin' ) . '</th>';
		echo '<th>' . esc_html__( 'Label', 'nera-strikeawin' ) . '</th>';
		echo '<th>' . esc_html__( 'Price', 'nera-strikeawin' ) . '</th>';
		echo '<th>' . esc_html__( 'Multiplier', 'nera-strikeawin' ) . '</th>';
		echo '<th>' . esc_html__( 'Ceiling', 'nera-strikeawin' ) . '</th>';
		echo '<th></th></tr></thead><tbody>';
		foreach ( $tiers as $i => $tier ) {
			self::tier_row( (int) $i, $tier );
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button" id="saw-add-tier">' . esc_html__( '+ Add tier', 'nera-strikeawin' ) . '</button></p>';
		echo '</div>';

		submit_button( __( 'Save settings', 'nera-strikeawin' ), 'primary saw-btn-primary' );
		echo '</form>';

		// Tier repeater JS.
		?>
		<script type="text/html" id="saw-tier-template">
			<?php self::tier_row( 0, array( 'key' => '', 'label' => '', 'price' => '', 'multiplier' => '', 'ceiling' => '' ), true ); ?>
		</script>
		<script>
		( function() {
			var body = document.querySelector( '#saw-tiers-table tbody' );
			var tpl  = document.getElementById( 'saw-tier-template' ).innerHTML;
			function reindex() {
				body.querySelectorAll( 'tr' ).forEach( function( tr, i ) {
					tr.querySelectorAll( '[data-name]' ).forEach( function( el ) {
						el.setAttribute( 'name', 'tier[' + i + '][' + el.getAttribute( 'data-name' ) + ']' );
					} );
				} );
			}
			document.getElementById( 'saw-add-tier' ).addEventListener( 'click', function() {
				var tr = document.createElement( 'tr' );
				tr.innerHTML = tpl.trim();
				body.appendChild( tr );
				reindex();
			} );
			body.addEventListener( 'click', function( e ) {
				if ( e.target.classList.contains( 'saw-remove-tier' ) ) {
					e.target.closest( 'tr' ).remove();
					reindex();
				}
			} );
			reindex();
		} )();
		</script>
		<?php
		echo '</div>';
	}

	/**
	 * Render a global-tier table row.
	 *
	 * @param int   $i    Row index.
	 * @param array $tier Tier row.
	 * @param bool  $tpl  Template mode.
	 */
	private static function tier_row( $i, $tier, $tpl = false ) {
		$n = function ( $field ) use ( $i, $tpl ) {
			return $tpl ? '' : sprintf( 'name="tier[%d][%s]"', (int) $i, $field );
		};
		echo '<tr>';
		printf( '<td><input type="text" data-name="key" %s value="%s"></td>', $n( 'key' ), esc_attr( $tier['key'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<td><input type="text" data-name="label" %s value="%s"></td>', $n( 'label' ), esc_attr( $tier['label'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<td><input type="number" step="0.01" min="0" data-name="price" %s value="%s" style="width:90px"></td>', $n( 'price' ), esc_attr( $tier['price'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<td><input type="number" min="1" data-name="multiplier" %s value="%s" style="width:80px"></td>', $n( 'multiplier' ), esc_attr( $tier['multiplier'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<td><input type="number" min="0" data-name="ceiling" %s value="%s" style="width:80px"></td>', $n( 'ceiling' ), esc_attr( $tier['ceiling'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<td><button type="button" class="button-link saw-remove-tier" title="' . esc_attr__( 'Remove', 'nera-strikeawin' ) . '">&times;</button></td>';
		echo '</tr>';
	}

	/**
	 * A labelled set of radios for one of the behaviour settings.
	 *
	 * Radios rather than a select: there are only ever two choices and each one
	 * needs its own sentence. A select hides the option not currently chosen,
	 * which is exactly the one an administrator is trying to understand.
	 *
	 * @param string $name     Field name.
	 * @param string $label    Field label.
	 * @param string $help     Explanatory sentence shown under the label.
	 * @param array  $choices  key => label.
	 * @param string $selected Currently resolved value.
	 */
	private static function radio_field( $name, $label, $help, array $choices, $selected, array $extras = array() ) {
		echo '<div class="saw-field-block">';
		echo '<p class="saw-field-block__label"><strong>' . esc_html( $label ) . '</strong></p>';
		echo '<p class="saw-muted">' . esc_html( $help ) . '</p>';
		foreach ( $choices as $value => $choice_label ) {
			printf(
				'<label class="saw-radio"><input type="radio" name="%1$s" value="%2$s"%3$s> <span>%4$s</span></label>',
				esc_attr( $name ),
				esc_attr( $value ),
				checked( (string) $selected, (string) $value, false ),
				esc_html( $choice_label )
			);
			// Markup that belongs to one choice (already escaped by the caller), printed
			// directly under it.
			if ( isset( $extras[ $value ] ) ) {
				echo $extras[ $value ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
		echo '</div>';
	}
}
