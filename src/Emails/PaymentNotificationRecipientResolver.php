<?php
/**
 * Emails: Payment Notification Recipient Resolver
 *
 * @package SimplePay
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.8
 */

namespace SimplePay\Core\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PaymentNotificationRecipientResolver class.
 *
 * Resolves the "Payment Notification" email recipient(s) based on the
 * price(s)/product(s) that were purchased, allowing a merchant to route
 * notifications to different recipients depending on what was purchased.
 *
 * @since 4.17.8
 */
class PaymentNotificationRecipientResolver {

	/**
	 * Resolves the recipient(s) for the "Payment Notification" email.
	 *
	 * - No purchased price has a notification recipient override: the
	 *   provided default (global) recipient(s) are returned unchanged.
	 * - Every purchased price has an override: the deduplicated list of
	 *   those overrides is returned, without the default recipient(s).
	 * - Only some purchased prices have an override: the default
	 *   recipient(s) are returned followed by the overrides, so a price
	 *   without an override still notifies the default recipient(s).
	 *
	 * Overrides are only used while the form's "Send to different recipients
	 * per price" setting is on.
	 * See simpay_is_per_price_notification_recipients_enabled().
	 *
	 * The overrides are returned as a comma-separated string, matching the
	 * shape of the global `PaymentNotificationEmail::get_to()` setting. This
	 * keeps the value passed to the `simpay_email_payment_notification_to`
	 * filter a string, as it has been since that filter was introduced in
	 * 4.7.12 -- returning an array would break existing callbacks that treat
	 * it as one. `Mailer::set_to()` passes the value straight to `wp_mail()`,
	 * which accepts a comma-separated list.
	 *
	 * @since 4.17.8
	 *
	 * @param string                               $default_to Default (global) recipient(s) to fall back to.
	 *                                                         Comma-separated when there is more than one.
	 * @param \SimplePay\Core\Abstracts\Form|false $form Payment Form the purchase was made through.
	 * @param string                               $price_instances_metadata Raw `simpay_price_instances`
	 *                                                                       metadata value, in the format
	 *                                                                       `instance_id:quantity:unit_amount`,
	 *                                                                       with multiple items separated by `|`.
	 * @return string Comma-separated recipient(s).
	 */
	public static function resolve( $default_to, $form, $price_instances_metadata ) {
		$overrides = self::get_price_overrides( $form, $price_instances_metadata );

		if ( empty( $overrides ) ) {
			return $default_to;
		}

		if ( self::has_price_without_override( $form, $price_instances_metadata ) ) {
			$overrides = self::merge_recipients(
				self::split_recipients( $default_to ),
				$overrides
			);
		}

		return implode( ', ', $overrides );
	}

	/**
	 * Determines if any of the purchased price option instance(s) do not have
	 * a notification recipient override, and therefore use the default
	 * (global) recipient(s).
	 *
	 * A purchased price that is no longer on the payment form counts as a
	 * price without an override, so its purchase is never left unannounced.
	 *
	 * @since 4.17.8
	 *
	 * @param \SimplePay\Core\Abstracts\Form|false $form Payment Form the purchase was made through.
	 * @param string                               $price_instances_metadata Raw `simpay_price_instances` metadata value.
	 * @return bool True if at least one purchased price has no override. False
	 *              if every purchased price has one, or nothing was purchased.
	 */
	public static function has_price_without_override( $form, $price_instances_metadata ) {
		if ( false === $form || ! is_string( $price_instances_metadata ) || '' === $price_instances_metadata ) {
			return false;
		}

		$instance_ids = self::parse_instance_ids( $price_instances_metadata );

		if ( empty( $instance_ids ) ) {
			return false;
		}

		$with_override = array();

		foreach ( simpay_get_payment_form_prices( $form ) as $price ) {
			if ( empty( self::split_recipients( $price->notification_recipients ) ) ) {
				continue;
			}

			$with_override[] = $price->instance_id;
		}

		return ! empty( array_diff( $instance_ids, $with_override ) );
	}

	/**
	 * Splits a comma-separated list of recipients into a list of non-empty,
	 * trimmed values.
	 *
	 * @since 4.17.8
	 *
	 * @param mixed $recipients Comma-separated recipient(s).
	 * @return array<string> Recipients. Empty if the value is not a string.
	 */
	private static function split_recipients( $recipients ) {
		if ( ! is_string( $recipients ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'trim', explode( ',', $recipients ) ),
				function ( $recipient ) {
					return '' !== $recipient;
				}
			)
		);
	}

	/**
	 * Merges two lists of recipients, keeping the first occurrence of each
	 * address. Addresses are compared without regard to letter case.
	 *
	 * @since 4.17.8
	 *
	 * @param array<string> $first  Recipients listed first.
	 * @param array<string> $second Recipients added after them.
	 * @return array<string> Unique recipients, in the order given.
	 */
	private static function merge_recipients( $first, $second ) {
		$merged = array();
		$seen   = array();

		foreach ( array_merge( $first, $second ) as $recipient ) {
			$key = strtolower( $recipient );

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$merged[]     = $recipient;
		}

		return $merged;
	}

	/**
	 * Returns a deduplicated list of notification recipient overrides for
	 * the purchased price option instance(s).
	 *
	 * @since 4.17.8
	 *
	 * @param \SimplePay\Core\Abstracts\Form|false $form Payment Form the purchase was made through.
	 * @param string                               $price_instances_metadata Raw `simpay_price_instances` metadata value.
	 * @return array<string> List of unique, valid email addresses. Empty if no
	 *                       overrides are set for any of the purchased prices.
	 */
	public static function get_price_overrides( $form, $price_instances_metadata ) {
		$overrides = array();

		if ( false === $form || ! is_string( $price_instances_metadata ) || '' === $price_instances_metadata ) {
			return $overrides;
		}

		$instance_ids = self::parse_instance_ids( $price_instances_metadata );

		if ( empty( $instance_ids ) ) {
			return $overrides;
		}

		// Retrieve the form's price options once instead of once per
		// purchased price instance. `simpay_payment_form_prices_get_price_by_instance_id()`
		// rebuilds the full price list (including re-fetching any defined
		// Stripe Prices) on every call, which would otherwise be repeated
		// for each purchased item in a multi-item purchase.
		$prices = simpay_get_payment_form_prices( $form );

		// The per-price recipients are only used while the form's "Send to
		// different recipients per price" setting is on. Recipients stay
		// saved when it is turned off, so they must be ignored here.
		if ( ! simpay_is_per_price_notification_recipients_enabled( $form, $prices ) ) {
			return $overrides;
		}

		foreach ( $prices as $price ) {
			if ( ! in_array( $price->instance_id, $instance_ids, true ) ) {
				continue;
			}

			$overrides = self::merge_recipients(
				$overrides,
				self::split_recipients( $price->notification_recipients )
			);
		}

		return $overrides;
	}

	/**
	 * Parses a `simpay_price_instances` metadata value into a list of unique
	 * Price option instance IDs.
	 *
	 * Format: `instance_id:quantity:unit_amount`, with multiple items
	 * separated by `|`.
	 *
	 * @since 4.17.8
	 *
	 * @param string $price_instances_metadata Raw metadata value.
	 * @return array<string> Unique Price option instance IDs.
	 */
	private static function parse_instance_ids( $price_instances_metadata ) {
		$instance_ids = array();

		foreach ( explode( '|', $price_instances_metadata ) as $price_instance ) {
			$parts = explode( ':', $price_instance );

			if ( empty( $parts[0] ) ) {
				continue;
			}

			$instance_ids[] = $parts[0];
		}

		return array_unique( $instance_ids );
	}
}
