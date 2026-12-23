<?php
/**
 * Subscriptions: Observer
 *
 * Keeps the local subscriptions table in sync with Stripe going forward. Rows
 * are added when a subscription is created from a payment form and updated as
 * subscription lifecycle webhooks arrive. Backfilling existing/historical
 * subscriptions from the Stripe API is tracked separately (#3533).
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.4
 */

namespace SimplePay\Core\Subscription;

use SimplePay\Core\EventManagement\SubscriberInterface;
use SimplePay\Core\StripeConnect\ApplicationFee;
use SimplePay\Vendor\Stripe\StripeObject;

/**
 * SubscriptionObserver class.
 *
 * @since 4.17.4
 */
class SubscriptionObserver implements SubscriberInterface {

	/**
	 * Subscription repository.
	 *
	 * @since 4.17.4
	 * @var \SimplePay\Core\Subscription\SubscriptionRepository
	 */
	private $subscriptions;

	/**
	 * Application fee.
	 *
	 * @since 4.17.4
	 * @var \SimplePay\Core\StripeConnect\ApplicationFee
	 */
	private $application_fee;

	/**
	 * SubscriptionObserver.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Core\Subscription\SubscriptionRepository $subscriptions Subscription repository.
	 * @param \SimplePay\Core\StripeConnect\ApplicationFee        $application_fee Application fee.
	 */
	public function __construct(
		SubscriptionRepository $subscriptions,
		ApplicationFee $application_fee
	) {
		$this->subscriptions   = $subscriptions;
		$this->application_fee = $application_fee;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_subscribed_events() {
		return array(
			// Created from a payment form (initial record).
			'simpay_after_subscription_from_payment_form_request' => array(
				'add_on_subscription',
				10,
				2,
			),
			// Created through Stripe Checkout and recorded with its
			// transaction: on the payment confirmation page, by the
			// reconciler, or by the `checkout.session.completed` webhook.
			'_simpay_after_checkout_session_subscription' => array(
				'add_on_checkout_session',
				10,
				2,
			),
			// First invoice paid -- confirms/activates the subscription.
			'simpay_webhook_subscription_created'         => array(
				'sync_on_webhook',
				10,
				2,
			),
			// customer.subscription.updated -- renewals, plan changes, and
			// scheduled (period-end) cancellations.
			'simpay_webhook_subscription_updated'         => array(
				'sync_on_webhook',
				10,
				2,
			),
			// customer.subscription.deleted -- the subscription has ended.
			'simpay_webhook_subscription_cancel'          => array(
				'sync_on_webhook',
				10,
				2,
			),
			// Payment collection paused or resumed through WP Simple Pay. Keeps
			// the record current on sites where webhooks arrive late or not
			// at all.
			'simpay_subscription_paused'                  => 'sync_pause_state',
			'simpay_subscription_resumed'                 => 'sync_pause_state',
			// Canceled, or set to cancel at period end, through WP Simple Pay.
			'simpay_subscription_canceled'                => 'sync_cancel_state',
		);
	}

	/**
	 * Adds a subscription record when one is created from a payment form.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @param \SimplePay\Core\Abstracts\Form        $form Payment form.
	 * @return void
	 */
	public function add_on_subscription( $subscription, $form ) {
		$this->upsert( $subscription, (int) $form->id );
	}

	/**
	 * Adds or updates a subscription record when a Stripe Checkout Session
	 * that created it is recorded, in Lite or Pro.
	 *
	 * Upserts, so a record that already exists (for example, one a webhook
	 * or the backfill added first) is updated instead of added again.
	 *
	 * @since 4.17.9
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @param int                                   $form_id Payment form ID, or 0 if unknown.
	 * @return void
	 */
	public function add_on_checkout_session( $subscription, $form_id ) {
		if ( ! is_object( $subscription ) ) {
			return;
		}

		// Without a form ID, fall back to the Subscription's metadata.
		$this->upsert( $subscription, (int) $form_id > 0 ? (int) $form_id : null );
	}

	/**
	 * Syncs a subscription record from a lifecycle webhook event.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Event        $event Stripe webhook event. Unused.
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @return void
	 */
	public function sync_on_webhook( $event, $subscription ) {
		if ( null === $subscription ) {
			return;
		}

		$this->upsert( $subscription, null, $event );
	}

	/**
	 * Updates only the paused state of an existing subscription record.
	 *
	 * Runs right after payment collection is paused or resumed through WP
	 * Simple Pay. The Subscription returned by that update has no expanded
	 * Customer, so nothing else is written: a full sync would blank the email.
	 *
	 * @since 4.17.8
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @return void
	 */
	public function sync_pause_state( $subscription ) {
		if ( ! is_object( $subscription ) || ! isset( $subscription->id ) ) {
			return;
		}

		$existing = $this->subscriptions->get_by_object_id( $subscription->id );

		if ( ! $existing instanceof Subscription ) {
			return;
		}

		$this->subscriptions->update(
			$existing->id,
			$this->get_pause_data( $subscription, null, $existing )
		);
	}

	/**
	 * Updates only the cancellation state of an existing subscription record.
	 *
	 * Runs right after a subscription is canceled, or set to cancel at the end
	 * of its billing period, through WP Simple Pay. Like `sync_pause_state()`
	 * it writes only these columns, because the Subscription returned by the
	 * cancel request has no expanded Customer.
	 *
	 * @since 4.17.8
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @return void
	 */
	public function sync_cancel_state( $subscription ) {
		if ( ! is_object( $subscription ) || ! isset( $subscription->id ) ) {
			return;
		}

		$existing = $this->subscriptions->get_by_object_id( $subscription->id );

		if ( ! $existing instanceof Subscription ) {
			return;
		}

		$data = array(
			'cancel_at_period_end' => ! empty( $subscription->cancel_at_period_end ),
		);

		if ( isset( $subscription->status ) && is_string( $subscription->status ) ) {
			$data['status'] = $subscription->status;
		}

		if ( ! empty( $subscription->canceled_at ) ) {
			$data['canceled_at'] = $this->to_datetime( $subscription->canceled_at );
		}

		$this->subscriptions->update( $existing->id, $data );
	}

	/**
	 * Imports a Stripe Subscription into the local table.
	 *
	 * Shared entry point for backfilling existing subscriptions from the Stripe
	 * API (#3533); reuses the same mapping/upsert as the webhook path so there
	 * is a single source of truth for how a Stripe Subscription maps to a row.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @return void
	 */
	public function import_from_stripe( $subscription ) {
		$this->upsert( $subscription );
	}

	/**
	 * Creates or updates the local record for a Stripe Subscription.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @param int|null                              $form_id Payment form ID, when known from the request.
	 * @param \SimplePay\Vendor\Stripe\Event|null   $event Webhook event the Subscription came from, if any.
	 * @return void
	 */
	private function upsert( $subscription, $form_id = null, $event = null ) {
		if ( ! isset( $subscription->id ) || ! is_string( $subscription->id ) ) {
			return;
		}

		// The confirmation page and the webhooks can save the same
		// Subscription at the same time, and the table has no unique key on
		// its ID: without the lock both could find no row and add one each.
		$lock = $this->lock( $subscription->id );

		try {
			$this->save( $subscription, $form_id, $event );
		} finally {
			$this->unlock( $lock );
		}
	}

	/**
	 * Takes a database lock for one Subscription, waiting up to a few seconds
	 * for another request that holds it.
	 *
	 * @since 4.17.9
	 *
	 * @param string $subscription_id Stripe Subscription ID.
	 * @return string|null Lock name, or null when the lock was not taken.
	 */
	private function lock( $subscription_id ) {
		global $wpdb;

		// Lock names are shared by every database on the server, and are at
		// most 64 characters.
		$name = 'wpsp_sub_' . md5( $wpdb->prefix . $subscription_id );

		$locked = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, 5 )
		);

		// Not taken (timed out, or locks are unavailable): save anyway rather
		// than lose the Subscription.
		return '1' === (string) $locked ? $name : null;
	}

	/**
	 * Releases a lock taken by `lock()`.
	 *
	 * @since 4.17.9
	 *
	 * @param string|null $name Lock name, or null when no lock was taken.
	 * @return void
	 */
	private function unlock( $name ) {
		global $wpdb;

		if ( null === $name ) {
			return;
		}

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name )
		);
	}

	/**
	 * Creates or updates the local record for a Stripe Subscription. Called
	 * by `upsert()` while it holds the Subscription's lock.
	 *
	 * @since 4.17.9
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @param int|null                              $form_id Payment form ID, when known from the request.
	 * @param \SimplePay\Vendor\Stripe\Event|null   $event Webhook event the Subscription came from, if any.
	 * @return void
	 */
	private function save( $subscription, $form_id, $event ) {
		$data     = $this->map_subscription( $subscription, $form_id );
		$existing = $this->subscriptions->get_by_object_id( $subscription->id );

		$data = array_merge(
			$data,
			$this->get_pause_data(
				$subscription,
				$event,
				$existing instanceof Subscription ? $existing : null
			)
		);

		if ( $existing instanceof Subscription ) {
			// The originating form is only known at creation time; don't let a
			// later webbook overwrite it with 0.
			unset( $data['form_id'], $data['object_id'] );

			$this->subscriptions->update( $existing->id, $data );

			return;
		}

		$this->subscriptions->add( $data );
	}

	/**
	 * Maps a Stripe Subscription to the local column data.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @param int|null                              $form_id Payment form ID, when known from the request.
	 * @return array<string, mixed>
	 */
	private function map_subscription( $subscription, $form_id = null ) {
		// Resolve the customer, which may be an ID or an expanded object.
		$customer    = isset( $subscription->customer ) ? $subscription->customer : null;
		$customer_id = null;
		$email       = null;

		if ( is_object( $customer ) ) {
			$customer_id = isset( $customer->id ) ? $customer->id : null;
			$email       = isset( $customer->email ) ? $customer->email : null;
		} elseif ( is_string( $customer ) ) {
			$customer_id = $customer;
		}

		// Resolve the form ID from metadata when it was not passed in.
		if ( null === $form_id ) {
			$form_id = isset( $subscription->metadata->simpay_form_id )
				? (int) $subscription->metadata->simpay_form_id
				: 0;
		}

		$price = $this->get_primary_price( $subscription );

		return array(
			'form_id'              => (int) $form_id,
			'object_id'            => (string) $subscription->id,
			'customer_id'          => $customer_id,
			'email'                => $email,
			'livemode'             => isset( $subscription->livemode ) ? (bool) $subscription->livemode : false,
			'status'               => isset( $subscription->status ) ? (string) $subscription->status : '',
			'amount'               => $this->get_amount( $subscription ),
			'currency'             => $this->get_currency( $subscription, $price ),
			'billing_interval'     => ( $price && isset( $price->recurring->interval ) )
				? (string) $price->recurring->interval
				: null,
			'interval_count'       => ( $price && isset( $price->recurring->interval_count ) )
				? (int) $price->recurring->interval_count
				: 1,
			'current_period_end'   => $this->to_datetime(
				isset( $subscription->current_period_end ) ? $subscription->current_period_end : null
			),
			'cancel_at_period_end' => isset( $subscription->cancel_at_period_end )
				? (bool) $subscription->cancel_at_period_end
				: false,
			'canceled_at'          => $this->to_datetime(
				isset( $subscription->canceled_at ) ? $subscription->canceled_at : null
			),
			'trial_end'            => $this->to_datetime(
				isset( $subscription->trial_end ) ? $subscription->trial_end : null
			),
			'application_fee'      => $this->application_fee->has_application_fee(),
		);
	}

	/**
	 * Returns the paused-state column data for a Stripe Subscription.
	 *
	 * Stripe's `pause_collection` does not say when the pause started, so the
	 * time is taken from the best source available, in this order:
	 *
	 * 1. The webhook event that reports the change to `pause_collection`.
	 *    Its `created` time is when the pause happened, wherever it was made.
	 * 2. The time already stored on the record.
	 * 3. The `simpay_paused_at` metadata written when pausing through WP
	 *    Simple Pay.
	 *
	 * A subscription paused in the Stripe Dashboard and first seen by a later,
	 * unrelated sync has none of these. It is still flagged as paused, with no
	 * time.
	 *
	 * @since 4.17.8
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription          $subscription Stripe Subscription.
	 * @param \SimplePay\Vendor\Stripe\Event|null            $event Webhook event the Subscription came from, if any.
	 * @param \SimplePay\Core\Subscription\Subscription|null $existing Existing record, if any.
	 * @return array{collection_paused: bool, paused_at: string|null}
	 */
	private function get_pause_data( $subscription, $event = null, $existing = null ) {
		if ( ! SubscriptionStatus::is_collection_paused( $subscription ) ) {
			return array(
				'collection_paused' => false,
				'paused_at'         => null,
			);
		}

		$paused_at = null;

		if ( $this->event_started_pause( $event ) && isset( $event->created ) ) {
			$paused_at = (int) $event->created;
		} elseif ( null !== $existing && ! empty( $existing->collection_paused ) && ! empty( $existing->paused_at ) ) {
			$paused_at = (int) $existing->paused_at;
		} else {
			$paused_at = SubscriptionStatus::get_paused_at_from_metadata( $subscription );
		}

		return array(
			'collection_paused' => true,
			'paused_at'         => $this->to_datetime( $paused_at ),
		);
	}

	/**
	 * Determines if a webhook event reports payment collection going from not
	 * paused to paused.
	 *
	 * Stripe lists a changed field in `previous_attributes` with its old
	 * value. A pause that just started has `pause_collection` there with a
	 * null value. `isset()` is false for null, so the keys are read instead.
	 *
	 * @since 4.17.8
	 *
	 * @param \SimplePay\Vendor\Stripe\Event|null $event Webhook event, if any.
	 * @return bool
	 */
	private function event_started_pause( $event ) {
		if ( ! is_object( $event ) || ! isset( $event->data->previous_attributes ) ) {
			return false;
		}

		$previous = $event->data->previous_attributes;

		if ( $previous instanceof StripeObject ) {
			$previous = $previous->toArray();
		} elseif ( is_object( $previous ) ) {
			$previous = get_object_vars( $previous );
		}

		if ( ! is_array( $previous ) || ! array_key_exists( 'pause_collection', $previous ) ) {
			return false;
		}

		return null === $previous['pause_collection'];
	}

	/**
	 * Returns the first subscription item's Price object, if available.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @return \SimplePay\Vendor\Stripe\Price|null
	 */
	private function get_primary_price( $subscription ) {
		if (
			! isset( $subscription->items->data ) ||
			! is_array( $subscription->items->data ) ||
			empty( $subscription->items->data )
		) {
			return null;
		}

		$item = $subscription->items->data[0];

		return isset( $item->price ) ? $item->price : null;
	}

	/**
	 * Returns the total recurring amount across all subscription items.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @return int
	 */
	private function get_amount( $subscription ) {
		if (
			! isset( $subscription->items->data ) ||
			! is_array( $subscription->items->data )
		) {
			return 0;
		}

		$amount = 0;

		foreach ( $subscription->items->data as $item ) {
			if ( ! isset( $item->price->unit_amount ) ) {
				continue;
			}

			$quantity = isset( $item->quantity ) ? (int) $item->quantity : 1;
			$amount  += (int) $item->price->unit_amount * $quantity;
		}

		return $amount;
	}

	/**
	 * Returns the subscription currency, falling back to the price currency.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
	 * @param \SimplePay\Vendor\Stripe\Price|null   $price Primary price.
	 * @return string
	 */
	private function get_currency( $subscription, $price ) {
		if ( isset( $subscription->currency ) && ! empty( $subscription->currency ) ) {
			return (string) $subscription->currency;
		}

		if ( $price && isset( $price->currency ) ) {
			return (string) $price->currency;
		}

		return '';
	}

	/**
	 * Converts a Stripe Unix timestamp to a GMT datetime string.
	 *
	 * @since 4.17.4
	 *
	 * @param int|null $timestamp Unix timestamp.
	 * @return string|null
	 */
	private function to_datetime( $timestamp ) {
		if ( empty( $timestamp ) ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', (int) $timestamp );
	}
}
