/**
 * Helpers for the setup wizard "Configure Emails" step.
 *
 * Payment Receipt and Payment Notification emails are toggled per payment
 * type (`email_<id>_one_time` / `email_<id>_subscription`). The wizard still
 * shows a single toggle per email, so these helpers map that toggle onto the
 * per-type settings.
 *
 * Only keys that are registered with the REST API schema may be written: the
 * settings endpoint rejects the whole request if an unknown property (such as
 * the legacy `email_<id>` key) is present. The `_subscription` key is only
 * registered when subscriptions are available for the license.
 *
 * @since 4.17.8
 */

/**
 * Returns the per-type setting keys for an email.
 *
 * @since 4.17.8
 *
 * @param {string}  emailId          Email ID, e.g. `payment-confirmation`.
 * @param {boolean} hasSubscriptions Whether subscriptions are available.
 * @return {string[]} Setting keys.
 */
export function getEmailToggleKeys( emailId, hasSubscriptions ) {
	const keys = [ `email_${ emailId }_one_time` ];

	if ( hasSubscriptions ) {
		keys.push( `email_${ emailId }_subscription` );
	}

	return keys;
}

/**
 * Determines if an email is enabled for at least one payment type.
 *
 * Missing values are treated as enabled, matching the `yes` schema default.
 *
 * @since 4.17.8
 *
 * @param {Object}  settings         Current `simpay_settings` values.
 * @param {string}  emailId          Email ID.
 * @param {boolean} hasSubscriptions Whether subscriptions are available.
 * @return {boolean} True if the email is enabled for any payment type.
 */
export function isEmailEnabled( settings, emailId, hasSubscriptions ) {
	const values = settings || {};

	return getEmailToggleKeys( emailId, hasSubscriptions ).some(
		( key ) => 'no' !== values[ key ]
	);
}

/**
 * Builds the settings edits for toggling an email on or off.
 *
 * @since 4.17.8
 *
 * @param {string}  emailId          Email ID.
 * @param {boolean} enabled          Whether the email should be enabled.
 * @param {boolean} hasSubscriptions Whether subscriptions are available.
 * @return {Object} Settings edits keyed by setting ID.
 */
export function getEmailToggleEdits( emailId, enabled, hasSubscriptions ) {
	const value = enabled ? 'yes' : 'no';

	return getEmailToggleKeys( emailId, hasSubscriptions ).reduce(
		( edits, key ) => ( { ...edits, [ key ]: value } ),
		{}
	);
}
