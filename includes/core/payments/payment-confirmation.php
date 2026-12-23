<?php
/**
 * Payment confirmation
 *
 * @package SimplePay\Core\Payments\Payment_Confirmation
 * @copyright Copyright (c) 2022, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 3.6.0
 */

namespace SimplePay\Core\Payments\Payment_Confirmation;

use SimplePay\Core\API;
use SimplePay\Core\Emails;
use SimplePay\Core\Utils\DebugLog;
use SimplePay\Vendor\Stripe\Customer;
use SimplePay\Vendor\Stripe\Exception\InvalidArgumentException;
use SimplePay\Vendor\Stripe\Exception\InvalidRequestException;
use SimplePay\Vendor\Stripe\Exception\RateLimitException;
use SimplePay\Vendor\Stripe\Stripe;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs action(s) related to viewing a payment confirmation.
 *
 * @since 4.6.4
 *
 * @param array $payment_confirmation_data {
 *   Contextual information about this payment confirmation.
 *
 *   @type \SimplePay\Vendor\Stripe\Customer                  $customer
 *                                                            Stripe Customer
 *   @type \SimplePay\Core\Abstracts\Form                     $form
 *                                                            Payment form.
 *   @type array<\SimplePay\Core\Vendor\Stripe\Subscription>  $subscriptions
 *                                                            The Customer's latest Subscriptions (limit 1).
 *   @type array<\SimplePay\Core\Vendor\Stripe\PaymentIntent> $paymentintents
 *                                                            The Customer's latest PaymentIntents (limit 1).
 * }
 * @return void
 */
function do_confirmation_actions( $payment_confirmation_data ) {
	/**
	 * Internal hook to allow legacy hooks that rely on "complete" payments.
	 *
	 * @since 3.6.0
	 *
	 * @param array $payment_confirmation_data {
	 *   Contextual information about this payment confirmation.
	 *
	 *   @type \SimplePay\Vendor\Stripe\Customer                  $customer
	 *                                                            Stripe Customer
	 *   @type \SimplePay\Core\Abstracts\Form                     $form
	 *                                                            Payment form.
	 *   @type array<\SimplePay\Core\Vendor\Stripe\Subscription>  $subscriptions
	 *                                                            The Customer's latest Subscriptions (limit 1).
	 *   @type array<\SimplePay\Core\Vendor\Stripe\PaymentIntent> $paymentintents
	 *                                                            The Customer's latest PaymentIntents (limit 1).
	 * }
	 * @param \SimplePay\Core\Abstracts\Form                      $form Payment form.
	 * @param array<string, mixed>                                $_GET $_GET data.
	 */
	do_action(
		'_simpay_payment_confirmation', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$payment_confirmation_data,
		$payment_confirmation_data['form'],
		$_GET // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	);

	if ( ! empty( $payment_confirmation_data['paymentintents'] ) ) {
		$objects     = $payment_confirmation_data['paymentintents'];
		$object_type = 'payment_intent';
	} else {
		$objects     = $payment_confirmation_data['subscriptions'];
		$object_type = 'subscription';
	}

	if ( empty( $objects ) ) {
		return;
	}

	// Retrieve the most current object associated with the Customer.
	//
	// @todo In the future, if multiple purchases can be associated with a single
	// Customer, this will need to pull a more specific item to check.
	$object = current( $objects );

	// Flag/action used to ensure this only runs once.
	$flag = 'simpay_payment_receipt_viewed';

	// Do nothing if the object has already been tracked as viewed.
	//
	// PaymentIntents are created with the flag set to an empty string, so an
	// empty value means the receipt has not been viewed yet.
	if ( ! empty( $object->metadata->$flag ) ) {
		return;
	}

	// The confirmation data is read through a cache (see `get_confirmation_data()`),
	// so a repeat view can receive a stale copy of the object that does not yet
	// include the flag written below. A local marker covers that window.
	$viewed_marker = get_receipt_viewed_marker_key( $object->id );

	if ( false !== get_transient( $viewed_marker ) ) {
		return;
	}

	// Update the purchase object, marking it as viewed.
	$update = array(
		'metadata' => array(
			$flag => time(),
		),
	);

	// The receipt has already been rendered by the time this runs, so a failed
	// update must not replace it with an error. Leave the receipt unmarked so a
	// later view can try again.
	try {
		switch ( $object_type ) {
			case 'payment_intent':
				API\PaymentIntents\update(
					$object->id,
					$update,
					$payment_confirmation_data['form']->get_api_request_args()
				);
				break;

			case 'subscription':
				API\Subscriptions\update(
					$object->id,
					$update,
					$payment_confirmation_data['form']->get_api_request_args()
				);
				break;
		}
	} catch ( \Exception $e ) {
		Stripe::getLogger()->error(
			sprintf(
				/* translators: %1$s Stripe object ID. %2$s Error message. */
				__(
					'Unable to mark the payment receipt for "%1$s" as viewed, so the simpay_payment_receipt_viewed action did not run. It will be retried on the next view: %2$s',
					'stripe'
				),
				$object->id,
				$e->getMessage()
			)
		);

		return;
	}

	// Outlives the one-day API cache, after which fresh data carries the flag.
	set_transient( $viewed_marker, time(), 2 * DAY_IN_SECONDS );

	/**
	 * Performs an action the first time a payment receipt is viewed. This will
	 * not be called when a payment receipt for a specific purchase is visited again.
	 *
	 * @since 4.6.4
	 *
	 * @param array $payment_confirmation_data {
	 *   Contextual information about this payment confirmation.
	 *
	 *   @type \SimplePay\Vendor\Stripe\Customer                  $customer
	 *                                                            Stripe Customer
	 *   @type \SimplePay\Core\Abstracts\Form                     $form
	 *                                                            Payment form.
	 *   @type array<\SimplePay\Core\Vendor\Stripe\Subscription>  $subscriptions
	 *                                                            Subscriptions associated with the Customer.
	 *   @type array<\SimplePay\Core\Vendor\Stripe\PaymentIntent> $paymentintents
	 *                                                            PaymentIntents associated with the Customer.
	 * }
	 */
	do_action( $flag, $payment_confirmation_data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
}

/**
 * Returns the transient key that marks a purchase's receipt as viewed locally.
 *
 * @since 4.17.8
 *
 * @param string $object_id Stripe PaymentIntent or Subscription ID.
 * @return string
 */
function get_receipt_viewed_marker_key( $object_id ) {
	return 'simpay_receipt_viewed_' . md5( (string) $object_id );
}

/**
 * Retrieves relevant payment confirmation data from a \SimplePay\Vendor\Stripe\Checkout\Session
 * or \SimplePay\Vendor\Stripe\Customer ID.
 *
 * @since 3.6.6
 * @since 4.0.0 Allow a Payment Form ID to be explicitely set.
 * @since 4.17.9 Returns no data when the Customer or Checkout Session can't be
 *               found, or the Checkout Session has no Customer. Other Stripe
 *               API errors are still thrown: use `get_current_confirmation_data()`
 *               where they must not be.
 *
 * @param bool|string $customer_id Customer ID to retrieve. Default false.
 * @param bool|string $session_id Session ID to retrieve. Default false.
 * @param bool|int    $form_id Form ID. Default false.
 * @throws RateLimitException If Stripe rate limits a request. Other Stripe API
 *                            errors, except an unknown or invalid ID, are
 *                            thrown as well.
 * @return array {
 *   Contextual information about this payment confirmation.
 *
 *   @type \SimplePay\Vendor\Stripe\Customer                  $customer
 *                                                            Stripe Customer
 *   @type \SimplePay\Core\Abstracts\Form                     $form
 *                                                            Payment form.
 *   @type array<\SimplePay\Core\Vendor\Stripe\Subscription>  $subscriptions
 *                                                            Subscriptions associated with the Customer.
 *   @type array<\SimplePay\Core\Vendor\Stripe\PaymentIntent> $paymentintents
 *                                                            PaymentIntents associated with the Customer.
 * }
 */
function get_confirmation_data( $customer_id = false, $session_id = false, $form_id = false ) {
	$payment_confirmation_data = array();

	// Find the used Payment Form via the URL.
	$form_id = isset( $_GET['form_id'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		? absint( $_GET['form_id'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		: $form_id;

	if ( false === $form_id ) {
		return $payment_confirmation_data;
	}

	/**
	 * Filters the ID of the form to retrieve.
	 *
	 * @since 3.6.2
	 *
	 * @param int   $form_id ID of the form the payment was created from.
	 * @param array $payment_confirmation_data Array of data to send to the Payment Confirmation smart tags.
	 */
	$form_id = apply_filters(
		'simpay_payment_confirmation_form_id',
		$form_id,
		$payment_confirmation_data
	);

	$form = simpay_get_form( $form_id );

	if ( false === $form ) {
		return $payment_confirmation_data;
	}

	// Attach form to confirmation data.
	$payment_confirmation_data['form'] = $form;

	// Check for a Checkout Session ID or Customer ID.
	// This area blurs the lines between Lite/Pro code since Lite can only use Checkout Session.
	$session_id  = isset( $_GET['session_id'] ) ? sanitize_text_field( wp_unslash( $_GET['session_id'] ) ) : $session_id; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$customer_id = isset( $_GET['customer_id'] ) ? sanitize_text_field( wp_unslash( $_GET['customer_id'] ) ) : $customer_id; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	// Do nothing if we can't find a Checkout Session or Customer to reference.
	if ( ! ( $session_id || $customer_id ) ) {
		return $payment_confirmation_data;
	}

	$is_cache = ! isset( $_GET['subscription_key'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	// Using the available identifier, find the relevant customer.
	//
	// The IDs come from the URL, so they may not exist (or not in this
	// Stripe account or mode). Stripe rejects them with an invalid request
	// error, which means there is no payment to confirm. Other errors (rate
	// limits, outages) are left to the caller: a webhook should fail so
	// Stripe retries it.
	try {
		if ( $session_id ) {
			$session = API\CheckoutSessions\retrieve(
				array(
					'id'     => $session_id,
					'expand' => array(
						'customer',
						'line_items',
					),
				),
				$form->get_api_request_args(),
				array(
					'cached' => $is_cache,
				)
			);

			$payment_confirmation_data['checkout_session'] = $session;

			$customer = $session->customer;
		} else {
			$customer = API\Customers\retrieve(
				array(
					'id' => $customer_id,
				),
				$form->get_api_request_args(),
				array(
					'cached' => $is_cache,
				)
			);
		}
	} catch ( RateLimitException $e ) {
		// Extends InvalidRequestException, but the ID may well exist.
		throw $e;
	} catch ( InvalidRequestException $e ) {
		log_missing_confirmation_record( $e->getMessage() );

		return array();
	} catch ( InvalidArgumentException $e ) {
		log_missing_confirmation_record( $e->getMessage() );

		return array();
	}

	// A Checkout Session can be created without a Customer, e.g. in payment
	// mode. The payment can't be looked up, so there is nothing to confirm.
	if ( ! $customer instanceof Customer ) {
		log_missing_confirmation_record(
			sprintf(
				'No Customer found for %s.',
				$session_id ? $session_id : $customer_id
			)
		);

		return array();
	}

	$payment_confirmation_data['customer'] = $customer;

	// Retrieve the PaymentIntent the Customer is linked to.
	$paymentintents = API\PaymentIntents\all(
		apply_filters(
			'simpay_get_confirmation_data_payment_intent_args',
			array(
				'customer' => $customer->id,
				'limit'    => 1,
			)
		),
		$form->get_api_request_args(),
		array(
			'cached' => $is_cache,
		)
	);

	if ( $paymentintents ) {
		$payment_confirmation_data['paymentintents'] = $paymentintents->data;
	}

	/**
	 * Filters the payment confirmation data.
	 *
	 * @since 3.6.0
	 *
	 * @param array $payment_confirmation_data Array of data to send to the Payment Confirmation smart tags.
	 */
	$payment_confirmation_data = apply_filters( 'simpay_payment_confirmation_data', $payment_confirmation_data );

	return $payment_confirmation_data;
}

/**
 * Retrieves the payment confirmation data for the current request (the IDs in
 * the URL), without throwing.
 *
 * The data is read while WordPress loads (e.g. on `init` and `parse_request`),
 * where an uncaught Stripe API error shows WordPress's critical error page.
 * Any error is logged and treated as "no payment confirmation data", so the
 * page shows its normal "no payment record" state.
 *
 * @since 4.17.9
 *
 * @return array Payment confirmation data (see `get_confirmation_data()`), or
 *               an empty array.
 */
function get_current_confirmation_data() {
	try {
		return get_confirmation_data();
	} catch ( \Exception $e ) {
		log_missing_confirmation_record( $e->getMessage() );

		return array();
	}
}

/**
 * Logs why the payment confirmation data could not be retrieved.
 *
 * @since 4.17.9
 *
 * @param string $reason Reason, e.g. a Stripe API error message.
 * @return void
 */
function log_missing_confirmation_record( $reason ) {
	DebugLog::log(
		sprintf(
			'Unable to retrieve the payment confirmation data: %s',
			$reason
		)
	);
}

/**
 * Returns the default Payment Confirmation message for "One-Time Amount" payments.
 *
 * @since 4.0.0
 *
 * @return string
 */
function get_one_time_amount_message_default() {
	$license   = simpay_get_license();
	$is_lite   = $license->is_lite();
	$has_email = false;

	if ( false === $is_lite ) {
		$email = new Emails\Email\PaymentConfirmationEmail();

		// Check the one-time toggle specifically: this message is only shown
		// for one-time payments, and the confirmation email can be enabled for
		// subscriptions while disabled for one-time payments.
		$has_email = $email->is_enabled_for_payment_type( 'one_time' );
	}

	$message = '';

	if ( true === $has_email ) {
		$message = sprintf(
			/* translators: %s: Total amount */
			esc_html__( 'Thank you. Your payment of %s has been received. Please check your email for additional information.', 'stripe' ),
			'{total-amount}'
		);
	} else {
		$message = sprintf(
			/* translators: %s: Total amount */
			esc_html__( 'Thank you. Your payment of %s has been received.', 'stripe' ),
			'{total-amount}'
		);

	}

	return $message;
}

/**
 * Retrieves the default confirmation content set in Settings > Payment Confirmation.
 *
 * @since 3.6.0
 *
 * @return string
 */
function get_content() {
	$payment_confirmation_data = get_confirmation_data();

	if ( isset( $payment_confirmation_data['checkout_session'] ) && isset( $payment_confirmation_data['checkout_session']['mode'] ) && 'subscription' === $payment_confirmation_data['checkout_session']['mode'] ) {
		$content = simpay_get_setting(
			'subscription_details',
			get_subscription_message_default()
		);
	} else {
		$content = simpay_get_setting(
			'one_time_payment_details',
			get_one_time_amount_message_default()
		);
	}

	$display_options = array();

	/**
	 * Filters the Payment Confirmation editor content.
	 *
	 * @since 3.0.0
	 * @deprecated 3.6.0
	 *
	 * @param string $content Editor content.
	 * @param string $type Editor type. one_time, subscription, or trial.
	 * @param array  $display_options Content display options.
	 */
	$content = apply_filters_deprecated(
		'simpay_get_editor_content',
		array(
			$content,
			'one_time',
			$display_options,
		),
		'3.6.0',
		'simpay_payment_confirmation_content'
	);

	return $content;
}

/**
 * Creates a generic error message shown when the confirmation page is
 * reached but the relevant records are unable to be retrieved.
 *
 * @since 3.6.0
 *
 * @return string
 */
function get_error() {
	$message = wpautop( esc_html__( 'Unable to locate payment record.', 'stripe' ) );

	/**
	 * Filter the error message shown when a Payment Confirmation cannot be created.
	 *
	 * @since unknown
	 *
	 * @param string Error message.
	 */
	return apply_filters( 'simpay_charge_error_message', $message );
}

/**
 * Returns the default Payment Confirmation message for "Subscription" payments.
 *
 * @since 4.0.0
 *
 * @return string
 */
function get_subscription_message_default() {
	$email = new Emails\Email\PaymentConfirmationEmail();

	// Check the subscription toggle specifically: this message is only shown
	// for subscriptions, and the confirmation email can be enabled for
	// one-time payments while disabled for subscriptions.
	$has_email = $email->is_enabled_for_payment_type( 'subscription' );
	$message   = '';

	if ( true === $has_email ) {
		$message = sprintf(
			/* translators: %1$s: Total amount, %2$s: Recurring amount, %3$s: Next invoice date */
			esc_html__( 'Thank you. Your payment of %1$s has been received and your subscription has been activated. You will be charged %2$s from %3$s. Please check your email for additional information.', 'stripe' ),
			'{total-amount}',
			'{recurring-amount}',
			'{next-invoice-date}'
		);
	} else {
		$message = sprintf(
			/* translators: %1$s: Total amount, %2$s: Recurring amount, %3$s: Next invoice date */
			esc_html__( 'Thank you. Your payment of %1$s has been received and your subscription has been activated. You will be charged %2$s from %3$s.', 'stripe' ),
			'{total-amount}',
			'{recurring-amount}',
			'{next-invoice-date}'
		);
	}

	return $message;
}
