<?php
/**
 * Subscriptions: Status helpers
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.4
 */

namespace SimplePay\Core\Subscription;

/**
 * SubscriptionStatus class.
 *
 * Single source of truth for how a Stripe Subscription status is labelled,
 * grouped into list views, and whether its period end is a renewal.
 *
 * @since 4.17.4
 */
class SubscriptionStatus {

	/**
	 * The period end is the next renewal.
	 *
	 * @since 4.17.4
	 * @var string
	 */
	const PERIOD_END_RENEWS = 'renews';

	/**
	 * The period end is when the subscription stops.
	 *
	 * @since 4.17.4
	 * @var string
	 */
	const PERIOD_END_ENDS = 'ends';

	/**
	 * Statuses that will never bill again, so have no upcoming period end.
	 *
	 * `paused` is included: a paused subscription does not renew until it is
	 * resumed, so a date would read as a promise it will not keep.
	 *
	 * @since 4.17.4
	 * @var array<int, string>
	 */
	const NON_RENEWING = array( 'canceled', 'incomplete_expired', 'paused' );

	/**
	 * Statuses of a subscription that has ended for good. Stripe can leave a
	 * stale `pause_collection` on these, so they never count as paused.
	 *
	 * @since 4.17.8
	 * @var array<int, string>
	 */
	const ENDED = array( 'canceled', 'incomplete_expired' );

	/**
	 * Statuses whose payment collection can be paused.
	 *
	 * @since 4.17.8
	 * @var array<int, string>
	 */
	const PAUSABLE = array( 'active', 'trialing', 'past_due', 'unpaid' );

	/**
	 * Offer to pause payment collection.
	 *
	 * @since 4.17.8
	 * @var string
	 */
	const ACTION_PAUSE = 'pause';

	/**
	 * Offer to resume payment collection.
	 *
	 * @since 4.17.8
	 * @var string
	 */
	const ACTION_RESUME = 'resume';

	/**
	 * Stripe Subscription metadata key holding the Unix timestamp of when
	 * payment collection was paused through WP Simple Pay. Stripe's
	 * `pause_collection` does not record when the pause started.
	 *
	 * @since 4.17.8
	 * @var string
	 */
	const PAUSED_AT_META_KEY = 'simpay_paused_at';

	/**
	 * Returns every known status mapped to its label.
	 *
	 * @since 4.17.4
	 *
	 * @return array<string, string>
	 */
	public static function get_labels() {
		return array(
			'active'             => __( 'Active', 'stripe' ),
			'trialing'           => __( 'Trialing', 'stripe' ),
			'past_due'           => __( 'Past Due', 'stripe' ),
			'canceled'           => __( 'Canceled', 'stripe' ),
			'incomplete'         => __( 'Incomplete', 'stripe' ),
			'incomplete_expired' => __( 'Incomplete Expired', 'stripe' ),
			'unpaid'             => __( 'Unpaid', 'stripe' ),
			'paused'             => __( 'Paused', 'stripe' ),
		);
	}

	/**
	 * Returns the label for a status, falling back to a humanized key.
	 *
	 * @since 4.17.4
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	public static function get_label( $status ) {
		$labels = self::get_labels();

		if ( isset( $labels[ $status ] ) ) {
			return $labels[ $status ];
		}

		return ucwords( str_replace( '_', ' ', $status ) );
	}

	/**
	 * Returns the list-table status views, keyed by view key, each with a
	 * label and the stored statuses it matches.
	 *
	 * Every status Stripe can report belongs to exactly one view, so the view
	 * counts always add up to the "All" count. `incomplete_expired` is folded
	 * into "Incomplete" rather than given a view of its own.
	 *
	 * @since 4.17.4
	 *
	 * @return array<string, array{label: string, statuses: array<int, string>}>
	 */
	public static function get_views() {
		$labels = self::get_labels();

		return array(
			'active'     => array(
				'label'    => $labels['active'],
				'statuses' => array( 'active' ),
			),
			'trialing'   => array(
				'label'    => $labels['trialing'],
				'statuses' => array( 'trialing' ),
			),
			'past_due'   => array(
				'label'    => $labels['past_due'],
				'statuses' => array( 'past_due' ),
			),
			'unpaid'     => array(
				'label'    => $labels['unpaid'],
				'statuses' => array( 'unpaid' ),
			),
			'incomplete' => array(
				'label'    => $labels['incomplete'],
				'statuses' => array( 'incomplete', 'incomplete_expired' ),
			),
			'paused'     => array(
				'label'    => $labels['paused'],
				'statuses' => array( 'paused' ),
			),
			'canceled'   => array(
				'label'    => $labels['canceled'],
				'statuses' => array( 'canceled' ),
			),
		);
	}

	/**
	 * Returns what a subscription's current period end means.
	 *
	 * @since 4.17.4
	 *
	 * @since 4.17.8 Added the `$collection_paused` parameter.
	 *
	 * @param string               $status               Status key.
	 * @param bool|int|string|null $cancel_at_period_end Whether it cancels at period end.
	 * @param bool|int|string|null $collection_paused    Optional. Whether payment
	 *                                                   collection is paused. A paused
	 *                                                   subscription does not bill at
	 *                                                   its period end.
	 * @return string One of the PERIOD_END_* constants, or an empty string when
	 *                the period end should not be shown at all.
	 */
	public static function get_period_end_type( $status, $cancel_at_period_end, $collection_paused = false ) {
		if ( in_array( $status, self::NON_RENEWING, true ) ) {
			return '';
		}

		if ( ! empty( $collection_paused ) ) {
			return '';
		}

		return ! empty( $cancel_at_period_end )
			? self::PERIOD_END_ENDS
			: self::PERIOD_END_RENEWS;
	}

	/**
	 * Determines if a subscription's payment collection is paused.
	 *
	 * Pausing through WP Simple Pay (or "Pause payment collection" in the
	 * Stripe Dashboard) sets `pause_collection` and leaves the Stripe status
	 * as it was, usually `active`. So the status alone does not show it.
	 *
	 * Accepts a Stripe Subscription (reads `pause_collection`), or a local
	 * subscription record or list table row (reads `collection_paused`).
	 *
	 * @since 4.17.8
	 *
	 * @param mixed $subscription Stripe Subscription, local record, or row.
	 * @return bool False when the value is not a subscription, when the
	 *              subscription has ended, or when collection is not paused.
	 */
	public static function is_collection_paused( $subscription ) {
		if ( ! is_object( $subscription ) ) {
			return false;
		}

		if ( in_array( self::read_status( $subscription ), self::ENDED, true ) ) {
			return false;
		}

		// Local record or list table row.
		if ( isset( $subscription->collection_paused ) ) {
			return ! empty( $subscription->collection_paused );
		}

		// Stripe Subscription. `isset()` is false for a null value.
		return isset( $subscription->pause_collection );
	}

	/**
	 * Determines if a subscription should be shown as paused.
	 *
	 * True when payment collection is paused (see `is_collection_paused()`),
	 * and for Stripe's own `paused` status (a trial that ended without a
	 * payment method).
	 *
	 * @since 4.17.8
	 *
	 * @param mixed $subscription Stripe Subscription, local record, or row.
	 * @return bool
	 */
	public static function is_paused( $subscription ) {
		if ( ! is_object( $subscription ) ) {
			return false;
		}

		if ( 'paused' === self::read_status( $subscription ) ) {
			return true;
		}

		return self::is_collection_paused( $subscription );
	}

	/**
	 * Returns the status to show for a subscription: `paused` when it is
	 * paused in either way, otherwise its Stripe status.
	 *
	 * @since 4.17.8
	 *
	 * @param mixed $subscription Stripe Subscription, local record, or row.
	 * @return string
	 */
	public static function get_display_status( $subscription ) {
		if ( self::is_paused( $subscription ) ) {
			return 'paused';
		}

		return is_object( $subscription ) ? self::read_status( $subscription ) : '';
	}

	/**
	 * Determines if the current license includes pausing subscriptions.
	 *
	 * Pausing and resuming payment collection needs WP Simple Pay Pro on the
	 * Plus plan or higher. This covers the admin Pause and Resume actions, the
	 * REST routes behind them, and the customer's own Pause button.
	 *
	 * @since 4.17.9
	 *
	 * @return bool
	 */
	public static function is_pause_available() {
		$license = simpay_get_license();

		return false === $license->is_lite() && $license->is_pro( 'plus', '>=' );
	}

	/**
	 * Returns the one pause action that fits a subscription's current state.
	 *
	 * @since 4.17.8
	 *
	 * @param mixed $subscription Stripe Subscription, local record, or row.
	 * @return string `ACTION_RESUME` when payment collection is paused,
	 *                `ACTION_PAUSE` when it can be paused, or an empty string
	 *                when neither applies (ended, incomplete, or Stripe's own
	 *                `paused` status, which clearing `pause_collection` does
	 *                not lift).
	 */
	public static function get_pause_action( $subscription ) {
		if ( self::is_collection_paused( $subscription ) ) {
			return self::ACTION_RESUME;
		}

		if (
			is_object( $subscription ) &&
			in_array( self::read_status( $subscription ), self::PAUSABLE, true )
		) {
			return self::ACTION_PAUSE;
		}

		return '';
	}

	/**
	 * Determines if a subscription can still be canceled.
	 *
	 * False once it has ended, and once it is already set to cancel at the
	 * end of its billing period.
	 *
	 * @since 4.17.8
	 *
	 * @param mixed $subscription Stripe Subscription, local record, or row.
	 * @return bool
	 */
	public static function can_cancel( $subscription ) {
		if ( ! is_object( $subscription ) ) {
			return false;
		}

		$status = self::read_status( $subscription );

		if ( '' === $status || in_array( $status, self::ENDED, true ) ) {
			return false;
		}

		return empty( $subscription->cancel_at_period_end );
	}

	/**
	 * Returns when a Stripe Subscription's payment collection was paused
	 * through WP Simple Pay, from its metadata.
	 *
	 * @since 4.17.8
	 *
	 * @param mixed $subscription Stripe Subscription.
	 * @return int|null Unix timestamp. Null when collection is not paused, or
	 *                  when it was paused elsewhere (the Stripe Dashboard) and
	 *                  so has no recorded time.
	 */
	public static function get_paused_at_from_metadata( $subscription ) {
		if ( ! is_object( $subscription ) || ! self::is_collection_paused( $subscription ) ) {
			return null;
		}

		$key = self::PAUSED_AT_META_KEY;

		if ( ! isset( $subscription->metadata->{$key} ) ) {
			return null;
		}

		$paused_at = $subscription->metadata->{$key};

		if ( ! is_numeric( $paused_at ) || (int) $paused_at <= 0 ) {
			return null;
		}

		return (int) $paused_at;
	}

	/**
	 * Reads the status of a subscription-like object.
	 *
	 * @since 4.17.8
	 *
	 * @param object $subscription Stripe Subscription, local record, or row.
	 * @return string
	 */
	private static function read_status( $subscription ) {
		return isset( $subscription->status ) && is_scalar( $subscription->status )
			? (string) $subscription->status
			: '';
	}
}
