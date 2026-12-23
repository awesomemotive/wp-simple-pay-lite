<?php
/**
 * Payment Methods: Asynchronous (voucher and bank transfer) payment methods
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2022, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.9
 */

namespace SimplePay\Core\PaymentMethods;

/**
 * AsyncPaymentMethods class.
 *
 * Single source of truth for payment methods that are confirmed by the
 * customer outside of the checkout flow, possibly days later:
 *
 * - Vouchers (Boleto, Konbini, Multibanco, OXXO): the customer pays a
 *   voucher in cash or through their bank.
 * - Bank transfers (`customer_balance`): the customer pushes funds to a
 *   virtual bank account.
 *
 * The PaymentIntent stays `requires_action` until the customer pays, and
 * `next_action` holds the details the customer needs to pay.
 *
 * @since 4.17.9
 */
class AsyncPaymentMethods {

	/**
	 * Stripe payment method types of voucher-based payment methods.
	 *
	 * @since 4.17.9
	 *
	 * @var string[]
	 */
	const VOUCHER_TYPES = array(
		'boleto',
		'konbini',
		'multibanco',
		'oxxo',
	);

	/**
	 * Stripe payment method type of bank transfers.
	 *
	 * @since 4.17.9
	 *
	 * @var string
	 */
	const BANK_TRANSFER_TYPE = 'customer_balance';

	/**
	 * PaymentIntent `next_action.type` values that hold the instructions a
	 * customer needs to complete an asynchronous payment, keyed by the Stripe
	 * payment method type.
	 *
	 * @since 4.17.9
	 *
	 * @var array<string, string>
	 */
	const NEXT_ACTION_TYPES = array(
		'boleto'           => 'boleto_display_details',
		'konbini'          => 'konbini_display_details',
		'multibanco'       => 'multibanco_display_details',
		'oxxo'             => 'oxxo_display_details',
		'customer_balance' => 'display_bank_transfer_instructions',
	);

	/**
	 * Countries whose IBAN Stripe can issue for EUR bank transfers.
	 *
	 * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-payment_method_options-customer_balance-bank_transfer-eu_bank_transfer-country
	 * @since 4.17.9
	 *
	 * @var string[]
	 */
	const EU_BANK_TRANSFER_COUNTRIES = array(
		'be',
		'de',
		'es',
		'fr',
		'ie',
		'nl',
	);

	/**
	 * Determines if a Stripe payment method type is a voucher.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $payment_method_type Stripe payment method type.
	 * @return bool
	 */
	public static function is_voucher_type( $payment_method_type ) {
		return is_string( $payment_method_type ) &&
			in_array( $payment_method_type, self::VOUCHER_TYPES, true );
	}

	/**
	 * Returns the domestic bank transfer funding types, keyed by Stripe
	 * account country, then by currency.
	 *
	 * Only domestic combinations are offered. Cross-border bank transfers
	 * (e.g. EUR or GBP on a US account) require a bank transfer account to be
	 * added to each Customer in the Stripe Dashboard first, so they can't be
	 * offered on a payment form.
	 *
	 * @link https://docs.stripe.com/payments/bank-transfers#eligibility-and-availability
	 * @link https://docs.stripe.com/payments/bank-transfers/accept-a-payment
	 * @since 4.17.9
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function get_bank_transfer_types() {
		$types = array(
			'gb' => array(
				'gbp' => 'gb_bank_transfer',
			),
			'jp' => array(
				'jpy' => 'jp_bank_transfer',
			),
			'mx' => array(
				'mxn' => 'mx_bank_transfer',
			),
			'us' => array(
				'usd' => 'us_bank_transfer',
			),
		);

		foreach ( self::EU_BANK_TRANSFER_COUNTRIES as $country ) {
			$types[ $country ] = array(
				'eur' => 'eu_bank_transfer',
			);
		}

		ksort( $types );

		return $types;
	}

	/**
	 * Returns the Stripe account countries that can offer bank transfers.
	 *
	 * @since 4.17.9
	 *
	 * @return string[]
	 */
	public static function get_bank_transfer_countries() {
		return array_keys( self::get_bank_transfer_types() );
	}

	/**
	 * Returns the currencies a Stripe account country can accept bank
	 * transfers in.
	 *
	 * @since 4.17.9
	 *
	 * @param mixed $account_country Stripe account country.
	 * @return string[] Lowercase currency codes. Empty if the country can't
	 *                  offer bank transfers.
	 */
	public static function get_bank_transfer_currencies( $account_country ) {
		$account_country = is_string( $account_country )
			? strtolower( trim( $account_country ) )
			: '';
		$types           = self::get_bank_transfer_types();

		if ( ! isset( $types[ $account_country ] ) ) {
			return array();
		}

		return array_keys( $types[ $account_country ] );
	}

	/**
	 * Returns the `payment_method_options[customer_balance]` value Stripe
	 * requires to charge a bank transfer, for an account country and
	 * currency.
	 *
	 * @link https://docs.stripe.com/payments/bank-transfers/accept-a-payment
	 * @since 4.17.9
	 *
	 * @param mixed $account_country Stripe account country.
	 * @param mixed $currency Payment currency.
	 * @return array<string, mixed>|null Options, or null if the combination
	 *                                   can't be charged with a bank transfer.
	 */
	public static function get_bank_transfer_options( $account_country, $currency ) {
		$account_country = is_string( $account_country )
			? strtolower( trim( $account_country ) )
			: '';
		$currency        = is_string( $currency ) ? strtolower( trim( $currency ) ) : '';
		$types           = self::get_bank_transfer_types();

		if ( ! isset( $types[ $account_country ][ $currency ] ) ) {
			return null;
		}

		$type = $types[ $account_country ][ $currency ];

		$bank_transfer = array(
			'type' => $type,
		);

		// EUR transfers are made to an IBAN issued in the account's country.
		if ( 'eu_bank_transfer' === $type ) {
			$bank_transfer['eu_bank_transfer'] = array(
				'country' => strtoupper( $account_country ),
			);
		}

		$options = array(
			'funding_type'  => 'bank_transfer',
			'bank_transfer' => $bank_transfer,
		);

		/**
		 * Filters the `payment_method_options[customer_balance]` value used
		 * to charge a bank transfer.
		 *
		 * @since 4.17.9
		 *
		 * @param array<string, mixed> $options Bank transfer options.
		 * @param string               $account_country Lowercase Stripe account country.
		 * @param string               $currency Lowercase payment currency.
		 */
		$options = apply_filters(
			'simpay_bank_transfer_payment_method_options',
			$options,
			$account_country,
			$currency
		);

		return is_array( $options ) ? $options : null;
	}
}
