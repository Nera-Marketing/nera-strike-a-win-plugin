<?php
/**
 * Quiz run engine: server-authoritative scoring, drip delivery, timer, finalize.
 *
 * A run IS resumable: start() finds an active run and returns it. The server owns
 * the clock end to end — the run has a wall-clock `expires_at` stamped when it
 * starts, and each slot's deadline is chained forward from the moment the previous
 * slot ended, so the clock keeps running while the player is disconnected. A
 * player who reconnects lands on whichever question is live and scores zero for
 * the ones that lapsed meanwhile (ADR 0020).
 *
 * The answer key never leaves the server. Sudden death is removed — wrong/timeout
 * score zero and the run continues through all slots.
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Run
 */
class Nera_SAW_Run {

	/**
	 * Start (or resume) a run for a Competition + Tier, consuming one run from the
	 * player's balance (FIFO). Resumes an existing active run without consuming.
	 *
	 * With $resume (a "Continue your run" press) nothing is ever consumed: when no run
	 * is in progress the player's latest run on this competition and tier is returned
	 * if it has ended, so the page shows its result.
	 *
	 * @param int    $competition_id Competition product ID.
	 * @param string $tier_key       Tier key.
	 * @param int    $user_id        Acting user ID.
	 * @param string $language       Requested language, or ''.
	 * @param bool   $resume         Continue an existing run only.
	 * @return array|WP_Error Run state payload, or WP_Error.
	 */
	public static function start( $competition_id, $tier_key, $user_id, $language = '', $resume = false ) {
		global $wpdb;

		// Two Starts at once would both find no active run and both consume a run
		// from the balance: one Start at a time per player and competition. The
		// wait covers a whole Start ahead in the queue, so a double tap gets the
		// same run back instead of an error.
		$lock = self::start_lock_name( (int) $user_id, (int) $competition_id );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, 10 ) ) ) {
			return new WP_Error( 'saw_start_busy', __( 'Your run is still starting. Please try again.', 'nera-strikeawin' ), array( 'status' => 409 ) );
		}
		try {
			return self::start_locked( $competition_id, $tier_key, $user_id, $language, (bool) $resume );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}
	}

	/**
	 * Name of the per-player, per-competition Start lock (GET_LOCK is server-wide,
	 * so the name carries the database and table prefix).
	 *
	 * @param int $user_id        User ID.
	 * @param int $competition_id Competition product ID.
	 * @return string
	 */
	private static function start_lock_name( $user_id, $competition_id ) {
		global $wpdb;
		return 'saw_start_' . md5( DB_NAME . '|' . $wpdb->prefix ) . '_' . (int) $user_id . '_' . (int) $competition_id;
	}

	/**
	 * The body of start(), run while the Start lock is held.
	 *
	 * @param int    $competition_id Competition product ID.
	 * @param string $tier_key       Tier key.
	 * @param int    $user_id        Acting user ID.
	 * @param string $language       Requested language, or ''.
	 * @param bool   $resume         Continue an existing run only.
	 * @return array|WP_Error Run state payload, or WP_Error.
	 */
	private static function start_locked( $competition_id, $tier_key, $user_id, $language, $resume = false ) {
		$competition_id = (int) $competition_id;
		$user_id        = (int) $user_id;
		$tier_key       = (string) $tier_key;

		if ( ! Nera_SAW_Competition_Config::is_competition( $competition_id ) ) {
			return new WP_Error( 'saw_not_competition', __( 'Not a Strike And Win competition.', 'nera-strikeawin' ) );
		}

		// Resume an in-progress run for this competition (do not consume another).
		// A language requested on a resume is not honoured — the run already has
		// one, and self::redraw_run_slots() (inside resume_active_run()) is what
		// keeps a redraw in it rather than re-resolving.
		$resumed = self::resume_active_run( $competition_id, $user_id );
		if ( is_wp_error( $resumed ) ) {
			return $resumed;
		}
		if ( null !== $resumed ) {
			return $resumed;
		}

		// A Continue that arrives after its run ended (a reload or tab close abandoned
		// it while the page still offered Continue) must not buy a new run.
		if ( $resume ) {
			return self::ended_run_state( $competition_id, $tier_key, $user_id );
		}

		// Consume one run from the balance (FIFO, attributed to the granting order).
		$grant = Nera_SAW_Run_Grants::consume_fifo( $user_id, $competition_id, $tier_key );
		if ( ! $grant ) {
			return new WP_Error( 'saw_no_runs', __( 'You have no runs left for this tier. Buy an entry to play.', 'nera-strikeawin' ), array( 'status' => 402 ) );
		}

		// Always draw from the competition's live config so admin distribution
		// updates apply to the next run (grant snapshots are for purchase audit only).
		$config = Nera_SAW_Competition_Config::get( $competition_id );

		// Freeze the language and the Quiz Method this run is actually drawn under,
		// so nothing downstream — the draw, the stage display, a later resume — has
		// to ask a live setting again and risk disagreeing with how the run was
		// built. See resolve_run_language() and Nera_SAW_Question_Bank::draw_for_run().
		$config['language']    = self::resolve_run_language( $competition_id, $language );
		$config['quiz_method'] = Nera_SAW_Mode::quiz_method( $competition_id );

		$draw = Nera_SAW_Question_Bank::draw_for_run( $config, $user_id, $competition_id );
		if ( empty( $draw['slots'] ) ) {
			// Refund the consumed run; nothing to play.
			Nera_SAW_Run_Grants::refund( (int) $grant->id );
			return new WP_Error( 'saw_no_questions', __( 'No questions are available for this competition.', 'nera-strikeawin' ) );
		}

		$run_id = self::insert_run(
			array(
				'user_id'            => $user_id,
				'competition_id'     => $competition_id,
				'order_id'           => (int) $grant->order_id,
				'variation_id'       => 0,
				'tier_key'           => $tier_key,
				'language'           => (string) $config['language'],
				'config_snapshot'    => wp_json_encode( $config ),
				'status'             => 'active',
				// One run's worth of reserved tickets — settled at finalize.
				'max_possible_spins' => (int) $grant->reserved_per_run,
			)
		);

		foreach ( $draw['slots'] as $slot ) {
			self::insert_slot( $run_id, $slot );
		}

		// Questions are marked seen when a slot is SERVED, not here. A run that is
		// abandoned before question 3 must not burn questions 4-10 out of that
		// player's bank forever — see serve_slot() and ADR 0020.
		self::start_clock( $run_id, count( $draw['slots'] ), $config );

		$run   = self::get( $run_id );
		// Slot 1's clock starts now, on the server: the client arms its countdown from
		// the seconds_left this returns (ADR 0041).
		$clock = self::live_clock( $run, $config );
		$state = self::state( $run ) + $clock;
		// The whole run's content, once, instead of one fetch per question as the
		// player advances — see bulk_slots_payload()'s own docblock for why this
		// carries no correct-answer flag and does not start any timer by itself.
		// The run-wide question length, so the client can size each question's
		// countdown; the deadline serve_slot() stamps stays the one that scores.
		$state['timer_seconds'] = self::timer_for( $config );
		$state['slots']         = self::bulk_slots_payload( $run );
		return $state;
	}

	/**
	 * Settle which language a NEW run is drawn in.
	 *
	 * First hit wins:
	 *   1. An explicit request, if that language is actually playable for this
	 *      competition (declared in Polylang AND the bank has enough at every
	 *      level the distribution asks for) — see playable_languages().
	 *   2. Polylang's own current-language resolution, unvalidated — a player who
	 *      never saw a language screen (nothing to choose from, or the request
	 *      skipped it) gets what the site was already showing them, which is
	 *      today's behaviour and must not change under them.
	 *   3. '' — no explicit language at all. draw_for_run() reads this as "leave
	 *      the query at Polylang's ambient scope", which is a no-op without
	 *      Polylang and identical to (2) with it.
	 *
	 * NEVER Nera_SAW_Competition_Config::get()'s bare 'en' default: that default
	 * exists so the config array always has the key, not as a claim that this run
	 * is in English. Trusting it here would hard-lock every run to English on any
	 * multi-language site, silently overriding whatever language the player was
	 * actually looking at the site in.
	 *
	 * @param int    $competition_id Competition product ID.
	 * @param string $requested      What the player asked for, or ''.
	 * @return string Language code, or '' when nothing can be resolved.
	 */
	private static function resolve_run_language( $competition_id, $requested ) {
		$requested = sanitize_key( (string) $requested );

		if ( '' !== $requested && in_array( $requested, self::playable_languages( $competition_id ), true ) ) {
			return $requested;
		}

		if ( class_exists( 'Nera_SAW_Language' ) && Nera_SAW_Language::engine_present() ) {
			$current = Nera_SAW_Language::current();
			if ( '' !== $current ) {
				return $current;
			}
		}

		return '';
	}

	/**
	 * Which languages this competition can actually be played in: declared in
	 * Polylang, AND the bank has enough questions at every level the competition's
	 * distribution asks for. The second half is what stops a language screen
	 * offering a choice that would immediately reuse already-seen questions or
	 * fall short of the run's length — see CONTEXT.md "Bank health".
	 *
	 * With no multilingual engine this returns empty, not `[ 'en' ]` — there is no
	 * *choice* to speak of on a monolingual site, which is what
	 * `Nera_SAW_Language_Switcher`-style callers use to decide whether a language
	 * screen has anything to show at all.
	 *
	 * @param int $competition_id Competition product ID.
	 * @return array<int, string>
	 */
	public static function playable_languages( $competition_id ) {
		$competition_id = (int) $competition_id;

		if ( ! class_exists( 'Nera_SAW_Language' ) || ! Nera_SAW_Language::is_multilingual() ) {
			return array();
		}

		$config       = Nera_SAW_Competition_Config::get( $competition_id );
		$distribution = array_filter( (array) $config['distribution'] );
		if ( empty( $distribution ) ) {
			return array();
		}

		$cat_terms = Nera_SAW_Question_Bank::product_category_ids( $competition_id );
		$offerable = array();

		foreach ( Nera_SAW_Language::codes() as $code ) {
			$healthy = true;
			foreach ( $distribution as $level_key => $need ) {
				if ( Nera_SAW_Question_Bank::count_available( $level_key, $cat_terms, $code ) < (int) $need ) {
					$healthy = false;
					break;
				}
			}
			if ( $healthy ) {
				$offerable[] = $code;
			}
		}

		return $offerable;
	}

	/**
	 * The player's in-progress run for a competition (if any).
	 *
	 * An `errored` run is not in progress: it is parked for an administrator, and
	 * counting it here would make the player's next Start resume a run that can no
	 * longer be played, instead of using the run they still hold.
	 *
	 * @param int $competition_id Competition ID.
	 * @param int $user_id        User ID.
	 * @return object|null
	 */
	private static function active_run( $competition_id, $user_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE user_id = %d AND competition_id = %d AND status = 'active' AND end_reason <> 'errored' ORDER BY id DESC LIMIT 1",
				(int) $user_id,
				(int) $competition_id
			)
		);
	}

	/**
	 * The player's latest run on a competition and tier, whatever its status.
	 *
	 * @param int    $competition_id Competition ID.
	 * @param string $tier_key       Tier key.
	 * @param int    $user_id        User ID.
	 * @return object|null Run row.
	 */
	private static function latest_run( $competition_id, $tier_key, $user_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE user_id = %d AND competition_id = %d AND tier_key = %s ORDER BY id DESC LIMIT 1",
				(int) $user_id,
				(int) $competition_id,
				(string) $tier_key
			)
		);
	}

	/**
	 * The player's latest run on a competition and tier when it has ended, so a late
	 * "Continue your run" link can open its result.
	 *
	 * @param int    $user_id        User ID.
	 * @param int    $competition_id Competition ID.
	 * @param string $tier_key       Tier key.
	 * @return object|null Finalized run row, or null.
	 */
	public static function ended_run( $user_id, $competition_id, $tier_key ) {
		if ( (int) $user_id < 1 || '' === (string) $tier_key ) {
			return null;
		}
		$run = self::latest_run( (int) $competition_id, (string) $tier_key, (int) $user_id );
		return ( $run && 'finalized' === $run->status ) ? $run : null;
	}

	/**
	 * What a Continue press gets when no run is in progress: the ended run's state
	 * (the page shows its result), or an error. Never consumes a run.
	 *
	 * @param int    $competition_id Competition ID.
	 * @param string $tier_key       Tier key.
	 * @param int    $user_id        User ID.
	 * @return array|WP_Error
	 */
	private static function ended_run_state( $competition_id, $tier_key, $user_id ) {
		$run = self::latest_run( $competition_id, $tier_key, $user_id );
		if ( ! $run ) {
			return new WP_Error( 'saw_nothing_to_resume', __( 'There is no run to continue.', 'nera-strikeawin' ), array( 'status' => 409 ) );
		}
		if ( 'finalized' === $run->status ) {
			return self::state( $run );
		}
		// Still active but closed after an interruption (the "close" policy, or past the
		// come-back limit): it waits for an administrator.
		return new WP_Error(
			'saw_interrupted',
			__( 'This run was closed after it was interrupted. Please contact support and we will restore it.', 'nera-strikeawin' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Resume an active run, redrawing slots when the live distribution changed
	 * and the player has not answered yet (so admin edits apply immediately).
	 *
	 * @param int $competition_id Competition ID.
	 * @param int $user_id        User ID.
	 * @return array|WP_Error|null Run state, error, or null when no active run.
	 */
	private static function resume_active_run( $competition_id, $user_id ) {
		$active = self::active_run( $competition_id, $user_id );
		if ( ! $active ) {
			return null;
		}

		// Gone past the come-back limit: it goes to an administrator. Under "let the
		// player continue" this Start begins a fresh run from the balance instead;
		// under "close the run" the player is told the run was closed (below).
		if ( self::past_come_back_limit( $active ) ) {
			$active = self::close_past_limit( $active );
			if ( Nera_SAW_Mode::allows_resume() ) {
				return null;
			}
		}

		// Score and swap whatever lapsed while the player was away before deciding
		// where they land, as serve_slot() does.
		$active = self::catch_up( $active );
		if ( is_wp_error( $active ) ) {
			return $active;
		}
		if ( 'errored' === (string) $active->end_reason ) {
			return new WP_Error(
				'saw_interrupted',
				__( 'This run was closed after it was interrupted. Please contact support and we will restore it.', 'nera-strikeawin' ),
				array( 'status' => 409 )
			);
		}

		$live_config = Nera_SAW_Competition_Config::get( $competition_id );
		$slot_count  = (int) self::count_slots( (int) $active->id );
		$expected    = Nera_SAW_Competition_Config::total_questions( $live_config );

		if ( $slot_count !== $expected && 0 === self::count_answered_slots( (int) $active->id ) ) {
			$active = self::redraw_run_slots( $active, $live_config, $user_id, $competition_id );
			if ( is_wp_error( $active ) ) {
				return $active;
			}
		}

		$run_config = json_decode( (string) $active->config_snapshot, true );
		$clock      = self::live_clock( $active, is_array( $run_config ) ? $run_config : array() );
		$state      = self::state( self::get_run( (int) $active->id ) ) + $clock;
		$state['timer_seconds'] = self::timer_for( $live_config );
		$state['slots']         = self::bulk_slots_payload( $active );
		return $state;
	}

	/**
	 * Replace all slots on an unanswered run with a fresh draw from live config.
	 *
	 * @param object $run            Run row.
	 * @param array  $config         Live competition config.
	 * @param int    $user_id        User ID.
	 * @param int    $competition_id Competition ID.
	 * @return object|WP_Error Updated run row.
	 */
	private static function redraw_run_slots( $run, array $config, $user_id, $competition_id ) {
		$run_id = (int) $run->id;

		/*
		 * Freeze the same two things start() does, but the language comes from the
		 * run itself rather than being re-resolved: this player is already playing
		 * in it, nothing has been answered yet (the only condition under which a
		 * redraw happens), and a redraw must not change the language out from under
		 * them just because the site's ambient language has since moved on. The
		 * Quiz Method IS re-resolved — "always draw from live config" already
		 * applies to distribution, and nothing has been shown yet for it to disagree
		 * with.
		 */
		$config['language']    = (string) $run->language;
		$config['quiz_method'] = Nera_SAW_Mode::quiz_method( $competition_id );

		$draw = Nera_SAW_Question_Bank::draw_for_run( $config, $user_id, $competition_id );
		if ( empty( $draw['slots'] ) ) {
			return new WP_Error( 'saw_no_questions', __( 'No questions are available for this competition.', 'nera-strikeawin' ) );
		}

		global $wpdb;
		$slots_table = Nera_SAW_Database::table( 'run_slots' );

		// All or nothing. Deleting then re-inserting without a transaction can
		// leave a run with zero slots and a grant already consumed, which is
		// unplayable and unrefundable (ADR 0020).
		$wpdb->query( 'START TRANSACTION' );

		$wpdb->delete( $slots_table, array( 'run_id' => $run_id ), array( '%d' ) );

		self::update_run(
			$run_id,
			array(
				'config_snapshot' => wp_json_encode( $config ),
				'language'        => (string) $config['language'],
			)
		);

		$inserted = 0;
		foreach ( $draw['slots'] as $slot ) {
			if ( self::insert_slot( $run_id, $slot ) ) {
				$inserted++;
			}
		}

		if ( $inserted !== count( $draw['slots'] ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'saw_redraw_failed', __( 'The quiz could not be prepared. Please try again.', 'nera-strikeawin' ) );
		}

		$wpdb->query( 'COMMIT' );

		// The redrawn run may be a different length, so the wall clock restarts
		// with it. Nothing was answered — resume_active_run() only redraws in that
		// case — so no earned time is lost.
		self::start_clock( $run_id, $inserted, $config );

		return self::get_run( $run_id );
	}

	/**
	 * Fetch a run row by ID.
	 *
	 * @param int $run_id Run ID.
	 * @return object|null
	 */
	private static function get_run( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $run_id ) );
	}

	/**
	 * Count slots that already have an answer (including timeouts).
	 *
	 * @param int $run_id Run ID.
	 * @return int
	 */
	private static function count_answered_slots( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$t} WHERE run_id = %d AND answered_at IS NOT NULL",
				(int) $run_id
			)
		);
	}

	/**
	 * Start a slot's clock if it has none yet: served_at, deadline_at, the run's
	 * wall clock and the player's seen list. Only the first caller stamps it.
	 *
	 * @param object $run       Run row.
	 * @param object $slot      Slot row; served_at and deadline_at are set on it.
	 * @param array  $config    Config snapshot.
	 * @param int    $served_ts When the clock starts, as ts() reads a stored time.
	 */
	private static function stamp_slot( $run, $slot, array $config, $served_ts ) {
		if ( ! $slot || $slot->served_at ) {
			return;
		}
		$served      = gmdate( 'Y-m-d H:i:s', (int) $served_ts );
		$deadline_at = gmdate( 'Y-m-d H:i:s', (int) $served_ts + self::timer_for( $config ) );

		// Only the first stamp counts: a Resume or a duplicate answer racing the
		// request that scored the slot before must not move the clock it started.
		$stamped = self::update_slot(
			$slot->id,
			array(
				'served_at'   => $served,
				'deadline_at' => $deadline_at,
			),
			array( 'served_at' => null )
		);
		if ( ! $stamped ) {
			$stored = self::get_slot( (int) $slot->run_id, (int) $slot->slot_no );
			if ( $stored ) {
				$slot->served_at   = $stored->served_at;
				$slot->deadline_at = $stored->deadline_at;
			}
			return;
		}
		$slot->served_at   = $served;
		$slot->deadline_at = $deadline_at;

		self::roll_expiry( $run, $slot, $config );
		Nera_SAW_Question_Bank::mark_seen( (int) $run->user_id, array( (int) $slot->question_id ) );
	}

	/**
	 * Seconds until a stamped slot's deadline.
	 *
	 * @param object $slot Slot row.
	 * @return int|null Null when the slot has no clock.
	 */
	private static function slot_seconds_left( $slot ) {
		if ( ! $slot || ! $slot->deadline_at ) {
			return null;
		}
		return max( 0, self::ts( $slot->deadline_at ) - self::ts( current_time( 'mysql' ) ) );
	}

	/**
	 * The answer reveal sits between a reply and the next question, so the next
	 * slot's clock starts this long after the answer it follows.
	 *
	 * @return int Seconds.
	 */
	private static function feedback_hold_seconds() {
		return Nera_SAW_Constants::quiz_feedback_enabled() ? (int) Nera_SAW_Constants::feedback_seconds() : 0;
	}

	/**
	 * Where a run picks up: the next slot's clock (started now if it never was)
	 * and what was already scored, for Start and Resume.
	 *
	 * @param object $run    Run row.
	 * @param array  $config Config snapshot.
	 * @return array Keys: seconds_left (int|null), answered (list of slot verdicts).
	 */
	private static function live_clock( $run, array $config ) {
		$out = array(
			'seconds_left' => null,
			'answered'     => self::answered_slots( (int) $run->id ),
		);
		if ( 'active' !== $run->status ) {
			return $out;
		}
		$next = self::next_unanswered_slot( (int) $run->id );
		if ( $next ) {
			self::stamp_slot( $run, $next, $config, self::ts( current_time( 'mysql' ) ) );
			$out['seconds_left'] = self::slot_seconds_left( $next );
		}
		return $out;
	}

	/**
	 * The server's verdict on every answered slot, in slot order.
	 *
	 * @param int $run_id Run ID.
	 * @return array<int, array{slot_no:int, correct:bool, timed_out:bool, spins_awarded:int}>
	 */
	private static function answered_slots( $run_id ) {
		global $wpdb;
		$t    = Nera_SAW_Database::table( 'run_slots' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT slot_no, outcome, spins_awarded FROM {$t} WHERE run_id = %d AND answered_at IS NOT NULL ORDER BY slot_no ASC",
				(int) $run_id
			)
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'slot_no'       => (int) $row->slot_no,
				'correct'       => 'correct' === $row->outcome,
				'timed_out'     => 'timeout' === $row->outcome,
				'spins_awarded' => (int) $row->spins_awarded,
			);
		}
		return $out;
	}

	/**
	 * Serve a slot: stamp served_at + deadline on first view, return question
	 * WITHOUT the correct option.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $user_id Acting user.
	 * @param int $slot_no Slot number.
	 * @return array|WP_Error
	 */
	public static function serve_slot( $run_id, $user_id, $slot_no ) {
		$run = self::owned_run( $run_id, $user_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}

		// Settle anything that lapsed while the player was away before deciding
		// what to serve. This is what makes a reconnect land on the live question.
		$run = self::catch_up( $run );
		if ( is_wp_error( $run ) ) {
			return $run;
		}

		if ( 'active' !== $run->status ) {
			return self::state( $run );
		}

		$closed = self::guard_errored( $run );
		if ( $closed ) {
			return $closed;
		}

		$slot = self::get_slot( $run_id, $slot_no );
		if ( ! $slot ) {
			return new WP_Error( 'saw_bad_slot', __( 'Invalid slot.', 'nera-strikeawin' ) );
		}
		if ( $slot->answered_at ) {
			return new WP_Error( 'saw_answered', __( 'Slot already answered.', 'nera-strikeawin' ) );
		}

		$config = json_decode( $run->config_snapshot, true );
		$timer  = self::timer_for( is_array( $config ) ? $config : array() );

		// Snapshot the full question onto the slot on first serve (immune to later
		// edits/soft-delete; drives scoring + the Report).
		$snapshot = self::ensure_slot_snapshot( $slot );
		if ( ! $snapshot ) {
			return new WP_Error( 'saw_bad_question', __( 'Question missing.', 'nera-strikeawin' ) );
		}

		// The question's clock starts on first sight and never again (ADR 0030). The
		// first writer wins: the answer before it may already have stamped this slot
		// with the reveal hold, and a request that read the row before that must
		// keep the stored deadline rather than restart it.
		self::stamp_slot( $run, $slot, is_array( $config ) ? $config : array(), self::ts( current_time( 'mysql' ) ) );
		// No deadline after the stamp means the write itself failed: the question
		// has no clock, so serving it would show it as already timed out.
		if ( empty( $slot->deadline_at ) ) {
			return self::answer_failed_error();
		}

		$remaining = max( 0, ( self::ts( $slot->deadline_at ) - self::ts( current_time( 'mysql' ) ) ) );

		/*
		 * No question text, answers, level or stage metadata here any more — the
		 * client gets each slot's content from bulk_slots_payload() (Start/Resume)
		 * or the answer reply before it, keyed by slot_no. Repeating it on every
		 * arm call was the bulk of this endpoint's own work (building the
		 * shuffled answers list, the stage lookup) and its response size; this is
		 * now only the one thing that has to happen at the moment the player
		 * actually reaches the slot — stamp its clock — plus the small amount of
		 * live progress the client cannot already know locally.
		 */
		return array(
			'run_id'        => (int) $run_id,
			'slot_no'       => (int) $slot->slot_no,
			'total_slots'   => (int) self::count_slots( $run_id ),
			'timer_seconds' => (int) $timer,
			'seconds_left'  => (int) $remaining,
			'spins_so_far'  => (int) self::spins_so_far( $run_id ),
		);
	}

	/**
	 * Every slot's ladder and stage fields at once, plus question text and
	 * options for the first two unanswered slots only: the live question and the
	 * one after it. Each answer reply brings the next one (ahead_content()), so the
	 * browser never holds a question it could look up ahead of time. No
	 * correct-answer flag anywhere in it, same guarantee as serve_slot(). Sent from
	 * start()/resume(), so the ladder can show every slot's reward from Start.
	 *
	 * Deliberately does NOT call serve_slot() or touch served_at/deadline_at/
	 * mark_seen(): stamping a slot's timer here, before the player has
	 * actually reached it, is the exact bug ADR 0030 fixed (time bleeding from
	 * earlier screens into a later question). ensure_slot_snapshot() runs for
	 * every slot, content sent or not: it freezes which question each slot drew
	 * and its display order at Start, so a later edit or deletion of a question
	 * cannot change a run already under way.
	 *
	 * @param object $run Run row.
	 * @return array<int, array> One entry per slot, in slot order.
	 */
	private static function bulk_slots_payload( $run ) {
		global $wpdb;
		$t     = Nera_SAW_Database::table( 'run_slots' );
		$slots = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE run_id = %d ORDER BY slot_no ASC", (int) $run->id ) );

		$config     = json_decode( $run->config_snapshot, true );
		$config     = is_array( $config ) ? $config : array();
		$multiplier = self::tier_multiplier( $run );

		/*
		 * Stage assignment for every slot, computed once from the rows already
		 * fetched above — not stage_of() per slot. stage_of() re-runs its own
		 * "SELECT every slot in this run" query on every single call, which is
		 * fine for its real callers (once, for one slot — the live one, or the
		 * next one), but here, called once per slot in a 12-13 iteration loop,
		 * that turned into 12-13 redundant round trips of the same query,
		 * measured on staging at ~2s added to Start alone. Same grouping rule
		 * as stage_of(), just walked across $slots once.
		 */
		$stage_map = self::stage_map_for_slots( (array) $slots, $config );

		$out          = array();
		$content_left = 2;
		foreach ( (array) $slots as $slot ) {
			$snapshot = self::ensure_slot_snapshot( $slot );
			if ( ! $snapshot ) {
				continue; // Question missing/deleted — skip rather than break the whole payload.
			}

			$level_def = Nera_SAW_Constants::level( $slot->level_key );
			$stage     = isset( $stage_map[ (int) $slot->slot_no ] )
				? $stage_map[ (int) $slot->slot_no ]
				: array( 'stage_no' => 1, 'stage_count' => 1, 'is_first_of_stage' => true );

			$entry = array(
				'slot_no'            => (int) $slot->slot_no,
				'level'              => $slot->level_key,
				'level_label'        => $level_def ? (string) $level_def['label'] : '',
				'level_text_color'   => Nera_SAW_Constants::contrast_safe_text( Nera_SAW_Competition_Spec::ramp_color_for_level( $config, $slot->level_key ) ),
				'reward'             => (int) $slot->reward_base * $multiplier,
				'quiz_method'        => isset( $config['quiz_method'] ) ? (string) $config['quiz_method'] : Nera_SAW_Mode::QUIZ_RANDOM,
				'stage_no'           => $stage['stage_no'],
				'stage_count'        => $stage['stage_count'],
				'is_first_of_stage'  => $stage['is_first_of_stage'],
				'stage_reward_label' => Nera_SAW_Competition_Config::reward_label( $config, $slot->level_key ),
				'stage_label'        => Nera_SAW_Competition_Config::stage_label(
					$config,
					$slot->level_key,
					$stage['stage_no'],
					$stage['stage_count'],
					$level_def ? (string) $level_def['label'] : ''
				),
			);
			if ( $content_left > 0 && empty( $slot->answered_at ) ) {
				$entry = self::slot_content( $slot, $snapshot ) + $entry;
				--$content_left;
			}
			$out[] = $entry;
		}

		return $out;
	}

	/**
	 * A slot's question text and display-ordered options, with no correct-answer
	 * flag. The only place question content is put into a response: callers send
	 * it for the first two unanswered slots of a run and no further.
	 *
	 * @param object     $slot     Run slot row.
	 * @param array|null $snapshot Its snapshot, when the caller already has it.
	 * @return array{slot_no:int, question:string, answers:array, qkey:string}|null Null when the question is gone.
	 */
	private static function slot_content( $slot, $snapshot = null ) {
		$snapshot = $snapshot ? $snapshot : self::ensure_slot_snapshot( $slot );
		if ( ! $snapshot ) {
			return null;
		}
		$all     = (array) $snapshot['answers'];
		$order   = ! empty( $snapshot['display_order'] ) ? (array) $snapshot['display_order'] : array_keys( $all );
		$answers = array();
		foreach ( $order as $i ) {
			$i = (int) $i;
			if ( isset( $all[ $i ] ) ) {
				$answers[] = array(
					'index' => $i,
					'text'  => (string) $all[ $i ]['text'],
				);
			}
		}
		return array(
			'slot_no'  => (int) $slot->slot_no,
			'question' => (string) $snapshot['question_text'],
			'answers'  => $answers,
			'qkey'     => self::question_key( (int) $slot->run_id, (int) $slot->slot_no, (int) $slot->question_id ),
		);
	}

	/**
	 * The key a page sends back with its answer, naming the question it showed. It
	 * changes whenever a slot's question is swapped, and is a keyed hash rather than
	 * the bank id so it gives nothing to look answers up by. Recomputed, never stored.
	 *
	 * @param int $run_id      Run ID.
	 * @param int $slot_no     Slot number.
	 * @param int $question_id The slot's question.
	 * @return string 16 hex characters.
	 */
	public static function question_key( $run_id, $slot_no, $question_id ) {
		return substr( wp_hash( 'saw_q|' . (int) $run_id . '|' . (int) $slot_no . '|' . (int) $question_id ), 0, 16 );
	}

	/**
	 * The content of the slot after the new live one, for an answer reply: with
	 * the live slot already held, this keeps the browser one question ahead.
	 * One slot lookup, no stage fields (the client has them from Start).
	 *
	 * @param int         $run_id Run ID.
	 * @param object|null $next   The new live slot, or null when the run is done.
	 * @return array|null
	 */
	private static function ahead_content( $run_id, $next ) {
		if ( ! $next ) {
			return null;
		}
		$slot = self::get_slot( $run_id, (int) $next->slot_no + 1 );
		return $slot && empty( $slot->answered_at ) ? self::slot_content( $slot ) : null;
	}

	/**
	 * stage_of()'s own grouping rule (ladder: a stage is a consecutive run of
	 * slots sharing one level_key; random: every slot is its own stage), computed
	 * for every slot in one pass over an already-fetched slots list instead of
	 * one query per slot. See bulk_slots_payload(), its only caller.
	 *
	 * @param object[] $slots  Run slot rows, in slot_no order (must include slot_no + level_key).
	 * @param array    $config Decoded config snapshot (reads quiz_method).
	 * @return array<int, array{stage_no:int, stage_count:int, is_first_of_stage:bool}> Keyed by slot_no.
	 */
	private static function stage_map_for_slots( array $slots, array $config ) {
		$is_ladder = isset( $config['quiz_method'] ) && Nera_SAW_Mode::QUIZ_LADDER === $config['quiz_method'];
		$map       = array();

		if ( ! $is_ladder ) {
			$count = count( $slots );
			foreach ( $slots as $i => $row ) {
				$map[ (int) $row->slot_no ] = array(
					'stage_no'          => $i + 1,
					'stage_count'       => $count,
					'is_first_of_stage' => true,
				);
			}
			return $map;
		}

		$stage_no   = 0;
		$prev_level = null;
		foreach ( $slots as $row ) {
			$first = false;
			if ( $row->level_key !== $prev_level ) {
				$stage_no++;
				$prev_level = $row->level_key;
				$first      = true;
			}
			$map[ (int) $row->slot_no ] = array(
				'stage_no'          => $stage_no,
				'stage_count'       => null, // Filled in below, once the final count is known.
				'is_first_of_stage' => $first,
			);
		}
		foreach ( $map as $slot_no => $info ) {
			$map[ $slot_no ]['stage_count'] = $stage_no;
		}

		return $map;
	}

	/**
	 * Where a slot sits in the run's stages.
	 *
	 * Ladder mode: a stage is a consecutive run of slots sharing one level_key —
	 * draw_for_run() already leaves the ladder ascending and grouped, so "new
	 * level_key" is exactly "new stage". Random mode: every slot is its own stage,
	 * by definition (Quiz Method distinguishes the two — see CONTEXT.md).
	 *
	 * @param int   $run_id  Run ID.
	 * @param array $config  Decoded config_snapshot (already carries the frozen
	 *                       quiz_method — see Nera_SAW_Run::start()).
	 * @param int   $slot_no The slot being asked about.
	 * @return array{stage_no:int, stage_count:int, is_first_of_stage:bool}
	 */
	private static function stage_of( $run_id, array $config, $slot_no ) {
		global $wpdb;
		$t    = Nera_SAW_Database::table( 'run_slots' );
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT slot_no, level_key FROM {$t} WHERE run_id = %d ORDER BY slot_no ASC", (int) $run_id )
		);

		$is_ladder = isset( $config['quiz_method'] ) && Nera_SAW_Mode::QUIZ_LADDER === $config['quiz_method'];

		if ( ! $is_ladder ) {
			foreach ( $rows as $i => $row ) {
				if ( (int) $row->slot_no === (int) $slot_no ) {
					return array(
						'stage_no'          => $i + 1,
						'stage_count'       => count( $rows ),
						'is_first_of_stage' => true,
					);
				}
			}
			return array( 'stage_no' => 1, 'stage_count' => max( 1, count( $rows ) ), 'is_first_of_stage' => true );
		}

		$stage_no     = 0;
		$prev_level   = null;
		$found        = null;
		$first_in_run = array(); // stage_no => the slot_no that opens it.
		foreach ( $rows as $row ) {
			if ( $row->level_key !== $prev_level ) {
				$stage_no++;
				$prev_level                  = $row->level_key;
				$first_in_run[ $stage_no ]   = (int) $row->slot_no;
			}
			if ( (int) $row->slot_no === (int) $slot_no ) {
				$found = $stage_no;
			}
		}

		if ( null === $found ) {
			// Slot not found (shouldn't happen — caller already loaded it). Answer
			// safely rather than divide-by-zero the caller's percentage math.
			return array( 'stage_no' => 1, 'stage_count' => max( 1, $stage_no ), 'is_first_of_stage' => true );
		}

		return array(
			'stage_no'          => $found,
			'stage_count'       => $stage_no,
			'is_first_of_stage' => isset( $first_in_run[ $found ] ) && $first_in_run[ $found ] === (int) $slot_no,
		);
	}

	/**
	 * Ensure a slot carries a question snapshot; capture it from the live
	 * question on first access. Returns the decoded snapshot (or null).
	 *
	 * @param object $slot Slot row (updated in place).
	 * @return array|null { question_id, question_text, answers[], correct_index, level_key }
	 */
	private static function ensure_slot_snapshot( &$slot ) {
		if ( ! empty( $slot->question_snapshot ) ) {
			$decoded = json_decode( $slot->question_snapshot, true );
			if ( is_array( $decoded ) && isset( $decoded['answers'] ) ) {
				return $decoded;
			}
		}
		$question = Nera_SAW_Question_Bank::get( (int) $slot->question_id );
		if ( ! $question ) {
			return null;
		}
		$answers = array_values( (array) $question->answers );
		// Stable randomised display order (indices into $answers), captured once so
		// the shown order is consistent across re-serves. Scoring stays by the
		// original index, so shuffling display never affects correctness.
		$display_order = range( 0, max( 0, count( $answers ) - 1 ) );
		if ( count( $answers ) > 1 ) {
			shuffle( $display_order );
		}
		$snapshot = array(
			'question_id'   => (int) $question->id,
			'question_text' => (string) $question->question_text,
			'answers'       => $answers,
			'correct_index' => (int) $question->correct_index,
			'level_key'     => (string) $question->level_key,
			'display_order' => $display_order,
		);
		$json = wp_json_encode( $snapshot );
		self::update_slot( $slot->id, array( 'question_snapshot' => $json ) );
		$slot->question_snapshot = $json;
		return $snapshot;
	}

	/**
	 * Submit an answer for a slot. Scored server-side against the deadline.
	 *
	 * @param int    $run_id  Run ID.
	 * @param int    $user_id Acting user.
	 * @param int    $slot_no Slot number.
	 * @param string $chosen  Chosen option a-d (or '' for none).
	 * @param string $qkey    The question_key() of the question the page showed; '' to score whatever the slot holds.
	 * @return array|WP_Error
	 */
	public static function submit_answer( $run_id, $user_id, $slot_no, $chosen, $qkey = '' ) {
		$run = self::owned_run( $run_id, $user_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( 'active' !== $run->status ) {
			return self::state( $run );
		}

		$closed = self::guard_errored( $run );
		if ( $closed ) {
			return $closed;
		}
		if ( self::past_come_back_limit( $run ) ) {
			return self::guard_errored( self::close_past_limit( $run ) );
		}

		$slot = self::get_slot( $run_id, $slot_no );
		if ( ! $slot || ! $slot->served_at ) {
			return new WP_Error( 'saw_not_served', __( 'Slot was not served.', 'nera-strikeawin' ) );
		}
		// A swap (a return to a lapsed question) can replace the question while an
		// answer for the old one is on its way: scoring it against the new one would
		// spend the new question on an answer the player never gave to it.
		$qkey = (string) $qkey;
		if ( '' !== $qkey && ! hash_equals( self::question_key( (int) $run_id, (int) $slot_no, (int) $slot->question_id ), $qkey ) ) {
			return self::stale_question_error( $run );
		}
		if ( $slot->answered_at ) {
			return self::answered_error( $run, $slot_no );
		}

		$now_ts    = self::ts( current_time( 'mysql' ) );
		$deadline  = self::ts( $slot->deadline_at ) + Nera_SAW_Constants::LATENCY_GRACE_SECONDS;
		$timed_out = $now_ts > $deadline;

		// Score against the slot snapshot (stable across later question edits).
		$snapshot = self::ensure_slot_snapshot( $slot );
		$answers  = $snapshot ? (array) $snapshot['answers'] : array();
		$correct_index = $snapshot ? (int) $snapshot['correct_index'] : -1;

		// Chosen answer is an index ('' / non-numeric = no answer).
		$has_choice   = ( '' !== (string) $chosen && is_numeric( $chosen ) );
		$chosen_index = $has_choice ? (int) $chosen : null;
		if ( null !== $chosen_index && ! isset( $answers[ $chosen_index ] ) ) {
			$chosen_index = null; // out-of-range guard.
		}

		$correct     = ( ! $timed_out && null !== $chosen_index && $chosen_index === $correct_index );
		$awarded     = $correct ? (int) $slot->reward_base * self::tier_multiplier( $run ) : 0;
		$chosen_text = ( ! $timed_out && null !== $chosen_index ) ? (string) $answers[ $chosen_index ]['text'] : null;
		$correct_txt = isset( $answers[ $correct_index ] ) ? (string) $answers[ $correct_index ]['text'] : null;

		// Per-slot outcome (see CONTEXT "Slot outcome"). A non-answer — timed out or
		// an empty submission — reads as 'timeout'; a wrong pick reads as 'wrong'.
		if ( $correct ) {
			$outcome = 'correct';
		} elseif ( $timed_out || null === $chosen_index ) {
			$outcome = 'timeout';
		} else {
			$outcome = 'wrong';
		}

		$answered_at = current_time( 'mysql' );
		$config      = json_decode( (string) $run->config_snapshot, true );
		$config      = is_array( $config ) ? $config : array();

		// A late answer on the live question is a return to a lapsed question: the
		// question sent ahead was in the browser all that time, so it is swapped too.
		$first = $timed_out ? self::next_unanswered_slot( $run_id ) : null;
		$lapse = null;
		if ( $first && (int) $first->id === (int) $slot->id ) {
			$lapse = self::return_to_lapsed(
				$run,
				self::ts( $answered_at ) + self::feedback_hold_seconds(),
				false,
				array(
					'answered_at'  => $answered_at,
					'chosen_index' => null,
					'chosen_text'  => null,
					'correct_text' => $correct_txt,
				)
			);
			if ( $lapse['failed'] ) {
				return self::answer_failed_error();
			}
			if ( ! $lapse['claimed'] ) {
				return self::answered_error( $run, $slot_no );
			}
		}

		// Scored only if still unanswered and still on the question and clock read
		// above: of parallel answers for one slot, one write lands and the others are
		// told the slot is taken, and an answer read before a swap or re-arm writes nothing.
		$scored = $lapse ? 1 : self::update_slot(
			$slot->id,
			array(
				'answered_at'   => $answered_at,
				'chosen_index'  => $timed_out ? null : $chosen_index,
				'chosen_text'   => $chosen_text,
				'correct_text'  => $correct_txt,
				'is_correct'    => $correct ? 1 : 0,
				'outcome'       => $outcome,
				'spins_awarded' => $awarded,
			),
			array(
				'answered_at' => null,
				'question_id' => (int) $slot->question_id,
				'deadline_at' => $slot->deadline_at,
			)
		);
		if ( false === $scored ) {
			global $wpdb;
			Nera_SAW_Log::error(
				'answer_failed',
				sprintf( 'Saving the answer failed: %s', (string) $wpdb->last_error ),
				array(
					'run_id'         => (int) $run_id,
					'competition_id' => (int) $run->competition_id,
					'tier_key'       => (string) $run->tier_key,
					'user_id'        => (int) $user_id,
					'slot_no'        => (int) $slot_no,
				)
			);
			return self::answer_failed_error();
		}
		if ( ! $scored ) {
			return self::answered_error( $run, $slot_no );
		}

		$next         = self::next_unanswered_slot( $run_id );
		$seconds_left = null;
		if ( $next ) {
			// The next question's clock starts on the server, once the reveal of this
			// one is over: nothing the client sends moves it (ADR 0041).
			self::stamp_slot( $run, $next, $config, self::ts( $answered_at ) + self::feedback_hold_seconds() );
			$seconds_left = self::slot_seconds_left( $next );
		} else {
			// Score only — do NOT mint here. Minting is heavy (creates every earned
			// LFW ticket + confirm + email) and would block this answer request, so
			// the client could never reach the results screen (ADR 0011). The mint is
			// deferred to complete_run(), which the results screen calls behind its
			// "Adding your tickets…" spinner. (abandon()/expired still mint inline —
			// they have no results screen to defer to.)
			self::finalize_scoring( $run_id );
		}

		// Only what the client reads after an answer: state() would add a run
		// ordinal and a stage lookup to every tap.
		$done = $next ? null : self::get( $run_id );
		return array(
			'run_id'         => (int) $run_id,
			'status'         => $done ? (string) $done->status : 'active',
			'competition_id' => (int) $run->competition_id,
			'tier_key'       => (string) $run->tier_key,
			'next_slot'      => $next ? (int) $next->slot_no : null,
			'seconds_left'   => $seconds_left,
			'spins_so_far'   => (int) self::spins_so_far( $run_id ),
			'spins_final'    => $done && 'finalized' === $done->status ? (int) $done->spins_confirmed : null,
			'ahead'          => self::ahead_content( $run_id, $next ),
			// The new live question, when the one the browser holds was swapped.
			'slots'          => ( $lapse && $lapse['swapped'] && $next ) ? array( self::slot_content( $next ) ) : null,
			'result'         => array(
				'slot_no'       => (int) $slot_no,
				'correct'       => (bool) $correct,
				'timed_out'     => ( 'timeout' === $outcome ),
				'spins_awarded' => (int) $awarded,
				// The correct option, for the Answer reveal (ADR 0017). serve_slot()
				// never sends this; it is disclosed only here, after the slot has been
				// answered and locked, so it cannot be read before committing to a pick.
				// -1 when the snapshot is unusable — the client then reveals nothing.
				'correct_index' => (int) $correct_index,
			),
		);
	}

	/**
	 * The reply to an answer for a slot that is already scored: 409 saw_answered
	 * carrying the stored verdict and where the run stands, so a client whose
	 * first reply was lost, or a second tab, shows that result instead of a new one.
	 *
	 * @param object $run     Run row.
	 * @param int    $slot_no Slot number.
	 * @return WP_Error
	 */
	private static function answered_error( $run, $slot_no ) {
		$run_id = (int) $run->id;
		$slot   = self::get_slot( $run_id, $slot_no );
		if ( ! $slot ) {
			return self::answer_failed_error();
		}
		// The write matched no row yet the slot reads unanswered: a return to the
		// lapsed question swapped or re-armed it after the answer was read. Nothing
		// was scored, so the verdict stays on the server and the page gets the slot as it is now.
		if ( ! $slot->answered_at ) {
			return self::stale_question_error( $run );
		}
		$next = self::next_unanswered_slot( $run_id );
		if ( $next ) {
			// The scoring request may not have started the next clock yet. Start it
			// where that request would (if it gets there first, its stamp stands),
			// so this reply has a countdown to give.
			if ( ! $next->served_at && $slot && $slot->answered_at ) {
				$config = json_decode( (string) $run->config_snapshot, true );
				self::stamp_slot( $run, $next, is_array( $config ) ? $config : array(), self::ts( $slot->answered_at ) + self::feedback_hold_seconds() );
			}
		} else {
			$current = self::get( $run_id );
			if ( $current && 'active' === $current->status ) {
				// The last slot: settle the run here as well (idempotent; it waits on
				// the scoring request's row lock), so this reply reports it finished
				// and /complete can follow at once.
				self::finalize_scoring( $run_id );
			}
		}

		$done     = self::get( $run_id );
		$snapshot = $slot ? self::ensure_slot_snapshot( $slot ) : null;
		return new WP_Error(
			'saw_answered',
			__( 'Slot already answered.', 'nera-strikeawin' ),
			array(
				'status'        => 409,
				'correct'       => $slot && 1 === (int) $slot->is_correct,
				'timed_out'     => $slot && 'timeout' === (string) $slot->outcome,
				'spins_awarded' => $slot ? (int) $slot->spins_awarded : 0,
				'correct_index' => $snapshot ? (int) $snapshot['correct_index'] : -1,
				'run_status'    => $done ? (string) $done->status : '',
				'next_slot'     => $next ? (int) $next->slot_no : null,
				'seconds_left'  => $next ? self::slot_seconds_left( $next ) : null,
				'spins_so_far'  => (int) self::spins_so_far( $run_id ),
				'spins_final'   => $done && 'finalized' === $done->status ? (int) $done->spins_confirmed : null,
				'ahead'         => self::ahead_content( $run_id, $next ),
			)
		);
	}

	/**
	 * The reply to an answer for a question the slot no longer holds: 409
	 * saw_stale_question, nothing written, carrying the run as /resume reports it
	 * (the live question's content and seconds left, what was scored) so the page
	 * repaints from it. The run's own status is under run_status: status is the HTTP code.
	 *
	 * @param object $run Run row.
	 * @return WP_Error
	 */
	private static function stale_question_error( $run ) {
		$run    = self::get_run( (int) $run->id );
		$config = json_decode( (string) $run->config_snapshot, true );
		$config = is_array( $config ) ? $config : array();
		$state  = self::state( $run ) + self::live_clock( $run, $config );

		$state['timer_seconds'] = self::timer_for( $config );
		$state['slots']         = self::bulk_slots_payload( $run );
		$state['run_status']    = $state['status'];
		$state['status']        = 409;
		return new WP_Error(
			'saw_stale_question',
			__( 'This question was replaced. Here is the current one.', 'nera-strikeawin' ),
			$state
		);
	}

	/**
	 * The reply to an answer that was not saved: generic and retryable, with no
	 * slot data.
	 *
	 * @return WP_Error
	 */
	private static function answer_failed_error() {
		return new WP_Error(
			'saw_answer_failed',
			__( 'We could not save your answer. Please try again.', 'nera-strikeawin' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * The error for a return to a lapsed question whose writes failed (rolled back
	 * and logged): the run is left as it was, so the player can try again.
	 *
	 * @return WP_Error
	 */
	private static function resume_failed_error() {
		return new WP_Error(
			'saw_resume_failed',
			__( 'We could not bring your run back. Please try again.', 'nera-strikeawin' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Finalize a run (idempotent): settle pool, mark finalized, and mint the
	 * earned LFW tickets inline. Used by the paths that have no results screen to
	 * defer to — abandon() and the expired-run cron — so their tickets are still
	 * minted (ADR 0011). Normal completion does NOT call this: submit_answer() only
	 * scores (finalize_scoring) and the results screen mints via complete_run(), so
	 * the heavy mint never blocks the answer request.
	 *
	 * @param int    $run_id     Run ID.
	 * @param string $end_reason Why the run ended: completed|abandoned|expired.
	 * @return bool
	 */
	public static function finalize( $run_id, $end_reason = 'completed' ) {
		if ( ! self::finalize_scoring( $run_id, $end_reason ) ) {
			return false;
		}
		self::mint_tickets_for_run( $run_id );
		return true;
	}

	/**
	 * Score settlement only — fast path after the last answer (no LFW mint).
	 *
	 * @param int    $run_id     Run ID.
	 * @param string $end_reason Why the run ended: completed|abandoned|expired.
	 * @return bool
	 */
	public static function finalize_scoring( $run_id, $end_reason = 'completed' ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );

		/*
		 * Claim this run before touching anything else: lock its row for the
		 * whole critical section (score + pool confirm + write) inside one
		 * transaction, so a double-submit from the client or an overlapping
		 * cron sweep (finalize_stale()) cannot both pass the status check and
		 * both call Nera_SAW_Spin_Pool::confirm_clamped() for the same run.
		 * A plain read-then-write here (as this used to be) left exactly that
		 * window open.
		 */
		$wpdb->query( 'START TRANSACTION' );
		$settled = false;
		try {
			$run = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d FOR UPDATE", (int) $run_id ) );

			if ( ! $run || 'active' !== $run->status ) {
				$wpdb->query( 'ROLLBACK' );
				$settled = true;
				if ( $run ) {
					Nera_SAW_Log::add(
						'run_finalize_race_avoided',
						array(
							'message'        => sprintf( 'finalize_scoring() found run #%d already %s — another call already claimed it.', (int) $run_id, (string) $run->status ),
							'run_id'         => (int) $run_id,
							'competition_id' => (int) $run->competition_id,
							'tier_key'       => (string) $run->tier_key,
							'user_id'        => (int) $run->user_id,
							'order_id'       => (int) $run->order_id,
						)
					);
				}
				return false;
			}

			$correct = (int) self::count_correct( $run_id );
			$spins   = (int) self::spins_so_far( $run_id );

			/*
			 * Confirm against the pool BEFORE writing spins_confirmed, and write back
			 * whatever the pool actually backed — never the raw score regardless. In
			 * the normal case (this run's worst case was reserved at grant time, and
			 * nothing has since sold past what Nera_SAW_Cart_Entry's checkout gate
			 * allows) confirmed === $spins and nothing here changes behaviour. See
			 * Nera_SAW_Spin_Pool::confirm_clamped() for why a run's recorded ticket
			 * count must never be allowed to exceed what was actually reserved for it.
			 */
			$reserved_slice  = (int) $run->max_possible_spins;
			$confirmed_spins = $spins;
			if ( $reserved_slice > 0 || $spins > 0 ) {
				$confirmed_spins = Nera_SAW_Spin_Pool::confirm_clamped( (int) $run->competition_id, $reserved_slice, $spins );
			}

			self::update_run(
				$run_id,
				array(
					'status'          => 'finalized',
					'end_reason'      => (string) $end_reason,
					'correct_count'   => $correct,
					'spins_confirmed' => $confirmed_spins,
					'finalized_at'    => current_time( 'mysql' ),
				)
			);

			$wpdb->query( 'COMMIT' );
			$settled = true;
		} finally {
			if ( ! $settled ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}

		if ( $confirmed_spins < $spins ) {
			Nera_SAW_Log::error(
				'run_complete',
				sprintf(
					'Ticket pool short at finalize: run earned %1$d but the pool could only confirm %2$d for competition #%3$d. Player was awarded %2$d, not %1$d.',
					$spins,
					$confirmed_spins,
					(int) $run->competition_id
				),
				array(
					'run_id'         => (int) $run_id,
					'competition_id' => (int) $run->competition_id,
					'tier_key'       => (string) $run->tier_key,
					'user_id'        => (int) $run->user_id,
					'order_id'       => (int) $run->order_id,
					'context'        => array(
						'earned'    => $spins,
						'confirmed' => $confirmed_spins,
						'reserved'  => $reserved_slice,
					),
				)
			);
		}

		if ( Nera_SAW_Run_Grants::is_free_run( $run ) ) {
			/**
			 * Fires once when a free run finalizes (this call claimed it).
			 *
			 * @param int    $run_id         Run ID.
			 * @param int    $user_id        User ID.
			 * @param int    $competition_id Free competition ID.
			 * @param string $end_reason     completed|abandoned|expired.
			 */
			do_action( 'nera_saw_free_run_finalized', (int) $run_id, (int) $run->user_id, (int) $run->competition_id, (string) $end_reason );
		}

		return true;
	}

	/**
	 * Mint LFW tickets for a finalized run (idempotent). Returns this run's numbers.
	 *
	 * @param int $run_id Run ID.
	 * @return string[]
	 */
	public static function mint_tickets_for_run( $run_id ) {
		$run = self::get( $run_id );
		if ( ! $run || 'finalized' !== $run->status ) {
			return array();
		}

		$spins = (int) $run->spins_confirmed;
		if ( $spins < 1 ) {
			return array();
		}

		if ( self::tickets_minted_for_run( $run_id ) ) {
			return self::collect_run_ticket_numbers( $run_id );
		}

		/*
		 * Two completions of the same run (a double request, a retry, the stale-run
		 * sweeper next to the client) can both pass the check above before either
		 * has allocated its numbers. Mint under a per-run lock and check again
		 * inside it, so a run's tickets are minted at most once.
		 */
		if ( ! self::acquire_run_mint_lock( $run_id ) ) {
			Nera_SAW_Log::error(
				'run_complete',
				sprintf( 'Run mint lock busy for run #%d — another completion is minting it.', (int) $run_id ),
				array( 'run_id' => (int) $run_id, 'competition_id' => (int) $run->competition_id, 'user_id' => (int) $run->user_id )
			);
			return self::collect_run_ticket_numbers( $run_id );
		}

		try {
			if ( self::tickets_minted_for_run( $run_id ) ) {
				return self::collect_run_ticket_numbers( $run_id );
			}

			$numbers = Nera_SAW_Ticket_Award::award( (int) $run->order_id, (int) $run->competition_id, (int) $run->user_id, $spins, (string) $run->tier_key, (int) $run_id );
			$picked  = is_array( $numbers ) ? $numbers : array();
			self::allocate_numbers_to_slots( $run_id, $picked );
			Nera_SAW_Ticket_Award::prune_orphan_tickets_for_order( (int) $run->order_id, (int) $run->competition_id );
			Nera_SAW_Integrations::sync_public_sold_count( (int) $run->competition_id );
			self::maybe_close_competition( $run );
		} finally {
			self::release_run_mint_lock( $run_id );
		}

		return self::collect_run_ticket_numbers( $run_id );
	}

	/**
	 * Name of the database lock that serialises minting for one run. MySQL
	 * named locks are server-wide, so the name carries the site's database and
	 * table prefix (and stays within the 64-character limit).
	 *
	 * @param int $run_id Run ID.
	 * @return string
	 */
	private static function run_mint_lock_name( $run_id ) {
		global $wpdb;
		return 'saw_mint_' . md5( DB_NAME . '|' . $wpdb->prefix ) . '_' . (int) $run_id;
	}

	/**
	 * Take the per-run mint lock, waiting up to 15 seconds for a concurrent
	 * completion of the same run to finish.
	 *
	 * @param int $run_id Run ID.
	 * @return bool Whether the lock is held.
	 */
	private static function acquire_run_mint_lock( $run_id ) {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::run_mint_lock_name( $run_id ), 15 ) );
	}

	/**
	 * Release the per-run mint lock.
	 *
	 * @param int $run_id Run ID.
	 */
	private static function release_run_mint_lock( $run_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::run_mint_lock_name( $run_id ) ) );
	}

	/**
	 * Client completion payload: mint tickets (if needed) + balances.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $user_id User ID.
	 * @return array|WP_Error
	 */
	public static function complete_run( $run_id, $user_id ) {
		$run = self::owned_run( $run_id, $user_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( 'finalized' !== $run->status ) {
			return new WP_Error( 'saw_not_finalized', __( 'This run is not finished yet.', 'nera-strikeawin' ), array( 'status' => 400 ) );
		}

		$numbers  = self::mint_tickets_for_run( (int) $run_id );
		$balances = Nera_SAW_Run_Grants::balance( (int) $user_id, (int) $run->competition_id );
		$tier_key = (string) $run->tier_key;

		$config     = json_decode( $run->config_snapshot, true );
		$tier_label = $tier_key;
		if ( is_array( $config ) ) {
			$tier = Nera_SAW_Competition_Config::tier( $config, $tier_key );
			if ( $tier && ! empty( $tier['label'] ) ) {
				$tier_label = (string) $tier['label'];
			}
		}
		$is_free = class_exists( 'Nera_SAW_Free' ) && Nera_SAW_Run_Grants::is_free_run( $run );

		// The draw's ticket cap and the tickets earned or reserved so far (read after minting),
		// for a theme's chance figures on a paid result.
		$odds = array();
		if ( ! $is_free ) {
			$spec = Nera_SAW_Competition_Spec::get( (int) $run->competition_id );
			if ( $spec ) {
				$odds = array(
					'cap'  => (int) $spec['stock']['total'],
					'pool' => (int) $spec['stock']['won'] + (int) $spec['stock']['reserved'],
				);
			}
		}

		return $odds + array(
			'run_id'                => (int) $run_id,
			'competition_id'        => (int) $run->competition_id,
			'order_id'              => (int) $run->order_id,
			'tier_key'              => $tier_key,
			'tier_label'            => $tier_label,
			'spins_final'           => (int) $run->spins_confirmed,
			'ticket_numbers'        => $numbers,
			'runs_remaining_total'  => Nera_SAW_Run_Grants::balance_total( (int) $user_id, (int) $run->competition_id ),
			'runs_remaining_tier'   => isset( $balances[ $tier_key ] ) ? (int) $balances[ $tier_key ] : 0,
			'slot_results'          => self::slot_results( (int) $run_id, self::tier_multiplier( $run ) ),
			// The player's tickets on this competition after this run, for the results
			// screen's draw box (minting above has already run).
			'tickets_in_draw'       => self::tickets_in_draw( (int) $user_id, (int) $run->competition_id ),
			// The live draw date: a free competition's own live draw date, '' while it is
			// not set. Paid competitions have no draw date (their end date is when entries
			// close), so the app shows "to be confirmed".
			'draw_date'             => $is_free ? Nera_SAW_Free::live_draw_text( (int) $run->competition_id ) : '',
			// When entries close, for copy that is about closing ("The draw closes …").
			'draw_closes'           => ! $is_free && class_exists( 'Nera_SAW_Standalone_Result_Screen' )
				? Nera_SAW_Standalone_Result_Screen::draw_date( wc_get_product( (int) $run->competition_id ) )
				: '',
			'is_free'               => $is_free,
		) + self::purchase_position( $run ) + self::next_run_position( (int) $user_id, $run );
	}

	/**
	 * Tickets a player holds on one competition whose draw has not happened yet.
	 *
	 * @param int $user_id        User ID.
	 * @param int $competition_id Competition product ID.
	 * @return int
	 */
	public static function tickets_in_draw( $user_id, $competition_id ) {
		global $wpdb;
		$runs  = Nera_SAW_Database::table( 'runs' );
		$slots = Nera_SAW_Database::table( 'run_slots' );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COALESCE( SUM( s.spins_awarded ), 0 ) FROM {$runs} r
				 JOIN {$slots} s ON s.run_id = r.id
				 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = r.competition_id AND m.meta_key = 'lty_lottery_status'
				 WHERE r.user_id = %d AND r.competition_id = %d AND r.status = 'finalized' AND ( m.meta_value IS NULL OR m.meta_value <> 'lty_lottery_finished' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $user_id,
				(int) $competition_id
			)
		);
	}

	/**
	 * The run a player would play next on this run's tier, counted over every
	 * active grant they hold for it ("quiz 2 of 6"), the same count the play
	 * page's briefing shows. Zeroes when nothing is left to play on the tier.
	 *
	 * @param int    $user_id User ID.
	 * @param object $run     Run row (reads competition_id, tier_key).
	 * @return array{next_run_no:int, next_run_total:int}
	 */
	private static function next_run_position( $user_id, $run ) {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COALESCE( SUM( qty ), 0 ) AS n, COALESCE( SUM( consumed ), 0 ) AS c FROM ' . Nera_SAW_Database::table( 'run_grants' ) . " WHERE user_id = %d AND competition_id = %d AND tier_key = %s AND status = 'active'", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(int) $user_id,
				(int) $run->competition_id,
				(string) $run->tier_key
			)
		);
		$total = $row ? (int) $row->n : 0;
		$next  = $row ? (int) $row->c + 1 : 0;
		if ( $total < 1 || $next > $total ) {
			return array( 'next_run_no' => 0, 'next_run_total' => 0 );
		}
		return array( 'next_run_no' => $next, 'next_run_total' => $total );
	}

	/**
	 * Per-question outcome for a finished run, in slot order — the results
	 * screen's row of chips ("+2", "0", "–"). Safe to disclose in full: the run is
	 * over, so every one of these is history, not an answer key still in play.
	 *
	 * `reward` is what the question was worth on the run's tier, whatever the
	 * outcome, so a wrong or missed question still shows its value.
	 *
	 * @param int $run_id     Run ID.
	 * @param int $multiplier The run's tier multiplier.
	 * @return array<int, array{slot_no:int, outcome:string, spins_awarded:int, reward:int}>
	 */
	private static function slot_results( $run_id, $multiplier = 1 ) {
		global $wpdb;
		$t    = Nera_SAW_Database::table( 'run_slots' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT slot_no, outcome, spins_awarded, reward_base FROM {$t} WHERE run_id = %d ORDER BY slot_no ASC",
				(int) $run_id
			)
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'slot_no'       => (int) $row->slot_no,
				// A slot the run never reached (an early finalize) has no outcome
				// stamped at all; that is a timeout in every way that matters here —
				// no answer was ever counted for it.
				'outcome'       => $row->outcome ? (string) $row->outcome : 'timeout',
				'spins_awarded' => (int) $row->spins_awarded,
				'reward'        => (int) $row->reward_base * max( 1, (int) $multiplier ),
			);
		}
		return $out;
	}

	/**
	 * Where this run sits in the purchase that paid for it — "run 2 of 3".
	 *
	 * Counted within one order line rather than across the player's whole balance,
	 * because that is the promise the customer was sold: they bought three runs on
	 * this competition at this tier, and this is the second of those three. A player
	 * who then buys three more starts again at one, which is what they expect.
	 *
	 * Returns zeroes rather than omitting the keys when the purchase cannot be
	 * identified — a seeded run, or one whose order has since been deleted — so a
	 * template can test `total > 1` without first testing that the keys exist.
	 *
	 * @param object $run Run row.
	 * @return array { purchase_run_no: int, purchase_run_total: int }
	 */
	private static function purchase_position( $run ) {
		$none = array(
			'purchase_run_no'    => 0,
			'purchase_run_total' => 0,
		);

		$order_id = (int) $run->order_id;
		if ( $order_id < 1 ) {
			return $none;
		}

		global $wpdb;
		$grants = Nera_SAW_Database::table( 'run_grants' );
		$runs   = Nera_SAW_Database::table( 'runs' );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( SUM( qty ), 0 ) FROM {$grants}
				 WHERE user_id = %d AND competition_id = %d AND tier_key = %s AND order_id = %d",
				(int) $run->user_id,
				(int) $run->competition_id,
				(string) $run->tier_key,
				$order_id
			)
		);
		if ( $total < 1 ) {
			return $none;
		}

		// Position by id: runs are created in the order they are played, so the
		// count of same-purchase runs up to and including this one is its number.
		$position = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$runs}
				 WHERE user_id = %d AND competition_id = %d AND tier_key = %s AND order_id = %d AND id <= %d",
				(int) $run->user_id,
				(int) $run->competition_id,
				(string) $run->tier_key,
				$order_id,
				(int) $run->id
			)
		);

		return array(
			'purchase_run_no'    => max( 1, $position ),
			'purchase_run_total' => max( $total, $position ),
		);
	}

	/**
	 * Abandon an active run: the player deliberately left mid-quiz (ADR 0010).
	 * Every unanswered slot is snapshotted (so its question detail is stored even
	 * if it was never displayed) and scored zero, tickets already earned are
	 * minted, and the run is finalized with end_reason = abandoned. Idempotent:
	 * a run already finalized (e.g. by a duplicate beacon or the cron backstop)
	 * just returns its completion summary without re-scoring.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $user_id Acting user.
	 * @return array|WP_Error Completion summary, or WP_Error.
	 */
	public static function abandon( $run_id, $user_id ) {
		$run = self::owned_run( $run_id, $user_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}

		if ( 'active' === $run->status ) {
			global $wpdb;
			$t      = Nera_SAW_Database::table( 'run_slots' );
			$now    = current_time( 'mysql' );
			$now_ts = self::ts( $now );
			$slots  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE run_id = %d AND answered_at IS NULL", (int) $run_id ) );

			foreach ( (array) $slots as $slot ) {
				// Capture the question detail even for slots never served.
				self::ensure_slot_snapshot( $slot );
				// A served slot whose deadline already lapsed is a genuine timeout;
				// anything still in time (or never served) is abandoned-on-leave.
				$expired = $slot->deadline_at
					&& ( self::ts( $slot->deadline_at ) + Nera_SAW_Constants::LATENCY_GRACE_SECONDS ) < $now_ts;
				self::update_slot(
					(int) $slot->id,
					array(
						'answered_at'   => $now,
						'chosen_index'  => null,
						'is_correct'    => 0,
						'outcome'       => $expired ? 'timeout' : 'abandoned',
						'spins_awarded' => 0,
					),
					array( 'answered_at' => null )
				);
			}

			self::finalize( (int) $run_id, 'abandoned' );
		}

		return self::complete_run( (int) $run_id, (int) $user_id );
	}

	/**
	 * Flag an active run as errored (ADR 0013): a client error/stall left it stuck
	 * mid-quiz. Marks end_reason='errored' WITHOUT finalizing, so the Report can
	 * surface it and offer Restore. No-op unless the run is active and owned — a run
	 * the player later retries and finishes gets overwritten to completed/abandoned
	 * by finalize_scoring(), so only genuinely stuck runs keep the marker.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $user_id Acting user (ownership guard).
	 * @return void
	 */
	public static function mark_errored( $run_id, $user_id ) {
		$run = self::get( $run_id );
		if ( ! $run || (int) $run->user_id !== (int) $user_id ) {
			return;
		}
		if ( 'active' !== $run->status || 'errored' === (string) $run->end_reason ) {
			return;
		}
		self::update_run(
			$run_id,
			array(
				'end_reason' => 'errored',
				'errored_by' => 'client',
			)
		);
	}

	/**
	 * How many of a player's runs their own client closed as errored, restored or
	 * not. The admin reads it before restoring: a client can flag its own run, so a
	 * player who does it often is worth a look before the refund.
	 *
	 * @param int $user_id Player.
	 * @return int
	 */
	public static function self_reported_count( $user_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND errored_by = 'client' AND end_reason = 'errored'", // phpcs:ignore WordPress.DB.PreparedSQL
				(int) $user_id
			)
		);
	}

	/**
	 * Restore an errored run (admin action, ADR 0013): the run got stuck through a
	 * fault that was not the player's (e.g. a network drop), so return the consumed
	 * run to their balance and void the stuck run. Errored runs never minted (mint
	 * only happens at finish/leave), so there are no tickets to revert.
	 *
	 * Strictly limited to active + errored runs so it can never void an in-progress
	 * or finalized run.
	 *
	 * @param int $run_id Run ID.
	 * @return array|WP_Error Result summary, or WP_Error.
	 */
	public static function restore( $run_id ) {
		$run = self::get( $run_id );
		if ( ! $run ) {
			return new WP_Error( 'saw_no_run', __( 'Run not found.', 'nera-strikeawin' ) );
		}
		if ( 'active' !== $run->status || 'errored' !== (string) $run->end_reason ) {
			return new WP_Error( 'saw_not_restorable', __( 'Only an errored (stuck) run can be restored.', 'nera-strikeawin' ), array( 'status' => 400 ) );
		}

		$refunded = Nera_SAW_Run_Grants::refund_one(
			(int) $run->user_id,
			(int) $run->competition_id,
			(string) $run->tier_key,
			(int) $run->order_id
		);

		self::update_run(
			$run_id,
			array(
				'status'       => 'voided',
				'finalized_at' => current_time( 'mysql' ),
			)
		);

		if ( class_exists( 'Nera_SAW_Log' ) ) {
			Nera_SAW_Log::add(
				'run_restored',
				array(
					'run_id'         => (int) $run_id,
					'competition_id' => (int) $run->competition_id,
					'tier_key'       => (string) $run->tier_key,
					'order_id'       => (int) $run->order_id,
					'user_id'        => (int) $run->user_id,
					'message'        => sprintf(
						'Run restored by admin #%d — run %s to player balance, run voided.',
						get_current_user_id(),
						$refunded ? 'returned' : 'NOT returned (no consumed grant found)'
					),
					'context'        => array( 'admin_id' => get_current_user_id(), 'refunded' => $refunded ),
				)
			);
		}

		return array(
			'run_id'   => (int) $run_id,
			'refunded' => (bool) $refunded,
			'status'   => 'voided',
		);
	}

	/**
	 * Whether ticket numbers were allocated to earning slots for this run.
	 *
	 * @param int $run_id Run ID.
	 * @return bool
	 */
	private static function tickets_minted_for_run( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		$row = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT awarded_numbers FROM {$t}
				 WHERE run_id = %d AND spins_awarded > 0
				   AND awarded_numbers IS NOT NULL AND awarded_numbers != '' AND awarded_numbers != '[]'
				 LIMIT 1",
				(int) $run_id
			)
		);
		return (bool) $row;
	}

	/**
	 * All ticket numbers minted for this run (from slot allocation).
	 *
	 * @param int $run_id Run ID.
	 * @return string[]
	 */
	public static function collect_run_ticket_numbers( $run_id ) {
		global $wpdb;
		$t     = Nera_SAW_Database::table( 'run_slots' );
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT awarded_numbers FROM {$t} WHERE run_id = %d AND awarded_numbers IS NOT NULL AND awarded_numbers != ''", (int) $run_id ) );
		$out   = array();
		foreach ( (array) $rows as $raw ) {
			$chunk = json_decode( (string) $raw, true );
			if ( is_array( $chunk ) ) {
				foreach ( $chunk as $num ) {
					$num = (string) $num;
					if ( '' !== $num ) {
						$out[] = $num;
					}
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Ticket numbers for several runs in one query, in slot order.
	 *
	 * The page that lists a player's runs used to ask `collect_run_ticket_numbers()`
	 * once per run: 31 runs, 31 queries. This is the same answer for any number of
	 * runs at the cost of one.
	 *
	 * @param int[] $run_ids Run IDs.
	 * @return array<int, string[]> run_id => ticket numbers (every id present, possibly empty).
	 */
	public static function ticket_numbers_for_runs( array $run_ids ) {
		global $wpdb;
		$run_ids = array_values( array_unique( array_filter( array_map( 'intval', $run_ids ) ) ) );
		$out     = array_fill_keys( $run_ids, array() );
		if ( ! $run_ids ) {
			return $out;
		}

		$t     = Nera_SAW_Database::table( 'run_slots' );
		$place = implode( ',', array_fill( 0, count( $run_ids ), '%d' ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT run_id, awarded_numbers FROM {$t} WHERE run_id IN ({$place}) AND awarded_numbers IS NOT NULL AND awarded_numbers != '' ORDER BY run_id ASC, slot_no ASC", $run_ids ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $place is only %d placeholders.
		);
		foreach ( (array) $rows as $row ) {
			$chunk = json_decode( (string) $row->awarded_numbers, true );
			if ( ! is_array( $chunk ) ) {
				continue;
			}
			foreach ( $chunk as $num ) {
				$num = (string) $num;
				if ( '' !== $num ) {
					$out[ (int) $row->run_id ][] = $num;
				}
			}
		}
		foreach ( $out as $run_id => $numbers ) {
			$out[ $run_id ] = array_values( array_unique( $numbers ) );
		}
		return $out;
	}

	/**
	 * Every run this player has ever started or finished, on competitions
	 * they have touched at all — the "My runs & tickets" account page
	 * (client finding #45/#2): nothing before this existed to answer "what
	 * do I hold in the draw" once the result screen has been left. Voided
	 * runs (admin-restored, refunded back to the balance — see
	 * `run_counts_for_order_tier()`'s own docblock) are excluded: nothing
	 * left for a player to act on or be told about.
	 *
	 * Completed runs can be paged per competition. Only the page asked for has its
	 * ticket numbers loaded, which is the expensive part: a player with a hundred
	 * runs and a few thousand tickets used to get all of them in the page.
	 *
	 * @param int   $user_id        Player.
	 * @param int   $competition_id Limit to one competition, or 0 for every
	 *                              competition this player has a run on.
	 * @param int   $per_page       Completed runs per page; 0 returns every one (the old behaviour).
	 * @param array $pages          competition_id => page number wanted (default 1).
	 * @return array<int, array{
	 *     competition_id: int,
	 *     title: string,
	 *     in_progress: array<int, array{run_id:int, tier_key:string, started_at:string}>,
	 *     completed: array<int, array{run_id:int, tier_key:string, finalized_at:string, correct_count:int, ticket_numbers:string[]}>,
	 *     completed_total: int,
	 *     completed_page: int,
	 *     completed_pages: int
	 * }> Keyed by competition_id, in no particular order.
	 */
	public static function runs_for_user( $user_id, $competition_id = 0, $per_page = 0, array $pages = array() ) {
		global $wpdb;
		$t    = Nera_SAW_Database::table( 'runs' );
		$where = array( "user_id = %d", "status IN ( 'active', 'finalized' )" );
		$args  = array( (int) $user_id );
		if ( $competition_id ) {
			$where[] = 'competition_id = %d';
			$args[]  = (int) $competition_id;
		}
		$sql  = "SELECT id, competition_id, tier_key, status, correct_count, started_at, finalized_at
			FROM {$t} WHERE " . implode( ' AND ', $where ) . ' ORDER BY competition_id ASC, id DESC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built from literal fragments only, $args is what prepare() binds.

		$by_competition = array();
		foreach ( (array) $rows as $row ) {
			$cid = (int) $row->competition_id;
			if ( ! isset( $by_competition[ $cid ] ) ) {
				$by_competition[ $cid ] = array(
					'competition_id'  => $cid,
					'title'           => get_the_title( $cid ),
					'in_progress'     => array(),
					'completed'       => array(),
					'completed_total' => 0,
					'completed_page'  => 1,
					'completed_pages' => 1,
				);
			}

			if ( 'active' === $row->status ) {
				$by_competition[ $cid ]['in_progress'][] = array(
					'run_id'     => (int) $row->id,
					'tier_key'   => (string) $row->tier_key,
					'started_at' => (string) $row->started_at,
				);
			} else {
				$by_competition[ $cid ]['completed'][] = array(
					'run_id'         => (int) $row->id,
					'tier_key'       => (string) $row->tier_key,
					'finalized_at'   => (string) $row->finalized_at,
					'correct_count'  => (int) $row->correct_count,
					'ticket_numbers' => array(),
				);
			}
		}

		// Page each competition's completed runs, then load numbers for those only.
		$per_page = max( 0, (int) $per_page );
		$wanted   = array();
		foreach ( $by_competition as $cid => &$entry ) {
			$total                    = count( $entry['completed'] );
			$entry['completed_total'] = $total;
			if ( $per_page > 0 ) {
				$entry['completed_pages'] = max( 1, (int) ceil( $total / $per_page ) );
				$entry['completed_page']  = min( $entry['completed_pages'], max( 1, isset( $pages[ $cid ] ) ? (int) $pages[ $cid ] : 1 ) );
				$entry['completed']       = array_slice( $entry['completed'], ( $entry['completed_page'] - 1 ) * $per_page, $per_page );
			}
			foreach ( $entry['completed'] as $run ) {
				$wanted[] = $run['run_id'];
			}
		}
		unset( $entry );

		$numbers = self::ticket_numbers_for_runs( $wanted );
		foreach ( $by_competition as $cid => &$entry ) {
			foreach ( $entry['completed'] as &$run ) {
				$run['ticket_numbers'] = $numbers[ $run['run_id'] ];
			}
			unset( $run );
		}
		unset( $entry );

		return array_values( $by_competition );
	}

	/**
	 * Ticket numbers earned on all finalized runs for one order line tier.
	 *
	 * @param int    $order_id       Order ID.
	 * @param int    $competition_id Competition product ID.
	 * @param string $tier_key       Tier key.
	 * @return string[]
	 */
	public static function ticket_numbers_for_order_tier( $order_id, $competition_id, $tier_key ) {
		global $wpdb;
		$t       = Nera_SAW_Database::table( 'runs' );
		$run_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$t} WHERE order_id = %d AND competition_id = %d AND tier_key = %s AND status = 'finalized'",
				(int) $order_id,
				(int) $competition_id,
				(string) $tier_key
			)
		);
		$numbers = array();
		foreach ( (array) $run_ids as $run_id ) {
			$numbers = array_merge( $numbers, self::collect_run_ticket_numbers( (int) $run_id ) );
		}
		return array_values( array_unique( array_map( 'strval', $numbers ) ) );
	}

	/**
	 * Ticket numbers earned on all finalized runs for an order (every tier).
	 *
	 * @param int $order_id       Order ID.
	 * @param int $competition_id Competition product ID.
	 * @return string[]
	 */
	public static function ticket_numbers_for_order( $order_id, $competition_id ) {
		global $wpdb;
		$t       = Nera_SAW_Database::table( 'runs' );
		$run_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$t} WHERE order_id = %d AND competition_id = %d AND status = 'finalized'",
				(int) $order_id,
				(int) $competition_id
			)
		);
		$numbers = array();
		foreach ( (array) $run_ids as $run_id ) {
			$numbers = array_merge( $numbers, self::collect_run_ticket_numbers( (int) $run_id ) );
		}
		return array_values( array_unique( array_map( 'strval', $numbers ) ) );
	}

	/**
	 * Reverse index of every minted ticket number on a competition, to its
	 * owning run — the Strike And Win draw-entry feature's own need (client
	 * follow-up on Draw results): an admin keys in the ticket numbers an
	 * offline draw actually picked, and the system has to say whether each
	 * one is real and, if so, whose run it belongs to.
	 *
	 * Built once per competition (every finalized run's slots decoded) since
	 * nothing about the admin's job here is a hot path — entering a
	 * handful of winning numbers after a competition closes — unlike the
	 * per-request `collect_run_ticket_numbers()` calls elsewhere.
	 *
	 * @param int $competition_id Competition product ID.
	 * @return array<string, array{run_id:int, user_id:int, order_id:int}> Ticket number => owner.
	 */
	public static function ticket_owner_map_for_competition( $competition_id ) {
		global $wpdb;
		$runs  = Nera_SAW_Database::table( 'runs' );
		$slots = Nera_SAW_Database::table( 'run_slots' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id AS run_id, r.user_id, r.order_id, s.awarded_numbers
				 FROM {$runs} r
				 INNER JOIN {$slots} s ON s.run_id = r.id
				 WHERE r.competition_id = %d AND r.status = 'finalized'
				   AND s.awarded_numbers IS NOT NULL AND s.awarded_numbers != ''",
				(int) $competition_id
			)
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$chunk = json_decode( (string) $row->awarded_numbers, true );
			if ( ! is_array( $chunk ) ) {
				continue;
			}
			foreach ( $chunk as $num ) {
				$num = (string) $num;
				if ( '' === $num ) {
					continue;
				}
				// First owner wins if a number were ever duplicated across
				// runs (should not happen — minting is unique per
				// competition — but a map needs a single answer regardless).
				if ( ! isset( $map[ $num ] ) ) {
					$map[ $num ] = array(
						'run_id'   => (int) $row->run_id,
						'user_id'  => (int) $row->user_id,
						'order_id' => (int) $row->order_id,
					);
				}
			}
		}
		return $map;
	}

	/**
	 * How many of an order line's runs are actually finished vs. still live —
	 * the distinction `Nera_SAW_Run_Grants::order_line_stats()` never made
	 * (client finding #41): that method's own "completed" was really
	 * `grants.consumed`, a count of runs drawn from the balance at the
	 * moment they START, not finished — so a run still live at Stage 3
	 * already read "Runs completed". Finished is this row's own
	 * `status = 'finalized'` (set once, only by `finalize_scoring()`); live
	 * is `status = 'active'` — the same two states `abandon()`/normal
	 * completion ever leave a started run in, short of the admin-only
	 * `restore()` path, which refunds the grant and voids the run rather
	 * than leaving it in either bucket. The same `order_id` +
	 * `competition_id` + `tier_key` scoping as `ticket_numbers_for_order_
	 * tier()` above, for the same reason: `runs` has no `order_item_id` of
	 * its own to join on more precisely.
	 *
	 * @param int    $order_id       Order ID.
	 * @param int    $competition_id Competition product ID.
	 * @param string $tier_key       Tier key.
	 * @return array{in_progress: int, interrupted: int, completed: int}
	 */
	public static function run_counts_for_order_tier( $order_id, $competition_id, $tier_key ) {
		global $wpdb;
		$t      = Nera_SAW_Database::table( 'runs' );
		$counts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM(CASE WHEN status = 'active' AND end_reason <> 'errored' THEN 1 ELSE 0 END) AS in_progress,
					SUM(CASE WHEN status = 'active' AND end_reason = 'errored' THEN 1 ELSE 0 END) AS interrupted,
					SUM(CASE WHEN status = 'finalized' THEN 1 ELSE 0 END) AS completed
				FROM {$t} WHERE order_id = %d AND competition_id = %d AND tier_key = %s",
				(int) $order_id,
				(int) $competition_id,
				(string) $tier_key
			)
		);

		return array(
			'in_progress' => $counts ? (int) $counts->in_progress : 0,
			'interrupted' => $counts ? (int) $counts->interrupted : 0,
			'completed'   => $counts ? (int) $counts->completed : 0,
		);
	}


	/**
	 * Finalize runs whose last slot deadline has passed (abandoned). Cron-driven.
	 */
	/**
	 * @param bool $force_resume Settle under the resume policy whatever the setting
	 *                           says. Used when the policy is being switched: the
	 *                           backlog belongs to the policy that was in force when
	 *                           those runs were played, so it is settled under that
	 *                           one rather than retroactively re-judged.
	 */
	public static function finalize_stale( $force_resume = false ) {
		global $wpdb;
		$runs  = Nera_SAW_Database::table( 'runs' );
		$slots = Nera_SAW_Database::table( 'run_slots' );
		$now   = current_time( 'mysql' );

		/*
		 * Active runs whose own wall clock has passed.
		 *
		 * The previous form of this query asked for runs with no unanswered slot
		 * still within its deadline, and counted `deadline_at IS NULL` — a slot
		 * that was never served — as "within deadline". A player who stopped at
		 * question 5 left slots 6-10 unserved, so the run never qualified and the
		 * only runs it could ever close were those where every slot was served and
		 * none answered. See ADR 0020.
		 *
		 * `expires_at` is NULL only on runs that predate that column and have not
		 * been back-filled; those are skipped here rather than guessed at, and the
		 * migration screen exists to give them a value.
		 *
		 * `errored` runs are excluded. An errored run is still `status = active` by
		 * design — that is how the Report finds it and offers Restore — so without
		 * this clause the sweep would close it, mint its tickets, and remove the
		 * marker before any administrator saw it.
		 */
		$closes = ! $force_resume && ! Nera_SAW_Mode::allows_resume();

		$cutoff = self::ts( $now ) - Nera_SAW_Constants::LATENCY_GRACE_SECONDS;
		$args   = array( gmdate( 'Y-m-d H:i:s', $cutoff ) );

		/*
		 * Under "let the player continue" only runs past their come-back limit are
		 * selected, by the rule come_back_limit() applies: the first unanswered
		 * slot's deadline plus the resume window must also have passed. A run with
		 * no such deadline (no slot served, or none left unanswered) counts as past
		 * through IFNULL rather than a placeholder date, because the window has no
		 * upper bound and can put the cutoff before any placeholder. Selecting
		 * every run past expires_at would let runs still waiting fill the batch on
		 * every pass.
		 */
		$waiting = '';
		if ( ! $closes && ! $force_resume ) {
			$waiting = "AND IFNULL(
				 ( SELECT s.deadline_at FROM {$slots} s
				   WHERE s.run_id = {$runs}.id AND s.answered_at IS NULL
				   AND s.slot_no = ( SELECT MIN( s2.slot_no ) FROM {$slots} s2 WHERE s2.run_id = s.run_id AND s2.answered_at IS NULL ) ) < %s,
				 1
				 ) = 1";
			$args[] = gmdate( 'Y-m-d H:i:s', $cutoff - Nera_SAW_Mode::resume_window_seconds() );
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$runs}
				 WHERE status = 'active'
				 AND end_reason <> 'errored'
				 AND expires_at IS NOT NULL
				 AND expires_at < %s
				 {$waiting}
				 ORDER BY expires_at ASC
				 LIMIT 200",
				$args
			)
		);

		foreach ( (array) $ids as $rid ) {
			if ( $closes ) {
				// Resume is off: a run that went silent is an interruption, and
				// interruptions are an administrator's call, not an automatic
				// score of zero. Nothing is minted.
				$row = self::get_run( (int) $rid );
				if ( $row ) {
					self::close_interrupted( $row );
				}
				continue;
			}

			// Under "let the player continue" a run past its own clock waits for the
			// player until the come-back limit; past that it goes to an administrator
			// and nothing is minted.
			if ( ! $force_resume ) {
				$row = self::get_run( (int) $rid );
				if ( $row && self::past_come_back_limit( $row ) ) {
					self::mark_interruption_expired( $row );
				}
				continue;
			}

			// Settling the previous policy's runs: unanswered slots are timeouts and
			// the run ends as 'expired' (ADR 0010).
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$slots} SET answered_at = %s, is_correct = 0, outcome = 'timeout', spins_awarded = 0
					 WHERE run_id = %d AND answered_at IS NULL",
					$now,
					(int) $rid
				)
			);
			self::finalize( (int) $rid, 'expired' );
		}
	}

	/**
	 * Allocate minted LFW numbers to the slots that earned them, in play order.
	 * Each correct slot takes its spins_awarded next numbers; wrong/timeout slots
	 * take none. Deterministic and sums to the minted total (ADR 0003).
	 *
	 * @param int      $run_id  Run ID.
	 * @param string[] $numbers Minted ticket numbers (in mint order).
	 */
	private static function allocate_numbers_to_slots( $run_id, array $numbers ) {
		global $wpdb;
		$t      = Nera_SAW_Database::table( 'run_slots' );
		$slots  = $wpdb->get_results( $wpdb->prepare( "SELECT id, spins_awarded FROM {$t} WHERE run_id = %d AND spins_awarded > 0 ORDER BY slot_no ASC", (int) $run_id ) );
		$cursor = 0;
		$total  = count( $numbers );
		foreach ( (array) $slots as $slot ) {
			$take  = (int) $slot->spins_awarded;
			$chunk = array();
			for ( $i = 0; $i < $take && $cursor < $total; $i++, $cursor++ ) {
				$chunk[] = (string) $numbers[ $cursor ];
			}
			self::update_slot( (int) $slot->id, array( 'awarded_numbers' => wp_json_encode( $chunk ) ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Helpers / data access                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Tier multiplier for a run (from its snapshot).
	 *
	 * @param object $run Run row.
	 * @return int
	 */
	private static function tier_multiplier( $run ) {
		$config = json_decode( $run->config_snapshot, true );
		$tier   = is_array( $config ) ? Nera_SAW_Competition_Config::tier( $config, $run->tier_key ) : null;
		return $tier ? max( 1, (int) $tier['multiplier'] ) : 1;
	}

	/**
	 * Close the competition if capacity can no longer honour the lowest tier.
	 *
	 * @param object $run Run row.
	 */
	private static function maybe_close_competition( $run ) {
		$config = json_decode( $run->config_snapshot, true );
		if ( ! is_array( $config ) || empty( $config['tiers'] ) ) {
			return;
		}
		$lowest = PHP_INT_MAX;
		foreach ( $config['tiers'] as $tier ) {
			$max    = Nera_SAW_Competition_Config::max_possible_spins( $config, $tier['key'] );
			$lowest = min( $lowest, $max );
		}
		if ( PHP_INT_MAX !== $lowest ) {
			Nera_SAW_Spin_Pool::maybe_close( (int) $run->competition_id, (int) $lowest );
		}
	}

	/**
	 * Find the first Strikeawin competition line item: [item_id, product_id, variation_id].
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	private static function find_competition_item( $order ) {
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$pid = (int) $item->get_product_id();
			if ( Nera_SAW_Competition_Config::is_competition( $pid ) ) {
				return array( $item_id, $pid, (int) $item->get_variation_id() );
			}
		}
		return null;
	}

	/**
	 * MySQL datetime -> unix timestamp (site timezone aware).
	 *
	 * @param string $mysql Datetime.
	 * @return int
	 */
	private static function ts( $mysql ) {
		return (int) strtotime( $mysql );
	}

	/**
	 * "Run X of N" for one run — client finding #36 / `requirements.md`'s own
	 * "Run 1 of 3" line: N is how many runs THIS SAME purchase bought for
	 * this tier (`run_grants.qty`, summed across that order+competition+
	 * tier — ordinarily one grant row, but never assume it), and X is this
	 * run's own position in the order they were started (ascending `id`,
	 * the same FIFO order `Nera_SAW_Run_Grants::consume_fifo()` draws
	 * grants in) among every run this order+tier has ever started.
	 *
	 * Scoped to one order on purpose, not a lifetime total across every
	 * order this player ever placed on the tier — "Run 1 of 3" describes
	 * what THIS purchase bought, not a running career total; a second,
	 * later purchase starts its own "Run 1 of N" again.
	 *
	 * @param object $run Run row (reads order_id, competition_id, tier_key, id).
	 * @return array{index:int, total:int}
	 */
	public static function run_ordinal_for_order_tier( $run ) {
		global $wpdb;
		$grants_t = Nera_SAW_Database::table( 'run_grants' );
		$runs_t   = Nera_SAW_Database::table( 'runs' );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(qty),0) FROM {$grants_t} WHERE order_id = %d AND competition_id = %d AND tier_key = %s",
				(int) $run->order_id,
				(int) $run->competition_id,
				(string) $run->tier_key
			)
		);

		$index = 1 + (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$runs_t} WHERE order_id = %d AND competition_id = %d AND tier_key = %s AND id < %d",
				(int) $run->order_id,
				(int) $run->competition_id,
				(string) $run->tier_key,
				(int) $run->id
			)
		);

		// A run with no real granting order (order_id = 0 — test/seed data)
		// or a total that has somehow fallen behind the started count never
		// shows "Run 2 of 1"; the started count becomes the floor instead.
		$total = max( $total, $index );

		return array(
			'index' => $index,
			'total' => $total,
		);
	}

	/**
	 * Build the client-safe run state payload.
	 *
	 * @param object $run Run row.
	 * @return array
	 */
	private static function state( $run ) {
		$next    = self::next_unanswered_slot( (int) $run->id );
		$ordinal = self::run_ordinal_for_order_tier( $run );

		$out = array(
			'run_id'       => (int) $run->id,
			'status'       => $run->status,
			'run_index'    => $ordinal['index'],
			'run_total'    => $ordinal['total'],
			'total_slots'  => (int) self::count_slots( (int) $run->id ),
			'next_slot'    => $next ? (int) $next->slot_no : null,
			'spins_so_far' => (int) self::spins_so_far( (int) $run->id ),
			'spins_final'  => 'finalized' === $run->status ? (int) $run->spins_confirmed : null,
			'competition_id' => (int) $run->competition_id,
			'tier_key'     => (string) $run->tier_key,
			'order_id'     => (int) $run->order_id,
		);

		/*
		 * A look at the NEXT slot's stage, without serving it. This is what lets the
		 * client show the stage-break screen BEFORE the next question's clock starts
		 * rather than after — serve_slot() stamps served_at/deadline_at on first
		 * fetch, so fetching early to decide whether to show a break would burn the
		 * player's answering time behind that screen. Reading level_key off the
		 * already-drawn run_slots row costs nothing and starts nothing.
		 */
		if ( $next ) {
			$config = json_decode( $run->config_snapshot, true );
			if ( is_array( $config ) ) {
				$stage      = self::stage_of( (int) $run->id, $config, (int) $next->slot_no );
				$level_def  = Nera_SAW_Constants::level( $next->level_key );

				$out['next_stage'] = array(
					'is_first_of_stage' => (bool) $stage['is_first_of_stage'],
					'stage_no'          => (int) $stage['stage_no'],
					'stage_count'       => (int) $stage['stage_count'],
					'quiz_method'       => isset( $config['quiz_method'] ) ? (string) $config['quiz_method'] : Nera_SAW_Mode::QUIZ_RANDOM,
					'level_label'       => $level_def ? (string) $level_def['label'] : '',
					// The break screen's own colour, not the slot's — it is shown
					// BEFORE that slot is fetched (see the note above this block), so
					// slot.level_text_color on the client still holds the previous
					// stage's colour at that moment.
					'level_text_color'  => Nera_SAW_Constants::contrast_safe_text( Nera_SAW_Competition_Spec::ramp_color_for_level( $config, $next->level_key ) ),
					'reward_label'      => Nera_SAW_Competition_Config::reward_label( $config, $next->level_key ),
					'stage_label'       => Nera_SAW_Competition_Config::stage_label(
						$config,
						$next->level_key,
						$stage['stage_no'],
						$stage['stage_count'],
						$level_def ? (string) $level_def['label'] : ''
					),
				);
			}
		}

		return $out;
	}

	/**
	 * Fetch + ownership check.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $user_id User ID.
	 * @return object|WP_Error
	 */
	private static function owned_run( $run_id, $user_id ) {
		$run = self::get( $run_id );
		if ( ! $run ) {
			return new WP_Error( 'saw_no_run', __( 'Run not found.', 'nera-strikeawin' ) );
		}
		if ( (int) $run->user_id !== (int) $user_id ) {
			return new WP_Error( 'saw_forbidden', __( 'Not your run.', 'nera-strikeawin' ), array( 'status' => 403 ) );
		}
		return $run;
	}

	/**
	 * Get a run row.
	 *
	 * @param int $run_id Run ID.
	 * @return object|null
	 */
	public static function get( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $run_id ) );
	}

	/**
	 * Existing run for an order+competition.
	 *
	 * @param int $order_id       Order ID.
	 * @param int $competition_id Product ID.
	 * @return object|null
	 */
	private static function get_by_order_competition( $order_id, $competition_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE order_id = %d AND competition_id = %d ORDER BY id DESC LIMIT 1",
				(int) $order_id,
				(int) $competition_id
			)
		);
	}

	/**
	 * Insert a run row.
	 *
	 * @param array $data Data.
	 * @return int
	 */
	private static function insert_run( array $data ) {
		global $wpdb;
		$t   = Nera_SAW_Database::table( 'runs' );
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$t,
			array(
				'user_id'            => (int) $data['user_id'],
				'competition_id'     => (int) $data['competition_id'],
				'order_id'           => (int) $data['order_id'],
				'variation_id'       => (int) $data['variation_id'],
				'tier_key'           => (string) $data['tier_key'],
				'language'           => (string) $data['language'],
				'config_snapshot'    => (string) $data['config_snapshot'],
				'status'             => (string) $data['status'],
				'max_possible_spins' => (int) $data['max_possible_spins'],
				'created_at'         => $now,
				'started_at'         => $now,
			),
			array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a run row.
	 *
	 * @param int   $run_id Run ID.
	 * @param array $data   Fields.
	 */
	private static function update_run( $run_id, array $data ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );
		$wpdb->update( $t, $data, array( 'id' => (int) $run_id ) );
	}

	/**
	 * Insert a run slot.
	 *
	 * @param int   $run_id Run ID.
	 * @param array $slot   Slot spec.
	 */
	private static function insert_slot( $run_id, array $slot ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		return (bool) $wpdb->insert(
			$t,
			array(
				'run_id'      => (int) $run_id,
				'slot_no'     => (int) $slot['slot_no'],
				'level_key'   => (string) $slot['level_key'],
				'question_id' => (int) $slot['question_id'],
				'reward_base' => (int) $slot['reward_base'],
				'was_seen'    => empty( $slot['was_seen'] ) ? 0 : 1,
			),
			array( '%d', '%d', '%s', '%d', '%d', '%d' )
		);
	}

	/* =====================================================================
	 * The run clock (ADR 0020)
	 *
	 * Three pieces, and each exists because the other two cannot do its job:
	 *
	 *  - `runs.expires_at` is the wall clock for the whole run. It is the only
	 *    thing the sweep can key on, because a run that was abandoned early has
	 *    no served slots left to prove it is over.
	 *  - Each slot's `deadline_at` is chained forward from the moment the
	 *    previous slot ended, so the clock runs while nobody is looking.
	 *  - catch_up() settles whatever lapsed before anything is served or scored,
	 *    which is what makes a reconnect land on the live question.
	 * ================================================================== */

	/**
	 * Per-question timer for a run.
	 *
	 * The timer is one site-wide setting, so the config is not consulted: a
	 * `timer_seconds` left in an older competition config or run snapshot is
	 * ignored. The parameter stays so every caller keeps passing the config
	 * it already has.
	 *
	 * @param array $config Config snapshot (unused).
	 * @return int Seconds.
	 */
	private static function timer_for( array $config ) {
		unset( $config );
		return Nera_SAW_Constants::timer_seconds();
	}

	/**
	 * How long a run of this shape may take, end to end.
	 *
	 * One timer per question plus a single grace allowance. Deliberately an upper
	 * bound rather than a tight fit: it decides when a silent run is swept, and
	 * sweeping a run a player is still in would take tickets off them.
	 *
	 * @param array $config     Config snapshot.
	 * @param int   $slot_count Number of slots.
	 * @return int Seconds.
	 */
	public static function run_window_seconds( array $config, $slot_count ) {
		$slot_count = max( 1, (int) $slot_count );

		// Whole seconds. The latency grace is a float, and PHP 8.1 deprecates
		// handing a fractional float to anything expecting an int — which every
		// caller here does, via gmdate(). Round up so the grace is never lost.
		return (int) ceil( ( $slot_count * self::timer_for( $config ) ) + Nera_SAW_Constants::LATENCY_GRACE_SECONDS );
	}

	/**
	 * Stamp the run's wall clock.
	 *
	 * Only the run-level clock. A question's own clock starts when it is stamped:
	 * slot 1 at Start, each later slot at the previous answer plus the answer
	 * reveal's hold, so the reveal is never paid for out of the question's timer
	 * (ADR 0030, ADR 0041).
	 *
	 * @param int   $run_id     Run ID.
	 * @param int   $slot_count Number of slots drawn.
	 * @param array $config     Config snapshot.
	 */
	private static function start_clock( $run_id, $slot_count, array $config ) {
		$now = current_time( 'mysql' );

		$fields = array(
			'expires_at' => gmdate( 'Y-m-d H:i:s', self::ts( $now ) + self::run_window_seconds( $config, $slot_count ) ),
		);

		// insert_run() already stamps started_at. Only fill it if it is somehow
		// absent — a redraw restarts the *clock*, but the run still began when it
		// began, and the Report reads started_at as "played at".
		$existing = self::get_run( (int) $run_id );
		if ( $existing && empty( $existing->started_at ) ) {
			$fields['started_at'] = $now;
		}

		self::update_run( (int) $run_id, $fields );
	}

	/* ====================================================================
	 * Interrupted runs: the question deadline is the only clock (ADR 0042)
	 *
	 * Nothing tells the server a player is still there, and nothing is frozen.
	 * A player who comes back (Start on the active run, /resume, or a late
	 * /answer) to a live question whose deadline has passed finds it scored as a
	 * timeout, the question sent ahead swapped and the next one on a full timer.
	 * ================================================================== */

	/**
	 * The latest moment a player may come back to a run, plus the latency grace.
	 *
	 * Under "let the player continue": the later of the run's own clock and the
	 * lapsed live question's deadline plus the resume window. Under "close the
	 * run": the run's own clock alone, so a dropout shorter than that is played
	 * through like any other return.
	 *
	 * @param object $run Run row.
	 * @return float|null Unix time, or null when the run has no clock at all.
	 */
	private static function come_back_limit( $run ) {
		$limit = $run->expires_at ? self::ts( $run->expires_at ) : 0;
		if ( Nera_SAW_Mode::allows_resume() ) {
			$first = self::next_unanswered_slot( (int) $run->id );
			if ( $first && $first->deadline_at ) {
				$limit = max( $limit, self::ts( $first->deadline_at ) + Nera_SAW_Mode::resume_window_seconds() );
			}
		}
		return $limit ? $limit + Nera_SAW_Constants::LATENCY_GRACE_SECONDS : null;
	}

	/**
	 * Has the player stayed away past the come-back limit?
	 *
	 * @param object $run Run row.
	 * @return bool
	 */
	public static function past_come_back_limit( $run ) {
		if ( ! $run || 'active' !== $run->status || 'errored' === (string) $run->end_reason ) {
			return false;
		}
		$limit = self::come_back_limit( $run );
		return null !== $limit && self::ts( current_time( 'mysql' ) ) > $limit;
	}

	/**
	 * Close a run past its come-back limit for an administrator, logged in the
	 * words of the policy in force.
	 *
	 * @param object $run Run row.
	 * @return object The run, refreshed.
	 */
	private static function close_past_limit( $run ) {
		return Nera_SAW_Mode::allows_resume() ? self::mark_interruption_expired( $run ) : self::close_interrupted( $run );
	}

	/**
	 * Close a run whose player did not come back in time, for an administrator.
	 *
	 * Same end state as the "close the run" policy: `errored`, nothing minted, and
	 * Restore refunds the run.
	 *
	 * @param object $run Run row.
	 * @return object The run, refreshed.
	 */
	private static function mark_interruption_expired( $run ) {
		$run_id = (int) $run->id;

		self::update_run(
			$run_id,
			array(
				'end_reason' => 'errored',
				'errored_by' => 'server',
			)
		);

		if ( class_exists( 'Nera_SAW_Log' ) ) {
			Nera_SAW_Log::error(
				'run_interrupted',
				sprintf(
					/* translators: %d: minutes the player had to come back */
					__( 'The player did not come back within %d minutes of the question that ran out, so the run was closed for review.', 'nera-strikeawin' ),
					(int) round( Nera_SAW_Mode::resume_window_seconds() / MINUTE_IN_SECONDS )
				),
				array(
					'run_id'         => $run_id,
					'competition_id' => (int) $run->competition_id,
					'tier_key'       => (string) $run->tier_key,
					'user_id'        => (int) $run->user_id,
				)
			);
		}

		$fresh = self::get_run( $run_id );
		return $fresh ? $fresh : $run;
	}

	/**
	 * Where a player stands with a competition's run: the one answer every screen asks.
	 *
	 *   none   no run in progress.
	 *   live   a run is in progress (possibly in another tab).
	 *   closed the newest run was closed after an interruption and waits for an
	 *          administrator (it is not a run in progress: others may be played).
	 *
	 * Settles first: a run past its limit is closed right here, so the answer never
	 * depends on the cron having fired.
	 *
	 * @param int $user_id        User ID.
	 * @param int $competition_id Competition ID.
	 * @return array{state: string, run: object|null, until: int}
	 */
	public static function live_state( $user_id, $competition_id ) {
		$none = array( 'state' => 'none', 'run' => null, 'until' => 0 );
		if ( (int) $user_id < 1 || (int) $competition_id < 1 ) {
			return $none;
		}

		$active = self::active_run( (int) $competition_id, (int) $user_id );
		if ( $active && self::past_come_back_limit( $active ) ) {
			self::close_past_limit( $active );
			$active = null;
		}
		if ( $active && 'active' === $active->status && 'errored' !== (string) $active->end_reason ) {
			return array( 'state' => 'live', 'run' => $active, 'until' => 0 );
		}

		global $wpdb;
		$t      = Nera_SAW_Database::table( 'runs' );
		$closed = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE user_id = %d AND competition_id = %d AND status = 'active' AND end_reason = 'errored' ORDER BY id DESC LIMIT 1",
				(int) $user_id,
				(int) $competition_id
			)
		);

		// Only news while it is the player's latest run here: once they have played or ended
		// another, the old closed run is not what they need to be told about.
		if ( $closed ) {
			$later = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND competition_id = %d AND id > %d", (int) $user_id, (int) $competition_id, (int) $closed->id )
			);
			if ( $later > 0 ) {
				return $none;
			}
		}

		return $closed ? array( 'state' => 'closed', 'run' => $closed, 'until' => 0 ) : $none;
	}

	/**
	 * Does this state forbid starting another run?
	 *
	 * @param array $live Result of live_state().
	 * @return bool
	 */
	public static function blocks_new_run( array $live ) {
		return 'live' === $live['state'];
	}

	/**
	 * live_state() for every competition the player has a run in, keyed by competition ID.
	 *
	 * @param int $user_id User ID.
	 * @return array<int, array>
	 */
	public static function live_states_for_user( $user_id ) {
		if ( (int) $user_id < 1 ) {
			return array();
		}

		global $wpdb;
		$t   = Nera_SAW_Database::table( 'runs' );
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT DISTINCT competition_id FROM {$t} WHERE user_id = %d AND status = 'active'", (int) $user_id )
		);

		$out = array();
		foreach ( (array) $ids as $cid ) {
			$live = self::live_state( (int) $user_id, (int) $cid );
			if ( 'none' !== $live['state'] ) {
				$out[ (int) $cid ] = $live;
			}
		}

		return $out;
	}

	/**
	 * Pick a run back up: what lapsed while the player was away is settled
	 * (catch_up()), and the reply carries the live question and its seconds left.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $user_id Acting user.
	 * @return array|WP_Error Run state.
	 */
	public static function resume( $run_id, $user_id ) {
		$run = self::owned_run( $run_id, $user_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}

		if ( 'active' !== $run->status ) {
			return self::state( $run ) + array( 'answered' => self::answered_slots( (int) $run->id ) );
		}

		if ( 'errored' === (string) $run->end_reason || self::past_come_back_limit( $run ) ) {
			if ( 'errored' !== (string) $run->end_reason ) {
				self::close_past_limit( $run );
			}
			return new WP_Error(
				'saw_interrupted',
				__( 'This run was closed after it was interrupted. Please contact support and we will restore it.', 'nera-strikeawin' ),
				array( 'status' => 409 )
			);
		}

		// Included every time, not only for a fresh Start: a client that reached
		// Resume via a full page reload (not just a tab switch) has no in-memory
		// copy of the run's content left to fall back on.
		$fresh_run = self::catch_up( $run );
		if ( is_wp_error( $fresh_run ) ) {
			return $fresh_run;
		}
		if ( 'errored' === (string) $fresh_run->end_reason ) {
			return new WP_Error(
				'saw_interrupted',
				__( 'This run was closed after it was interrupted. Please contact support and we will restore it.', 'nera-strikeawin' ),
				array( 'status' => 409 )
			);
		}
		$fresh_config = json_decode( (string) $fresh_run->config_snapshot, true );
		$clock        = self::live_clock( $fresh_run, is_array( $fresh_config ) ? $fresh_config : array() );
		$fresh_run    = self::get_run( (int) $run_id );
		$state        = self::state( $fresh_run ) + $clock;
		$state['timer_seconds'] = self::timer_for( is_array( $fresh_config ) ? $fresh_config : array() );
		$state['slots']         = self::bulk_slots_payload( $fresh_run );
		return $state;
	}

	/**
	 * The player is back on a live question whose deadline has passed, with no
	 * answer recorded.
	 *
	 * The first return in a run (resume_count 0) is a recovery, when the bank has an
	 * unseen question left for the lapsed slot: nothing is scored,
	 * the lapsed question and the one sent ahead are swapped for unseen questions of
	 * the same level and reward, and the lapsed slot starts again on a full timer. A
	 * later return scores the lapsed question as a timeout, swaps the question sent
	 * ahead (its text was in the browser while the player was away) and arms it on a
	 * full timer. A late answer never recovers: the player was there.
	 *
	 * A return is claimed on the run row (resume_count moves from the value read to
	 * the next), so of parallel returns one writes and the others find the count
	 * moved and write nothing. The lapsed slot is also guarded on its deadline, which
	 * a late answer racing a recovery relies on. A write that fails rolls the whole
	 * return back and reports `failed`, so the caller answers with an error instead
	 * of the old questions.
	 *
	 * @param object $run    Run row.
	 * @param int    $arm_ts When the next question's clock starts.
	 * @param bool   $count  Whether this return counts on resume_count (a late
	 *                       answer does not: the player never left).
	 * @param array  $scored Extra fields for the lapsed slot's row.
	 * @return array{claimed: bool, failed: bool, next: object|null, swapped: bool}
	 */
	private static function return_to_lapsed( $run, $arm_ts, $count = true, array $scored = array() ) {
		global $wpdb;
		$runs   = Nera_SAW_Database::table( 'runs' );
		$slots  = Nera_SAW_Database::table( 'run_slots' );
		$out    = array( 'claimed' => false, 'failed' => false, 'next' => null, 'swapped' => false );
		$now_ts = self::ts( current_time( 'mysql' ) );
		$config = json_decode( (string) $run->config_snapshot, true );
		$config = is_array( $config ) ? $config : array();
		$lang   = isset( $config['language'] ) ? (string) $config['language'] : (string) $run->language;

		$open = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$slots} WHERE run_id = %d AND answered_at IS NULL ORDER BY slot_no ASC LIMIT 2",
				(int) $run->id
			)
		);
		if ( ! $open ) {
			return $out;
		}
		$lapsed = $open[0];
		$ahead  = isset( $open[1] ) ? $open[1] : null;

		// Read after the caller decided: a parallel return may have re-armed the slot since.
		if ( ! $lapsed->deadline_at || self::ts( $lapsed->deadline_at ) + Nera_SAW_Constants::LATENCY_GRACE_SECONDS >= $now_ts ) {
			return $out;
		}
		$resumes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT resume_count FROM {$runs} WHERE id = %d", (int) $run->id ) );
		$recover = $count && 0 === $resumes;

		// Drawn before the claim, so the transaction holds its row locks only for the
		// writes. A request that loses the claim drew for nothing and writes nothing.
		$exclude   = self::resume_exclude_ids( $run );
		$live_pick = $recover ? Nera_SAW_Question_Bank::draw_replacement( (string) $lapsed->level_key, (int) $run->competition_id, (int) $run->user_id, $exclude, $lang ) : null;
		if ( $live_pick ) {
			$exclude[] = (int) $live_pick['question_id'];
		} else {
			// No unseen question left to recover with: re-arming the lapsed one would
			// give its text, already read while away, a full timer. It is scored as a
			// later lapse is, and the recovery is used up.
			$recover = false;
		}
		$pick = $ahead ? Nera_SAW_Question_Bank::draw_replacement( (string) $ahead->level_key, (int) $run->competition_id, (int) $run->user_id, $exclude, $lang ) : null;

		$ended_ts = min( self::ts( $lapsed->deadline_at ), $now_ts );
		$guard    = array(
			'answered_at' => null,
			'deadline_at' => $lapsed->deadline_at,
		);
		$wpdb->query( 'START TRANSACTION' );
		$ok     = true;
		$failed = false;
		if ( $count && ( $recover || $ahead ) ) {
			$claim  = $wpdb->query( $wpdb->prepare( "UPDATE {$runs} SET resume_count = resume_count + 1 WHERE id = %d AND resume_count = %d", (int) $run->id, $resumes ) );
			$failed = false === $claim;
			$ok     = 1 === (int) $claim;
		}
		if ( $ok ) {
			if ( $recover ) {
				$claimed = self::update_slot(
					(int) $lapsed->id,
					array(
						'served_at'         => null,
						'deadline_at'       => null,
						'question_id'       => (int) $live_pick['question_id'],
						'question_snapshot' => null,
						'was_seen'          => (int) $live_pick['was_seen'],
					),
					$guard
				);
			} else {
				$claimed = self::update_slot(
					(int) $lapsed->id,
					array_merge(
						array(
							'answered_at'   => gmdate( 'Y-m-d H:i:s', $ended_ts ),
							'is_correct'    => 0,
							'outcome'       => 'timeout',
							'spins_awarded' => 0,
						),
						$scored
					),
					$guard
				);
			}
			$failed = false === $claimed;
			$ok     = 1 === (int) $claimed;
		}
		if ( $ok && $pick ) {
			$swap = self::update_slot(
				(int) $ahead->id,
				array(
					'question_id'       => (int) $pick['question_id'],
					'question_snapshot' => null,
					'was_seen'          => (int) $pick['was_seen'],
					'served_at'         => null,
					'deadline_at'       => null,
				),
				array( 'answered_at' => null )
			);
			$failed = false === $swap;
			$ok     = ! $failed;
			// Nothing matched: the question ahead stays as it was, logged as not swapped.
			if ( 0 === $swap ) {
				$pick = null;
			}
		}
		$db_error = (string) $wpdb->last_error;
		$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
		if ( ! $ok ) {
			if ( $failed ) {
				$out['failed'] = true;
				Nera_SAW_Log::error(
					'resume_failed',
					sprintf( 'Returning to the lapsed question %d failed: %s', (int) $lapsed->slot_no, $db_error ),
					array(
						'run_id'         => (int) $run->id,
						'competition_id' => (int) $run->competition_id,
						'tier_key'       => (string) $run->tier_key,
						'user_id'        => (int) $run->user_id,
						'slot_no'        => (int) $lapsed->slot_no,
					)
				);
			}
			return $out;
		}

		$out['claimed'] = true;
		if ( ! $recover && ! $ahead ) {
			return $out;
		}

		// The recovered slot is the live one again; otherwise the question ahead is next.
		$next = self::get_slot( (int) $run->id, (int) ( $recover ? $lapsed->slot_no : $ahead->slot_no ) );
		if ( $next && ! $next->answered_at ) {
			self::stamp_slot( $run, $next, $config, $arm_ts );
			$out['next'] = $next;
		}
		$out['swapped'] = (bool) $pick || (bool) $live_pick;

		$swaps  = array();
		$failed = array();
		if ( $recover ) {
			$swaps[] = array(
				'slot_no' => (int) $lapsed->slot_no,
				'old'     => (int) $lapsed->question_id,
				'new'     => (int) $live_pick['question_id'],
			);
		}
		if ( $ahead ) {
			if ( $pick ) {
				$swaps[] = array(
					'slot_no' => (int) $ahead->slot_no,
					'old'     => (int) $ahead->question_id,
					'new'     => (int) $pick['question_id'],
				);
			} else {
				$failed[] = (int) $ahead->slot_no;
			}
		}
		if ( $swaps ) {
			// The old questions' text reached the browser.
			Nera_SAW_Question_Bank::mark_seen( (int) $run->user_id, wp_list_pluck( $swaps, 'old' ) );
		}

		if ( class_exists( 'Nera_SAW_Log' ) ) {
			Nera_SAW_Log::add(
				'run_resume',
				array(
					'run_id'         => (int) $run->id,
					'competition_id' => (int) $run->competition_id,
					'tier_key'       => (string) $run->tier_key,
					'user_id'        => (int) $run->user_id,
					'slot_no'        => (int) $lapsed->slot_no,
					'message'        => $recover
						? sprintf( 'Lapsed question %d recovered on a full timer, %d question(s) swapped', (int) $lapsed->slot_no, count( $swaps ) )
						: sprintf( 'Lapsed question %d scored as timed out, %d question swapped', (int) $lapsed->slot_no, count( $swaps ) ),
					'context'        => array(
						'trigger'          => $count ? 'return' : 'late_answer',
						'recovered'        => $recover,
						'lapsed_slot'      => (int) $lapsed->slot_no,
						'restored_seconds' => 0,
						'swapped'          => count( $swaps ),
						'swaps'            => $swaps,
						'swap_failed'      => $failed,
					),
				)
			);
		}

		return $out;
	}

	/**
	 * Questions a resume must not draw: every question in the run, and every one
	 * an earlier resume of it swapped out (the player has read those).
	 *
	 * @param object $run Run row.
	 * @return int[]
	 */
	private static function resume_exclude_ids( $run ) {
		global $wpdb;
		$t   = Nera_SAW_Database::table( 'run_slots' );
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT question_id FROM {$t} WHERE run_id = %d", (int) $run->id ) ) );
		if ( class_exists( 'Nera_SAW_Log' ) ) {
			foreach ( Nera_SAW_Log::for_run( (int) $run->id ) as $row ) {
				if ( 'run_resume' !== (string) $row->event ) {
					continue;
				}
				$ctx = json_decode( (string) $row->context, true );
				foreach ( (array) ( is_array( $ctx ) && isset( $ctx['swaps'] ) ? $ctx['swaps'] : array() ) as $swap ) {
					if ( isset( $swap['old'] ) ) {
						$ids[] = (int) $swap['old'];
					}
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Refuse to serve or score a run that was closed after an interruption.
	 *
	 * @param object $run Run row.
	 * @return WP_Error|null
	 */
	private static function guard_errored( $run ) {
		if ( 'errored' === (string) $run->end_reason ) {
			return new WP_Error(
				'saw_interrupted',
				__( 'This run was closed after it was interrupted. Please contact support and we will restore it.', 'nera-strikeawin' ),
				array( 'status' => 409 )
			);
		}
		return null;
	}

	/**
	 * Push the run's wall clock out when a question is served.
	 *
	 * Deadlines are stamped at serve time, so the run-level `expires_at` can no
	 * longer be fixed at the start: the answer reveal and the stage-break screen sit
	 * between questions and are not on any question's timer. It rolls forward from
	 * each serve to that question's deadline, plus a timer for every question still
	 * to come, plus the between-question slack.
	 *
	 * @param object $run    Run row.
	 * @param object $slot   The slot just served (deadline_at set).
	 * @param array  $config Config snapshot.
	 */
	private static function roll_expiry( $run, $slot, array $config ) {
		global $wpdb;
		$t     = Nera_SAW_Database::table( 'run_slots' );
		$after = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE run_id = %d AND slot_no > %d", (int) $run->id, (int) $slot->slot_no )
		);

		$expires = self::ts( $slot->deadline_at )
			+ ( $after * self::timer_for( $config ) )
			+ (int) ceil( Nera_SAW_Constants::LATENCY_GRACE_SECONDS )
			+ ( ( $after + 1 ) * Nera_SAW_Constants::BETWEEN_QUESTIONS_SLACK_SECONDS );

		self::update_run(
			(int) $run->id,
			array(
				'expires_at' => gmdate( 'Y-m-d H:i:s', $expires ),
			)
		);
	}

	/**
	 * Settle what lapsed while nobody was watching.
	 *
	 * Under either policy: a run past the come-back limit goes to an
	 * administrator; a live question past its deadline goes through
	 * return_to_lapsed(); a live question inside its deadline is left as it is.
	 * A deliberate leave does not come through here: abandon() handles it.
	 *
	 * @param object $run Run row.
	 * @return object|WP_Error The run, refreshed (its status may have changed), or
	 *                         an error when the return's writes failed.
	 */
	private static function catch_up( $run ) {
		if ( ! $run || 'active' !== $run->status || 'errored' === (string) $run->end_reason ) {
			return $run;
		}

		$first = self::next_unanswered_slot( (int) $run->id );
		if ( ! $first ) {
			return $run;
		}

		$now_ts = self::ts( current_time( 'mysql' ) );
		$grace  = Nera_SAW_Constants::LATENCY_GRACE_SECONDS;
		$lapsed = $first->deadline_at && ( self::ts( $first->deadline_at ) + $grace ) < $now_ts;

		if ( self::past_come_back_limit( $run ) ) {
			return self::close_past_limit( $run );
		}
		if ( ! $lapsed ) {
			return $run; // The live question, still inside its deadline.
		}

		// Report tells the two apart (ADR 0010): the run's own clock ran out, or the player left with time left.
		$run_over = $run->expires_at && ( self::ts( $run->expires_at ) + $grace ) < $now_ts;

		$back = self::return_to_lapsed( $run, $now_ts );
		if ( $back['failed'] ) {
			return self::resume_failed_error();
		}

		// The lapsed question was the last one: the run is finished (ADR 0010).
		if ( $back['claimed'] && ! $back['next'] && ! self::next_unanswered_slot( (int) $run->id ) ) {
			self::finalize( (int) $run->id, $run_over ? 'expired' : 'abandoned' );
		}

		$fresh = self::get_run( (int) $run->id );
		return $fresh ? $fresh : $run;
	}

	/**
	 * Settle the runs left over from the previous resume policy.
	 *
	 * Called when an administrator switches to "close the run". Everything already
	 * stuck was played while the old policy was in force, so it is finished under
	 * the old policy — the tickets those players earned are issued and the runs are
	 * closed properly — rather than being reclassified as somebody's problem after
	 * the fact.
	 *
	 * Capped, because minting is heavy: it creates every earned ticket, confirms it
	 * and emails the player (ADR 0011). A few thousand runs inside one settings save
	 * would time out, so the cap stops and the caller says what is left.
	 *
	 * @param int $limit Maximum runs to back-fill in this pass.
	 * @return array { settled: int, remaining: int }
	 */
	public static function settle_legacy_runs( $limit = 500 ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'runs' );

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$t}
				 WHERE status = 'active' AND end_reason <> 'errored' AND expires_at IS NULL
				 ORDER BY id ASC LIMIT %d",
				max( 1, (int) $limit )
			)
		);

		$settled = 0;
		foreach ( (array) $ids as $id ) {
			if ( self::backfill_expires_at( (int) $id ) ) {
				$settled++;
			}
		}

		// Sweep them now, under the policy they were played under. The sweep is
		// itself capped per pass, so loop until it stops finding work.
		$guard = 0;
		do {
			// current_time( 'mysql' ), not UTC_TIMESTAMP(): expires_at is written in
			// the site's own time (start_clock()), so comparing it against MySQL's
			// UTC would be off by the site's offset.
			$before = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$t} WHERE status = 'active' AND end_reason <> 'errored' AND expires_at IS NOT NULL AND expires_at < %s",
					current_time( 'mysql' )
				)
			);
			if ( $before < 1 ) {
				break;
			}
			self::finalize_stale( true );
			$guard++;
		} while ( $guard < 20 );

		$remaining = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'active' AND end_reason <> 'errored' AND expires_at IS NULL" );

		return array(
			'settled'   => $settled,
			'remaining' => $remaining,
		);
	}

	/**
	 * End a run that was interrupted, and leave it for an administrator.
	 *
	 * Marked `errored` rather than `expired` on purpose. `errored` is the existing
	 * "stuck, a human should look" state (ADR 0013) and it deliberately does NOT
	 * finalize — so nothing is minted, the Report surfaces it, and Restore refunds
	 * the run to the player. Under this policy that is the fair outcome: the player
	 * did not get the run they paid for, so they get the run back rather than a
	 * partial score.
	 *
	 * @param object $run Run row.
	 * @return object The run, refreshed.
	 */
	private static function close_interrupted( $run ) {
		$run_id = (int) $run->id;

		if ( 'active' !== $run->status || 'errored' === (string) $run->end_reason ) {
			return $run;
		}

		self::update_run(
			$run_id,
			array(
				'end_reason' => 'errored',
				'errored_by' => 'server',
			)
		);

		if ( class_exists( 'Nera_SAW_Log' ) ) {
			Nera_SAW_Log::error(
				'run_interrupted',
				__( 'The run was interrupted — the connection was lost or the browser was closed mid-quiz. Resume is switched off, so the run was closed for review.', 'nera-strikeawin' ),
				array(
					'run_id'  => $run_id,
					'user_id' => (int) $run->user_id,
				)
			);
		}

		$fresh = self::get_run( $run_id );
		return $fresh ? $fresh : $run;
	}

	/**
	 * Give a pre-`expires_at` run a wall clock, derived from what it holds.
	 *
	 * Used by the migration screen, never automatically: these runs were left
	 * `active` by a sweep that has never run, so back-filling them is what makes
	 * the first sweep close them — and closing them mints the tickets their
	 * players earned. That is correct, and it is not something to do to a live
	 * site without looking first.
	 *
	 * @param object $run Run row (expires_at NULL).
	 * @return string|null The computed datetime, or null if it cannot be derived.
	 */
	public static function derive_expires_at( $run ) {
		if ( ! $run ) {
			return null;
		}

		$config = json_decode( $run->config_snapshot, true );
		$config = is_array( $config ) ? $config : array();
		$count  = (int) self::count_slots( (int) $run->id );
		if ( $count < 1 ) {
			$count = 1;
		}

		// started_at is the honest origin. Runs that never started fall back to
		// created_at, which is never later, so the window can only be generous.
		$origin = $run->started_at ? $run->started_at : $run->created_at;
		if ( ! $origin ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', self::ts( $origin ) + self::run_window_seconds( $config, $count ) );
	}

	/**
	 * Persist a derived wall clock onto one run.
	 *
	 * @param int $run_id Run ID.
	 * @return bool Whether a value was written.
	 */
	public static function backfill_expires_at( $run_id ) {
		$run = self::get_run( (int) $run_id );
		if ( ! $run || $run->expires_at ) {
			return false;
		}
		$value = self::derive_expires_at( $run );
		if ( ! $value ) {
			return false;
		}
		self::update_run( (int) $run_id, array( 'expires_at' => $value ) );
		return true;
	}

	/**
	 * Update a slot row.
	 *
	 * @param int   $slot_id Slot row ID.
	 * @param array $data    Fields.
	 * @param array $where   Extra conditions (a null value matches IS NULL).
	 * @return int|false Rows changed, false on a database error.
	 */
	private static function update_slot( $slot_id, array $data, array $where = array() ) {
		global $wpdb;
		$t       = Nera_SAW_Database::table( 'run_slots' );
		$changed = $wpdb->update( $t, $data, array( 'id' => (int) $slot_id ) + $where );
		return false === $changed ? false : (int) $changed;
	}

	/**
	 * Get a slot by run + slot number.
	 *
	 * @param int $run_id  Run ID.
	 * @param int $slot_no Slot number.
	 * @return object|null
	 */
	private static function get_slot( $run_id, $slot_no ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE run_id = %d AND slot_no = %d", (int) $run_id, (int) $slot_no )
		);
	}

	/**
	 * The next unanswered slot (lowest slot_no).
	 *
	 * @param int $run_id Run ID.
	 * @return object|null
	 */
	private static function next_unanswered_slot( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE run_id = %d AND answered_at IS NULL ORDER BY slot_no ASC LIMIT 1", (int) $run_id )
		);
	}

	/**
	 * Count slots in a run.
	 *
	 * @param int $run_id Run ID.
	 * @return int
	 */
	private static function count_slots( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE run_id = %d", (int) $run_id ) );
	}

	/**
	 * Count correct answers.
	 *
	 * @param int $run_id Run ID.
	 * @return int
	 */
	private static function count_correct( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE run_id = %d AND is_correct = 1", (int) $run_id ) );
	}

	/**
	 * Spins earned so far in a run.
	 *
	 * @param int $run_id Run ID.
	 * @return int
	 */
	private static function spins_so_far( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'run_slots' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(spins_awarded),0) FROM {$t} WHERE run_id = %d", (int) $run_id ) );
	}

	/**
	 * The reservation linked to a run.
	 *
	 * @param int $run_id Run ID.
	 * @return object|null
	 */
	private static function reservation_for_run( $run_id ) {
		global $wpdb;
		$t = Nera_SAW_Database::table( 'reservations' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE run_id = %d ORDER BY id DESC LIMIT 1", (int) $run_id ) );
	}
}
