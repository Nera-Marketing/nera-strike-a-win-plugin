<?php
/**
 * Award earned LFW tickets at run finalize (replaces the Spin-to-Win wheel grant).
 *
 * The quiz-earned COUNT (not the order quantity) of ticket numbers is picked at
 * random from the competition's remaining LFW pool, written to the order line
 * item using the same meta contract nera-lottery-async's prepick uses
 * (`_lty_lottery_tickets` / `lty_lottery_tickets` + `_lty_hold_tickets`), then the
 * async bulk generator mints them — which also attaches the numbers to the order
 * item. Section 9: tickets are minted only here (earned), never on purchase.
 *
 * This replicates prepick for an arbitrary count using LFW public methods +
 * documented meta. Concurrency at the number level is held by
 * `Nera_LTY_Async_Locks::acquire()` around the pick-and-mint section in
 * award() below (bounded retry, not indefinite — see acquire_mint_lock()); the
 * earned COUNT is guarded by `Nera_SAW_Spin_Pool::confirm_clamped()` at
 * finalize (`class-run.php::finalize_scoring()`), which a run can only reach
 * with a reservation to draw down because `Nera_SAW_Cart_Entry` now refuses a
 * sale the pool cannot back (`validate_pool_capacity()`,
 * `check_cart_pool_capacity()`). Before this, none of the three actually held:
 * the lock was cited here but never acquired, the reservation could fail
 * silently and the sale still complete, and a run's score was written
 * uncapped regardless of what confirm() reported.
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Ticket_Award
 */
class Nera_SAW_Ticket_Award {

	/**
	 * Order meta flag marking that this order's tickets were earned via the
	 * Strike And Win quiz (not purchased). Read by the confirmation-email copy
	 * filter to tailor the wording. @see Nera_SAW_Integrations::filter_email_body().
	 */
	const ORDER_FLAG_EARNED = '_nera_saw_quiz_earned';

	/**
	 * Ticket post meta: the run a free-run ticket was minted for.
	 */
	const RUN_META = '_nera_saw_run_id';

	/**
	 * Ticket post meta: the friend a referral bonus ticket rewards (ADR 0040).
	 */
	const BONUS_META = '_nera_saw_ref_bonus';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_details_before_order_table', array( __CLASS__, 'sync_order_ticket_lines_on_view' ), 4, 1 );
	}

	/**
	 * Reconcile per-tier ticket meta before the order table renders (fixes LFW
	 * copying all product tickets onto every line when one order has two tiers).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function sync_order_ticket_lines_on_view( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$competition_ids = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product_id = (int) $item->get_product_id();
			if ( $product_id && Nera_SAW_Competition_Config::is_competition( $product_id ) ) {
				$competition_ids[ $product_id ] = true;
			}
		}
		foreach ( array_keys( $competition_ids ) as $competition_id ) {
			self::sync_order_line_tickets( (int) $order->get_id(), (int) $competition_id );
			self::prune_orphan_tickets_for_order( (int) $order->get_id(), (int) $competition_id );
			Nera_SAW_Integrations::sync_public_sold_count( (int) $competition_id );
		}
	}

	/**
	 * Generate `$count` earned LFW tickets for the competition line of an order.
	 *
	 * @param int    $order_id       Order ID.
	 * @param int    $competition_id Competition product ID.
	 * @param int    $user_id        User ID.
	 * @param int    $count          Earned ticket count.
	 * @param string $tier_key       Tier that earned the tickets (required when the order has multiple tier lines).
	 * @param int    $run_id         Run that earned the tickets (keys a free run's tickets to it).
	 * @return string[] Minted ticket numbers (empty on failure).
	 */
	public static function award( $order_id, $competition_id, $user_id, $count, $tier_key = '', $run_id = 0 ) {
		$count = max( 0, (int) $count );
		if ( $count < 1 ) {
			return array();
		}
		// A free run has no order: its tickets are minted straight onto the competition.
		if ( (int) $order_id < 1 ) {
			return null !== Nera_SAW_Run_Grants::free_grant( (int) $user_id, (int) $competition_id )
				? self::award_free( (int) $competition_id, (int) $user_id, $count, (int) $run_id )
				: array();
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array();
		}
		$product = wc_get_product( $competition_id );
		if ( ! $product || ! function_exists( 'lty_is_lottery_product' ) || ! lty_is_lottery_product( $product ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[nera-strikeawin] Ticket award: not a lottery product #' . (int) $competition_id );
			}
			return array();
		}

		$item = self::find_item( $order, (int) $competition_id, (string) $tier_key );
		if ( ! $item ) {
			return array();
		}

		/*
		 * Everything from picking numbers through minting them is one critical
		 * section: two finalizes reading the same "available" snapshot at once is
		 * exactly how two players end up holding the same ticket number. The
		 * companion async plugin already ships the lock built for this
		 * (Nera_LTY_Async_Bulk_Generator's own docblock requires callers to hold
		 * it) — this class's own docblock has said so since it was written; it
		 * just never actually acquired it. Bounded retry rather than blocking
		 * indefinitely: the lock's TTL (4h) is sized for bulk admin jobs, and a
		 * single run's handful of tickets should never legitimately need to wait
		 * that long for one. If every attempt is beaten to it, fall back to
		 * running unlocked rather than dropping the run's tickets entirely — same
		 * exposure as before this change, not a new failure mode, and logged so
		 * it is visible instead of silent.
		 */
		$lock_token = self::acquire_mint_lock( $competition_id );
		if ( false === $lock_token ) {
			Nera_SAW_Log::error(
				'run_complete',
				sprintf( 'Ticket mint lock busy for competition #%d — proceeding unlocked.', (int) $competition_id ),
				array( 'competition_id' => (int) $competition_id, 'order_id' => (int) $order_id, 'user_id' => (int) $user_id )
			);
		}

		try {
			$picked = self::pick_numbers( $product, $count );
			if ( empty( $picked ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( '[nera-strikeawin] Ticket award: no available numbers for #' . (int) $competition_id );
				}
				return array();
			}

			// Merge with numbers already earned on this tier line (run-backed; never
			// trust order-item meta — LFW confirm can copy foreign tickets onto siblings).
			$existing = Nera_SAW_Run::ticket_numbers_for_order_tier( (int) $order_id, (int) $competition_id, (string) $tier_key );
			$numbers  = array_values( array_unique( array_merge( $existing, array_map( 'strval', $picked ) ) ) );
			$item->update_meta_data( '_lty_lottery_tickets', $numbers );
			$item->update_meta_data( 'lty_lottery_tickets', $numbers );
			$item->save();

			// Hold picked numbers so concurrent workers don't reuse them.
			$held   = (array) get_post_meta( $competition_id, '_lty_hold_tickets', true );
			$merged = array_values( array_unique( array_merge( array_map( 'strval', $held ), array_map( 'strval', $picked ) ) ) );
			update_post_meta( $competition_id, '_lty_hold_tickets', $merged );
			update_post_meta( $competition_id, 'lty_hold_tickets', $merged );

			// Flag the order as quiz-earned BEFORE confirmation so the ticket
			// confirmation email (fired synchronously during confirm_tickets below)
			// can tailor its copy. @see Nera_SAW_Integrations::filter_email_body().
			$order->update_meta_data( self::ORDER_FLAG_EARNED, 'yes' );
			$order->save();

			// Mint via the async bulk generator (attaches numbers to the order item,
			// fires lty_lottery_ticket_after_created).
			if ( class_exists( 'Nera_LTY_Async_Bulk_Generator' ) && method_exists( 'Nera_LTY_Async_Bulk_Generator', 'create_ticket_for_order' ) ) {
				try {
					Nera_LTY_Async_Bulk_Generator::create_ticket_for_order( $order );
				} catch ( Exception $e ) {
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						error_log( '[nera-strikeawin] Ticket generation failed: ' . $e->getMessage() );
					}
					return array();
				}

				// The bulk generator mints tickets in `lty_ticket_pending` status and
				// fires only `lty_lottery_ticket_after_created` — it does NOT confirm
				// them. Confirm now (advancing them to `lty_ticket_buyer`) so
				// `lty_lottery_ticket_confirmed` fires and the customer gets the ticket
				// confirmation email. Mirrors the async worker's confirm sequence.
				self::confirm_tickets( $order_id );
			} else {
				/**
				 * Fires when tickets should be generated but the async generator is
				 * unavailable. A fallback generator can hook this.
				 *
				 * @param int   $order_id       Order ID.
				 * @param int   $competition_id Product ID.
				 * @param int   $user_id        User ID.
				 * @param array $picked         Picked ticket numbers.
				 */
				do_action( 'nera_saw_generate_tickets_fallback', $order_id, $competition_id, $user_id, $picked );
			}

			// Release the transient hold on the picked numbers now that they are real
			// (confirmed) ticket posts and therefore counted as "placed". Without this
			// the hold list grows every run until it covers the whole pool and
			// pick_numbers() can never find an available number again — silently
			// killing ticket generation on a live server. (The async path releases
			// holds the same way via Nera_LTY_Async_Prepick::cleanup_holds().)
			self::release_holds( $competition_id, $picked );
		} finally {
			if ( is_string( $lock_token ) ) {
				Nera_LTY_Async_Locks::release( $competition_id, $lock_token );
			}
		}

		/**
		 * Fires after Strike And Win generates earned tickets for a run. Used to
		 * tailor the confirmation email copy for quiz-earned tickets.
		 *
		 * @param int   $order_id       Order ID.
		 * @param int   $competition_id Product ID.
		 * @param int   $user_id        User ID.
		 * @param array $picked         Ticket numbers generated.
		 */
		do_action( 'nera_saw_tickets_awarded', $order_id, $competition_id, $user_id, $picked );

		self::sync_order_line_tickets( (int) $order_id, (int) $competition_id );

		return array_map( 'strval', $picked );
	}

	/**
	 * Mint a free run's tickets: no order and no order line, so the tickets are
	 * created directly as confirmed (`lty_ticket_buyer`) LTY tickets on the
	 * competition, with LTY's own ticket meta and `lty_order_id` 0. They count,
	 * list and draw like any other ticket of that competition; the run's slots keep
	 * the numbers. No LTY confirmation email fires (it needs an order).
	 *
	 * Each ticket carries the run ID (RUN_META). Tickets the run already holds
	 * (a mint that stopped before its numbers reached the slots) are reused, and
	 * only the missing ones are created, so a run never ends up with more
	 * tickets than it earned.
	 *
	 * @param int $competition_id Free competition ID.
	 * @param int $user_id        User ID.
	 * @param int $count          Earned ticket count.
	 * @param int $run_id         Run that earned the tickets (0 = unknown).
	 * @return string[] The run's ticket numbers (empty on failure).
	 */
	private static function award_free( $competition_id, $user_id, $count, $run_id = 0 ) {
		$product = wc_get_product( $competition_id );
		$user    = get_user_by( 'id', $user_id );
		if ( ! $user || ! $product || ! function_exists( 'lty_is_lottery_product' ) || ! lty_is_lottery_product( $product ) || ! function_exists( 'lty_create_new_lottery_ticket' ) ) {
			return array();
		}

		$lock_token = self::acquire_mint_lock( $competition_id );
		if ( false === $lock_token ) {
			Nera_SAW_Log::error(
				'run_complete',
				sprintf( 'Ticket mint lock busy for competition #%d — proceeding unlocked.', (int) $competition_id ),
				array( 'competition_id' => (int) $competition_id, 'order_id' => 0, 'user_id' => (int) $user_id )
			);
		}

		$existing = array();
		$picked   = array();
		try {
			$existing = $run_id > 0 ? self::run_ticket_numbers( $product, $run_id ) : array();
			$missing  = $count - count( $existing );
			$picked   = $missing > 0 ? self::pick_numbers( $product, $missing ) : array();
			foreach ( $picked as $number ) {
				$ticket_id = self::create_orderless_ticket( $product, $user, $number );
				if ( $ticket_id && $run_id > 0 ) {
					update_post_meta( (int) $ticket_id, self::RUN_META, (int) $run_id );
				}
			}
			if ( $picked ) {
				// LTY's confirm raises this counter per ticket and its delete lowers it.
				$product->update_post_meta( 'lty_ticket_count', (int) $product->get_lty_ticket_count() + count( $picked ) );
			}
		} finally {
			if ( is_string( $lock_token ) ) {
				Nera_LTY_Async_Locks::release( $competition_id, $lock_token );
			}
		}

		if ( empty( $picked ) ) {
			if ( empty( $existing ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[nera-strikeawin] Ticket award: no available numbers for #' . (int) $competition_id );
			}
			return array_map( 'strval', $existing );
		}
		if ( class_exists( 'LTY_Transient_Handler' ) ) {
			LTY_Transient_Handler::delete_all_transients( $competition_id, $user_id );
		}

		/** This action is documented in award(). */
		do_action( 'nera_saw_tickets_awarded', 0, $competition_id, $user_id, $picked );

		return array_map( 'strval', array_merge( $existing, $picked ) );
	}

	/**
	 * Mint one referral bonus ticket for a user on a free competition, with no order
	 * and no run. The ticket carries the friend it rewards (BONUS_META), so a retry
	 * finds it and never mints a second. The spin pool share is the caller's.
	 *
	 * @param int $competition_id Free competition ID.
	 * @param int $user_id        Ticket owner (the friend or the referrer).
	 * @param int $friend_id      The friend the reward is for.
	 * @return string 'minted', 'held' (the user already has this bonus ticket) or '' (none minted).
	 */
	public static function award_bonus( $competition_id, $user_id, $friend_id ) {
		$product = wc_get_product( $competition_id );
		$user    = get_user_by( 'id', $user_id );
		if ( ! $user || ! $product || ! function_exists( 'lty_is_lottery_product' ) || ! lty_is_lottery_product( $product ) || ! function_exists( 'lty_create_new_lottery_ticket' ) ) {
			return '';
		}

		$lock_token = self::acquire_mint_lock( $competition_id );
		if ( false === $lock_token ) {
			Nera_SAW_Log::error(
				'referral',
				sprintf( 'Ticket mint lock busy for competition #%d — proceeding unlocked.', (int) $competition_id ),
				array( 'competition_id' => (int) $competition_id, 'user_id' => (int) $user_id )
			);
		}

		$result = '';
		$picked = array();
		try {
			if ( self::has_bonus_ticket( $product, $user_id, $friend_id ) ) {
				$result = 'held';
			} else {
				$picked    = self::pick_numbers( $product, 1 );
				$ticket_id = $picked ? self::create_orderless_ticket( $product, $user, $picked[0] ) : 0;
				if ( $ticket_id ) {
					update_post_meta( (int) $ticket_id, self::BONUS_META, (int) $friend_id );
					// The product's count prop was loaded before the lock; another mint may have raised it since.
					wp_cache_delete( $competition_id, 'post_meta' );
					$fresh = (int) get_post_meta( $competition_id, '_lty_ticket_count', true );
					$product->update_post_meta( 'lty_ticket_count', $fresh + 1 );
					$result = 'minted';
				}
			}
		} finally {
			if ( is_string( $lock_token ) ) {
				Nera_LTY_Async_Locks::release( $competition_id, $lock_token );
			}
		}

		if ( 'minted' === $result ) {
			if ( class_exists( 'LTY_Transient_Handler' ) ) {
				LTY_Transient_Handler::delete_all_transients( $competition_id, $user_id );
			}
			/** This action is documented in award(). */
			do_action( 'nera_saw_tickets_awarded', 0, $competition_id, $user_id, $picked );
		}
		return $result;
	}

	/**
	 * Whether the user already holds the bonus ticket for this friend on the competition.
	 *
	 * @param WC_Product $product   Lottery product.
	 * @param int        $user_id   Ticket owner.
	 * @param int        $friend_id Friend the reward is for.
	 * @return bool
	 */
	private static function has_bonus_ticket( $product, $user_id, $friend_id ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p
				 JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = %s AND b.meta_value = %s
				 JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = 'lty_user_id' AND u.meta_value = %s
				 WHERE p.post_type = 'lty_lottery_ticket' AND p.post_parent = %d
				   AND p.post_status IN ( 'lty_ticket_buyer', 'lty_ticket_winner' )",
				self::BONUS_META,
				(string) (int) $friend_id,
				(string) (int) $user_id,
				(int) $product->get_lottery_id()
			)
		) > 0;
	}

	/**
	 * Create a confirmed LTY ticket with no order.
	 *
	 * @param WC_Product $product Lottery product.
	 * @param WP_User    $user    Owner.
	 * @param string     $number  Ticket number.
	 * @return int Ticket post ID (0 on failure).
	 */
	private static function create_orderless_ticket( $product, $user, $number ) {
		return (int) lty_create_new_lottery_ticket(
			array(
				'lty_user_id'       => (int) $user->ID,
				'lty_product_id'    => (int) $product->get_id(),
				'lty_amount'        => 0,
				'lty_user_name'     => $user->user_login,
				'lty_user_email'    => $user->user_email,
				'lty_currency'      => get_woocommerce_currency(),
				'lty_order_id'      => 0,
				'lty_answer'        => '',
				'lty_answers'       => array(),
				'lty_valid_answer'  => 'no',
				'lty_ip_address'    => '',
				'lty_list_count'    => $product->get_lty_list_count(),
				'lty_ticket_number' => (string) $number,
			),
			array(
				'post_parent' => $product->get_lottery_id(),
				'post_status' => 'lty_ticket_buyer',
			)
		);
	}

	/**
	 * Ticket numbers already minted for a free run on the competition, oldest first.
	 *
	 * @param WC_Product $product Lottery product.
	 * @param int        $run_id  Run ID.
	 * @return string[]
	 */
	private static function run_ticket_numbers( $product, $run_id ) {
		global $wpdb;
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT n.meta_value FROM {$wpdb->posts} p
					 JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = %s AND r.meta_value = %s
					 JOIN {$wpdb->postmeta} n ON n.post_id = p.ID AND n.meta_key = 'lty_ticket_number'
					 WHERE p.post_type = 'lty_lottery_ticket' AND p.post_parent = %d
					   AND p.post_status IN ( 'lty_ticket_buyer', 'lty_ticket_winner' )
					 ORDER BY p.ID ASC",
					self::RUN_META,
					(string) (int) $run_id,
					(int) $product->get_lottery_id()
				)
			)
		);
	}

	/**
	 * Remove LFW ticket posts for an order that are not backed by run slot data.
	 *
	 * @param int $order_id       Order ID.
	 * @param int $competition_id Competition product ID.
	 */
	public static function prune_orphan_tickets_for_order( $order_id, $competition_id ) {
		if ( $order_id < 1 || $competition_id < 1 || ! class_exists( 'Nera_LTY_Async_Helpers' ) ) {
			return;
		}

		$valid_numbers = Nera_SAW_Run::ticket_numbers_for_order( $order_id, $competition_id );
		if ( empty( $valid_numbers ) ) {
			return;
		}
		$valid = array_fill_keys( $valid_numbers, true );

		foreach ( Nera_LTY_Async_Helpers::get_ticket_post_ids_for_order( $order_id ) as $ticket_id ) {
			$product_id = (int) get_post_meta( (int) $ticket_id, 'lty_product_id', true );
			if ( $product_id !== (int) $competition_id ) {
				continue;
			}
			$number = (string) get_post_meta( (int) $ticket_id, 'lty_ticket_number', true );
			if ( '' === $number || isset( $valid[ $number ] ) ) {
				continue;
			}
			wp_trash_post( (int) $ticket_id );
		}

		if ( class_exists( 'LTY_Transient_Handler' ) && method_exists( 'LTY_Transient_Handler', 'delete_all_transients' ) ) {
			LTY_Transient_Handler::delete_all_transients( (int) $competition_id, 0 );
		}
	}

	/**
	 * Write each tier line's `_lty_lottery_tickets` from finalized runs (source of truth).
	 *
	 * @param int $order_id       Order ID.
	 * @param int $competition_id Competition product ID.
	 */
	public static function sync_order_line_tickets( $order_id, $competition_id ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order || ! Nera_SAW_Competition_Config::is_competition( (int) $competition_id ) ) {
			return;
		}

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product || (int) $item->get_product_id() !== (int) $competition_id ) {
				continue;
			}

			$tier_key = (string) $item->get_meta( Nera_SAW_Reservations::ITEM_TIER );
			if ( '' === $tier_key ) {
				$stats = Nera_SAW_Run_Grants::order_line_stats( (int) $order_id, (int) $item_id );
				if ( $stats && ! empty( $stats['tier_key'] ) ) {
					$tier_key = (string) $stats['tier_key'];
				}
			}
			if ( '' === $tier_key ) {
				continue;
			}

			$numbers = Nera_SAW_Run::ticket_numbers_for_order_tier( (int) $order_id, (int) $competition_id, $tier_key );
			$item->update_meta_data( '_lty_lottery_tickets', $numbers );
			$item->update_meta_data( 'lty_lottery_tickets', $numbers );
			$item->save();
		}
	}

	/**
	 * Release picked numbers from the competition's LFW hold list. The hold is
	 * only meant to stop a concurrent run from grabbing the same number between
	 * pick and mint; once the ticket posts exist it must be released, or the hold
	 * accumulates until the whole pool is "held" and no run can ever win again.
	 *
	 * @param int      $competition_id Competition product ID.
	 * @param string[] $picked         Numbers to release.
	 * @return void
	 */
	private static function release_holds( $competition_id, array $picked ) {
		if ( empty( $picked ) ) {
			return;
		}
		$drop = array_fill_keys( array_map( 'strval', $picked ), true );

		foreach ( array( '_lty_hold_tickets', 'lty_hold_tickets' ) as $key ) {
			$held = (array) get_post_meta( (int) $competition_id, $key, true );
			if ( empty( $held ) ) {
				continue;
			}
			$pruned = array_values(
				array_filter(
					array_map( 'strval', $held ),
					static function ( $n ) use ( $drop ) {
						return ! isset( $drop[ $n ] );
					}
				)
			);
			update_post_meta( (int) $competition_id, $key, $pruned );
		}
	}

	/**
	 * Confirm freshly minted (pending) tickets for an order so their status
	 * advances to `lty_ticket_buyer` and `lty_lottery_ticket_confirmed` fires
	 * (which sends the ticket confirmation email).
	 *
	 * This replicates the nera-lottery-async worker's confirm step: our direct
	 * mint path (`create_ticket_for_order`) sets `lty_lottery_ticket_created_once`
	 * but does not persist the `lty_ticket_ids_in_order` list that LFW's
	 * confirmation reads, so we rebuild it first. LFW's own
	 * `lty_lottery_ticket_updated_once` guard keeps this idempotent, and the async
	 * email has its own sent-once guard, so a second call is safe.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private static function confirm_tickets( $order_id ) {
		if ( ! class_exists( 'LTY_Order_Handler' ) || ! method_exists( 'LTY_Order_Handler', 'update_lottery_ticket_in_order' ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[nera-strikeawin] Ticket confirm skipped: LTY_Order_Handler unavailable for order #' . (int) $order_id );
			}
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$order->read_meta_data( true );

		// Already confirmed — nothing to do (LFW guards this too).
		if ( $order->get_meta( 'lty_lottery_ticket_updated_once' ) ) {
			return;
		}

		// Rebuild the ticket-id list our mint path does not persist, so LFW's
		// confirmation can find the tickets to advance (matches the worker).
		if ( class_exists( 'Nera_LTY_Async_Helpers' ) && method_exists( 'Nera_LTY_Async_Helpers', 'ensure_ticket_ids_in_order' ) ) {
			Nera_LTY_Async_Helpers::ensure_ticket_ids_in_order( $order );
		}

		LTY_Order_Handler::update_lottery_ticket_in_order( $order->get_id(), $order );
	}

	/**
	 * Acquire the companion async plugin's per-product mint lock, retrying briefly
	 * rather than either blocking indefinitely or giving up on the first miss.
	 *
	 * The lock's own TTL (`Nera_LTY_Async_Locks::LOCK_TTL`, 4 hours) is sized for
	 * a bulk admin generation job, not a single run's handful of tickets — a run
	 * that can't get the lock within a few hundred milliseconds is contending
	 * with something else entirely, and waiting longer would risk the run's own
	 * request timing out instead. Five attempts, ~40ms apart, comfortably covers
	 * two finalizes landing in the same instant without meaningfully slowing a
	 * clean one down.
	 *
	 * @param int $competition_id Product ID.
	 * @return string|false|null Lock token; null when the async plugin (and so the
	 *                            lock) is absent; false when every attempt lost the race.
	 */
	private static function acquire_mint_lock( $competition_id ) {
		if ( ! class_exists( 'Nera_LTY_Async_Locks' ) ) {
			return null;
		}
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$token = Nera_LTY_Async_Locks::acquire( $competition_id );
			if ( false !== $token ) {
				return $token;
			}
			usleep( 40000 ); // 40ms
		}
		return false;
	}

	/**
	 * Pick `$count` available ticket numbers from the product's range.
	 * available = range − placed − held.
	 *
	 * Lottery's get_ticket_numbers_based_on_start_number() formats every number in
	 * the range, about ten filter calls each, so a 100,000-number competition spent
	 * seconds of a run's finalize building a list it then threw almost all of away.
	 * Only the numbers actually checked are formatted here, through Lottery's own
	 * format_automatic_ticket_number(), so the numbers look the same as before.
	 * Random picks draw positions and fall back to the full list when the range is
	 * too full to hit free numbers quickly.
	 *
	 * @param WC_Product $product Lottery product.
	 * @param int        $count   How many.
	 * @return string[]
	 */
	private static function pick_numbers( $product, $count ) {
		$count  = (int) $count;
		$placed = method_exists( $product, 'get_placed_tickets' ) ? (array) $product->get_placed_tickets( true ) : array();
		$held   = (array) get_post_meta( $product->get_id(), '_lty_hold_tickets', true );
		$used   = array_fill_keys( array_map( 'strval', array_merge( $placed, $held ) ), true );

		$number_type = (string) get_post_meta( $product->get_id(), '_lty_ticket_number_type', true );

		if ( $count > 0
			&& method_exists( $product, 'format_automatic_ticket_number' )
			&& method_exists( $product, 'get_automatic_ticket_start_number' )
			&& method_exists( $product, 'get_lty_maximum_tickets' ) ) {
			// Same range as Lottery's own list: the raw start, not cast, so a padded start formats as it does there.
			$start = $product->get_automatic_ticket_start_number();
			$end   = absint( $product->get_lty_maximum_tickets() + $start - 1 );

			if ( (int) $start <= $end ) {
				$picked = array();

				// Type "1" picks the lowest free numbers in order, although Lottery labels "1" Random (ADR 0043).
				if ( '1' === $number_type ) {
					for ( $i = $start; $i <= $end && count( $picked ) < $count; $i++ ) {
						$n = (string) $product->format_automatic_ticket_number( $i );
						if ( ! isset( $used[ $n ] ) && ! isset( $picked[ $n ] ) ) {
							$picked[ $n ] = true;
						}
					}
					return array_map( 'strval', array_keys( $picked ) );
				}

				$misses = 50 * $count + 50;
				while ( count( $picked ) < $count && $misses > 0 ) {
					$n = (string) $product->format_automatic_ticket_number( random_int( (int) $start, $end ) );
					if ( isset( $used[ $n ] ) || isset( $picked[ $n ] ) ) {
						--$misses;
						continue;
					}
					$picked[ $n ] = true;
				}
				if ( count( $picked ) === $count ) {
					return array_map( 'strval', array_keys( $picked ) );
				}
			}
		}

		return self::pick_from_full_list( $product, $count, $used, $number_type );
	}

	/**
	 * Pick from the whole formatted list: used when the product can't format single
	 * numbers, the range is empty, or a random pick kept missing.
	 *
	 * @param WC_Product $product     Lottery product.
	 * @param int        $count       How many.
	 * @param array      $used        Placed and held numbers as keys.
	 * @param string     $number_type _lty_ticket_number_type.
	 * @return string[]
	 */
	private static function pick_from_full_list( $product, $count, $used, $number_type ) {
		$pool = array();
		if ( method_exists( $product, 'get_ticket_numbers_based_on_start_number' ) ) {
			$pool = (array) $product->get_ticket_numbers_based_on_start_number();
		} elseif ( method_exists( $product, 'get_overall_tickets' ) ) {
			$pool = (array) $product->get_overall_tickets();
		}
		if ( empty( $pool ) && method_exists( $product, 'get_lty_maximum_tickets' ) ) {
			$max = (int) $product->get_lty_maximum_tickets();
			for ( $i = 1; $i <= $max; $i++ ) {
				$pool[] = (string) $i;
			}
		}

		$available = array_values(
			array_filter(
				array_map( 'strval', $pool ),
				static function ( $n ) use ( $used ) {
					return ! isset( $used[ $n ] );
				}
			)
		);
		if ( empty( $available ) ) {
			return array();
		}

		if ( '1' !== $number_type ) {
			shuffle( $available );
		}
		return array_slice( $available, 0, (int) $count );
	}

	/**
	 * Find the order line for a competition + tier.
	 *
	 * @param WC_Order $order          Order.
	 * @param int      $competition_id Product ID.
	 * @param string   $tier_key       Tier key (optional).
	 * @return WC_Order_Item_Product|null
	 */
	private static function find_item( $order, $competition_id, $tier_key = '' ) {
		$order_id = (int) $order->get_id();

		if ( '' !== $tier_key ) {
			foreach ( $order->get_items() as $item_id => $item ) {
				if ( ! $item instanceof WC_Order_Item_Product || (int) $item->get_product_id() !== (int) $competition_id ) {
					continue;
				}
				$item_tier = (string) $item->get_meta( Nera_SAW_Reservations::ITEM_TIER );
				if ( '' === $item_tier ) {
					$stats = Nera_SAW_Run_Grants::order_line_stats( $order_id, (int) $item_id );
					if ( $stats && ! empty( $stats['tier_key'] ) ) {
						$item_tier = (string) $stats['tier_key'];
					}
				}
				if ( $item_tier === (string) $tier_key ) {
					return $item;
				}
			}
		}

		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && (int) $item->get_product_id() === (int) $competition_id ) {
				return $item;
			}
		}
		return null;
	}
}
