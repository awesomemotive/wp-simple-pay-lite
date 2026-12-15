<?php
/**
 * Emails: One-time vs. subscription notification toggle migration
 *
 * @package SimplePay
 * @subpackage Core
 * @copyright Copyright (c) 2026, Sandhills Development, LLC
 * @license http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since 4.17.8
 */

namespace SimplePay\Core\Emails;

use SimplePay\Core\EventManagement\SubscriberInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * EmailNotificationToggleMigration class.
 *
 * The "Payment Confirmation" (customer) and "Payment Notification" (admin)
 * emails historically shared a single combined "enable notification emails"
 * setting that governed delivery for both one-time payments and
 * subscriptions. This migration splits that legacy setting into two
 * independent settings -- `email_{id}_one_time` and `email_{id}_subscription`
 * -- the first time it runs on a site.
 *
 * Existing merchants keep their prior behavior: both new settings are
 * initialized to whatever the legacy combined setting was set to (or its
 * 'yes' default), so nothing changes unexpectedly on upgrade. Once the new
 * settings exist they are never overwritten, so merchant changes (including
 * mixed on/off states) are always preserved.
 *
 * @since 4.17.8
 */
class EmailNotificationToggleMigration implements SubscriberInterface {

	/**
	 * IDs of emails that support independent one-time/subscription toggles.
	 *
	 * @since 4.17.8
	 * @var array<int, string>
	 */
	const MIGRATABLE_EMAIL_IDS = array(
		'payment-confirmation',
		'payment-notification',
	);

	/**
	 * {@inheritdoc}
	 */
	public function get_subscribed_events() {
		return array(
			'admin_init' => 'maybe_migrate_email_type_toggles',
		);
	}

	/**
	 * Splits the legacy combined enable/disable email setting into
	 * independent "one-time payment" and "subscription" settings, the first
	 * time this runs on a given site.
	 *
	 * @since 4.17.8
	 *
	 * @return void
	 */
	public function maybe_migrate_email_type_toggles() {
		foreach ( self::MIGRATABLE_EMAIL_IDS as $email_id ) {
			$this->maybe_migrate_email_type_toggle( $email_id );
		}
	}

	/**
	 * Splits a single email's legacy combined setting into independent
	 * "one-time payment" and "subscription" settings, if it has not already
	 * been done.
	 *
	 * @since 4.17.8
	 *
	 * @param string $email_id Email ID (e.g. 'payment-confirmation').
	 * @return void
	 */
	private function maybe_migrate_email_type_toggle( $email_id ) {
		$settings = simpay_get_settings();

		$one_time_key     = sprintf( 'email_%s_one_time', $email_id );
		$subscription_key = sprintf( 'email_%s_subscription', $email_id );

		// Already migrated (or explicitly configured by the merchant), leave
		// the existing values alone.
		if (
			isset( $settings[ $one_time_key ] ) &&
			isset( $settings[ $subscription_key ] )
		) {
			return;
		}

		$legacy_value = 'yes' === simpay_get_setting(
			sprintf( 'email_%s', $email_id ),
			'yes'
		) ? 'yes' : 'no';

		if ( ! isset( $settings[ $one_time_key ] ) ) {
			simpay_update_setting( $one_time_key, $legacy_value );
		}

		if ( ! isset( $settings[ $subscription_key ] ) ) {
			simpay_update_setting( $subscription_key, $legacy_value );
		}
	}
}
