<?php
/**
 * Voluntary spending limits on quiz purchases.
 *
 * The limit plugin counts every paid order and checks every checkout. Here only the
 * entries a player buys count and only those are checked: a wallet top-up is money
 * moved, not spent, and the quiz it later pays for is counted once, when bought.
 * The pay sheet never prints the checkout's terms area, where the limit plugin draws
 * its confirm step, so the sheet carries its own notice and tick.
 *
 * Every hook is inert without the limit plugin.
 *
 * @package Nera_Strikeawin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Nera_SAW_Spending_Limit
 */
class Nera_SAW_Spending_Limit {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'nera_sl_spent_in_window', array( __CLASS__, 'quiz_spend' ), 10, 4 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'free_topup' ), 20, 2 );
		add_action( 'woocommerce_checkout_before_terms_and_conditions', array( __CLASS__, 'no_card_for_topup' ), 1 );
		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'no_card_fragment_for_topup' ), 20 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( __CLASS__, 'sheet_notice' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
	}

	/**
	 * Is the limit plugin present and switched on?
	 *
	 * @return bool
	 */
	private static function on() {
		return class_exists( 'Nera_SL_User_Limit' ) && class_exists( 'Nera_SL_Checkout' ) && class_exists( 'Nera_SL_Settings' ) && Nera_SL_Settings::is_enabled();
	}

	/**
	 * What the player spent on entries in the window: the order lines other than the
	 * wallet top-up product. Lines, not order totals, because a split payment can carry
	 * the wallet share as a negative fee, which would leave it out of the total.
	 *
	 * @param float $total   The limit plugin's sum of order totals.
	 * @param int   $user_id Player.
	 * @param int   $start   Window start (unix ts).
	 * @param int   $end     Window end (unix ts, exclusive).
	 * @return float
	 */
	public static function quiz_spend( $total, $user_id, $start, $end ) {
		if ( ! function_exists( 'wc_get_orders' ) || (int) $user_id < 1 ) {
			return (float) $total;
		}

		$orders = wc_get_orders(
			array(
				'customer_id'  => (int) $user_id,
				'status'       => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
				'date_created' => ( (int) $start ) . '...' . ( (int) $end - 1 ),
				'limit'        => -1,
				'return'       => 'objects',
			)
		);

		$topup = Nera_SAW_Wallet::product_id();
		$spent = 0.0;
		foreach ( $orders as $order ) {
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( $topup && (int) $item->get_product_id() === $topup ) {
					continue;
				}
				$spent += (float) $item->get_total() + (float) $item->get_total_tax();
			}
		}

		return $spent;
	}

	/**
	 * A top-up is not held to the spending limit; the wallet's own top-up limits still apply.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Checkout errors.
	 */
	public static function free_topup( $data, $errors ) {
		unset( $data );
		if ( ! Nera_SAW_Checkout::is_topup_cart() || ! $errors instanceof WP_Error ) {
			return;
		}
		$errors->remove( 'nera_sl_over_blocked' );
		$errors->remove( 'nera_sl_over_soft' );
	}

	/**
	 * No limit card (and so no confirm dialog) on the checkout of a top-up.
	 */
	public static function no_card_for_topup() {
		if ( class_exists( 'Nera_SL_Checkout' ) && Nera_SAW_Checkout::is_topup_cart() ) {
			remove_action( 'woocommerce_checkout_before_terms_and_conditions', array( 'Nera_SL_Checkout', 'render_card' ) );
		}
	}

	/**
	 * The card's refresh, left out on a top-up as the card is.
	 *
	 * @param array $fragments Selector => HTML.
	 * @return array
	 */
	public static function no_card_fragment_for_topup( $fragments ) {
		if ( class_exists( 'Nera_SL_Checkout' ) && Nera_SAW_Checkout::is_topup_cart() ) {
			unset( $fragments[ Nera_SL_Checkout::CARD_SELECTOR ] );
		}
		return $fragments;
	}

	/**
	 * Over the limit, the pay sheet's method step says so above Back: with the confirm
	 * tick when the player may go on, without it when the wallet can't cover the order.
	 * Drawn into the sheet each time the sheet is drawn, so a redrawn sheet keeps it.
	 *
	 * @param array $fragments Selector => HTML.
	 * @return array
	 */
	public static function sheet_notice( $fragments ) {
		$key = Nera_SAW_Standalone_Basket::SHEET;
		if ( empty( $fragments[ $key ] ) || ! self::on() || ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $fragments;
		}

		$eval = Nera_SL_User_Limit::evaluate_for_user( get_current_user_id(), (float) WC()->cart->get_total( 'edit' ) );
		if ( empty( $eval['has_limit'] ) || ! in_array( $eval['state'], array( 'over_soft', 'over_blocked' ), true ) ) {
			return $fragments;
		}

		$html = self::notice_html( $eval['state'] );
		$sheet = (string) $fragments[ $key ];
		foreach ( array( '<button type="button" class="saw-paysheet__back"', '<div class="saw-paysheet__errors"' ) as $anchor ) {
			$at = strpos( $sheet, $anchor );
			if ( false !== $at ) {
				$fragments[ $key ] = substr_replace( $sheet, $html, $at, 0 );
				break;
			}
		}

		return $fragments;
	}

	/**
	 * The notice, in the limit plugin's words.
	 *
	 * @param string $state 'over_soft' or 'over_blocked'.
	 * @return string
	 */
	private static function notice_html( $state ) {
		if ( 'over_blocked' === $state ) {
			return '<div class="saw-paysheet__notice saw-paysheet__limit" data-saw-limit="over_blocked"><p>'
				. esc_html__( 'This order exceeds your spending limit and your wallet balance does not cover it. Top up your wallet or reduce the order to continue.', 'nera-spending-limit' )
				. '</p></div>';
		}

		return '<div class="saw-paysheet__notice saw-paysheet__limit" data-saw-limit="over_soft"><p>'
			. esc_html__( 'This order will take you over the spending limit you set. You can continue, but you will be asked to confirm.', 'nera-spending-limit' )
			. '</p><label class="saw-check"><input type="checkbox" name="' . esc_attr( Nera_SL_Checkout::ACK_FIELD ) . '" value="1" autocomplete="off" data-saw-limit-ack data-saw-limit-error="'
			. esc_attr__( 'This order exceeds the spending limit you set. Please confirm you want to continue.', 'nera-spending-limit' )
			. '"><span>' . esc_html__( 'Continue anyway', 'nera-spending-limit' ) . '</span></label></div>';
	}

	/**
	 * The tick's own message on Pay, on the competition screen the sheet opens over.
	 */
	public static function assets() {
		if ( ! self::on() || ! is_user_logged_in() || ! class_exists( 'Nera_SAW_Router' ) || 'competition' !== Nera_SAW_Router::current_route() ) {
			return;
		}
		wp_enqueue_script(
			'nera-saw-spending-limit',
			NERA_SAW_PLUGIN_URL . 'assets/js/spending-limit.js',
			array(),
			(string) filemtime( NERA_SAW_PLUGIN_DIR . 'assets/js/spending-limit.js' ),
			true
		);
	}
}
