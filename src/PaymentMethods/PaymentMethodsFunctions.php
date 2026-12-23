<?php
/**
 * Payment Methods: Functions
 *
 * @package SimplePay\Core\PaymentMethods
 * @copyright Copyright (c) 2022, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 3.8.0
 * @version 4.16.0 Moved from legacy code.
 */

namespace SimplePay\Core\PaymentMethods;

use SimplePay\Core\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns a list of registered Payment Methods.
 *
 * @since 3.8.0
 *
 * @return array<string, \SimplePay\Core\PaymentMethods\PaymentMethod> List of Payment Methods.
 */
function get_payment_methods(): array {
	$payment_methods = Utils\get_collection( 'payment-methods' );

	if ( false === $payment_methods ) {
		return array();
	}

	return $payment_methods->get_items();
}

/**
 * Returns a Payment Method.
 *
 * @since 3.8.0
 *
 * @param string $payment_method_id ID of the registered Payment Method.
 * @return \SimplePay\Core\PaymentMethods\PaymentMethod|false Payment Method if found, otherwise `false`.
 */
function get_payment_method( $payment_method_id ) {
	$payment_methods = Utils\get_collection( 'payment-methods' );

	if ( false === $payment_methods ) {
		return false;
	}

	$item = $payment_methods->get_item( $payment_method_id );
	if ( false === $item || ! $item instanceof \SimplePay\Core\PaymentMethods\PaymentMethod ) {
		return false;
	}
	return $item;
}


/**
 * Retrieves saved Payment Methods for a specific form.
 *
 * @since 3.8.0
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @return \SimplePay\Core\PaymentMethods\PaymentMethod[] List of Payment Methods.
 */
function get_form_payment_methods( $form ) {
	$payment_form = 'stripe_checkout' === $form->get_display_type()
			? 'stripe-checkout'
			: 'stripe-elements';

	$payment_methods = simpay_get_filtered(
		'payment_methods',
		simpay_get_saved_meta( $form->id, '_payment_methods', array() ),
		$form->id
	);

	// Form hasn't been updated since 3.8.0.
	if ( empty( $payment_methods ) ) {
		$payment_methods = array(
			'card' => array(
				'id' => 'card',
			),
		);
		// Use saved Payment Methods for Payment Form.
	} elseif ( is_array( $payment_methods ) && isset( $payment_methods[ $payment_form ] ) && is_array( $payment_methods[ $payment_form ] ) ) {
			$payment_methods = $payment_methods[ $payment_form ];
	} else {
		$payment_methods = array();
	}

	$payment_methods = array_map(
		/**
		 * Attach saved Payment Method settings to the \SimplePay\Core\PaymentMethods\PaymentMethod.
		 *
		 * @since 3.8.0
		 *
		 * @param array $payment_method Saved Payment Method data.
		 * @return false|\SimplePay\Core\PaymentMethods\PaymentMethod Payment Method object if available
		 *                                                             otherwise false.
		 */
		function ( $payment_method ) {
			if ( ! is_array( $payment_method ) || ! isset( $payment_method['id'] ) ) {
				return false;
			}

			$payment_method_obj = get_payment_method( (string) $payment_method['id'] );

			if ( false === $payment_method_obj ) {
				return false;
			}

			$payment_method_obj->config = is_array( $payment_method ) ? $payment_method : array();

			return $payment_method_obj;
		},
		is_array( $payment_methods ) ? $payment_methods : array()
	);

	// Ensure at least one Payment Method is enabled.
	// Giropay might have been disabled due to deprecation.
	$payment_methods = array_filter( $payment_methods );

	if ( empty( $payment_methods ) ) {
		$payment_methods[] = get_payment_method( 'card' );
	}

	return array_filter(
		$payment_methods,
		function ( $payment_method ) {
			return is_object( $payment_method ) && is_a( $payment_method, 'SimplePay\\Core\\PaymentMethods\\PaymentMethod' );
		}
	);
}

/**
 * Returns a list of payment method IDs (slugs) that are enabled for a specific form.
 *
 * @since 4.6.0
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @return string[] List of payment method IDs.
 */
function get_form_payment_method_ids( $form ) {
	$allowed_payment_methods = get_form_payment_methods( $form );

	return array_reduce(
		$allowed_payment_methods,
		function ( array $carry, $payment_method ) {
			switch ( $payment_method->id ) {
				case 'sepa-debit':
					$id = 'sepa_debit';
					break;
				case 'ach-debit':
					$id = 'us_bank_account';
					break;
				case 'afterpay-clearpay':
					$id = 'afterpay_clearpay';
					break;
				default:
					$id = $payment_method->id;
			}

			array_push( $carry, $id );

			return $carry;
		},
		array()
	);
}

/**
 * Determines if Link by Stripe is enabled for an on-site payment form.
 *
 * Link is enabled per form via the Email field's "Enable Link" setting. It
 * only applies to on-site (Payment Element) forms; Stripe Checkout manages
 * Link itself.
 *
 * @since 4.17.6
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @return bool
 */
function is_form_link_enabled( $form ) {
	return has_on_site_email_field( $form, __NAMESPACE__ . '\\is_email_field_link_enabled' );
}

/**
 * Determines if Link by Stripe is offered as a payment method on a payment
 * form, not only as saved payment details for returning Link customers.
 *
 * The Email field's "Offer Link sign-up and bank payments" setting adds
 * `link` to the payment method types. That lets new customers sign up for
 * Link, and it also makes Stripe show Link's bank funding source (a "Bank"
 * tab) on card-only forms. Stripe offers no way to keep the first without the
 * second, so the setting is off by default.
 *
 * @since 4.17.9
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @return bool
 */
function is_form_link_payment_method_enabled( $form ) {
	return has_on_site_email_field(
		$form,
		__NAMESPACE__ . '\\is_email_field_link_payment_method_enabled'
	);
}

/**
 * Determines if a payment form's "Disable Stripe Link" setting is on.
 *
 * The `_disable_stripe_link` meta is override-only: it is `yes` only when the
 * merchant chose to hide Link. Missing meta (or `no`) leaves Link on, as
 * Stripe Checkout does by default.
 *
 * @since 4.17.9
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @return bool
 */
function is_form_stripe_link_disabled( $form ) {
	return 'yes' === simpay_get_saved_meta( $form->id, '_disable_stripe_link', 'no' );
}

/**
 * Determines if a Payment Element outside the payment form, such as the
 * Update Payment Method page, may offer Link by Stripe for a form's
 * customers.
 *
 * On-site forms follow the Email field's "Offer Saved Payment Methods"
 * setting. Stripe Checkout forms offer Link unless "Disable Stripe Link" is
 * on, so their customers keep Link when they update a payment method.
 *
 * @since 4.17.9
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @return bool
 */
function is_form_link_wallet_enabled( $form ) {
	if ( 'stripe_checkout' === $form->get_display_type() ) {
		return ! is_form_stripe_link_disabled( $form );
	}

	return is_form_link_enabled( $form );
}

/**
 * Determines if an on-site payment form has an Email field whose settings
 * pass the given check. Stripe Checkout forms always return false: Checkout
 * manages Link itself.
 *
 * @since 4.17.9
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @param callable                       $check Receives an Email field's settings, returns bool.
 * @return bool
 */
function has_on_site_email_field( $form, $check ) {
	if ( 'stripe_checkout' === $form->get_display_type() ) {
		return false;
	}

	/** @var array<string, array<int|string, array<string, mixed>>> $custom_fields */
	$custom_fields = simpay_get_saved_meta( $form->id, '_custom_fields', array() );

	if ( ! isset( $custom_fields['email'] ) || ! is_array( $custom_fields['email'] ) ) {
		return false;
	}

	foreach ( $custom_fields['email'] as $field ) {
		if ( is_array( $field ) && $check( $field ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Determines if an Email field's settings have Link by Stripe enabled.
 *
 * @since 4.17.6
 *
 * @param array<string, mixed> $settings Email field settings.
 * @return bool
 */
function is_email_field_link_enabled( $settings ) {
	return isset( $settings['link'] ) &&
		is_array( $settings['link'] ) &&
		isset( $settings['link']['enabled'] ) &&
		'yes' === $settings['link']['enabled'];
}

/**
 * Determines if an Email field's settings offer Link by Stripe as a payment
 * method (Link sign-up and Link's bank payments). Requires Link to be enabled
 * on the field.
 *
 * @since 4.17.9
 *
 * @param array<string, mixed> $settings Email field settings.
 * @return bool
 */
function is_email_field_link_payment_method_enabled( $settings ) {
	return is_email_field_link_enabled( $settings ) &&
		is_array( $settings['link'] ) &&
		isset( $settings['link']['payment_method'] ) &&
		'yes' === $settings['link']['payment_method'];
}

/**
 * Retrieves saved Payment Method settings for a specific form.
 *
 * @since 3.9.0
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @param string                         $payment_method Payment Method ID.
 * @return array<string, mixed> List of Payment Method settings.
 */
function get_form_payment_method_settings( $form, $payment_method ) {
	$payment_form = 'stripe_checkout' === $form->get_display_type()
			? 'stripe-checkout'
			: 'stripe-elements';

	// Reset payment method IDs to WP Simple Pay IDs, not Stripe IDs.
	// i.e us_bank_account back to ach-debit.
	switch ( $payment_method ) {
		case 'sepa_debit':
			$payment_method = 'sepa-debit';
			break;
		case 'us_bank_account':
			$payment_method = 'ach-debit';
			break;
		case 'afterpay_clearpay':
			$payment_method = 'afterpay-clearpay';
			break;
		default:
			$payment_method = $payment_method;
	}

	$payment_methods = simpay_get_filtered(
		'payment_methods',
		simpay_get_saved_meta( $form->id, '_payment_methods', array() ),
		$form->id
	);

	// Form hasn't been updated since 3.8.0.
	if ( empty( $payment_methods ) ) {
		$payment_methods = array(
			'card' => array(
				'id' => 'card',
			),
		);
		// Use saved Payment Methods for Payment Form.
	} elseif ( is_array( $payment_methods ) && isset( $payment_methods[ $payment_form ] ) && is_array( $payment_methods[ $payment_form ] ) ) {
			$payment_methods = $payment_methods[ $payment_form ];
	} else {
		$payment_methods = array();
	}

	if ( ! is_array( $payment_methods ) ) {
		return array();
	}

	if ( ! isset( $payment_methods[ $payment_method ] ) || ! is_array( $payment_methods[ $payment_method ] ) ) {
		return array();
	}

	return $payment_methods[ $payment_method ];
}

/**
 * Determines the amount needed to recover fees for a specific form's payment
 * method configuration.
 *
 * @since 4.6.6
 *
 * @param \SimplePay\Core\Abstracts\Form $form Payment Form.
 * @param string                         $payment_method_id Payment Method ID.
 * @param int                            $amount Amount to recover fees for.
 * @param bool                           $include_fixed_amount Whether to include the fixed amount in the total.
 *                                                             This is helpful for subscriptions with multiple
 *                                                             line items.
 * @return int
 */
function get_form_payment_method_fee_recovery_amount(
	$form,
	$payment_method_id,
	$amount,
	$include_fixed_amount = true
): int {
	$tax_status = get_post_meta( $form->id, '_tax_status', true );

	if ( 'none' !== $tax_status ) {
		return 0;
	}

	$payment_method_settings = get_form_payment_method_settings(
		$form,
		$payment_method_id
	);

	if (
		! is_array( $payment_method_settings ) ||
		! isset( $payment_method_settings['fee_recovery'] ) ||
		! is_array( $payment_method_settings['fee_recovery'] ) ||
		! isset( $payment_method_settings['fee_recovery']['enabled'] ) ||
		'yes' !== $payment_method_settings['fee_recovery']['enabled']
	) {
		return 0;
	}

	$fixed   = $include_fixed_amount
		? ( isset( $payment_method_settings['fee_recovery']['amount'] ) ? $payment_method_settings['fee_recovery']['amount'] : 0 )
		: 0;
	$percent = isset( $payment_method_settings['fee_recovery']['percent'] ) ? $payment_method_settings['fee_recovery']['percent'] : 0;

	return (int) round( ( $amount + $fixed ) / ( 1 - ( $percent / 100 ) ) - $amount );
}

/**
 * Returns the per-currency transaction amount limits for payment method types
 * that Stripe only accepts within a specific amount range.
 *
 * WP Simple Pay sends an explicit `payment_method_types` list to Stripe, so a
 * payment method whose amount range does not include the payment amount must
 * be removed before the intent is created. Otherwise Stripe rejects the
 * entire intent, which blocks every payment method on the form.
 *
 * Keys are Stripe payment method types (e.g. `afterpay_clearpay`). Each entry
 * contains:
 *
 * - `limits`: Limits keyed by lowercase currency code. The `*` key applies to
 *   any currency without its own entry. Each limit may define an inclusive
 *   `min` and/or `max`, in the currency's smallest unit (cents for two-decimal
 *   currencies, whole units for zero-decimal currencies).
 * - `basis`: Optional. The server-side amount that is compared: `amount` (the
 *   total charged, default) or `unit_amount` (the price option's unit amount).
 *   The frontend always compares the total due today.
 *
 * @link https://docs.stripe.com/payments/afterpay-clearpay#payment-options
 * @link https://docs.stripe.com/payments/zip
 * @link https://docs.stripe.com/payments/alma
 * @link https://docs.stripe.com/payments/boleto
 * @link https://docs.stripe.com/payments/oxxo
 * @link https://docs.stripe.com/payments/konbini
 * @link https://docs.stripe.com/payments/multibanco
 * @link https://docs.stripe.com/payments/bizum
 * @link https://docs.stripe.com/payments/twint
 * @link https://docs.stripe.com/payments/eps
 * @link https://docs.stripe.com/payments/satispay
 * @link https://docs.stripe.com/payments/mb-way
 * @link https://docs.stripe.com/payments/paynow
 * @link https://docs.stripe.com/payments/paypay
 * @link https://docs.stripe.com/payments/pay-by-bank
 * @since 4.17.5
 *
 * @return array<string, array<string, mixed>>
 */
function get_payment_method_amount_limits(): array {
	$limits = array(
		// Affirm has historically required a unit amount of at least 100.00.
		'affirm'            => array(
			'basis'  => 'unit_amount',
			'limits' => array(
				'*' => array(
					'min' => 10000,
				),
			),
		),
		// Afterpay/Clearpay transaction ranges, as published by Stripe.
		'afterpay_clearpay' => array(
			'basis'  => 'amount',
			'limits' => array(
				'aud' => array(
					'min' => 100,
					'max' => 400000,
				),
				'cad' => array(
					'min' => 100,
					'max' => 200000,
				),
				'gbp' => array(
					'min' => 100,
					'max' => 120000,
				),
				'nzd' => array(
					'min' => 100,
					'max' => 400000,
				),
				'usd' => array(
					'min' => 100,
					'max' => 400000,
				),
			),
		),
		// Zip transaction ranges, as published by Stripe.
		'zip'               => array(
			'basis'  => 'amount',
			'limits' => array(
				'aud' => array(
					'min' => 100,
					'max' => 5000000,
				),
				'usd' => array(
					'min' => 3500,
					'max' => 150000,
				),
			),
		),
		// Alma transaction range, as published by Stripe.
		'alma'              => array(
			'basis'  => 'amount',
			'limits' => array(
				'eur' => array(
					'min' => 5000,
					'max' => 500000,
				),
			),
		),
		// Boleto transaction range (5.00 - 49,999.99 BRL), as published by Stripe.
		'boleto'            => array(
			'basis'  => 'amount',
			'limits' => array(
				'brl' => array(
					'min' => 500,
					'max' => 4999999,
				),
			),
		),
		// OXXO transaction range (10.00 - 10,000.00 MXN), as published by Stripe.
		'oxxo'              => array(
			'basis'  => 'amount',
			'limits' => array(
				'mxn' => array(
					'min' => 1000,
					'max' => 1000000,
				),
			),
		),
		// Konbini transaction range (120 - 300,000 JPY, zero-decimal), as
		// published by Stripe.
		'konbini'           => array(
			'basis'  => 'amount',
			'limits' => array(
				'jpy' => array(
					'min' => 120,
					'max' => 300000,
				),
			),
		),
		// Multibanco transaction range (0.50 - 99,999.00 EUR), as published by Stripe.
		'multibanco'        => array(
			'basis'  => 'amount',
			'limits' => array(
				'eur' => array(
					'min' => 50,
					'max' => 9999900,
				),
			),
		),
		// Bizum transaction range (0.50–5,000.00 EUR), as published by Stripe.
		'bizum'             => array(
			'basis'  => 'amount',
			'limits' => array(
				'eur' => array(
					'min' => 50,
					'max' => 500000,
				),
			),
		),
		// TWINT transaction range (0.50–5,000 CHF), as published by Stripe.
		'twint'             => array(
			'basis'  => 'amount',
			'limits' => array(
				'chf' => array(
					'min' => 50,
					'max' => 500000,
				),
			),
		),
		// EPS minimum (1.00 EUR), as published by Stripe. Stripe sets no maximum.
		'eps'               => array(
			'basis'  => 'amount',
			'limits' => array(
				'eur' => array(
					'min' => 100,
				),
			),
		),
		// Satispay transaction range (0.50–999,999.99 EUR), as published by Stripe.
		'satispay'          => array(
			'basis'  => 'amount',
			'limits' => array(
				'eur' => array(
					'min' => 50,
					'max' => 99999999,
				),
			),
		),
		// MB WAY transaction range (0.50–5,000.00 EUR), as published by Stripe.
		'mb_way'            => array(
			'basis'  => 'amount',
			'limits' => array(
				'eur' => array(
					'min' => 50,
					'max' => 500000,
				),
			),
		),
		// PayNow transaction range (0.50–200,000.00 SGD), as published by Stripe.
		'paynow'            => array(
			'basis'  => 'amount',
			'limits' => array(
				'sgd' => array(
					'min' => 50,
					'max' => 20000000,
				),
			),
		),
		// PayPay transaction range (50–1,000,000 JPY, a zero-decimal currency),
		// as published by Stripe.
		'paypay'            => array(
			'basis'  => 'amount',
			'limits' => array(
				'jpy' => array(
					'min' => 50,
					'max' => 1000000,
				),
			),
		),
		// Pay by Bank default range (0.50–10,000 GBP), as published by Stripe.
		// Stripe publishes no EUR range, so EUR payments are not limited.
		'pay_by_bank'       => array(
			'basis'  => 'amount',
			'limits' => array(
				'gbp' => array(
					'min' => 50,
					'max' => 1000000,
				),
			),
		),
	);

	/**
	 * Filters the per-currency transaction amount limits of payment method types.
	 *
	 * Amounts are in the currency's smallest unit.
	 *
	 * @since 4.17.5
	 *
	 * @param array<string, array<string, mixed>> $limits Amount limits, keyed by Stripe payment method type.
	 */
	$limits = apply_filters( 'simpay_payment_method_amount_limits', $limits );

	return normalize_payment_method_amount_limits( $limits );
}

/**
 * Validates and normalizes a payment method amount limits table.
 *
 * This is the single source of truth for the shape of the limits used by the
 * payment form builder notices, server-side enforcement, and the Payment
 * Element (frontend) enforcement, so a (filtered) limit is displayed if, and
 * only if, it is enforced.
 *
 * - Payment method type keys must be non-empty strings.
 * - Currency keys are trimmed and lowercased (e.g. `USD` becomes `usd`). The
 *   `*` (any currency) key is kept. If two keys normalize to the same
 *   currency, the last one wins.
 * - `min` and `max` bounds must be numeric, and are cast to integers. Other
 *   bounds are dropped, as are currencies without a valid bound and payment
 *   method types without a valid currency limit.
 * - `basis` is `unit_amount` or `amount` (default).
 *
 * @since 4.17.6
 *
 * @param mixed $limits Amount limits, keyed by Stripe payment method type.
 * @return array<string, array{basis: string, limits: array<string, array<string, int>>}>
 */
function normalize_payment_method_amount_limits( $limits ): array {
	if ( ! is_array( $limits ) ) {
		return array();
	}

	$normalized = array();

	foreach ( $limits as $payment_method_type => $payment_method_limits ) {
		if (
			! is_string( $payment_method_type ) ||
			'' === $payment_method_type ||
			! is_array( $payment_method_limits ) ||
			! isset( $payment_method_limits['limits'] )
		) {
			continue;
		}

		$currency_limits = normalize_payment_method_currency_amount_limits(
			$payment_method_limits['limits']
		);

		if ( empty( $currency_limits ) ) {
			continue;
		}

		$normalized[ $payment_method_type ] = array(
			'basis'  => isset( $payment_method_limits['basis'] ) &&
				'unit_amount' === $payment_method_limits['basis']
				? 'unit_amount'
				: 'amount',
			'limits' => $currency_limits,
		);
	}

	return $normalized;
}

/**
 * Validates and normalizes the per-currency limits of a single payment method
 * type. See `normalize_payment_method_amount_limits()`.
 *
 * @since 4.17.6
 *
 * @param mixed $currency_limits Limits keyed by currency code.
 * @return array<string, array<string, int>> Limits keyed by lowercase currency
 *                                           code (or `*`), each with optional
 *                                           `min` and `max` keys.
 */
function normalize_payment_method_currency_amount_limits( $currency_limits ): array {
	if ( ! is_array( $currency_limits ) ) {
		return array();
	}

	$normalized = array();

	foreach ( $currency_limits as $currency => $limit ) {
		if ( ! is_string( $currency ) || ! is_array( $limit ) ) {
			continue;
		}

		$currency = strtolower( trim( $currency ) );

		if ( '' === $currency ) {
			continue;
		}

		$bounds = array();

		foreach ( array( 'min', 'max' ) as $bound ) {
			if ( isset( $limit[ $bound ] ) && is_numeric( $limit[ $bound ] ) ) {
				$bounds[ $bound ] = (int) $limit[ $bound ];
			}
		}

		if ( empty( $bounds ) ) {
			continue;
		}

		$normalized[ $currency ] = $bounds;
	}

	return $normalized;
}

/**
 * Returns the normalized per-currency limits of a payment method type.
 *
 * @since 4.17.6
 *
 * @param string                                   $payment_method_type Stripe payment method type, e.g. `afterpay_clearpay`.
 * @param array<string, array<string, mixed>>|null $limits Optional. The limits table returned by
 *                                                         `get_payment_method_amount_limits()`, to
 *                                                         avoid running its filter again. Read if
 *                                                         not an array. Default null.
 * @return array<string, array<string, int>> Limits keyed by lowercase currency code (or `*`).
 */
function get_payment_method_currency_amount_limits( $payment_method_type, $limits = null ): array {
	if ( ! is_array( $limits ) ) {
		$limits = get_payment_method_amount_limits();
	}

	if (
		! isset( $limits[ $payment_method_type ] ) ||
		! is_array( $limits[ $payment_method_type ] ) ||
		! isset( $limits[ $payment_method_type ]['limits'] )
	) {
		return array();
	}

	// Normalizing an already normalized table is a no-op, but a table passed
	// by a caller may not have come from `get_payment_method_amount_limits()`.
	return normalize_payment_method_currency_amount_limits(
		$limits[ $payment_method_type ]['limits']
	);
}

/**
 * Returns a payment method type's amount limit for a currency, falling back
 * to the `*` (any currency) limit.
 *
 * @since 4.17.5
 *
 * @param string                                   $payment_method_type Stripe payment method type, e.g. `afterpay_clearpay`.
 * @param string                                   $currency Currency code.
 * @param array<string, array<string, mixed>>|null $limits Optional. The limits table returned by
 *                                                         `get_payment_method_amount_limits()`, to
 *                                                         avoid running its filter again. Read if
 *                                                         not an array. Default null.
 * @return array<string, int> Limit with optional `min` and `max` keys. Empty if there is no limit.
 */
function get_payment_method_currency_amount_limit( $payment_method_type, $currency, $limits = null ): array {
	$currency_limits = get_payment_method_currency_amount_limits(
		$payment_method_type,
		$limits
	);
	$currency        = strtolower( trim( (string) $currency ) );

	if ( '' !== $currency && isset( $currency_limits[ $currency ] ) ) {
		return $currency_limits[ $currency ];
	}

	return isset( $currency_limits['*'] ) ? $currency_limits['*'] : array();
}

/**
 * Returns the server-side amount basis used to compare a payment method type
 * against its amount limits.
 *
 * @since 4.17.5
 *
 * @param string                                   $payment_method_type Stripe payment method type, e.g. `afterpay_clearpay`.
 * @param array<string, array<string, mixed>>|null $limits Optional. The limits table returned by
 *                                                         `get_payment_method_amount_limits()`, to
 *                                                         avoid running its filter again. Read if
 *                                                         not an array. Default null.
 * @return string `amount` (the total charged) or `unit_amount`.
 */
function get_payment_method_amount_limit_basis( $payment_method_type, $limits = null ): string {
	if ( ! is_array( $limits ) ) {
		$limits = get_payment_method_amount_limits();
	}

	if (
		isset( $limits[ $payment_method_type ] ) &&
		is_array( $limits[ $payment_method_type ] ) &&
		isset( $limits[ $payment_method_type ]['basis'] ) &&
		'unit_amount' === $limits[ $payment_method_type ]['basis']
	) {
		return 'unit_amount';
	}

	return 'amount';
}

/**
 * Determines if an amount is within a payment method type's amount limits
 * for a currency.
 *
 * Payment method types without limits (or without limits for the currency)
 * are always considered within limits. Bounds are inclusive.
 *
 * @since 4.17.5
 *
 * @param string                                   $payment_method_type Stripe payment method type, e.g. `afterpay_clearpay`.
 * @param string                                   $currency Currency code.
 * @param int                                      $amount Amount in the currency's smallest unit.
 * @param array<string, array<string, mixed>>|null $limits Optional. The limits table returned by
 *                                                         `get_payment_method_amount_limits()`, to
 *                                                         avoid running its filter again. Read if
 *                                                         not an array. Default null.
 * @return bool
 */
function is_amount_within_payment_method_limits( $payment_method_type, $currency, $amount, $limits = null ): bool {
	$limit = get_payment_method_currency_amount_limit(
		$payment_method_type,
		$currency,
		$limits
	);

	if ( empty( $limit ) ) {
		return true;
	}

	$amount = (int) $amount;

	if ( isset( $limit['min'] ) && $amount < $limit['min'] ) {
		return false;
	}

	if ( isset( $limit['max'] ) && $amount > $limit['max'] ) {
		return false;
	}

	return true;
}

/**
 * Returns the per-currency amount ranges of a payment method type that
 * define both a minimum and a maximum, for display.
 *
 * The `*` (any currency) limit and limits that only define one bound are
 * skipped. Reads the same normalized limits that are enforced (see
 * `normalize_payment_method_amount_limits()`), so malformed (e.g. filtered)
 * entries are ignored and currency codes are lowercased.
 *
 * @since 4.17.6
 *
 * @param string                                   $payment_method_type Stripe payment method type, e.g. `afterpay_clearpay`.
 * @param array<string, array<string, mixed>>|null $limits Optional. The limits table returned by
 *                                                         `get_payment_method_amount_limits()`, to
 *                                                         avoid running its filter again. Read if
 *                                                         not an array. Default null.
 * @return array<string, array{min: int, max: int}> Ranges keyed by lowercase currency code.
 */
function get_payment_method_amount_ranges( $payment_method_type, $limits = null ): array {
	$ranges = array();

	$currency_limits = get_payment_method_currency_amount_limits(
		$payment_method_type,
		$limits
	);

	foreach ( $currency_limits as $currency => $limit ) {
		if ( '*' === $currency || ! isset( $limit['min'], $limit['max'] ) ) {
			continue;
		}

		$ranges[ $currency ] = array(
			'min' => $limit['min'],
			'max' => $limit['max'],
		);
	}

	return $ranges;
}

/**
 * Determines if a payment form has a payment method saved (enabled).
 *
 * @since 4.17.8
 *
 * @param string $payment_method_id     Payment method ID, e.g. `twint`.
 * @param mixed  $saved_payment_methods The payment form's saved payment method
 *                                      settings, keyed by payment method ID.
 * @return bool True if the payment method is enabled on the payment form.
 */
function is_payment_method_saved( $payment_method_id, $saved_payment_methods ): bool {
	return (
		is_array( $saved_payment_methods ) &&
		isset( $saved_payment_methods[ $payment_method_id ] ) &&
		is_array( $saved_payment_methods[ $payment_method_id ] ) &&
		! empty( $saved_payment_methods[ $payment_method_id ]['id'] )
	);
}

/**
 * Groups payment methods for the payment form builder's payment method list.
 *
 * - `available`: Payment methods shown in the main, sortable list. These are
 *   the payment methods the Stripe account can use, including those that are
 *   only locked by the license level, which stay visible as an upgrade prompt.
 *   A payment method that cannot be used but is already saved on the payment
 *   form is also kept here, so the change does not go unnoticed.
 * - `unavailable`: Payment methods the Stripe account cannot use, where
 *   `PaymentMethod::is_available()` is false. These are shown in a separate,
 *   collapsed group below the main list.
 *
 * The order of the given payment methods is kept inside each group. Anything
 * that is not a `PaymentMethod` is dropped.
 *
 * @since 4.17.8
 *
 * @param array<int|string, mixed> $payment_methods       Payment methods to group.
 * @param mixed                    $saved_payment_methods Optional. The payment form's saved payment
 *                                                        method settings, keyed by payment method ID.
 *                                                        Default empty array.
 * @return array{available: array<int, \SimplePay\Core\PaymentMethods\PaymentMethod>, unavailable: array<int, \SimplePay\Core\PaymentMethods\PaymentMethod>}
 */
function group_payment_methods_by_availability( $payment_methods, $saved_payment_methods = array() ): array {
	$groups = array(
		'available'   => array(),
		'unavailable' => array(),
	);

	if ( ! is_array( $payment_methods ) ) {
		return $groups;
	}

	foreach ( $payment_methods as $payment_method ) {
		if ( ! $payment_method instanceof PaymentMethod ) {
			continue;
		}

		$group = (
			true === $payment_method->is_available() ||
			is_payment_method_saved( $payment_method->id, $saved_payment_methods )
		)
			? 'available'
			: 'unavailable';

		$groups[ $group ][] = $payment_method;
	}

	return $groups;
}

/**
 * Returns the payment methods the payment form builder's "Popular" filter
 * shows, which is the filter the payment method list starts with.
 *
 * @since 4.17.8
 *
 * @param array<int|string, mixed> $payment_methods Payment methods to filter.
 * @return array<int, \SimplePay\Core\PaymentMethods\PaymentMethod>
 */
function get_popular_payment_methods( $payment_methods ): array {
	if ( ! is_array( $payment_methods ) ) {
		return array();
	}

	return array_values(
		array_filter(
			$payment_methods,
			function ( $payment_method ) {
				return (
					$payment_method instanceof PaymentMethod &&
					'popular' === $payment_method->scope
				);
			}
		)
	);
}
