<?php
/**
 * Payment Methods: Pending payment instructions
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2022, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.9
 */

namespace SimplePay\Core\PaymentMethods;

use Exception;
use SimplePay\Core\Abstracts\Form;
use SimplePay\Core\API;
use SimplePay\Core\EventManagement\SubscriberInterface;
use SimplePay\Core\Utils\DebugLog;

/**
 * PendingPaymentInstructions class.
 *
 * A voucher (Boleto, Konbini, Multibanco, OXXO) or bank transfer payment is
 * not complete when the customer reaches the payment confirmation page: the
 * PaymentIntent stays `requires_action` until the customer pays, possibly
 * days later. The configured confirmation message ("Thank you. Your payment
 * of ... has been received.") would be wrong, so it is replaced with the
 * details the customer needs to complete the payment, read from the
 * PaymentIntent's `next_action`.
 *
 * Once the customer pays, Stripe sends `payment_intent.succeeded` and the
 * regular confirmation message (and emails) apply. If the voucher expires or
 * the payment is canceled first, a "payment not completed" notice is shown.
 *
 * The payment confirmation data caches the Customer's PaymentIntents for a
 * day, so a pending PaymentIntent is retrieved again before it is used, for
 * the confirmation page and the emails alike. It is retrieved at most once
 * per request, because the confirmation data is read more than once per page.
 *
 * @since 4.17.9
 */
class PendingPaymentInstructions implements SubscriberInterface {

	/**
	 * PaymentIntents retrieved again in this request, keyed by ID. `false`
	 * records a failed retrieval, so it is not attempted again.
	 *
	 * `get_confirmation_data()` isn't memoized and applies
	 * `simpay_payment_confirmation_data` on every call: a receipt shortcode
	 * reads it twice, a payment page three times.
	 *
	 * @since 4.17.9
	 *
	 * @var array<string, \SimplePay\Vendor\Stripe\PaymentIntent|false>
	 */
	private static $refreshed_payment_intents = array();

	/**
	 * Payment method types looked up in this request for `processing`
	 * PaymentIntents whose type the PaymentIntent does not show, keyed by
	 * PaymentIntent ID. `false` records a failed lookup.
	 *
	 * @since 4.17.9
	 *
	 * @var array<string, string|false>
	 */
	private static $payment_method_types = array();

	/**
	 * Forgets the PaymentIntents retrieved again in this request.
	 *
	 * @since 4.17.9
	 *
	 * @return void
	 */
	public static function reset_refreshed_payment_intents() {
		self::$refreshed_payment_intents = array();
		self::$payment_method_types      = array();
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_subscribed_events() {
		return array(
			'simpay_payment_confirmation_data'    => array(
				'maybe_refresh_payment_intent',
				20,
			),
			// Run after the per-form confirmation message (priority 99).
			'simpay_payment_confirmation_content' => array(
				'maybe_replace_confirmation_content',
				100,
				2,
			),
		);
	}

	/**
	 * Retrieves a pending voucher or bank transfer PaymentIntent again,
	 * without the cache, before it is used in the payment confirmation data.
	 *
	 * `get_confirmation_data()` caches the Customer's PaymentIntents for a
	 * day. Without this, a customer returning after paying (or the receipt
	 * email sent once the payment succeeds) would still see the payment as
	 * pending, and a partially funded bank transfer would show a stale amount
	 * remaining. Other PaymentIntents (e.g. card payments) are left as is.
	 *
	 * Each PaymentIntent is retrieved at most once per request; later calls
	 * reuse the result, including a failed retrieval.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $payment_confirmation_data Payment confirmation data.
	 * @return mixed
	 */
	public function maybe_refresh_payment_intent( $payment_confirmation_data ) {
		if (
			! is_array( $payment_confirmation_data ) ||
			empty( $payment_confirmation_data['paymentintents'] ) ||
			! is_array( $payment_confirmation_data['paymentintents'] ) ||
			! isset( $payment_confirmation_data['form'] ) ||
			! $payment_confirmation_data['form'] instanceof Form
		) {
			return $payment_confirmation_data;
		}

		$key            = array_key_first( $payment_confirmation_data['paymentintents'] );
		$payment_intent = self::to_array(
			$payment_confirmation_data['paymentintents'][ $key ]
		);

		if (
			! isset( $payment_intent['status'], $payment_intent['id'] ) ||
			! in_array( $payment_intent['status'], array( 'requires_action', 'processing' ), true ) ||
			! is_string( $payment_intent['id'] ) ||
			'' === $payment_intent['id'] ||
			(
				null === self::get_async_payment_method_type( $payment_intent ) &&
				! self::may_be_processing_voucher( $payment_intent )
			)
		) {
			return $payment_confirmation_data;
		}

		$payment_intent_id = $payment_intent['id'];

		if ( ! array_key_exists( $payment_intent_id, self::$refreshed_payment_intents ) ) {
			try {
				self::$refreshed_payment_intents[ $payment_intent_id ] = API\PaymentIntents\retrieve(
					$payment_intent_id,
					$payment_confirmation_data['form']->get_api_request_args()
				);
			} catch ( Exception $e ) {
				self::$refreshed_payment_intents[ $payment_intent_id ] = false;

				DebugLog::log(
					sprintf(
						'Unable to retrieve PaymentIntent %1$s for the payment confirmation: %2$s',
						$payment_intent_id,
						$e->getMessage()
					)
				);
			}
		}

		// Use the cached PaymentIntent rather than showing nothing if it
		// could not be retrieved.
		if ( false !== self::$refreshed_payment_intents[ $payment_intent_id ] ) {
			$payment_confirmation_data['paymentintents'][ $key ] = self::$refreshed_payment_intents[ $payment_intent_id ];
		}

		self::maybe_look_up_payment_method_type(
			$payment_confirmation_data['paymentintents'][ $key ],
			$payment_confirmation_data['form']
		);

		return $payment_confirmation_data;
	}

	/**
	 * Determines if a `processing` PaymentIntent may be a voucher payment whose
	 * payment method type the PaymentIntent does not show.
	 *
	 * A voucher PaymentIntent becomes `processing` once the voucher can no
	 * longer be paid (it expired), whether or not the customer paid it, and
	 * has no `next_action` then. Its payment method is not expanded, so when
	 * the form offered more than one payment method type, the type is only
	 * known by looking the payment method up.
	 *
	 * @since 4.17.9
	 *
	 * @param array<mixed> $payment_intent PaymentIntent, as an array.
	 * @return bool
	 */
	private static function may_be_processing_voucher( $payment_intent ) {
		if (
			! isset( $payment_intent['status'] ) ||
			'processing' !== $payment_intent['status']
		) {
			return false;
		}

		$types = array_filter(
			self::get_array( $payment_intent, 'payment_method_types' ),
			'is_string'
		);

		return array() !== array_intersect( $types, AsyncPaymentMethods::VOUCHER_TYPES );
	}

	/**
	 * Looks up the payment method type of a `processing` PaymentIntent that
	 * may be a voucher payment, once per request.
	 *
	 * The PaymentIntent itself is left as is: the payment confirmation smart
	 * tags read its `payment_method` as an ID.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed                          $payment_intent PaymentIntent.
	 * @param \SimplePay\Core\Abstracts\Form $form Payment form.
	 * @return void
	 */
	private static function maybe_look_up_payment_method_type( $payment_intent, $form ) {
		$payment_intent = self::to_array( $payment_intent );

		if (
			! isset( $payment_intent['id'], $payment_intent['payment_method'] ) ||
			! is_string( $payment_intent['id'] ) ||
			! is_string( $payment_intent['payment_method'] ) ||
			'' === $payment_intent['payment_method'] ||
			! self::may_be_processing_voucher( $payment_intent ) ||
			null !== self::get_async_payment_method_type( $payment_intent ) ||
			array_key_exists( $payment_intent['id'], self::$payment_method_types )
		) {
			return;
		}

		try {
			$payment_method = API\PaymentMethods\retrieve(
				$payment_intent['payment_method'],
				$form->get_api_request_args()
			);

			self::$payment_method_types[ $payment_intent['id'] ] = isset( $payment_method->type ) && is_string( $payment_method->type )
				? $payment_method->type
				: false;
		} catch ( Exception $e ) {
			self::$payment_method_types[ $payment_intent['id'] ] = false;

			DebugLog::log(
				sprintf(
					'Unable to retrieve PaymentMethod %1$s for the payment confirmation: %2$s',
					$payment_intent['payment_method'],
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Returns the voucher payment method type of a PaymentIntent that is
	 * `processing`: the voucher can no longer be paid, and Stripe has not yet
	 * confirmed whether it was paid in time.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $payment_intent PaymentIntent.
	 * @return string|null Stripe payment method type, or null if the payment is
	 *                     not a processing voucher payment.
	 */
	public static function get_processing_voucher_type( $payment_intent ) {
		$payment_intent = self::to_array( $payment_intent );

		if (
			! isset( $payment_intent['status'] ) ||
			'processing' !== $payment_intent['status']
		) {
			return null;
		}

		$type = self::get_async_payment_method_type( $payment_intent );

		if (
			null === $type &&
			isset( $payment_intent['id'] ) &&
			is_string( $payment_intent['id'] ) &&
			isset( self::$payment_method_types[ $payment_intent['id'] ] )
		) {
			$type = self::$payment_method_types[ $payment_intent['id'] ];
		}

		return is_string( $type ) && AsyncPaymentMethods::is_voucher_type( $type ) ? $type : null;
	}

	/**
	 * Replaces the payment confirmation content with the instructions needed
	 * to complete a pending voucher or bank transfer payment, or with a notice
	 * if the payment was not completed (e.g. the voucher expired).
	 *
	 * @since 4.17.9
	 *
	 * @param string               $content Payment confirmation content.
	 * @param array<string, mixed> $payment_confirmation_data Payment confirmation data.
	 * @return string
	 */
	public function maybe_replace_confirmation_content( $content, $payment_confirmation_data ) {
		if (
			! is_array( $payment_confirmation_data ) ||
			empty( $payment_confirmation_data['paymentintents'] ) ||
			! is_array( $payment_confirmation_data['paymentintents'] )
		) {
			return $content;
		}

		$payment_intent = current( $payment_confirmation_data['paymentintents'] );
		$instructions   = self::get_instructions( $payment_intent );

		if ( null !== $instructions ) {
			return self::render( $instructions );
		}

		$incomplete_type = self::get_incomplete_payment_method_type( $payment_intent );

		if ( null !== $incomplete_type ) {
			return self::render_incomplete( $incomplete_type );
		}

		$processing_type = self::get_processing_voucher_type( $payment_intent );

		if ( null !== $processing_type ) {
			return self::render_processing( $processing_type );
		}

		return $content;
	}

	/**
	 * Returns the payment method type of a voucher or bank transfer payment
	 * that was not completed: the voucher expired, the payment failed, or the
	 * PaymentIntent was canceled.
	 *
	 * The PaymentIntent no longer has a `next_action`, and returns to
	 * `requires_payment_method` (or is `canceled`), so the default "payment
	 * received" confirmation message would be wrong.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $payment_intent PaymentIntent.
	 * @return string|null Stripe payment method type, or null if the payment is
	 *                     not an incomplete voucher or bank transfer payment.
	 */
	public static function get_incomplete_payment_method_type( $payment_intent ) {
		$payment_intent = self::to_array( $payment_intent );

		if (
			! isset( $payment_intent['status'] ) ||
			! in_array( $payment_intent['status'], array( 'requires_payment_method', 'canceled' ), true )
		) {
			return null;
		}

		return self::get_async_payment_method_type( $payment_intent );
	}

	/**
	 * Returns the payment method type of a voucher or bank transfer payment
	 * that has not been received yet.
	 *
	 * The payment is pending while the PaymentIntent is `requires_action`
	 * with a voucher or bank transfer `next_action`. A voucher PaymentIntent
	 * is also `processing` once the voucher can no longer be paid, whether or
	 * not the customer paid it, until Stripe confirms the payment.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $payment_intent PaymentIntent.
	 * @return string|null Stripe payment method type, or null if the payment is
	 *                     not a pending voucher or bank transfer payment.
	 */
	public static function get_pending_payment_method_type( $payment_intent ) {
		$payment_intent = self::to_array( $payment_intent );

		if ( ! isset( $payment_intent['status'] ) ) {
			return null;
		}

		switch ( $payment_intent['status'] ) {
			case 'requires_action':
				return self::get_async_payment_method_type( $payment_intent );
			case 'processing':
				// Includes a payment method type looked up for the payment
				// confirmation data, when the PaymentIntent doesn't show it.
				return self::get_processing_voucher_type( $payment_intent );
			default:
				return null;
		}
	}

	/**
	 * Returns the voucher or bank transfer payment method type used (or
	 * attempted) by a PaymentIntent.
	 *
	 * Checked in order: the `next_action` type, the expanded payment method,
	 * the payment method of the last payment error (set when a voucher
	 * expires), then a single allowed payment method type.
	 *
	 * @since 4.17.9
	 *
	 * @param array<mixed> $payment_intent PaymentIntent, as an array.
	 * @return string|null Stripe payment method type, or null if the payment
	 *                     method type is unknown or not asynchronous.
	 */
	private static function get_async_payment_method_type( $payment_intent ) {
		$next_action        = self::get_array( $payment_intent, 'next_action' );
		$payment_method     = self::get_array( $payment_intent, 'payment_method' );
		$last_payment_error = self::get_array( $payment_intent, 'last_payment_error' );
		$last_error_method  = self::get_array( $last_payment_error, 'payment_method' );
		$types              = self::get_array( $payment_intent, 'payment_method_types' );
		$type               = null;

		if ( isset( $next_action['type'] ) && is_string( $next_action['type'] ) ) {
			$type = array_search(
				$next_action['type'],
				AsyncPaymentMethods::NEXT_ACTION_TYPES,
				true
			);

			// Another next action, e.g. 3D Secure for a card.
			if ( false === $type ) {
				return null;
			}
		} elseif ( isset( $payment_method['type'] ) ) {
			$type = $payment_method['type'];
		} elseif ( isset( $last_error_method['type'] ) ) {
			$type = $last_error_method['type'];
		} elseif ( 1 === count( $types ) ) {
			$type = reset( $types );
		}

		if (
			! is_string( $type ) ||
			! isset( AsyncPaymentMethods::NEXT_ACTION_TYPES[ $type ] )
		) {
			return null;
		}

		return $type;
	}

	/**
	 * Returns the instructions needed to complete a pending voucher or bank
	 * transfer payment.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $payment_intent PaymentIntent.
	 * @return array{
	 *   payment_method_type: string,
	 *   currency: string,
	 *   amount: int,
	 *   amount_remaining: int,
	 *   expires_at: int|null,
	 *   url: string,
	 *   pdf: string,
	 *   details: array<string, string>
	 * }|null Instructions, or null if the payment is not a pending voucher or
	 *        bank transfer payment.
	 */
	public static function get_instructions( $payment_intent ) {
		$payment_intent = self::to_array( $payment_intent );

		if (
			! isset( $payment_intent['status'], $payment_intent['next_action'] ) ||
			'requires_action' !== $payment_intent['status'] ||
			! is_array( $payment_intent['next_action'] ) ||
			! isset( $payment_intent['next_action']['type'] ) ||
			! is_string( $payment_intent['next_action']['type'] )
		) {
			return null;
		}

		$next_action_type    = $payment_intent['next_action']['type'];
		$payment_method_type = array_search(
			$next_action_type,
			AsyncPaymentMethods::NEXT_ACTION_TYPES,
			true
		);

		if (
			false === $payment_method_type ||
			! isset( $payment_intent['next_action'][ $next_action_type ] ) ||
			! is_array( $payment_intent['next_action'][ $next_action_type ] )
		) {
			return null;
		}

		$next_action = $payment_intent['next_action'][ $next_action_type ];
		$currency    = isset( $payment_intent['currency'] ) ? (string) $payment_intent['currency'] : '';
		$amount      = isset( $payment_intent['amount'] ) ? (int) $payment_intent['amount'] : 0;

		$amount_remaining = isset( $next_action['amount_remaining'] ) && is_numeric( $next_action['amount_remaining'] )
			? (int) $next_action['amount_remaining']
			: $amount;

		// OXXO uses `expires_after`, the other vouchers `expires_at`.
		$expires_at = null;

		foreach ( array( 'expires_at', 'expires_after' ) as $expires_key ) {
			if (
				isset( $next_action[ $expires_key ] ) &&
				is_numeric( $next_action[ $expires_key ] ) &&
				(int) $next_action[ $expires_key ] > 0
			) {
				$expires_at = (int) $next_action[ $expires_key ];
				break;
			}
		}

		$url = '';

		foreach ( array( 'hosted_voucher_url', 'hosted_instructions_url' ) as $url_key ) {
			if ( isset( $next_action[ $url_key ] ) && is_string( $next_action[ $url_key ] ) ) {
				$url = esc_url_raw( $next_action[ $url_key ], array( 'https' ) );
				break;
			}
		}

		$pdf = isset( $next_action['pdf'] ) && is_string( $next_action['pdf'] )
			? esc_url_raw( $next_action['pdf'], array( 'https' ) )
			: '';

		return array(
			'payment_method_type' => (string) $payment_method_type,
			'currency'            => $currency,
			'amount'              => $amount,
			'amount_remaining'    => $amount_remaining,
			'expires_at'          => $expires_at,
			'url'                 => $url,
			'pdf'                 => $pdf,
			'details'             => self::get_details( (string) $payment_method_type, $next_action ),
		);
	}

	/**
	 * Returns the labelled details (e.g. a voucher number or bank account
	 * number) to show for a pending payment.
	 *
	 * @since 4.17.9
	 *
	 * @param string               $payment_method_type Stripe payment method type.
	 * @param array<string, mixed> $next_action The `next_action.{type}` data.
	 * @return array<string, string> Values keyed by label.
	 */
	private static function get_details( $payment_method_type, $next_action ) {
		$fields = array();

		switch ( $payment_method_type ) {
			case 'boleto':
				$fields = array(
					'number' => __( 'Boleto number', 'stripe' ),
				);
				break;
			case 'oxxo':
				$fields = array(
					'number' => __( 'Reference number', 'stripe' ),
				);
				break;
			case 'multibanco':
				$fields = array(
					'entity'    => __( 'Entity', 'stripe' ),
					'reference' => __( 'Reference', 'stripe' ),
				);
				break;
			case 'customer_balance':
				$fields = array(
					'reference' => __( 'Reference', 'stripe' ),
				);
				break;
		}

		$details = self::get_labelled_values( $next_action, $fields );

		if ( 'konbini' === $payment_method_type ) {
			return $details + self::get_konbini_store_details( $next_action );
		}

		if (
			'customer_balance' !== $payment_method_type ||
			! isset( $next_action['financial_addresses'] ) ||
			! is_array( $next_action['financial_addresses'] )
		) {
			return $details;
		}

		// Bank account details. Each financial address holds its details
		// under a key matching its type, e.g. `iban` or `aba`.
		$bank_fields = array(
			'account_holder_name' => __( 'Account holder', 'stripe' ),
			'bank_name'           => __( 'Bank name', 'stripe' ),
			'branch_name'         => __( 'Branch name', 'stripe' ),
			'account_type'        => __( 'Account type', 'stripe' ),
			'account_number'      => __( 'Account number', 'stripe' ),
			'routing_number'      => __( 'Routing number', 'stripe' ),
			'sort_code'           => __( 'Sort code', 'stripe' ),
			'iban'                => __( 'IBAN', 'stripe' ),
			'bic'                 => __( 'BIC', 'stripe' ),
			'clabe'               => __( 'CLABE', 'stripe' ),
			'swift_code'          => __( 'SWIFT code', 'stripe' ),
		);

		foreach ( $next_action['financial_addresses'] as $address ) {
			if (
				! is_array( $address ) ||
				! isset( $address['type'] ) ||
				! is_string( $address['type'] ) ||
				! isset( $address[ $address['type'] ] ) ||
				! is_array( $address[ $address['type'] ] )
			) {
				continue;
			}

			// Later addresses don't overwrite values (e.g. the same account
			// number listed for ACH and wire transfers).
			$details += self::get_labelled_values(
				$address[ $address['type'] ],
				$bank_fields
			);
		}

		return $details;
	}

	/**
	 * Returns the confirmation number and payment code for each Konbini store
	 * chain, so the customer can pay at the store without the hosted voucher.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed> $next_action The `next_action.konbini_display_details` data.
	 * @return array<string, string> Values keyed by label.
	 */
	private static function get_konbini_store_details( $next_action ) {
		if ( ! isset( $next_action['stores'] ) || ! is_array( $next_action['stores'] ) ) {
			return array();
		}

		$store_names = array(
			'familymart' => __( 'FamilyMart', 'stripe' ),
			'lawson'     => __( 'Lawson', 'stripe' ),
			'ministop'   => __( 'Ministop', 'stripe' ),
			'seicomart'  => __( 'Seicomart', 'stripe' ),
		);

		$details = array();

		foreach ( $store_names as $store => $store_name ) {
			if ( ! isset( $next_action['stores'][ $store ] ) || ! is_array( $next_action['stores'][ $store ] ) ) {
				continue;
			}

			$details += self::get_labelled_values(
				$next_action['stores'][ $store ],
				array(
					'confirmation_number' => sprintf(
						/* translators: %s Konbini store chain name. */
						__( '%s confirmation number', 'stripe' ),
						$store_name
					),
					'payment_code'        => sprintf(
						/* translators: %s Konbini store chain name. */
						__( '%s payment code', 'stripe' ),
						$store_name
					),
				)
			);
		}

		return $details;
	}

	/**
	 * Returns the non-empty scalar values of the given fields, keyed by label.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed>  $values Values.
	 * @param array<string, string> $fields Labels keyed by field.
	 * @return array<string, string>
	 */
	private static function get_labelled_values( $values, $fields ) {
		$labelled = array();

		foreach ( $fields as $field => $label ) {
			if (
				! isset( $values[ $field ] ) ||
				! is_scalar( $values[ $field ] ) ||
				'' === (string) $values[ $field ]
			) {
				continue;
			}

			$labelled[ $label ] = (string) $values[ $field ];
		}

		return $labelled;
	}

	/**
	 * Renders the instructions needed to complete a pending payment.
	 *
	 * The output replaces the confirmation content before smart tags are
	 * parsed, so values are escaped here and no smart tags are used.
	 *
	 * @since 4.17.9
	 *
	 * @param array<string, mixed> $instructions Instructions returned by `get_instructions()`.
	 * @return string
	 */
	public static function render( $instructions ) {
		/** @var string $payment_method_type */
		$payment_method_type = $instructions['payment_method_type'];
		/** @var string $currency */
		$currency = $instructions['currency'];
		/** @var int $amount */
		$amount = $instructions['amount'];
		/** @var int $amount_remaining */
		$amount_remaining = $instructions['amount_remaining'];
		/** @var int|null $expires_at */
		$expires_at = $instructions['expires_at'];
		/** @var string $url */
		$url = $instructions['url'];
		/** @var string $pdf */
		$pdf = $instructions['pdf'];
		/** @var array<string, string> $details */
		$details = $instructions['details'];

		$method_name = self::get_payment_method_name( $payment_method_type );

		$html = '<div class="simpay-pending-payment-instructions">';

		$html .= '<p>' . esc_html__(
			'Thank you. Your order has been received, but your payment is not complete yet.',
			'stripe'
		) . '</p>';

		if ( AsyncPaymentMethods::BANK_TRANSFER_TYPE === $payment_method_type ) {
			if ( $amount_remaining < $amount ) {
				$instruction = sprintf(
					/* translators: %s Amount remaining to be paid. */
					__( 'We have received part of your payment. To complete it, transfer the remaining %s to the bank account below.', 'stripe' ),
					simpay_format_currency( $amount_remaining, $currency )
				);
			} else {
				$instruction = sprintf(
					/* translators: %s Amount to be paid. */
					__( 'To complete your payment, transfer %s to the bank account below. Include the reference so your payment can be matched to your order.', 'stripe' ),
					simpay_format_currency( $amount_remaining, $currency )
				);
			}
		} elseif ( null !== $expires_at ) {
			$instruction = sprintf(
				/* translators: %1$s Amount to be paid. %2$s Payment method name. %3$s Expiration date. */
				__( 'To complete your payment of %1$s, pay your %2$s voucher before %3$s.', 'stripe' ),
				simpay_format_currency( $amount_remaining, $currency ),
				$method_name,
				wp_date(
					get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
					$expires_at
				)
			);
		} else {
			$instruction = sprintf(
				/* translators: %1$s Amount to be paid. %2$s Payment method name. */
				__( 'To complete your payment of %1$s, pay your %2$s voucher.', 'stripe' ),
				simpay_format_currency( $amount_remaining, $currency ),
				$method_name
			);
		}

		$html .= '<p>' . esc_html( $instruction ) . '</p>';

		if ( ! empty( $details ) ) {
			$html .= '<ul>';

			foreach ( $details as $label => $value ) {
				$html .= sprintf(
					'<li><strong>%1$s:</strong> %2$s</li>',
					esc_html( $label ),
					esc_html( $value )
				);
			}

			$html .= '</ul>';
		}

		$links = array();

		if ( '' !== $url ) {
			$links[] = sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( $url ),
				esc_html__( 'View payment instructions', 'stripe' )
			);
		}

		if ( '' !== $pdf ) {
			$links[] = sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( $pdf ),
				esc_html__( 'Download voucher (PDF)', 'stripe' )
			);
		}

		if ( ! empty( $links ) ) {
			$html .= '<p>' . implode( ' | ', $links ) . '</p>';
		}

		$html .= '<p>' . esc_html__(
			'Your payment will be confirmed once it has been received, which can take a few days.',
			'stripe'
		) . '</p>';

		$html .= '</div>';

		/**
		 * Filters the instructions shown on the payment confirmation page for a
		 * pending voucher or bank transfer payment.
		 *
		 * @since 4.17.9
		 *
		 * @param string               $html Instructions HTML.
		 * @param array<string, mixed> $instructions Instructions returned by
		 *                                           `PendingPaymentInstructions::get_instructions()`.
		 */
		$html = apply_filters( 'simpay_pending_payment_instructions', $html, $instructions );

		return is_string( $html ) ? $html : '';
	}

	/**
	 * Renders the notice shown when a voucher or bank transfer payment was not
	 * completed.
	 *
	 * @since 4.17.9
	 *
	 * @param string $payment_method_type Stripe payment method type.
	 * @return string
	 */
	public static function render_incomplete( $payment_method_type ) {
		$html = '<div class="simpay-pending-payment-instructions simpay-incomplete-payment">';

		$html .= '<p>' . esc_html__( 'Your payment was not completed.', 'stripe' ) . '</p>';

		if ( AsyncPaymentMethods::BANK_TRANSFER_TYPE === $payment_method_type ) {
			$notice = __( 'Your bank transfer was not received in full before the payment expired or was canceled. Please try again, or contact us if you already sent the transfer.', 'stripe' );
		} else {
			$notice = sprintf(
				/* translators: %s Payment method name. */
				__( 'Your %s voucher expired or was canceled before it was paid. Please try again.', 'stripe' ),
				self::get_payment_method_name( $payment_method_type )
			);
		}

		$html .= '<p>' . esc_html( $notice ) . '</p>';
		$html .= '</div>';

		/**
		 * Filters the notice shown on the payment confirmation page when a
		 * voucher or bank transfer payment was not completed (e.g. the voucher
		 * expired).
		 *
		 * @since 4.17.9
		 *
		 * @param string $html Notice HTML.
		 * @param string $payment_method_type Stripe payment method type.
		 */
		$html = apply_filters( 'simpay_incomplete_payment_notice', $html, $payment_method_type );

		return is_string( $html ) ? $html : '';
	}

	/**
	 * Renders the notice shown while Stripe confirms whether an expired
	 * voucher was paid in time.
	 *
	 * @since 4.17.9
	 *
	 * @param string $payment_method_type Stripe payment method type.
	 * @return string
	 */
	public static function render_processing( $payment_method_type ) {
		$html = '<div class="simpay-pending-payment-instructions simpay-processing-payment">';

		$html .= '<p>' . esc_html__( 'Thank you. Your order has been received, but your payment is not confirmed yet.', 'stripe' ) . '</p>';

		$html .= '<p>' . esc_html(
			sprintf(
				/* translators: %s Payment method name. */
				__( 'Your %s voucher can no longer be paid, and we are waiting to hear whether it was paid before it expired. This can take a few days.', 'stripe' ),
				self::get_payment_method_name( $payment_method_type )
			)
		) . '</p>';

		$html .= '<p>' . esc_html__( 'If it was paid, your payment will be confirmed. If it was not, the payment will not be completed.', 'stripe' ) . '</p>';
		$html .= '</div>';

		/**
		 * Filters the notice shown on the payment confirmation page while Stripe
		 * confirms whether an expired voucher was paid in time.
		 *
		 * @since 4.17.9
		 *
		 * @param string $html Notice HTML.
		 * @param string $payment_method_type Stripe payment method type.
		 */
		$html = apply_filters( 'simpay_processing_payment_notice', $html, $payment_method_type );

		return is_string( $html ) ? $html : '';
	}

	/**
	 * Returns the display name of a payment method type.
	 *
	 * @since 4.17.9
	 *
	 * @param string $payment_method_type Stripe payment method type.
	 * @return string
	 */
	private static function get_payment_method_name( $payment_method_type ) {
		$payment_method = get_payment_method( $payment_method_type );

		return false !== $payment_method && ! empty( $payment_method->nicename )
			? $payment_method->nicename
			: ucwords( str_replace( '_', ' ', $payment_method_type ) );
	}

	/**
	 * Returns an array value of an array, or an empty array.
	 *
	 * @since 4.17.9
	 *
	 * @param array<mixed> $values Values.
	 * @param string       $key Key.
	 * @return array<mixed>
	 */
	private static function get_array( $values, $key ) {
		return isset( $values[ $key ] ) && is_array( $values[ $key ] )
			? $values[ $key ]
			: array();
	}

	/**
	 * Converts a Stripe object (or array) to an array, recursively.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $value Value.
	 * @return array<mixed>
	 */
	private static function to_array( $value ) {
		if ( is_object( $value ) && method_exists( $value, 'toArray' ) ) {
			$value = $value->toArray();
		}

		if ( is_object( $value ) ) {
			$value = json_decode( (string) wp_json_encode( $value ), true );
		}

		return is_array( $value ) ? $value : array();
	}
}
