<?php
/**
 * Transactions: Observer
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2022, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.4.6
 */

namespace SimplePay\Core\Transaction;

use Exception;
use SimplePay\Core\API;
use SimplePay\Core\EventManagement\SubscriberInterface;
use SimplePay\Core\License\LicenseAwareInterface;
use SimplePay\Core\License\LicenseAwareTrait;
use SimplePay\Core\StripeConnect\ApplicationFee;
use SimplePay\Core\Utils\DebugLog;
use SimplePay\Core\Webhook\InvoicePayload;
use stdClass;

/**
 * TransactionObserver class.
 *
 * @since 4.4.6
 */
class TransactionObserver implements SubscriberInterface, LicenseAwareInterface {

	use LicenseAwareTrait;

	/**
	 * Transaction repository.
	 *
	 * @since 4.4.6
	 * @var \SimplePay\Core\Transaction\TransactionRepository
	 */
	private $transactions;

	/**
	 * Application fee helper.
	 *
	 * @since 4.4.6
	 * @var \SimplePay\Core\StripeConnect\ApplicationFee
	 */
	private $application_fee;

	/**
	 * TransactionObserver.
	 *
	 * @since 4.4.6
	 *
	 * @param \SimplePay\Core\Transaction\TransactionRepository $transactions Transaction repository.
	 * @param \SimplePay\Core\StripeConnect\ApplicationFee      $application_fee Appilcation fee helper.
	 */
	public function __construct(
		TransactionRepository $transactions,
		ApplicationFee $application_fee
	) {
		$this->transactions    = $transactions;
		$this->application_fee = $application_fee;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_subscribed_events() {
		$observe = array(
			// Initial one time payment.
			'simpay_after_paymentintent_from_payment_form_request' =>
				array(
					array( 'add_on_payment_intent', 10, 4 ),
					// @todo This might not be the best place for this,
					// but it makes enough sense for now.
					array( 'maybe_decrement_stock', 10, 4 ),
				),
			// Initial recurring payment.
			'simpay_after_subscription_from_payment_form_request' =>
				array(
					array( 'add_on_subscription', 10, 2 ),
					// @todo This might not be the best place for this,
					// but it makes enough sense for now.
					array( 'maybe_decrement_stock', 10, 4 ),
				),
			// Initial invoice payment.
			'simpay_after_invoice_from_payment_form_request' =>
				array(
					array( 'add_on_multiple_line_invoice', 10, 2 ),
					array( 'maybe_decrement_stock', 10, 4 ),
				),
			'simpay_webhook_invoice_paid'               => array(
				array( 'update_on_multiple_line_invoice', 10, 2 ),
			),
			// Initial Checkout Session.
			'simpay_after_checkout_session_from_payment_form_request' =>
				array( 'add_on_checkout_session', 10, 2 ),
			// Update one time payment.
			'simpay_webhook_payment_intent_succeeded'   =>
				array( 'update_on_payment_intent', 10, 2 ),
			// Update Checkout Session.
			'simpay_webhook_checkout_session_completed' =>
				array( 'update_on_checkout_session', 10, 4 ),
			'simpay_webhook_invoice_payment_succeeded'  =>
				array(
					// Initial recurring subsequent invoice.
					array( 'add_on_invoice', 10, 3 ),
					// Update recurring subsequent invoice.
					array( 'update_on_invoice', 10, 3 ),
				),

			// Update on charge failed.
			// @todo This might not be the best place for this, but it makes
			// enough sense for now.
			'simpay_webhook_charge_failed'              =>
				array(
					array( 'update_on_failed', 10, 2 ),
					array( 'maybe_increment_stock', 10, 2 ),
				),
			'simpay_webhook_charge_refunded'            => array( 'add_refund_log', 10, 3 ),

			// A dispute (chargeback) was opened or closed.
			'simpay_webhook_charge_dispute_created'     => array( 'dispute_created', 10, 2 ),
			'simpay_webhook_charge_dispute_closed'      => array( 'dispute_closed', 10, 2 ),

			// Record a completed Checkout Session, and its Subscription, as
			// soon as the customer reaches the payment confirmation page.
			// Lite has no webhooks, and in Pro the webhooks can arrive late
			// or not at all (an unreachable site, a missing endpoint).
			'_simpay_payment_confirmation'              =>
				array( 'update_on_checkout_session_confirmation' ),
		);

		return $observe;
	}

	/**
	 * Logs a transaction when a refund is created.
	 *
	 * @since 4.10.0
	 * @since 4.17.9 A transaction added for an unlogged payment is dated by its charge.
	 *
	 * @param \SimplePay\Vendor\Stripe\Event  $event Stripe Event object.
	 * @param \SimplePay\Vendor\Stripe\Charge $charge Stripe Charge object.
	 * @param \SimplePay\Core\Abstracts\Form  $form Payment Form.
	 * @return void
	 */
	public function add_refund_log( $event, $charge, $form ) {
		// Check if the payment made form WP Simple Pay.
		if ( ! isset( $charge->payment_intent->metadata->simpay_form_id ) ) {
			return;
		}

		$transaction = $this->transactions->get_by_object_id(
			$charge->payment_intent->id
		);

		// Update the transaction status if it exists.
		if ( $transaction instanceof Transaction ) {
			$this->transactions->update(
				$transaction->id,
				array(
					'status'          => 'refunded',
					'amount_refunded' => $charge->amount_refunded,
				)
			);
		} else {
			// Create a new transaction log if it doesn't exist.
			//
			// Date it by the charge, not the refund: reports count refunded
			// charges as gross volume, so a row dated today would add an old
			// payment to the current period's revenue.
			$date_created = isset( $charge->created ) && is_numeric( $charge->created )
				? gmdate( 'Y-m-d H:i:s', (int) $charge->created )
				: '';

			$this->transactions->add(
				array(
					'date_created'        => $date_created,
					'form_id'             => $charge->payment_intent->metadata->simpay_form_id,
					'object'              => 'payment_intent',
					'object_id'           => $charge->payment_intent->id,
					'livemode'            => (bool) $charge->livemode,
					'amount_total'        => $charge->amount,
					'amount_subtotal'     => $charge->amount_refunded,
					'amount_shipping'     => 0,
					'amount_discount'     => 0,
					'amount_refunded'     => $charge->amount_refunded,
					'currency'            => $charge->currency,
					'payment_method_type' => null,
					'email'               => $charge->billing_details->email, // @phpstan-ignore-line
					'customer_id'         => $charge->customer->id, // @phpstan-ignore-line
					'subscription_id'     => null,
					'status'              => 'refunded',
					'application_fee'     => $this->application_fee->has_application_fee(),
				)
			);
		}
	}

	/**
	 * Marks a transaction as disputed when a chargeback is opened.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Event   $event   Stripe webhook event. Unused.
	 * @param \SimplePay\Vendor\Stripe\Dispute $dispute Stripe Dispute.
	 * @return void
	 */
	public function dispute_created( $event, $dispute ) {
		$transaction = $this->get_disputed_transaction( $dispute );

		if ( $transaction instanceof Transaction ) {
			$this->transactions->update(
				$transaction->id,
				array( 'status' => 'disputed' )
			);
		}
	}

	/**
	 * Updates a transaction when a chargeback is closed.
	 *
	 * A dispute that closes in our favour restores the payment to succeeded --
	 * `won`, an inquiry closed without becoming a formal dispute
	 * (`warning_closed`), or one Stripe prevented from becoming a chargeback
	 * (`prevented`). A lost dispute leaves the transaction disputed, since the
	 * funds have been withdrawn and there is no more accurate local state.
	 *
	 * The same split drives TransactionReconciler's safety net, which reads
	 * these statuses from TransactionReconciler::UNRESOLVED_DISPUTE_STATUSES
	 * rather than the charge's `disputed` flag -- that flag stays true after a
	 * dispute closes, so it cannot tell a won dispute from an open one.
	 *
	 * "Restores" is deliberate: `disputed` overwrote whatever the row said
	 * before, so closing one has to put back the status the row's own amounts
	 * describe, not assume `succeeded`. A partially refunded payment that is
	 * later disputed and won is still partially refunded, and this page reads
	 * that as status `refunded` plus `amount_refunded` < `amount_total` -- so
	 * writing `succeeded` here would drop the row out of the Partially
	 * Refunded view and its count while the refund still stands.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Event   $event   Stripe webhook event. Unused.
	 * @param \SimplePay\Vendor\Stripe\Dispute $dispute Stripe Dispute.
	 * @return void
	 */
	public function dispute_closed( $event, $dispute ) {
		$transaction = $this->get_disputed_transaction( $dispute );

		if ( ! $transaction instanceof Transaction || ! isset( $dispute->status ) ) {
			return;
		}

		$unresolved = in_array(
			(string) $dispute->status,
			TransactionReconciler::UNRESOLVED_DISPUTE_STATUSES,
			true
		);

		if ( $unresolved ) {
			return;
		}

		$this->transactions->update(
			$transaction->id,
			array( 'status' => self::get_undisputed_status( $transaction->amount_refunded ) )
		);
	}

	/**
	 * Returns the status a row should carry once a dispute against it no
	 * longer stands, given how much of it has been refunded.
	 *
	 * Shared with TransactionReconciler, which mirrors this handler when the
	 * `charge.dispute.closed` webhook is the one that goes missing, so both
	 * paths restore the same status for the same row.
	 *
	 * @since 4.17.4
	 *
	 * @param int|null $amount_refunded Amount refunded, in cents.
	 * @return string Either 'refunded' or 'succeeded'.
	 */
	public static function get_undisputed_status( $amount_refunded ) {
		return (int) $amount_refunded > 0 ? 'refunded' : 'succeeded';
	}

	/**
	 * Resolves the local transaction a dispute refers to, via its PaymentIntent.
	 *
	 * @since 4.17.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Dispute $dispute Stripe Dispute.
	 * @return \SimplePay\Core\Model\ModelInterface|null
	 */
	private function get_disputed_transaction( $dispute ) {
		if ( ! isset( $dispute->payment_intent ) || empty( $dispute->payment_intent ) ) {
			return null;
		}

		$payment_intent = $dispute->payment_intent;

		$object_id = is_object( $payment_intent ) && isset( $payment_intent->id )
			? $payment_intent->id
			: (string) $payment_intent;

		return $this->transactions->get_by_object_id( $object_id );
	}

	/**
	 * Logs a transaction when a PaymentIntent is created.
	 *
	 * @since 4.4.6
	 *
	 * @param \SimplePay\Vendor\Stripe\PaymentIntent $payment_intent PaymentIntent object.
	 * @param \SimplePay\Core\Abstracts\Form         $form Payment Form.
	 * @param array<mixed>                           $form_data Form data generated by the client.
	 * @param array<mixed>                           $form_values Form values.
	 * @return void
	 */
	public function add_on_payment_intent( $payment_intent, $form, $form_data, $form_values ) {
		// Retrieve from metadata if it exists (UPE only).
		if ( isset(
			$payment_intent->metadata->simpay_unit_amount,
			$payment_intent->metadata->simpay_quantity
		) ) {
			$quantity    = $payment_intent->metadata->simpay_quantity;
			$unit_amount = $payment_intent->metadata->simpay_unit_amount;

			$subtotal = $unit_amount * $quantity;

			// Calculate based on the form data (non-UPE).
		} else {
			$price = simpay_payment_form_prices_get_price_by_id(
				$form,
				$form_data['price']['id'] // @phpstan-ignore-line
			);

			if ( false === $price ) {
				return;
			}

			// Custom amount. Verify minimum amount.
			if ( false === simpay_payment_form_prices_is_defined_price( $price->id ) ) {
				// Ensure custom amount meets minimum requirement.
				$unit_amount = $form_data['customAmount'];

				if ( $unit_amount < $price->unit_amount_min ) {
					$unit_amount = $price->unit_amount_min;
				}
			} else {
				$unit_amount = $price->unit_amount;
			}

			/** @var int $unit_amount */

			// Backwards compatibility amount filter.
			if ( has_filter( 'simpay_form_' . $form->id . '_amount' ) ) {
				/** @var int $unit_amount */
				$unit_amount = simpay_get_filtered(
					'amount',
					simpay_convert_amount_to_dollars( $unit_amount ),
					$form->id
				);

				$unit_amount = simpay_convert_amount_to_cents( $unit_amount );
			}

			// Calculate quantity.
			$quantity = isset( $form_values['simpay_quantity'] )
				? intval( $form_values['simpay_quantity'] ) // @phpstan-ignore-line
				: 1;

			$subtotal = $unit_amount * $quantity;
		}

		/** @var \SimplePay\Vendor\Stripe\Customer $customer */
		$customer = $payment_intent->customer;

		$this->transactions->add(
			array(
				'form_id'             => $form->id,
				'object'              => $payment_intent->object,
				'object_id'           => $payment_intent->id,
				'livemode'            => (bool) $payment_intent->livemode,
				'amount_total'        => $payment_intent->amount,
				'amount_subtotal'     => $subtotal,
				'amount_shipping'     => 0,
				'amount_discount'     => 0,
				'amount_tax'          => isset( $payment_intent->metadata->simpay_tax_unit_amount )
					? (int) $payment_intent->metadata->simpay_tax_unit_amount
					: 0,
				'currency'            => $payment_intent->currency,
				'payment_method_type' => null,
				'email'               => $customer->email,
				'customer_id'         => $customer->id,
				'subscription_id'     => null,
				'status'              => $payment_intent->status,
				'application_fee'     => $this->application_fee->has_application_fee(),
			)
		);
	}

	/**
	 * Logs a transaction when a Subscription is created.
	 *
	 * Data will later be updated via the `invoice.payment_succeeded` webhook event.
	 *
	 * @since 4.4.6
	 *
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Subscription object.
	 * @param \SimplePay\Core\Abstracts\Form        $form Payment Form.
	 * @return void
	 */
	public function add_on_subscription( $subscription, $form ) {
		/** @var \SimplePay\Vendor\Stripe\Customer $customer */
		$customer = $subscription->customer;

		$this->transactions->add(
			array(
				'form_id'             => $form->id,
				'object'              => 'subscription',
				'object_id'           => $subscription->id,
				'livemode'            => (bool) $subscription->livemode,
				'amount_total'        => 0,
				'amount_subtotal'     => 0,
				'amount_shipping'     => 0,
				'amount_discount'     => 0,
				'amount_tax'          => 0,
				'currency'            => $customer->currency,
				'payment_method_type' => null,
				'email'               => $customer->email,
				'customer_id'         => $customer->id,
				'subscription_id'     => $subscription->id,
				'status'              => $subscription->status,
				'application_fee'     => $this->application_fee->has_application_fee(),
			)
		);
	}

	/**
	 * Logs a transaction when a subsequent Invoice is created.
	 *
	 * @since 4.11.0
	 *
	 * @param \SimplePay\Vendor\Stripe\Invoice $invoice Invoice object.
	 *
	 * @return void
	 */
	public function add_on_multiple_line_invoice( $invoice ) {
		if ( ! is_string( $invoice->payment_intent ) ) {
			return;
		}

		$transaction = $this->transactions->get_by_object_id(
			$invoice->payment_intent
		);

		// Do nothing if the PaymentIntent has already been logged.
		if ( $transaction instanceof Transaction ) {
			return;
		}

		if ( null === $invoice->total_discount_amounts ) {
			$total_discount = 0;
		} else {
			$total_discount = array_reduce(
				$invoice->total_discount_amounts,
				/**
				 * Adds a discount amount to the total discount.
				 *
				 * @since 4.4.6
				 *
				 * @param int       $total_discount Total discount, so far.
				 * @param \stdClass $discount Discount object.
				 */
				function ( $total_discount, $discount ) {
					/** @var \stdClass $discount */
					return $total_discount + $discount->amount;
				},
				0
			);
		}

		$metadata = $invoice->metadata;

		if ( ! isset( $metadata->simpay_form_id ) ) {
			return;
		}

		$this->transactions->add(
			array(
				'form_id'             => (int) $metadata->simpay_form_id,
				'object'              => 'payment_intent',
				'object_id'           => $invoice->payment_intent,
				'livemode'            => (bool) $invoice->livemode,
				'amount_total'        => $invoice->total,
				'amount_subtotal'     => $invoice->subtotal,
				'amount_discount'     => $total_discount,
				'amount_shipping'     => 0,
				'amount_tax'          => null === $invoice->tax
					? 0
					: $invoice->tax,
				'currency'            => $invoice->currency,
				'payment_method_type' => null,
				'email'               => $invoice->customer_email,
				'customer_id'         => $invoice->customer,
				// This Invoice is created by the plugin at its pinned API
				// version, so it has the legacy shape. The shape-aware read is
				// defensive only.
				'subscription_id'     => InvoicePayload::get_subscription_id( $invoice ),
				'status'              => $invoice->status,
				'application_fee'     => $this->application_fee->has_application_fee(),
			)
		);
	}

	/**
	 * Updates a transaction's status when a subsequent Invoice is paid.
	 *
	 * @since 4.11.0
	 * @since 4.17.5 Resolves the PaymentIntent from newer Stripe API payload shapes.
	 *
	 * @param \SimplePay\Vendor\Stripe\Event   $event Event object.
	 * @param \SimplePay\Vendor\Stripe\Invoice $invoice Invoice object.
	 * @return void
	 */
	public function update_on_multiple_line_invoice( $event, $invoice ) {
		$payment_intent_id = $this->get_invoice_payment_intent_id( $invoice );
		$retrieved_invoice = null;

		// Newer-shape webhook payloads omit the PaymentIntent. Retrieve the
		// Invoice at the plugin's pinned API version to find it.
		if ( null === $payment_intent_id ) {
			if ( ! isset( $invoice->metadata->simpay_form_id ) ) {
				return;
			}

			$form = simpay_get_form( $invoice->metadata->simpay_form_id );

			if ( false === $form ) {
				return;
			}

			$retrieved_invoice = $this->retrieve_invoice_with_payment_method(
				$invoice,
				$form
			);

			if ( ! is_object( $retrieved_invoice->payment_intent ) ) {
				return;
			}

			$payment_intent_id = $retrieved_invoice->payment_intent->id;
		}

		$transaction = $this->transactions->get_by_object_id(
			$payment_intent_id
		);

		if ( ! $transaction instanceof Transaction ) {
			return;
		}

		if ( null === $retrieved_invoice ) {
			$form = simpay_get_form( $transaction->form_id );

			if ( false === $form ) {
				return;
			}

			$retrieved_invoice = $this->retrieve_invoice_with_payment_method(
				$invoice,
				$form
			);
		}

		$invoice = $retrieved_invoice;

		// Both payload shapes read the expanded PaymentIntent and PaymentMethod
		// from the retrieved Invoice. Leave the transaction untouched if either
		// is missing.
		if (
			! is_object( $invoice->payment_intent ) ||
			! is_object( $invoice->payment_intent->payment_method )
		) {
			return;
		}

		/** @var \SimplePay\Vendor\Stripe\PaymentIntent $payment_intent */
		$payment_intent = $invoice->payment_intent;

		/** @var \SimplePay\Vendor\Stripe\PaymentMethod $payment_method */
		$payment_method = $payment_intent->payment_method;

		$this->transactions->update(
			$transaction->id,
			array(
				'payment_method_type' => $payment_method->type,
				'status'              => 'paid' === $invoice->status
					? 'succeeded'
					: 'canceled',
			)
		);
	}

	/**
	 * Logs a transaction when a subsequent Subscription Invoice is created.
	 *
	 * @since 4.4.6
	 *
	 * @param \SimplePay\Vendor\Stripe\Event        $event Event object.
	 * @param \SimplePay\Vendor\Stripe\Invoice      $invoice Invoice object.
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Subscription object.
	 * @return void
	 */
	public function add_on_invoice( $event, $invoice, $subscription ) {
		// Do nothing if this invoice event was triggered by creating a Subscription.
		// A previously inserted record will be updated instead.
		if ( 'subscription_cycle' !== $invoice->billing_reason ) {
			return;
		}

		$payment_intent_id = $this->get_invoice_payment_intent_id( $invoice, $subscription );

		if ( null === $payment_intent_id ) {
			return;
		}

		$transaction = $this->transactions->get_by_object_id( $payment_intent_id );

		// Do nothing if the PaymentIntent has already been logged.
		if ( $transaction instanceof Transaction ) {
			return;
		}

		if ( null === $invoice->total_discount_amounts ) {
			$total_discount = 0;
		} else {
			$total_discount = array_reduce(
				$invoice->total_discount_amounts,
				/**
				 * Adds a discount amount to the total discount.
				 *
				 * @since 4.4.6
				 *
				 * @param int       $total_discount Total discount, so far.
				 * @param \stdClass $discount Discount object.
				 */
				function ( $total_discount, $discount ) {
					/** @var \stdClass $discount */
					return $total_discount + $discount->amount;
				},
				0
			);
		}

		$metadata = $subscription->metadata;

		if ( ! isset( $metadata->simpay_form_id ) ) {
			return;
		}

		/** @var \SimplePay\Vendor\Stripe\PaymentMethod $payment_method */
		$payment_method      = $subscription->default_payment_method;
		$payment_method_type = $payment_method ? $payment_method->type : null;

		$this->transactions->add(
			array(
				'form_id'             => (int) $metadata->simpay_form_id,
				'object'              => 'payment_intent',
				'object_id'           => $payment_intent_id,
				'livemode'            => (bool) $invoice->livemode,
				'amount_total'        => $invoice->total,
				'amount_subtotal'     => $invoice->subtotal,
				'amount_discount'     => $total_discount,
				'amount_shipping'     => 0,
				'amount_tax'          => null === $invoice->tax
					? 0
					: $invoice->tax,
				'currency'            => $invoice->currency,
				'payment_method_type' => $payment_method_type,
				'email'               => $invoice->customer_email,
				'customer_id'         => $invoice->customer,
				'subscription_id'     => $subscription->id,
				'status'              => 'paid' === $invoice->status
					? 'succeeded'
					: 'canceled',
				'application_fee'     => $this->application_fee->has_application_fee(),
			)
		);
	}

	/**
	 * Logs a transaction when a Checkout Session is created. Either a payment_intent
	 * or invoice object will be created.
	 *
	 * Data will later be updated via the `checkout.session.completed` webhook event.
	 *
	 * @since 4.4.6
	 *
	 * @param \SimplePay\Vendor\Stripe\Checkout\Session $checkout_session Checkout Session object.
	 * @param \SimplePay\Core\Abstracts\Form            $form Payment Form.
	 * @return void
	 */
	public function add_on_checkout_session( $checkout_session, $form ) {
		$this->transactions->add(
			array(
				'form_id'             => $form->id,
				'object'              => 'checkout_session',
				'object_id'           => $checkout_session->id,
				'livemode'            => (bool) $checkout_session->livemode,
				'amount_total'        => 0,
				'amount_subtotal'     => 0,
				'amount_shipping'     => 0,
				'amount_discount'     => 0,
				'amount_tax'          => 0,
				'currency'            => $checkout_session->currency,
				'payment_method_type' => null,
				'email'               => $checkout_session->customer_email,
				'customer_id'         => $checkout_session->customer,
				'subscription_id'     => $checkout_session->subscription,
				'status'              => $checkout_session->status,
				'application_fee'     => $this->application_fee->has_application_fee(),
			)
		);
	}

	/**
	 * Updates a transaction's totals when receiving the `payment_intent.succeeded`
	 * webhook event.
	 *
	 * @since 4.4.6
	 *
	 * @param \SimplePay\Vendor\Stripe\Event         $event Event object.
	 * @param \SimplePay\Vendor\Stripe\PaymentIntent $payment_intent PaymentIntent object.
	 * @return void
	 */
	public function update_on_payment_intent( $event, $payment_intent ) {
		$transaction = $this->transactions->get_by_object_id(
			$payment_intent->id
		);

		// The PaymentIntent may belong to a Checkout Session whose
		// `checkout.session.completed` event has not been processed yet.
		if ( ! $transaction instanceof Transaction ) {
			if ( $this->maybe_rewrite_from_payment_intent_checkout_session( $payment_intent ) ) {
				return;
			}

			// The placeholder may have been rewritten in the meantime.
			$transaction = $this->transactions->get_by_object_id(
				$payment_intent->id
			);
		}

		if ( ! $transaction instanceof Transaction ) {
			return;
		}

		/** @var \SimplePay\Vendor\Stripe\PaymentMethod $payment_method */
		$payment_method      = $payment_intent->payment_method;
		$payment_method_type = $payment_method ? $payment_method->type : null;

		$this->transactions->update(
			$transaction->id,
			array(
				'payment_method_type' => $payment_method_type,
				'status'              => $payment_intent->status,
				'application_fee'     => $this->application_fee->has_application_fee(),
			)
		);
	}

	/**
	 * Rewrites the `checkout_session` placeholder transaction of the Checkout
	 * Session that created a PaymentIntent, if it has not been rewritten yet.
	 *
	 * Stripe does not guarantee the order of webhook events. A voucher, bank
	 * transfer, or bank debit payment can succeed before the
	 * `checkout.session.completed` event is processed (or while it is being
	 * processed with the then pending PaymentIntent), which would otherwise
	 * leave the transaction pending until the next reconciliation. The
	 * placeholder is rewritten here instead, with the current Checkout
	 * Session, so a later `checkout.session.completed` event finds nothing
	 * left to do.
	 *
	 * @since 4.17.9
	 *
	 * @param \SimplePay\Vendor\Stripe\PaymentIntent $payment_intent PaymentIntent object.
	 * @return bool True if a transaction was rewritten.
	 */
	private function maybe_rewrite_from_payment_intent_checkout_session( $payment_intent ) {
		if ( ! isset( $payment_intent->metadata->simpay_form_id ) ) {
			return false;
		}

		$form = simpay_get_form( $payment_intent->metadata->simpay_form_id );

		// Only Stripe Checkout payments start as a Checkout Session placeholder.
		if ( false === $form || 'stripe_checkout' !== $form->get_display_type() ) {
			return false;
		}

		try {
			$sessions = API\CheckoutSessions\all(
				array(
					'payment_intent' => $payment_intent->id,
					'limit'          => 1,
					'expand'         => array(
						'data.customer',
					),
				),
				$form->get_api_request_args()
			);
		} catch ( Exception $e ) {
			DebugLog::log(
				sprintf(
					'Unable to find the Checkout Session of PaymentIntent %1$s: %2$s',
					$payment_intent->id,
					$e->getMessage()
				)
			);

			return false;
		}

		$session = isset( $sessions->data[0] ) ? $sessions->data[0] : null;

		if (
			! $session instanceof \SimplePay\Vendor\Stripe\Checkout\Session ||
			'payment' !== $session->mode ||
			'complete' !== $session->status
		) {
			return false;
		}

		// Prefer the Customer expanded on the PaymentIntent by the webhook.
		$customer = $payment_intent->customer instanceof \SimplePay\Vendor\Stripe\Customer
			? $payment_intent->customer
			: $session->customer;

		if ( ! $customer instanceof \SimplePay\Vendor\Stripe\Customer ) {
			return false;
		}

		$transaction = $this->transactions->get_by_object_id( $session->id );

		// Already rewritten (e.g. by `checkout.session.completed`), or unknown.
		if (
			! $transaction instanceof Transaction ||
			'checkout_session' !== $transaction->object
		) {
			return false;
		}

		$this->rewrite_from_checkout_session(
			$transaction,
			$session,
			$customer,
			$payment_intent,
			null
		);

		return true;
	}

	/**
	 * Updates a transaction's totals when receiving the `checkout.session.completed`
	 * webhook event. This is used to avoid making manual calculations for the totals
	 * when creating the original transaction.
	 *
	 * @since 4.4.6
	 *
	 * @param \SimplePay\Vendor\Stripe\Event              $event Event object.
	 * @param \SimplePay\Vendor\Stripe\Customer           $customer Customer object.
	 * @param \SimplePay\Vendor\Stripe\PaymentIntent|null $payment_intent PaymentIntent object, if available.
	 * @param \SimplePay\Vendor\Stripe\Subscription|null  $subscription Subscription object, if available.
	 * @return void
	 */
	public function update_on_checkout_session( $event, $customer, $payment_intent, $subscription ) {
		/** @var \SimplePay\Vendor\Stripe\Checkout\Session $checkout_session */
		$checkout_session = $event->data->object; // @phpstan-ignore-line
		$transaction      = $this->transactions->get_by_object_id(
			$checkout_session->id
		);

		if ( ! $transaction instanceof Transaction ) {
			return;
		}

		$this->rewrite_from_checkout_session(
			$transaction,
			$checkout_session,
			$customer,
			$payment_intent,
			$subscription
		);
	}

	/**
	 * Rewrites a `checkout_session` placeholder transaction to the resulting
	 * PaymentIntent/SetupIntent and records its status.
	 *
	 * The transaction is marked succeeded, unless it is a one-time payment
	 * whose Checkout Session is still `unpaid`. Then the PaymentIntent's own
	 * status is recorded: `requires_action` for a voucher or bank transfer
	 * that has not been paid yet, and `processing` for a bank debit (ACH
	 * Direct Debit, SEPA Direct Debit, Bacs Direct Debit) that has not cleared.
	 * `payment_intent.succeeded` marks it succeeded later.
	 *
	 * Shared by the `checkout.session.completed` webhook, the reconciler, and
	 * the payment confirmation page, so a completed Checkout Session is
	 * recorded the same way whichever of them sees it first.
	 *
	 * @since 4.17.4
	 * @since 4.17.9 Records the PaymentIntent's status for an unpaid one-time
	 *               Checkout Session. Bank debits were previously marked
	 *               succeeded as soon as the session completed.
	 * @since 4.17.9 Accepts unexpanded or missing Invoice, PaymentIntent and
	 *               PaymentMethod objects, stores the Subscription ID rather
	 *               than an expanded Subscription, and records a verified
	 *               Subscription through `_simpay_after_checkout_session_subscription`.
	 *
	 * @param \SimplePay\Core\Transaction\Transaction     $transaction Local transaction record.
	 * @param \SimplePay\Vendor\Stripe\Checkout\Session   $checkout_session Checkout Session object.
	 * @param \SimplePay\Vendor\Stripe\Customer           $customer Customer object.
	 * @param \SimplePay\Vendor\Stripe\PaymentIntent|null $payment_intent PaymentIntent object, if available.
	 * @param \SimplePay\Vendor\Stripe\Subscription|null  $subscription Subscription object, if available.
	 * @return void
	 */
	public function rewrite_from_checkout_session( $transaction, $checkout_session, $customer, $payment_intent, $subscription ) {
		$status              = 'succeeded';
		$object              = null;
		$object_id           = null;
		$payment_method_type = null;

		// One time payment.
		if (
			'payment' === $checkout_session->mode &&
			null !== $payment_intent
		) {
			$object              = 'payment_intent';
			$object_id           = $payment_intent->id;
			$payment_method_type = $this->get_payment_method_type(
				isset( $payment_intent->payment_method ) ? $payment_intent->payment_method : null
			);

			// A completed Checkout Session is not necessarily paid: a voucher
			// (e.g. OXXO) or bank transfer is paid later (`requires_action`),
			// and an ACH, SEPA or Bacs debit is still clearing (`processing`).
			// Record the PaymentIntent's status instead of "succeeded", so
			// these payments show as Processing until they clear.
			// `payment_intent.succeeded` updates it once paid.
			// See https://docs.stripe.com/checkout/fulfillment#delayed-notification.
			if (
				isset( $checkout_session->payment_status ) &&
				'unpaid' === $checkout_session->payment_status &&
				isset( $payment_intent->status ) &&
				is_string( $payment_intent->status )
			) {
				$status = $payment_intent->status;
			}

			// Recurring payment, paid today.
		} elseif (
			'subscription' === $checkout_session->mode &&
			null !== $subscription &&
			! empty( $subscription->latest_invoice ) &&
			null === $checkout_session->setup_intent
		) {
			$payment_method_type = $this->get_payment_method_type(
				isset( $subscription->default_payment_method ) ? $subscription->default_payment_method : null
			);

			$payment_intent_id = is_object( $subscription->latest_invoice )
				? InvoicePayload::get_payment_intent_id( $subscription->latest_invoice )
				: null;

			if ( null !== $payment_intent_id ) {
				$object    = 'payment_intent';
				$object_id = $payment_intent_id;
			} else {
				// Nothing was charged today (a free trial, or a 100% off
				// coupon), so the first Invoice has no PaymentIntent. Record
				// it the way `update_on_invoice()` records a free first
				// Invoice, linking the SetupIntent that collects the
				// PaymentMethod when there is one.
				$object    = 'setup_intent';
				$object_id = isset( $subscription->pending_setup_intent )
					? InvoicePayload::get_id( $subscription->pending_setup_intent )
					: null;
			}

			// Recurring payment, trial.
			// Free trials/non-payment invoices for non-Stripe Checkout payment
			// forms do not have access to the SetupIntent.
		} elseif (
			'subscription' === $checkout_session->mode &&
			null !== $subscription &&
			null !== $checkout_session->setup_intent
		) {
			$object              = 'setup_intent';
			$object_id           = is_object( $checkout_session->setup_intent )
				? $checkout_session->setup_intent->id
				: $checkout_session->setup_intent;
			$payment_method_type = $this->get_payment_method_type(
				isset( $subscription->default_payment_method ) ? $subscription->default_payment_method : null
			);
		}

		/**
		 * @var \stdClass $default_totals
		 * @property int $amount_shipping
		 * @property int $amount_discount
		 * @property int $amount_tax
		 */
		$default_totals                  = new stdClass();
		$default_totals->amount_shipping = 0;
		$default_totals->amount_discount = 0;
		$default_totals->amount_tax      = 0;

		/**
		 * @var \stdClass $totals
		 * @property int $amount_shipping
		 * @property int $amount_discount
		 * @property int $amount_tax
		 */
		$totals = null !== $checkout_session->total_details
			? $checkout_session->total_details
			: $default_totals;

		$data = array(
			'object'              => $object,
			'object_id'           => $object_id,
			'amount_total'        => $checkout_session->amount_total,
			'amount_subtotal'     => $checkout_session->amount_subtotal,
			'amount_shipping'     => $totals->amount_shipping,
			'amount_discount'     => $totals->amount_discount,
			'amount_tax'          => $totals->amount_tax,
			'payment_method_type' => $payment_method_type,
			'email'               => $customer->email,
			'customer_id'         => $customer->id,
			'subscription_id'     => InvoicePayload::get_id( $checkout_session->subscription ),
			'status'              => $status,
			'application_fee'     => $this->application_fee->has_application_fee(),
		);

		// The `object` column cannot be empty: writing null to it fails the
		// whole update. When the resulting object is not known, keep the
		// placeholder's object and ID and record everything else.
		if ( null === $object ) {
			unset( $data['object'], $data['object_id'] );
		}

		$this->transactions->update( $transaction->id, $data );

		if ( ! $this->is_verified_checkout_subscription( $checkout_session, $customer, $subscription ) ) {
			return;
		}

		/** @var \SimplePay\Vendor\Stripe\Subscription $subscription */

		// The Subscription's own Customer is usually not expanded. It is the
		// Session's Customer (verified above), so use that: an unexpanded one
		// would record the Subscription with no email.
		if ( is_string( $subscription->customer ) ) {
			$subscription->customer = $customer;
		}

		/**
		 * Fires after a completed Checkout Session in subscription mode is
		 * recorded, so its verified Subscription can be recorded too.
		 *
		 * Internal. Stripe Checkout creates the Subscription off-site. This
		 * records it from the payment confirmation page, the reconciler, or
		 * the `checkout.session.completed` webhook, whichever sees the
		 * Session first, so the Subscription is listed right away in Lite
		 * (which has no webhooks) and in Pro (whose subscription webhooks can
		 * be late or missing). Saving is serialized per Subscription, so the
		 * Pro webhooks recording it at the same time do not add a second row.
		 *
		 * @since 4.17.9
		 *
		 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Stripe Subscription.
		 * @param int                                   $form_id Payment form ID.
		 */
		do_action( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			'_simpay_after_checkout_session_subscription',
			$subscription,
			(int) $transaction->form_id
		);
	}

	/**
	 * Updates a transaction when viewing the [simpay_payment_receipt]
	 * shortcode in Lite.
	 *
	 * @since 4.4.6
	 * @deprecated 4.17.9 Use `update_on_checkout_session_confirmation()`, which
	 *                    runs in Lite and Pro.
	 *
	 * @param array<string, mixed> $payment_confirmation_data Payment confirmation data.
	 * @return void
	 */
	public function update_on_checkout_session_lite( $payment_confirmation_data ) {
		$this->update_on_checkout_session_confirmation( $payment_confirmation_data );
	}

	/**
	 * Records a completed Checkout Session, and its Subscription, when the
	 * customer views the [simpay_payment_receipt] shortcode.
	 *
	 * The Session is retrieved from Stripe with the form's secret key, never
	 * read from the request, and only a completed Session is recorded. Runs
	 * only while the transaction is still the Session's open placeholder:
	 * once recorded (here or by a webhook) later views do nothing, even when
	 * the recorded transaction keeps the Session's ID.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed> $payment_confirmation_data Payment confirmation data.
	 * @return void
	 */
	public function update_on_checkout_session_confirmation( $payment_confirmation_data ) {
		// Session ID is not available, do nothing.
		if ( ! isset( $_GET['session_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$session_id  = sanitize_text_field( wp_unslash( $_GET['session_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$transaction = $this->transactions->get_by_object_id( $session_id );

		// Transaction cannot be found, do nothing.
		if ( ! $transaction instanceof Transaction ) {
			return;
		}

		// Only the open placeholder is recorded. A recorded Session keeps its
		// ID when its payment object is not known (e.g. nothing was due), so
		// it is found again on every view: don't retrieve it again.
		if ( 'open' !== $transaction->status ) {
			return;
		}

		/** @var \SimplePay\Core\Abstracts\Form|false $form */
		$form = $payment_confirmation_data['form'];

		if ( false === $form ) {
			return;
		}

		try {
			$session = API\CheckoutSessions\retrieve(
				array(
					'id'     => $session_id,
					'expand' => array(
						'customer',
						'payment_intent.payment_method',
						'subscription.latest_invoice',
						'subscription.default_payment_method',
					),
				),
				$form->get_api_request_args()
			);
		} catch ( Exception $e ) {
			// Do nothing if Session cannot be found.
			return;
		}

		// The confirmation URL can be opened with the ID of a Session that
		// was never paid. Only a completed Session is recorded.
		if ( ! isset( $session->status ) || 'complete' !== $session->status ) {
			return;
		}

		// A completed Session always has a Customer.
		if ( ! isset( $session->customer ) || ! is_object( $session->customer ) ) {
			return;
		}

		/** @var \SimplePay\Vendor\Stripe\Customer $customer */
		$customer = $session->customer;

		/** @var \SimplePay\Vendor\Stripe\PaymentIntent|null $payment_intent */
		$payment_intent = isset( $session->payment_intent ) && is_object( $session->payment_intent )
			? $session->payment_intent
			: null;

		/** @var \SimplePay\Vendor\Stripe\Subscription|null $subscription */
		$subscription = isset( $session->subscription ) && is_object( $session->subscription )
			? $session->subscription
			: null;

		$this->rewrite_from_checkout_session(
			$transaction,
			$session,
			$customer,
			$payment_intent,
			$subscription
		);
	}

	/**
	 * Determines whether a Checkout Session's Subscription can be recorded.
	 *
	 * The objects come from Stripe (a retrieve with the form's secret key, or
	 * a verified webhook). The Subscription must be the one the completed
	 * Session created, belong to the Session's Customer, and have started:
	 * an `incomplete` Subscription has not been paid for, and is recorded
	 * later by its webhooks or the Lite re-sync once it is.
	 *
	 * @since 4.17.9
	 *
	 * @param \SimplePay\Vendor\Stripe\Checkout\Session   $checkout_session Checkout Session object.
	 * @param \SimplePay\Vendor\Stripe\Customer|mixed     $customer Session's Customer object.
	 * @param \SimplePay\Vendor\Stripe\Subscription|mixed $subscription Subscription object, if available.
	 * @return bool
	 */
	private function is_verified_checkout_subscription( $checkout_session, $customer, $subscription ) {
		if (
			'subscription' !== $checkout_session->mode ||
			! isset( $checkout_session->status ) ||
			'complete' !== $checkout_session->status ||
			! is_object( $subscription ) ||
			! isset( $subscription->id ) ||
			! is_string( $subscription->id )
		) {
			return false;
		}

		// The Subscription the Session created.
		if ( InvoicePayload::get_id( $checkout_session->subscription ) !== $subscription->id ) {
			return false;
		}

		// Owned by the Session's Customer.
		$customer_id = InvoicePayload::get_id( $customer );

		if (
			null === $customer_id ||
			! isset( $subscription->customer ) ||
			InvoicePayload::get_id( $subscription->customer ) !== $customer_id
		) {
			return false;
		}

		$status = isset( $subscription->status ) ? $subscription->status : null;

		return is_string( $status ) &&
			! in_array( $status, array( 'incomplete', 'incomplete_expired' ), true );
	}

	/**
	 * Returns the type of a PaymentMethod that may not be expanded.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $payment_method PaymentMethod object, ID, or null.
	 * @return string|null
	 */
	private function get_payment_method_type( $payment_method ) {
		if ( is_object( $payment_method ) && isset( $payment_method->type ) ) {
			return (string) $payment_method->type;
		}

		return null;
	}

	/**
	 * Updates a transaction's totals when receiving the `invoice.payment_succeeded`
	 * webhook event, only for the first invoice created for a Subscription.
	 *
	 * Subsequent invoices are handled in `self::add_on_invoice()`.
	 *
	 * @since 4.4.6
	 * @since 4.17.5 Resolves the PaymentIntent from newer Stripe API payload
	 *               shapes, and leaves the transaction unchanged when a charged
	 *               Invoice's PaymentIntent cannot be resolved.
	 *
	 * @param \SimplePay\Vendor\Stripe\Event        $event Event object.
	 * @param \SimplePay\Vendor\Stripe\Invoice      $invoice Invoice object.
	 * @param \SimplePay\Vendor\Stripe\Subscription $subscription Subscription object.
	 * @return void
	 */
	public function update_on_invoice( $event, $invoice, $subscription ) {
		// Do nothing if this invoice event was not triggered by creating a Subscription.
		// A new record will be created instead for subsequent invoices.
		if ( 'subscription_create' !== $invoice->billing_reason ) {
			return;
		}

		$transaction = $this->transactions->get_by_object_id(
			$subscription->id
		);

		if ( ! $transaction instanceof Transaction ) {
			return;
		}

		$payment_intent_id = $this->get_invoice_payment_intent_id( $invoice, $subscription );

		// A newer-shape payload can omit the PaymentIntent of an Invoice that
		// was charged. Only a free Invoice is known to have none; otherwise
		// retrieve the Invoice at the plugin's pinned API version to find it.
		if ( null === $payment_intent_id && ! $this->is_free_invoice( $invoice ) ) {
			$payment_intent_id = $this->retrieve_invoice_payment_intent_id(
				$invoice,
				$transaction
			);

			// Leave the transaction as-is rather than unlinking a charged
			// Invoice from its payment.
			if ( null === $payment_intent_id ) {
				return;
			}
		}

		// No trial, or there was a setup fee, so there is a charge.
		if ( null !== $payment_intent_id ) {
			$object    = 'payment_intent';
			$object_id = $payment_intent_id;

			// Trial and no setup fee.
			// Stripe doesn't create a SetupIntent or PaymentIntent if the first
			// invoice is free. Set to a setup_intent and do not link anything.
			// This creates slightly different behavior than trials with Stripe
			// Checkout, which do have an accessible SetupIntent.
		} else {
			$object    = 'setup_intent';
			$object_id = null;
		}

		if ( null === $invoice->total_discount_amounts ) {
			$total_discount = 0;
		} else {
			$total_discount = array_reduce(
				$invoice->total_discount_amounts,
				/**
				 * Adds a discount amount to the total discount.
				 *
				 * @since 4.4.6
				 *
				 * @param int       $total_discount Total discount, so far.
				 * @param \stdClass $discount Discount object.
				 */
				function ( $total_discount, $discount ) {
					/** @var \stdClass $discount */
					return $total_discount + $discount->amount;
				},
				0
			);
		}

		/** @var \SimplePay\Vendor\Stripe\PaymentMethod $payment_method */
		$payment_method      = $subscription->default_payment_method;
		$payment_method_type = $payment_method ? $payment_method->type : null;

		$this->transactions->update(
			$transaction->id,
			array(
				'object'              => $object,
				'object_id'           => $object_id,
				'amount_total'        => $invoice->total,
				'amount_subtotal'     => $invoice->subtotal,
				'amount_discount'     => $total_discount,
				'amount_tax'          => null === $invoice->tax
					? 0
					: $invoice->tax,
				'payment_method_type' => $payment_method_type,
				'email'               => $invoice->customer_email,
				'customer_id'         => $invoice->customer,
				'subscription_id'     => $subscription->id,
				'status'              => in_array(
					$subscription->status,
					array( 'active', 'trialing' ),
					true
				)
					? 'succeeded'
					: 'canceled',
				'application_fee'     => $this->application_fee->has_application_fee(),
			)
		);
	}

	/**
	 * Updates a transaction's status on `charge.failed`.
	 *
	 * @since 4.6.7
	 *
	 * @param \SimplePay\Vendor\Stripe\Event  $event Event object.
	 * @param \SimplePay\Vendor\Stripe\Charge $charge Charge object.
	 * @return void
	 */
	public function update_on_failed( $event, $charge ) {
		/** @var \SimplePay\Vendor\Stripe\PaymentIntent $payment_intent */
		$payment_intent = $charge->payment_intent;

		/** @var \SimplePay\Vendor\Stripe\Invoice $invoice */
		$invoice = $charge->invoice;

		// Find from a Subscription.
		if ( $invoice && $invoice->subscription ) {
			/** @var \SimplePay\Vendor\Stripe\Subscription $subscription */
			$subscription   = $invoice->subscription;
			$transaction_id = $subscription->id;

			// Find from a one time payment.
		} else {
			$transaction_id = $payment_intent->id;
		}

		$transaction = $this->transactions->get_by_object_id( $transaction_id );

		if ( ! $transaction instanceof Transaction ) {
			return;
		}

		/**
		 * @var \stdClass $payment_method_details
		 * @property string $type
		 */
		$payment_method_details = $charge->payment_method_details;

		$this->transactions->update(
			$transaction->id,
			array(
				'object'              => 'payment_intent',
				'object_id'           => $payment_intent->id,
				'status'              => $charge->status,
				'payment_method_type' => $payment_method_details->type,
			)
		);
	}

	/**
	 * Possibly decremeents available stock/inventory if the price option requires it.
	 *
	 * @since 4.6.4
	 *
	 * @param stdClass                       $object Stripe object.
	 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
	 * @param array<mixed>                   $form_data Form data generated by the client.
	 * @param array<mixed>                   $form_values Form values.
	 * @return void
	 */
	public function maybe_decrement_stock( $object, $form, $form_data, $form_values ) {
		if ( false === $form->is_managing_inventory() ) {
			return;
		}

		$behavior = $form->get_inventory_behavior();
		$prices   = $object->metadata->simpay_price_instances;
		$prices   = explode( '|', $prices );

		switch ( $behavior ) {
			case 'combined':
				$price_option       = current( $prices );
				$price_option_parts = explode( ':', $price_option );
				$quantity           = intval( $price_option_parts[1] );
				$form->adjust_inventory( 'decrement', $quantity, null );

				break;
			case 'individual':
				foreach ( $prices as $price_option ) {
					$price_option_parts = explode( ':', $price_option );
					$instance_id        = $price_option_parts[0];
					$quantity           = intval( $price_option_parts[1] );

					$form->adjust_inventory( 'decrement', $quantity, $instance_id );
				}

				break;
		}
	}

	/**
	 * Increments inventory when a payment fails to process.
	 *
	 * @since 4.6.4
	 *
	 * @param \SimplePay\Vendor\Stripe\Event  $event Webhook event.
	 * @param \SimplePay\Vendor\Stripe\Charge $charge Charge object.
	 * @return void
	 */
	public function maybe_increment_stock( $event, $charge ) {
		// Subscription.
		if ( $charge->invoice ) {
			/** @var \SimplePay\Vendor\Stripe\Invoice $invoice Expanded by event receiver. */
			$invoice = $charge->invoice;

			if ( 'subscription_create' !== $invoice->billing_reason ) {
				return;
			}

			$object = $invoice->subscription;

			// One-time.
		} else {
			$object = $charge->payment_intent;
		}

		if ( ! isset( $object->metadata->simpay_form_id ) ) {
			return;
		}

		$form = simpay_get_form( $object->metadata->simpay_form_id );

		if ( false === $form ) {
			return;
		}

		if ( ! isset( $object->metadata->simpay_price_instances ) ) {
			return;
		}

		$prices = $object->metadata->simpay_price_instances;
		$prices = explode( '|', $prices );

		foreach ( $prices as $price_option ) {
			$price_option_parts = explode( ':', $price_option );
			$instance_id        = $price_option_parts[0];
			$quantity           = intval( $price_option_parts[1] );

			$form->adjust_inventory( 'increment', $quantity, $instance_id );
		}
	}

	/**
	 * Retrieves an Invoice, with its PaymentIntent and PaymentMethod expanded,
	 * at the plugin's pinned Stripe API version.
	 *
	 * @since 4.17.5
	 *
	 * @param \SimplePay\Vendor\Stripe\Invoice $invoice Invoice object.
	 * @param \SimplePay\Core\Abstracts\Form   $form Payment form.
	 * @return \SimplePay\Vendor\Stripe\Invoice
	 */
	private function retrieve_invoice_with_payment_method( $invoice, $form ) {
		return API\Invoices\retrieve(
			array(
				'id'     => (string) $invoice->id,
				'expand' => array(
					'payment_intent.payment_method',
				),
			),
			$form->get_api_request_args()
		);
	}

	/**
	 * Determines if an Invoice required no payment, so Stripe created no
	 * PaymentIntent for it (e.g. a trial without a setup fee).
	 *
	 * `amount_due` accounts for any customer credit balance applied; `total`
	 * is used when it is not present.
	 *
	 * @since 4.17.5
	 *
	 * @param \SimplePay\Vendor\Stripe\Invoice $invoice Invoice object.
	 * @return bool
	 */
	private function is_free_invoice( $invoice ) {
		if ( isset( $invoice->amount_due ) && is_numeric( $invoice->amount_due ) ) {
			return 0 >= (int) $invoice->amount_due;
		}

		if ( isset( $invoice->total ) && is_numeric( $invoice->total ) ) {
			return 0 >= (int) $invoice->total;
		}

		return false;
	}

	/**
	 * Returns the PaymentIntent ID of a Subscription's first Invoice by
	 * retrieving the Invoice at the plugin's pinned API version.
	 *
	 * @since 4.17.5
	 *
	 * @param \SimplePay\Vendor\Stripe\Invoice        $invoice Invoice object.
	 * @param \SimplePay\Core\Transaction\Transaction $transaction Transaction being updated.
	 * @return string|null PaymentIntent ID, or null if it cannot be resolved.
	 */
	private function retrieve_invoice_payment_intent_id( $invoice, $transaction ) {
		$form = simpay_get_form( $transaction->form_id );

		if ( false === $form ) {
			DebugLog::log(
				sprintf(
					'Could not resolve the PaymentIntent for Invoice %s: form %d not found.',
					(string) $invoice->id,
					(int) $transaction->form_id
				)
			);

			return null;
		}

		try {
			$retrieved_invoice = $this->retrieve_invoice_with_payment_method(
				$invoice,
				$form
			);
		} catch ( Exception $e ) {
			DebugLog::log(
				sprintf(
					'Could not retrieve Invoice %s to resolve its PaymentIntent: %s',
					(string) $invoice->id,
					$e->getMessage()
				)
			);

			return null;
		}

		$payment_intent_id = InvoicePayload::get_payment_intent_id( $retrieved_invoice );

		if ( null === $payment_intent_id ) {
			DebugLog::log(
				sprintf(
					'Invoice %s has an amount due but no PaymentIntent.',
					(string) $invoice->id
				)
			);
		}

		return $payment_intent_id;
	}

	/**
	 * Returns the PaymentIntent ID for an Invoice, supporting both the legacy
	 * and newer Stripe API payload shapes.
	 *
	 * Newer-shape webhook payloads do not include `payments` unless expanded,
	 * so when the payload carries no PaymentIntent this falls back to the
	 * Subscription's `latest_invoice`, which is retrieved at the plugin's
	 * pinned API version (legacy shape) when it is the same Invoice.
	 *
	 * @since 4.17.5
	 *
	 * @param \SimplePay\Vendor\Stripe\Invoice           $invoice Invoice object.
	 * @param \SimplePay\Vendor\Stripe\Subscription|null $subscription Subscription object.
	 * @return string|null
	 */
	private function get_invoice_payment_intent_id( $invoice, $subscription = null ) {
		$payment_intent_id = InvoicePayload::get_payment_intent_id( $invoice );

		if ( null !== $payment_intent_id ) {
			return $payment_intent_id;
		}

		if (
			! isset( $subscription->latest_invoice ) ||
			! is_object( $subscription->latest_invoice ) ||
			! isset( $subscription->latest_invoice->id, $invoice->id ) ||
			$subscription->latest_invoice->id !== $invoice->id
		) {
			return null;
		}

		return InvoicePayload::get_payment_intent_id( $subscription->latest_invoice );
	}
}
