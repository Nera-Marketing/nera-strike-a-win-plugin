<?php
/**
 * Front-end quiz surface: the [strikeawin_quiz] shortcode + Vite/Vue assets.
 *
 * The gameplay is rendered by a Vue island (built with Vite). The server stays
 * authoritative: Vue calls the drip REST API per slot; the answer key never
 * ships to the client; localStorage holds only a breadcrumb.
 *
 * Dev mode: define( 'NERA_SAW_DEV', true ) in wp-config.php and run `npm run dev`
 * in the plugin directory (port 5175).
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Frontend
 */
class Nera_SAW_Frontend {

	const SHORTCODE      = 'strikeawin_quiz';
	const SCRIPT_HANDLE  = 'nera-saw-app';
	const STYLE_HANDLE   = 'nera-saw-styles';
	const DATA_OBJECT    = 'NeraSAW';
	const DEV_SERVER_URL = 'http://localhost:5175';
	const DEV_ENTRY      = 'src/strikeawin.js';

	/**
	 * Hook shortcode + play-page chrome.
	 */
	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_play_page_assets' ), 16 );
	}

	/**
	 * Whether the current request is the configured play page.
	 *
	 * @return bool
	 */
	private static function is_play_page() {
		$page_id = Nera_SAW_Play_Page::get_page_id();
		return $page_id > 0 && is_page( $page_id );
	}

	/**
	 * Full-width play page layout + background (Spin To Win parity).
	 */
	public static function enqueue_play_page_assets() {
		if ( ! self::is_play_page() ) {
			return;
		}
		wp_enqueue_style(
			'nera-saw-play-page',
			NERA_SAW_PLUGIN_URL . 'assets/css/play-page.css',
			array(),
			NERA_SAW_VERSION
		);
	}

	/**
	 * @param array $classes Body classes.
	 * @return array
	 */
	public static function body_class( $classes ) {
		if ( self::is_play_page() ) {
			$classes[] = 'nera-strikeawin-page';
		}
		return $classes;
	}

	/**
	 * Render the shortcode.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		self::enqueue_shell_styles();

		if ( ! is_user_logged_in() ) {
			$inner = '<div class="saw-login-card"><p class="saw-login-text">' . sprintf(
				/* translators: %s login url */
				wp_kses_post( __( 'Please <a href="%s">log in</a> to use your runs and earn tickets.', 'nera-strikeawin' ) ),
				esc_url( wp_login_url( get_permalink() ) )
			) . '</p></div>';

			return self::wrap_page_shell(
				$inner,
				array(
					'title' => Nera_SAW_I18n::t( 'Play [BRAND]' ),
					'intro' => Nera_SAW_I18n::t( 'Log in to play the quiz and earn tickets for the draw.' ),
				)
			);
		}

		/*
		 * The URL wins when both are present, so a deep link (e.g. an order's Play
		 * button) can still send a player to a specific competition on the play
		 * page even though that page's shortcode carries no `id` of its own. The
		 * attribute exists for the opposite case: embedding this competition's
		 * quiz on some OTHER page, where there is no `saw_competition` query arg
		 * to read.
		 */
		$atts = shortcode_atts( array( 'id' => 0, 'tier' => '' ), $atts, self::SHORTCODE );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$competition_id = isset( $_GET[ Nera_SAW_Play_Page::QV_COMPETITION ] )
			? absint( $_GET[ Nera_SAW_Play_Page::QV_COMPETITION ] )
			: absint( $atts['id'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tier_key = isset( $_GET[ Nera_SAW_Play_Page::QV_TIER ] )
			? sanitize_key( wp_unslash( $_GET[ Nera_SAW_Play_Page::QV_TIER ] ) )
			: sanitize_key( $atts['tier'] );

		// A run is started ONLY from the Overview screen's Start button (token-gated,
		// in-page); no URL starts a run (ADR 0007). So the play page always renders
		// the Overview for a competition, or the hub. A tier narrows which of that
		// competition's Start cards the Overview shows — it never skips the click.
		if ( $competition_id > 0 ) {
			return self::wrap_page_shell(
				self::render_competition_overview( $competition_id, $tier_key ),
				self::competition_hero( wc_get_product( $competition_id ), $competition_id )
			);
		}

		return self::wrap_page_shell(
			self::render_hub(),
			array(
				'title' => Nera_SAW_I18n::t( 'Your [BRAND] entries' ),
				'intro' => Nera_SAW_I18n::t( 'Each run is one quiz. Correct answers earn tickets in the draw.' ),
			)
		);
	}

	/**
	 * Shell styles for hub + overview (Vue ships its own gameplay CSS).
	 */
	private static function enqueue_shell_styles() {
		wp_enqueue_style( self::STYLE_HANDLE . '-shell', NERA_SAW_PLUGIN_URL . 'assets/css/quiz.css', array(), NERA_SAW_VERSION );
	}

	/**
	 * Where the result screen's "Responsible play" link goes.
	 *
	 * @return string
	 */
	public static function responsible_play_url() {
		$url = class_exists( 'Nera_SAW_Standalone_Pages' ) ? Nera_SAW_Standalone_Pages::url( 'player-protection' ) : '';
		if ( ! $url && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$url = wc_get_account_endpoint_url( Nera_SAW_Account_Pages::RESPONSIBLE_PLAY );
		}
		return (string) $url;
	}

	/**
	 * A competition's page: the standalone section's own route when there is
	 * one, else the product permalink.
	 *
	 * @param int $competition_id Competition product ID.
	 * @return string
	 */
	public static function competition_permalink( $competition_id ) {
		$url = (string) apply_filters( 'nera_saw_standalone_competition_url', '', (int) $competition_id );
		return '' !== $url ? $url : (string) get_permalink( (int) $competition_id );
	}

	/**
	 * Enqueue the Vue island (Vite manifest in prod, dev server in dev) + localise.
	 *
	 * Public: the standalone section's own play template mounts the same Vue app
	 * without going through render()/render_competition_overview(), so it calls
	 * this directly.
	 */
	public static function enqueue_app( $competition_id = 0 ) {
		self::enqueue_shell_styles();

		$feedback_on = Nera_SAW_Constants::quiz_feedback_enabled();
		$competition_id = (int) $competition_id;

		// Which languages the quiz-language screen can actually offer for THIS
		// competition — empty on a monolingual site, or when the Russian (etc.)
		// bank is too thin for this competition's distribution. See
		// Nera_SAW_Run::playable_languages() and CONTEXT.md "Bank health".
		// With the setting off the list stays empty, so no card shows and the run takes
		// the page's current language.
		$languages = ( $competition_id && Nera_SAW_Constants::ask_quiz_language() ) ? Nera_SAW_Run::playable_languages( $competition_id ) : array();
		$language_names = array();
		foreach ( $languages as $code ) {
			$language_names[ $code ] = class_exists( 'Nera_SAW_Language' ) ? Nera_SAW_Language::name( $code ) : $code;
		}

		// Stage count + stage 1's label/colour, computed WITHOUT starting a run, so
		// the quiz-language screen (shown before any slot exists) can render the same
		// .saw-stagebar header the question/stage-break screens use instead of a bare
		// card — matching the reference design's screen 24. "Stage" is only a
		// deterministic, pre-run concept in ladder mode (Nera_SAW_Run::stage_of()'s own
		// doc comment): in random mode every question is its own stage and slot 1's
		// level is shuffled server-side per run, so a "first stage" label/colour would
		// just be a guess. Leave them blank there rather than show something that
		// might not match the run once it actually starts; stageCount still gets a
		// real (deterministic) total-question count so the "Stage 1 of N" text isn't
		// stuck at a hardcoded default.
		$stage_count        = 0;
		$first_stage_label  = '';
		$first_stage_color  = '';
		if ( $competition_id ) {
			$config       = Nera_SAW_Competition_Config::get( $competition_id );
			$distribution = array_filter( (array) $config['distribution'] );
			if ( Nera_SAW_Mode::is_ladder( $competition_id ) ) {
				$stage_count = count( $distribution );
				foreach ( Nera_SAW_Constants::ladder() as $level ) {
					if ( ! empty( $distribution[ $level['key'] ] ) ) {
						$first_stage_label = (string) $level['label'];
						$first_stage_color = Nera_SAW_Constants::contrast_safe_text( Nera_SAW_Competition_Spec::ramp_color_for_level( $config, $level['key'] ) );
						break;
					}
				}
			} else {
				$stage_count = Nera_SAW_Competition_Config::total_questions( $config );
			}
		}

		// The quiz bar and the playing-for banner: the competition's name, prize
		// photo and market value (already formatted, empty when not set), and each
		// tier's label and multiplier keyed by tier key ("Quiz 1 of 3 · Premium ×10").
		$quiz_competition = array(
			'name'  => '',
			'value' => '',
			'photo' => '',
			// Known at page load, so the result screen draws the free layout from the start.
			'is_free' => $competition_id && class_exists( 'Nera_SAW_Competition_Config' ) && Nera_SAW_Competition_Config::is_free( $competition_id ),
			'tiers' => array(),
		);
		$quiz_spec = ( $competition_id && class_exists( 'Nera_SAW_Competition_Spec' ) ) ? Nera_SAW_Competition_Spec::get( $competition_id ) : null;
		if ( $quiz_spec ) {
			$quiz_competition['name']  = (string) $quiz_spec['name'];
			$quiz_competition['photo'] = (string) $quiz_spec['image']['url'];
			$market_value              = (float) $quiz_spec['market_value'];
			if ( $market_value > 0 ) {
				$quiz_competition['value'] = function_exists( 'wc_price' )
					? html_entity_decode( wp_strip_all_tags( wc_price( $market_value, array( 'decimals' => 0 ) ) ), ENT_QUOTES, 'UTF-8' )
					: number_format_i18n( $market_value );
			}
			foreach ( (array) $quiz_spec['tiers'] as $quiz_tier ) {
				$quiz_competition['tiers'][ (string) $quiz_tier['key'] ] = array(
					'label'      => (string) $quiz_tier['label'],
					'multiplier' => (int) $quiz_tier['multiplier'],
				);
			}
		}

		$data = array(
			'root'               => esc_url_raw( rest_url( Nera_SAW_Rest::NS ) ),
			'nonce'              => wp_create_nonce( 'wp_rest' ),
			// wp_localize_script string-casts scalars (false → ""), so use 1/0.
			'showAnswerFeedback' => $feedback_on ? 1 : 0,
			'timerWarnSeconds'   => Nera_SAW_Constants::timer_warn_seconds(),
			'feedbackSeconds'    => Nera_SAW_Constants::feedback_seconds(),
			// Interrupted runs (ADR 0030). The client no longer pings on a timer —
			// see App.vue's checkAfterReturn() — so this only decides what a
			// backgrounded-then-foregrounded tab means: under 'resume' it may offer
			// Resume; under 'close' a real gap always abandons.
			'resumePolicy'       => Nera_SAW_Mode::allows_resume() ? 'resume' : 'close',
			// Seconds between the small "still here" pings while a run is on screen; 0 = none.
			'heartbeatSeconds'   => Nera_SAW_Constants::heartbeat_seconds(),
			'playableLanguages'  => $languages,
			'languageNames'      => $language_names,
			// Pre-run stage header data — see the comment above where these are
			// computed. Read by App.vue's language phase only.
			'stageCount'         => $stage_count,
			'firstStageLabel'    => $first_stage_label,
			'firstStageColor'    => $first_stage_color,
			'competition'        => $quiz_competition,
			// The free result's follow box (each link only when set) and its Back to home.
			'social'             => Nera_SAW_Constants::social_urls(),
			// The free result's bonus challenge card: the player's personal link and rewarded friends.
			'referral'           => self::referral_data( ! empty( $quiz_competition['is_free'] ), $competition_id ),
			'homeUrl'            => esc_url_raw( class_exists( 'Nera_SAW_Router' ) && Nera_SAW_Mode::is_standalone() ? Nera_SAW_Router::url() : home_url( '/' ) ),
			// "Back to competitions" on the results screen — the section's own list
			// in standalone; the main shop page in mix, where there is no equivalent
			// dedicated list. Never the empty string, so the button is never dead.
			'competitionsUrl'    => esc_url_raw(
				( class_exists( 'Nera_SAW_Standalone_Pages' ) && Nera_SAW_Standalone_Pages::url( 'competitions' ) )
					? Nera_SAW_Standalone_Pages::url( 'competitions' )
					: ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) )
			),
			// The results screen: which optional blocks show, and where its links go.
			'resultDisplay'      => Nera_SAW_Constants::result_display( $competition_id ),
			'competitionPermalink' => $competition_id ? esc_url_raw( self::competition_permalink( $competition_id ) ) : '',
			'myTicketsUrl'       => function_exists( 'wc_get_account_endpoint_url' ) ? esc_url_raw( wc_get_account_endpoint_url( 'my-runs-tickets' ) ) : '',
			// A run with no tickets links to responsible play: the section's player
			// protection page when it exists, else the account's responsible-play tab.
			'responsiblePlayUrl' => esc_url_raw( self::responsible_play_url() ),
			// The share sheet's story card: the brand logo (a theme can supply a
			// version made for the card's dark background) and the brand name, shown
			// as text when there is no logo.
			'shareCard'          => self::share_card(),
			// Texts for a chance box on a paid result (keys full, now, note, oneIn; placeholders
			// {cap}, {pool}, {x}). Empty by default: the box is a theme's to switch on.
			'resultOdds'         => (array) apply_filters( 'nera_saw_result_odds', array(), (int) $competition_id ),
			'strings'            => array(
				'loading'            => __( 'Loading your entry…', 'nera-strikeawin' ),
				'viewCompetition'    => Nera_SAW_I18n::t( 'View competition' ),
				'playAgain'          => __( 'Play again', 'nera-strikeawin' ),
				'selectAnswer'       => __( 'Choose an answer, then confirm to lock it in.', 'nera-strikeawin' ),
				// "Next question ({s})" — the client's supplied Russian packs the
				// countdown into the same sentence as the label, so the seconds
				// are substituted in by App.vue via fmt() instead of appended
				// outside the string as before.
				'nextQuestion'       => Nera_SAW_I18n::t( 'Next question ({s})' ),
				'continueLabel'      => Nera_SAW_I18n::t( 'Continue' ),
				'seeResults'         => __( 'See my results', 'nera-strikeawin' ),
				// Screen-reader-only announcements for the Answer reveal (the visual
				// reveal is colour alone, which assistive tech cannot convey).
				'revealCorrect'      => Nera_SAW_I18n::n_template( 'Correct. %d ticket earned.', 'Correct. %d tickets earned.' ),
				'revealWrong'        => __( 'Wrong. The correct answer was: %s', 'nera-strikeawin' ),
				'revealTimeout'      => __( 'Time up, no answer counted. The correct answer was: %s', 'nera-strikeawin' ),
				'revealWrongBare'    => __( 'Wrong. No tickets.', 'nera-strikeawin' ),
				'revealTimeoutBare'  => __( 'Time up. No answer counted.', 'nera-strikeawin' ),
				'leaveWarning'       => __( 'Leave this page? The timer keeps running and unanswered questions score zero.', 'nera-strikeawin' ),
				'leaveDialogTitle'   => __( 'Leave the quiz?', 'nera-strikeawin' ),
				'leaveDialogBody'    => __( 'The countdown keeps running on the server while you are away. Any question you have not submitted scores zero.', 'nera-strikeawin' ),
				// Shown instead of the above during the Answer reveal, where the
				// current question is already scored and no clock is running.
				'leaveDialogBodyReveal' => __( 'This answer is already saved. If you leave now, every question you have not reached scores zero.', 'nera-strikeawin' ),
				'stayOnQuiz'         => Nera_SAW_I18n::t( 'Keep playing' ),
				'leaveQuiz'          => __( 'Leave anyway', 'nera-strikeawin' ),
				'mintingTickets'     => __( 'Adding your tickets to the draw…', 'nera-strikeawin' ),
				'yourTicketNumbers'  => __( 'Your ticket numbers', 'nera-strikeawin' ),
				// No tier running alongside it — not in the client's supplied
				// files (that shape is always "n run left · n2 run left on
				// tier"); kept as a fallback, English-only until added.
				// Client finding #38: "1 runs left" — n_template() (not t())
				// so English picks its own two-form plural the same way
				// App.vue's fmt()/pickPluralForm() already does for Russian.
				'runsRemaining'      => Nera_SAW_I18n::n_template( '%d run left for this competition', '%d runs left for this competition' ),
				// The client's supplied Russian combines both counts into one
				// sentence, plural-aware on the FIRST count only — n_template()
				// now gives English that same (shared, not independent) plural
				// pick, rather than no plural handling at all (client finding
				// #38's exact reported case, n = n2 = 1, is fully correct
				// either way; n != n2 inherits the same one-shared-form
				// limitation the supplied Russian already has, unchanged).
				'runsRemainingCombined' => Nera_SAW_I18n::n_template(
					'{n} run left for this competition · {n2} run left on {tier}',
					'{n} runs left for this competition · {n2} runs left on {tier}'
				),
				'ticketsMintError'   => __( 'We could not add your tickets right now.', 'nera-strikeawin' ),
				'retryTickets'       => __( 'Try again', 'nera-strikeawin' ),
				'tryAgain'           => __( 'Try again', 'nera-strikeawin' ),
				'errorContactAdmin'  => __( 'Something went wrong. Please contact support and we will investigate and restore your run.', 'nera-strikeawin' ),
				'runRef'             => __( 'Run reference', 'nera-strikeawin' ),
				'runClosed'          => __( 'This run was closed after it was interrupted. Please contact support and we will restore it.', 'nera-strikeawin' ),
				// Quiz language screen.
				'quizLanguageTitle'  => __( 'Quiz language', 'nera-strikeawin' ),
				'quizLanguageIntro'  => __( 'Questions and answers will appear in this language', 'nera-strikeawin' ),
				// Question screen.
				'questionOf'         => Nera_SAW_I18n::t( 'Question {n} of {total}' ),
				// Client finding #36 / requirements.md's own "Run 1 of 3" —
				// stage bar and stage-break screen, shown only when more than
				// one run was bought in the same purchase (App.vue's own
				// runTotal > 1 check).
				'runOfTotal'         => Nera_SAW_I18n::t( 'Run {n} of {total}' ),
				// Was two separate keys ('worthTicket'/'worthTickets') picked by a
				// ternary in the template; one pipe-template now covers both,
				// English two-form or Russian three-form, same as every other
				// count-dependent string here (pickPluralForm() in App.vue).
				'worthTicket'        => Nera_SAW_I18n::n_template( 'Worth {k} ticket', 'Worth {k} tickets' ),
				'ticketsLabel'       => Nera_SAW_I18n::t( 'Tickets' ),
				// The quiz bar, the playing-for banner and the answer feedback line.
				'quizOf'             => Nera_SAW_I18n::t( 'Quiz {n} of {total}' ),
				'leaveLabel'         => Nera_SAW_I18n::t( 'Leave' ),
				'playingFor'         => Nera_SAW_I18n::t( 'Playing for' ),
				'feedbackRight'      => Nera_SAW_I18n::n_template( 'Right: +{k} ticket', 'Right: +{k} tickets' ),
				'feedbackWrong'      => Nera_SAW_I18n::t( 'Wrong: 0 tickets' ),
				'feedbackTimeout'    => Nera_SAW_I18n::t( 'Time’s up: 0 tickets' ),
				'checkingAnswer'     => Nera_SAW_I18n::t( 'Checking your answer' ),
				// Pre-run fallback only now (see stagePillLabel in App.vue) — the
				// in-game stage bar pill and stage-break subtitle read the server's
				// own combined, plural-aware sentence instead (slot.stage_label /
				// next.stage_label, Nera_SAW_Competition_Config::stage_label()).
				'stageOf'            => __( 'Stage %1$d of %2$d · %3$s', 'nera-strikeawin' ),
				'bankedLine'         => Nera_SAW_I18n::t( '+{k} banked. {t} tickets total.' ),
				'timeUpLine'         => Nera_SAW_I18n::t( "Time's up. {t} tickets total." ),
				'wrongLine'          => Nera_SAW_I18n::t( 'Not this time. {t} tickets total.' ),
				// Stage break.
				'stageBreakEyebrow'  => __( 'Stage %1$d of %2$d', 'nera-strikeawin' ),
				// Per-stage headline, read by App.vue as `stageBreakHeadline_{stage_no}`
				// with the difficulty label itself as the fallback for any stage
				// number beyond this list (a competition can have more or fewer
				// stages than the five named here). Stage 2's "Stepping up" is the
				// reference design's own example; the rest follow its tone.
				'stageBreakHeadline_1' => Nera_SAW_I18n::t( 'Warming up' ),
				'stageBreakHeadline_2' => Nera_SAW_I18n::t( 'Stepping up' ),
				'stageBreakHeadline_3' => Nera_SAW_I18n::t( 'Getting serious' ),
				'stageBreakHeadline_4' => Nera_SAW_I18n::t( 'Getting tough' ),
				'stageBreakHeadline_5' => Nera_SAW_I18n::t( 'The final stretch' ),
				// Results.
				'runComplete'        => Nera_SAW_I18n::t( 'Run complete' ),
				'inTheDrawTitle'     => Nera_SAW_I18n::t( "You're in the draw" ),
				// English singular/plural are the same text here, same as this
				// string's own pre-existing (unpluralized) English behaviour —
				// only the Russian side needs the real one/few/many distinction.
				'inTheDrawSubtitle'  => Nera_SAW_I18n::n_template( '{t} tickets banked from {c} correct answers.', '{t} tickets banked from {c} correct answers.' ),
				'zeroTicketsTitle'   => Nera_SAW_I18n::t( 'No tickets this run' ),
				'zeroCorrectSubtitle' => __( 'No tickets this run. No answer was correct before the clock ran out.', 'nera-strikeawin' ),
				'zeroSomeCorrectSubtitle' => __( '%1$d of %2$d correct, but not enough to bank a ticket.', 'nera-strikeawin' ),
				'scoreLabel'         => self::t_as( 'Score (result)', 'Score' ),
				'scoreValue'         => Nera_SAW_I18n::t( '{c} of {total} correct' ),
				'ticketsEarnedLabel' => self::t_as( 'Tickets earned (result)', 'Tickets earned' ),
				'yourEntryNumbers'   => Nera_SAW_I18n::t( 'Your entry numbers' ),
				'moreNumbers'        => Nera_SAW_I18n::t( '+{n} more' ),
				'showLess'           => Nera_SAW_I18n::t( 'Show less' ),
				// Client finding #46: the numbers shown are sequential (this
				// competition's own ticket-number-type setting — see
				// Nera_SAW_Ticket_Award::pick_numbers()), never random; the
				// random step is the draw itself, not the numbering. The old
				// copy claimed the opposite. Corrected wording per the
				// client's own copy sheet — already translated and sitting
				// unused under this exact English key in the supplied RU
				// files until now.
				'numbersPoolNote'    => Nera_SAW_I18n::t( 'Numbers are issued in order as tickets are earned. The draw itself is random and independently witnessed.' ),
				'drawInfoWithEntry'  => __( 'Random draw, independently witnessed. You\'ll be notified either way.', 'nera-strikeawin' ),
				'drawDatePrefix'     => __( 'Draw: %s', 'nera-strikeawin' ),
				'noEntryNote'        => __( 'No tickets were earned, so there is no entry in this draw, and no refund is due.', 'nera-strikeawin' ),
				'drawClosesPrefix'   => __( 'The draw closes %s.', 'nera-strikeawin' ),
				// Client finding #38: the old single zero-tickets subtitle
				// ('zeroCorrectSubtitle' below) said "landed in time" even
				// when every answer was simply wrong, not timed out. App.vue
				// now picks between the two based on each slot's own recorded
				// outcome, so this one covers "wrong" (and mixed wrong/
				// timeout) specifically.
				'zeroWrongSubtitle'  => Nera_SAW_I18n::t( 'None of the {n} answers were correct.' ),
				// Client finding #39: three distinct labels, not two — which
				// one of the first pair shows depends on runs remaining
				// (App.vue's own ternary), not on this run's ticket outcome.
				'playAnotherRun'     => Nera_SAW_I18n::t( 'Play your next run' ),
				'buyAnotherRun'      => Nera_SAW_I18n::t( 'Buy another run' ),
				'backToCompetitions' => Nera_SAW_I18n::t( 'Back to competitions' ),
				'resultKicker'       => Nera_SAW_I18n::t( 'Challenge completed' ),
				'resultHeadNone'     => Nera_SAW_I18n::t( 'No correct answers this time.' ),
				'resultHeadLow'      => Nera_SAW_I18n::t( 'Challenge done.' ),
				'resultHeadMid'      => Nera_SAW_I18n::t( 'Nice work.' ),
				'resultHeadHigh'     => Nera_SAW_I18n::t( 'Great score!' ),
				'resultHeadPerfect'  => Nera_SAW_I18n::t( 'Perfect score!' ),
				'correctAnswers'     => Nera_SAW_I18n::t( 'correct answers' ),
				'inThisDraw'         => Nera_SAW_I18n::t( 'in this draw' ),
				'ticketsInDraw'      => Nera_SAW_I18n::t( 'Your tickets in this draw' ),
				'ticketsCount'       => Nera_SAW_I18n::n_template( '{n} ticket', '{n} tickets' ),
				'noTicketsThisQuiz'  => Nera_SAW_I18n::t( 'No tickets from this quiz.' ),
				'resultDrawLine'     => Nera_SAW_I18n::t( 'Your tickets are entered in this prize draw · Live draw: {d}' ),
				'drawDateTbc'        => Nera_SAW_I18n::t( 'date to be confirmed' ),
				'playQuizOf'         => Nera_SAW_I18n::t( 'Play quiz {i} of {n}' ),
				'myTickets'          => Nera_SAW_I18n::t( 'My tickets' ),
				'backToCompetition'  => Nera_SAW_I18n::t( 'Back to the competition' ),
				'responsiblePlay'    => Nera_SAW_I18n::t( 'Responsible play' ),
				// Share my score sheet and its story card.
				'shareMyScore'       => Nera_SAW_I18n::t( 'Share my score' ),
				'shareStory'         => Nera_SAW_I18n::t( 'Story format · 9:16' ),
				'shareGo'            => Nera_SAW_I18n::t( 'Share' ),
				'shareCopy'          => Nera_SAW_I18n::t( 'Copy link' ),
				'shareCopied'        => Nera_SAW_I18n::t( 'Copied to clipboard' ),
				'shareCopyFail'      => Nera_SAW_I18n::t( 'Copy this: {x}' ),
				'shareClose'         => Nera_SAW_I18n::t( 'Close' ),
				'shareMaking'        => Nera_SAW_I18n::t( 'Making your link…' ),
				'shareError'         => Nera_SAW_I18n::t( "We couldn't make your link. Close this and try again." ),
				'shareKicker'        => Nera_SAW_I18n::t( 'Prize quiz' ),
				'shareMy'            => Nera_SAW_I18n::t( 'My score' ),
				'shareTixEarned'     => Nera_SAW_I18n::n_template( 'ticket earned', 'tickets earned' ),
				// Same English as the quiz bar's "Playing for", first person in Russian.
				'sharePlayingFor'    => self::t_as( 'Playing for (share card)', 'Playing for' ),
				// One line break, kept on the card.
				'shareChallenge'     => Nera_SAW_I18n::t( "Can you beat\nmy score?" ),
				'sharePlayFree'      => Nera_SAW_I18n::t( 'Play free at' ),
				'shareAge'           => Nera_SAW_I18n::t( '18+ · Skill-based prize competitions' ),
				'shareText'          => Nera_SAW_I18n::t( 'I scored {r}/{n} on [BRAND]. Can you beat my score?' ),
				'inviteText'         => Nera_SAW_I18n::t( 'I scored {r}/10 on the free Strike & Win quiz. Can you beat my score?' ),
				// Free competition result and its story card.
				'shareFreeKicker'    => Nera_SAW_I18n::t( 'Free quiz' ),
				'shareFreeFor'       => Nera_SAW_I18n::t( 'Free competition' ),
				'freeScore'          => Nera_SAW_I18n::t( 'Your score' ),
				'freeTickets'        => self::t_as( 'Tickets earned (free result)', 'Tickets earned' ),
				'freeAdded'          => Nera_SAW_I18n::t( 'Added to your account' ),
				'freeNone'           => Nera_SAW_I18n::t( 'No quiz tickets this time, so no draw entries were added.' ),
				'freeDrawLine'       => Nera_SAW_I18n::t( 'Entered in the prize draw · Live draw: {d}' ),
				'freeShareTitle'     => Nera_SAW_I18n::t( 'Think your friends can beat your score?' ),
				'freeShareSub'       => Nera_SAW_I18n::t( 'Challenge them. Your score link invites them to play free.' ),
				'freePreview'        => Nera_SAW_I18n::t( 'Preview your story' ),
				'freePreviewSub'     => Nera_SAW_I18n::t( 'Full 9:16 card for Stories and chats' ),
				'freeFollowTitle'    => Nera_SAW_I18n::t( 'More free prizes are coming.' ),
				'freeFollowSub'      => Nera_SAW_I18n::t( 'Follow [BRAND] so you don’t miss the next free competition.' ),
				'followInstagram'    => Nera_SAW_I18n::t( 'Follow on Instagram' ),
				'followTelegram'     => Nera_SAW_I18n::t( 'Join our Telegram channel' ),
				'followFacebook'     => Nera_SAW_I18n::t( 'Follow on Facebook' ),
				'backToHome'         => Nera_SAW_I18n::t( 'Back to home' ),
				// Free result: bonus challenge (invite friends) card.
				'invKicker'          => Nera_SAW_I18n::t( 'Bonus challenge' ),
				'invTitle'           => Nera_SAW_I18n::t( 'Invite {n} friends. Earn up to {n} extra tickets.' ),
				'invSub'             => Nera_SAW_I18n::t( 'And your friends get a bonus ticket too.' ),
				'invYou'             => Nera_SAW_I18n::t( 'You get' ),
				'invFriend'          => Nera_SAW_I18n::t( 'Your friend gets' ),
				'invUnit'            => Nera_SAW_I18n::t( 'Bonus ticket' ),
				'invProg'            => Nera_SAW_I18n::t( '{x} / {m} friends rewarded' ),
				'invLeft'            => Nera_SAW_I18n::t( '{n} bonus tickets still available' ),
				'invLeft1'           => Nera_SAW_I18n::t( '1 bonus ticket still available' ),
				'invLeft0'           => Nera_SAW_I18n::t( 'All bonus tickets earned' ),
				'invSlot'            => Nera_SAW_I18n::t( 'Friend {n}' ),
				'invHow'             => Nera_SAW_I18n::t( 'Your friend joins, verifies their email and completes the free quiz. You both receive a bonus ticket once eligible.' ),
				'invGo'              => Nera_SAW_I18n::t( 'Invite friends now' ),
				'invLink'            => Nera_SAW_I18n::t( 'Your personal link' ),
				'invShare'           => Nera_SAW_I18n::t( 'Share' ),
				'invCopy'            => self::t_as( 'Copy link (invite card)', 'Copy link' ),
				'invCopied'          => Nera_SAW_I18n::t( 'Copied' ),
			),
		);

		if ( self::is_dev_server_running() ) {
			add_action( 'wp_head', array( __CLASS__, 'inject_vite_client' ), 1 );
			add_action( 'wp_footer', array( __CLASS__, 'inject_dev_entry' ), 5 );
			wp_register_script( self::SCRIPT_HANDLE, '', array(), NERA_SAW_VERSION, true );
			wp_enqueue_script( self::SCRIPT_HANDLE );
		} else {
			self::enqueue_from_manifest();
		}

		wp_localize_script( self::SCRIPT_HANDLE, self::DATA_OBJECT, $data );
		// wp_localize_script turns scalars into strings; this flag is set as a real boolean
		// (the localized data prints before 'before' inline scripts).
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.' . self::DATA_OBJECT . '.revealNextButton = ' . ( Nera_SAW_Constants::reveal_next_button() ? 'true' : 'false' ) . ';',
			'before'
		);
	}

	/**
	 * Load JS + CSS from the Vite manifest.
	 */
	private static function enqueue_from_manifest() {
		$manifest_path = NERA_SAW_PLUGIN_DIR . 'dist/.vite/manifest.json';
		if ( ! file_exists( $manifest_path ) ) {
			return;
		}
		$manifest = json_decode( file_get_contents( $manifest_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! isset( $manifest[ self::DEV_ENTRY ] ) ) {
			return;
		}
		$entry  = $manifest[ self::DEV_ENTRY ];
		$js_url = NERA_SAW_PLUGIN_URL . 'dist/' . $entry['file'];

		wp_enqueue_script( self::SCRIPT_HANDLE, $js_url, array(), NERA_SAW_VERSION, true );
		add_filter( 'script_loader_tag', array( __CLASS__, 'add_module_type' ), 10, 2 );

		if ( ! empty( $entry['css'] ) ) {
			foreach ( $entry['css'] as $i => $css_file ) {
				wp_enqueue_style(
					self::STYLE_HANDLE . ( $i > 0 ? "-{$i}" : '' ),
					NERA_SAW_PLUGIN_URL . 'dist/' . $css_file,
					array(),
					NERA_SAW_VERSION
				);
			}
		}
	}

	/**
	 * Add type="module" to the app script tag.
	 *
	 * @param string $tag    Tag HTML.
	 * @param string $handle Handle.
	 * @return string
	 */
	public static function add_module_type( $tag, $handle ) {
		if ( self::SCRIPT_HANDLE !== $handle ) {
			return $tag;
		}
		return str_replace( '<script ', '<script type="module" ', $tag );
	}

	/**
	 * Inject the Vite HMR client (dev only).
	 */
	public static function inject_vite_client() {
		echo '<script type="module" src="' . esc_url( self::DEV_SERVER_URL . '/@vite/client' ) . '"></script>' . "\n";
	}

	/**
	 * Inject the Vite dev entry (dev only).
	 */
	public static function inject_dev_entry() {
		echo '<script type="module" src="' . esc_url( self::DEV_SERVER_URL . '/' . self::DEV_ENTRY ) . '"></script>' . "\n";
	}

	/**
	 * Is the plugin's Vite dev server reachable?
	 *
	 * @return bool
	 */
	private static function is_dev_server_running() {
		if ( ! defined( 'NERA_SAW_DEV' ) || ! NERA_SAW_DEV ) {
			return false;
		}
		$ctx = stream_context_create( array( 'http' => array( 'timeout' => 1 ) ) );
		return false !== @file_get_contents( self::DEV_SERVER_URL . '/@vite/client', false, $ctx ); // phpcs:ignore
	}

	/**
	 * Hub: competitions the player still has runs for.
	 *
	 * @return string
	 */
	private static function render_hub() {
		$user_id    = get_current_user_id();
		$by_comp    = Nera_SAW_Run_Grants::balance_by_competition( $user_id );
		// A run in progress (or one closed after an interruption) is listed even when no
		// runs are left to play: it is exactly the player who needs to find it.
		$live_runs  = Nera_SAW_Run::live_states_for_user( $user_id );
		foreach ( array_keys( $live_runs ) as $live_cid ) {
			if ( ! isset( $by_comp[ $live_cid ] ) ) {
				$by_comp[ $live_cid ] = array( 'total' => 0 );
			}
		}
		$play_base  = Nera_SAW_Play_Page::get_page_id() ? get_permalink( Nera_SAW_Play_Page::get_page_id() ) : get_permalink();
		$cards_html = '';

		foreach ( $by_comp as $competition_id => $row ) {
			$product = wc_get_product( (int) $competition_id );
			if ( ! $product || ! Nera_SAW_Competition_Config::is_competition( (int) $competition_id ) ) {
				continue;
			}

			$url   = add_query_arg( Nera_SAW_Play_Page::QV_COMPETITION, (int) $competition_id, $play_base );
			$image = self::competition_image_html( $product, 'saw-hub-card__img' );
			$runs  = (int) $row['total'];
			$live  = isset( $live_runs[ (int) $competition_id ] ) ? $live_runs[ (int) $competition_id ]['state'] : 'none';

			if ( 'live' === $live || 'held' === $live ) {
				$runs_text = __( 'Run in progress', 'nera-strikeawin' );
				$cta_text  = Nera_SAW_Mode::allows_resume() ? __( 'Continue your run', 'nera-strikeawin' ) : __( 'Open', 'nera-strikeawin' );
			} elseif ( 'closed' === $live ) {
				$runs_text = __( 'Last run interrupted and closed', 'nera-strikeawin' );
				$cta_text  = __( 'Open', 'nera-strikeawin' );
			} else {
				$runs_text = self::runs_label( $runs );
				$cta_text  = __( 'Open', 'nera-strikeawin' );
			}

			$cards_html .= '<a class="saw-hub-card" href="' . esc_url( $url ) . '">';
			$cards_html .= '<div class="saw-hub-card__media">' . $image . '</div>';
			$cards_html .= '<div class="saw-hub-card__body">';
			$cards_html .= '<h3 class="saw-hub-card__title">' . esc_html( $product->get_name() ) . '</h3>';
			$cards_html .= '<p class="saw-hub-card__runs">' . esc_html( $runs_text ) . '</p>';
			$cards_html .= '<span class="saw-hub-card__cta">' . esc_html( $cta_text ) . '</span>';
			$cards_html .= '</div></a>';
		}

		if ( '' === $cards_html ) {
			return self::notice(
				Nera_SAW_I18n::t( 'No runs to play yet. Buy a run on a competition page and it appears here.' )
			);
		}

		return '<div class="saw-hub"><div class="saw-hub__grid">' . $cards_html . '</div></div>';
	}

	/**
	 * Competition overview: hero, quick guide, tier play cards.
	 *
	 * @param int    $competition_id Competition product ID.
	 * @param string $tier_key       Narrow the Start section to one tier ('' = show every tier).
	 * @return string
	 */
	private static function render_competition_overview( $competition_id, $tier_key = '' ) {
		$competition_id = (int) $competition_id;
		if ( ! Nera_SAW_Competition_Config::is_competition( $competition_id ) ) {
			return self::notice( __( 'That competition could not be found.', 'nera-strikeawin' ), 'error' );
		}

		$product = wc_get_product( $competition_id );
		if ( ! $product ) {
			return self::notice( __( 'That competition could not be found.', 'nera-strikeawin' ), 'error' );
		}

		// Load the Vue quiz app so a Start click can mount it in place.
		self::enqueue_app( $competition_id );

		$config     = Nera_SAW_Competition_Config::get( $competition_id );
		$user_id    = get_current_user_id();
		$balances   = Nera_SAW_Run_Grants::balance( $user_id, $competition_id );
		$play_base  = get_permalink();
		$shop_url   = get_permalink( $competition_id );
		$hub_url    = remove_query_arg( array( Nera_SAW_Play_Page::QV_COMPETITION, Nera_SAW_Play_Page::QV_TIER, 'saw_start' ), $play_base );
		$timer      = Nera_SAW_Constants::timer_seconds();
		$timer_note = sprintf(
			/* translators: %d: seconds allowed per question (from Settings) */
			_n(
				'You have %d second per question. Wrong or too slow earns no tickets for that question.',
				'You have %d seconds per question. Wrong or too slow earns no tickets for that question.',
				$timer,
				'nera-strikeawin'
			),
			$timer
		);

		$description = $product->get_short_description();
		if ( '' === trim( wp_strip_all_tags( (string) $description ) ) ) {
			$description = wp_trim_words( wp_strip_all_tags( $product->get_description() ), 42, '…' );
		}

		$html  = '<div class="saw-hub saw-hub--competition">';
		$html .= '<nav class="saw-hub__nav">';
		$html .= '<a class="saw-hub__back" href="' . esc_url( $hub_url ) . '">' . esc_html__( 'All entries', 'nera-strikeawin' ) . '</a>';
		$html .= '<a class="saw-hub__back saw-hub__back--shop" href="' . esc_url( $shop_url ) . '">' . esc_html__( 'View competition', 'nera-strikeawin' ) . '</a>';
		$html .= '</nav>';

		$html .= '<div class="saw-overview">';
		$html .= '<section class="saw-competition-hero" aria-label="' . esc_attr__( 'Competition details', 'nera-strikeawin' ) . '">';
		$html .= '<div class="saw-competition-hero__media">' . self::competition_image_html( $product, 'saw-competition-hero__img' ) . '</div>';
		$html .= '<div class="saw-competition-hero__body">';
		if ( '' !== trim( wp_strip_all_tags( (string) $description ) ) ) {
			$html .= '<div class="saw-competition-hero__desc">' . wp_kses_post( wpautop( $description ) ) . '</div>';
		}
		$total_runs = Nera_SAW_Run_Grants::balance_total( $user_id, $competition_id );
		if ( $total_runs > 0 ) {
			$html .= '<p class="saw-competition-hero__balance">' . esc_html( self::runs_label( $total_runs ) ) . '</p>';
		}
		$html .= '</div></section>';

		$html .= '<aside class="saw-guide" aria-labelledby="saw-guide-title">';
		$html .= '<h3 id="saw-guide-title" class="saw-guide__title">' . esc_html__( 'How to earn tickets', 'nera-strikeawin' ) . '</h3>';
		$html .= '<ol class="saw-guide__steps">';
		$html .= '<li class="saw-guide__step"><span class="saw-guide__marker" aria-hidden="true">1</span><div><strong>' . esc_html__( 'Use a run', 'nera-strikeawin' ) . '</strong><p>' . esc_html__( 'Each run is one full quiz. Pick the tier you entered with.', 'nera-strikeawin' ) . '</p></div></li>';
		$html .= '<li class="saw-guide__step"><span class="saw-guide__marker" aria-hidden="true">2</span><div><strong>' . esc_html__( 'Answer every question in the quiz', 'nera-strikeawin' ) . '</strong><p>' . esc_html( $timer_note ) . ' ' . esc_html__( 'Tap an answer to lock it in. There is no second tap, so choose with care.', 'nera-strikeawin' ) . '</p></div></li>';
		$html .= '<li class="saw-guide__step saw-guide__step--stay"><span class="saw-guide__marker" aria-hidden="true">3</span><div><span class="saw-guide__tag">' . esc_html__( 'Player tip', 'nera-strikeawin' ) . '</span><strong>' . esc_html__( 'Stay on this page while you play', 'nera-strikeawin' ) . '</strong><p>' . esc_html__( 'Refreshing, using the back button, or leaving mid-run will ask you to confirm. The countdown keeps running on the server, so time you spend away still counts.', 'nera-strikeawin' ) . '</p></div></li>';
		$html .= '<li class="saw-guide__step"><span class="saw-guide__marker" aria-hidden="true">4</span><div><strong>' . esc_html__( 'Tickets enter the draw', 'nera-strikeawin' ) . '</strong><p>' . esc_html__( 'Every correct answer earns tickets in this draw. One order can include several runs, and each run adds its tickets to the same entry.', 'nera-strikeawin' ) . '</p></div></li>';
		$html .= '</ol></aside>';
		$html .= '</div>';

		$html .= '<section class="saw-tier-pick" aria-labelledby="saw-tier-pick-title">';
		$html .= '<h3 id="saw-tier-pick-title" class="saw-tier-pick__title">' . esc_html__( 'Start a run', 'nera-strikeawin' ) . '</h3>';
		$html .= '<ul class="saw-tier-pick__list">';

		$has_playable = false;
		foreach ( (array) $config['tiers'] as $tier ) {
			$key = (string) $tier['key'];
			if ( '' !== $tier_key && $key !== $tier_key ) {
				continue;
			}
			$runs    = isset( $balances[ $key ] ) ? (int) $balances[ $key ] : 0;
			$max     = (int) Nera_SAW_Competition_Config::max_possible_spins( $config, $key );
			$offered = Nera_SAW_Competition_Config::tier_offered( $config, $competition_id, $key );
			$classes = 'saw-tier-pick__card';
			if ( $runs > 0 ) {
				$has_playable = true;
			}

			$html .= '<li class="' . esc_attr( $classes ) . '">';
			$html .= '<div class="saw-tier-pick__head">';
			$html .= '<span class="saw-tier-pick__label">' . esc_html( (string) $tier['label'] ) . '</span>';
			$html .= '<span class="saw-tier-pick__runs">' . esc_html( self::runs_label( $runs ) ) . '</span>';
			$html .= '</div>';
			$html .= '<p class="saw-tier-pick__note">' . esc_html( sprintf( __( 'Up to %d tickets per run', 'nera-strikeawin' ), $max ) ) . '</p>';

			if ( $runs > 0 ) {
				// In-page, token-gated Start (ADR 0007). The token is a per-user,
				// per-competition+tier nonce; the launcher reads these data-attrs and
				// mounts the quiz — no URL can start a run.
				$token   = wp_create_nonce( Nera_SAW_Rest::start_token_action( $competition_id, $key ) );
				$html   .= '<button type="button" class="saw-btn saw-btn-play saw-start-run"'
					. ' data-competition="' . esc_attr( (string) $competition_id ) . '"'
					. ' data-tier="' . esc_attr( $key ) . '"'
					. ' data-nonce="' . esc_attr( $token ) . '">'
					. esc_html__( 'Play quiz', 'nera-strikeawin' ) . '</button>';
			} elseif ( ! $offered ) {
				$html .= '<span class="saw-btn saw-btn-disabled">' . esc_html__( 'Unavailable', 'nera-strikeawin' ) . '</span>';
			} else {
				$buy_url = add_query_arg(
					array(
						'add-to-cart'              => $competition_id,
						Nera_SAW_Cart_Entry::CART_KEY => $key,
					),
					function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : $shop_url
				);
				$html .= '<a class="saw-btn saw-btn-ghost" href="' . esc_url( $buy_url ) . '">' . esc_html__( 'Buy a run', 'nera-strikeawin' ) . '</a>';
			}
			$html .= '</li>';
		}

		$html .= '</ul>';

		if ( ! $has_playable ) {
			$html .= '<p class="saw-tier-pick__empty">' . sprintf(
				/* translators: %s competition page url */
				wp_kses_post( __( 'No runs left for this competition. <a href="%s">Buy an entry</a> to play.', 'nera-strikeawin' ) ),
				esc_url( $shop_url )
			) . '</p>';
		}

		$html .= '</section></div>';

		// Hidden quiz mount + launcher. A Start click mounts the Vue quiz in place,
		// passing the per-tier Start token; no URL can trigger a run (ADR 0007).
		$html .= '<div id="saw-quiz" class="saw-quiz-mount" hidden data-show-feedback="' . esc_attr( Nera_SAW_Constants::quiz_feedback_enabled() ? '1' : '0' ) . '"></div>';
		$html .= self::start_launcher_script();

		return $html;
	}

	/**
	 * Inline launcher: on a Start-button click, mount the quiz in place with the
	 * button's competition/tier/token. Vanilla JS, bound once. The token travels in
	 * the mount call (then the REST body), never the URL.
	 *
	 * Public for the same reason as enqueue_app(): the standalone section builds
	 * its own Start markup and reuses this rather than re-implementing the
	 * token-gated mount dance (ADR 0007 — no URL starts a run).
	 *
	 * @return string
	 */
	public static function start_launcher_script() {
		ob_start();
		?>
		<script>
		( function () {
			if ( window.__sawStartBound ) { return; }
			window.__sawStartBound = true;
			document.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest ? e.target.closest( '.saw-start-run' ) : null;
				if ( ! btn ) { return; }
				e.preventDefault();
				var mount = document.getElementById( 'saw-quiz' );
				if ( ! mount ) { return; }
				mount.setAttribute( 'data-competition', btn.getAttribute( 'data-competition' ) || '' );
				mount.setAttribute( 'data-tier', btn.getAttribute( 'data-tier' ) || '' );
				var overview = document.querySelector( '.saw-hub--competition' );
				if ( overview ) { overview.style.display = 'none'; }
				mount.hidden = false;
				var go = function () {
					if ( window.NeraSAWLaunch ) {
						window.NeraSAWLaunch( {
							competitionId: parseInt( btn.getAttribute( 'data-competition' ), 10 ) || 0,
							tier: btn.getAttribute( 'data-tier' ) || '',
							token: btn.getAttribute( 'data-nonce' ) || '',
							// Resume and Leave come from the interrupted-run popup: neither shows the
							// language screen, because the run already has its language.
							resume: btn.hasAttribute( 'data-saw-resume' ),
							leaveNow: btn.hasAttribute( 'data-saw-leave' ),
							mountEl: mount
						} );
					} else {
						// Bundle not ready yet; retry briefly.
						window.setTimeout( go, 120 );
					}
				};
				go();
			} );
		} )();
		</script>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Hero copy for a competition overview / quiz start.
	 *
	 * @param WC_Product|false|null $product        Product.
	 * @param int                   $competition_id Competition ID.
	 * @return array{title: string, intro: string}
	 */
	private static function competition_hero( $product, $competition_id ) {
		$title = $product ? $product->get_name() : get_the_title( (int) $competition_id );
		$intro = __( 'Each run is one quiz against the clock. Every correct answer earns tickets in this draw.', 'nera-strikeawin' );

		if ( $product ) {
			$short = $product->get_short_description();
			if ( '' !== trim( wp_strip_all_tags( (string) $short ) ) ) {
				$intro = wp_trim_words( wp_strip_all_tags( $short ), 28, '…' );
			}
		}

		return array(
			'title' => (string) $title,
			'intro' => (string) $intro,
		);
	}

	/**
	 * Spin To Win–style page shell: gradient background, hero, white card.
	 *
	 * @param string               $inner Inner HTML (placed inside .saw-root-wrap).
	 * @param array<string,string> $hero  Optional title + intro overrides.
	 * @return string
	 */
	private static function wrap_page_shell( $inner, array $hero = array() ) {
		$badge = isset( $hero['badge'] ) ? (string) $hero['badge'] : __( '[BRAND]', 'nera-strikeawin' );
		$title = isset( $hero['title'] ) ? (string) $hero['title'] : __( 'Play [BRAND]', 'nera-strikeawin' );
		$intro = isset( $hero['intro'] ) ? (string) $hero['intro'] : __( 'Each run is one quiz. Correct answers earn tickets in the draw.', 'nera-strikeawin' );

		$html  = '<div class="saw-page">';
		$html .= '<div class="saw-page-bg" aria-hidden="true"></div>';
		$html .= '<div class="saw-page-blob-right" aria-hidden="true"></div>';
		$html .= '<div class="saw-page-blob-left" aria-hidden="true"></div>';
		$html .= '<div class="saw-hero-container">';
		$html .= '<header class="saw-hero-header">';
		$html .= '<p class="saw-hero-badge"><span class="saw-hero-badge-dot" aria-hidden="true"></span>' . esc_html( $badge ) . '</p>';
		$html .= '<h1 class="saw-hero-heading">' . esc_html( $title ) . '</h1>';
		$html .= '<div class="saw-hero-divider" aria-hidden="true"></div>';
		$html .= '<p class="saw-hero-intro">' . esc_html( $intro ) . '</p>';
		$html .= '</header>';
		$html .= '<div class="saw-root-wrap">';
		$html .= '<div class="saw-root-blob-right" aria-hidden="true"></div>';
		$html .= '<div class="saw-root-blob-left" aria-hidden="true"></div>';
		$html .= $inner;
		$html .= '</div></div></div>';

		return $html;
	}

	/**
	 * Logo and brand name for the share sheet's story card.
	 *
	 * @return array{logo:string,brand:string}
	 */
	private static function share_card() {
		$logo = class_exists( 'Nera_SAW_Standalone_Fields' ) ? Nera_SAW_Standalone_Fields::shell( 'saw_logo' ) : null;
		$card = array(
			'logo'  => ( is_array( $logo ) && ! empty( $logo['url'] ) ) ? (string) $logo['url'] : '',
			'brand' => Nera_SAW_Brand::name(),
		);
		/**
		 * Filters the share card's logo URL and brand name.
		 *
		 * @param array{logo:string,brand:string} $card Logo URL ('' = brand name as text) and brand name.
		 */
		$card = (array) apply_filters( 'nera_saw_share_card', $card );

		return array(
			'logo'  => esc_url_raw( (string) ( $card['logo'] ?? '' ) ),
			'brand' => (string) ( $card['brand'] ?? Nera_SAW_Brand::name() ),
		);
	}

	/**
	 * Data for the free result's bonus challenge card; `enabled` 0 hides it.
	 *
	 * @param bool $is_free        Whether the competition is the free one.
	 * @param int  $competition_id The free competition just played; `rewarded` counts there.
	 * @return array{enabled:int,cap?:int,rewarded?:int,link?:string}
	 */
	private static function referral_data( $is_free, $competition_id ) {
		$user_id = get_current_user_id();
		if ( ! $is_free || ! $user_id || ! class_exists( 'Nera_SAW_Referral' ) || ! Nera_SAW_Referral::enabled() ) {
			return array( 'enabled' => 0 );
		}
		// link() creates the player's code on first use, so it is only called when the card shows.
		$link = Nera_SAW_Referral::link( $user_id );
		if ( '' === $link ) {
			return array( 'enabled' => 0 );
		}
		$cap = Nera_SAW_Referral::cap();
		return array(
			'enabled'  => 1,
			'cap'      => $cap,
			'rewarded' => min( $cap, Nera_SAW_Referral::rewarded_count( $user_id, (int) $competition_id ) ),
			'link'     => esc_url_raw( $link ),
		);
	}

	/**
	 * A string looked up by a key that differs from its English text: the
	 * translation when there is one, else the English.
	 *
	 * @param string $key     Lookup key in the language files.
	 * @param string $english English text.
	 * @return string
	 */
	private static function t_as( $key, $english ) {
		$value = Nera_SAW_I18n::t( $key );
		return $value === $key ? $english : $value;
	}

	/**
	 * Featured image markup for a competition product.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $class   Image class.
	 * @return string
	 */
	private static function competition_image_html( $product, $class ) {
		$image_id = $product->get_image_id();
		if ( $image_id ) {
			return wp_get_attachment_image( $image_id, 'medium_large', false, array( 'class' => $class ) );
		}
		$placeholder = function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'medium_large' ) : '';
		if ( '' === $placeholder ) {
			return '';
		}
		return '<img class="' . esc_attr( $class ) . '" src="' . esc_url( $placeholder ) . '" alt="" loading="lazy" decoding="async" />';
	}

	/**
	 * Human label for a run count.
	 *
	 * Public: the standalone play template's Start panel shows the same count.
	 *
	 * @param int $runs Run count.
	 * @return string
	 */
	public static function runs_label( $runs ) {
		$runs = (int) $runs;
		if ( 1 === $runs ) {
			return __( '1 run to play', 'nera-strikeawin' );
		}
		return sprintf(
			/* translators: %d run count */
			__( '%d runs to play', 'nera-strikeawin' ),
			$runs
		);
	}

	/**
	 * Simple notice wrapper.
	 *
	 * @param string $message Message.
	 * @param string $type    Optional type class suffix.
	 * @return string
	 */
	private static function notice( $message, $type = '' ) {
		$class = 'saw-hub saw-notice';
		if ( '' !== $type ) {
			$class .= ' saw-' . sanitize_html_class( $type );
		}
		return '<div class="' . esc_attr( $class ) . '">' . wp_kses_post( $message ) . '</div>';
	}
}