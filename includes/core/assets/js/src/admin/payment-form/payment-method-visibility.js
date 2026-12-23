/**
 * Payment form -> Payment method list visibility.
 *
 * Decides which payment methods the form builder's payment method list shows,
 * and keeps the "Not available for your Stripe account" group in sync with it.
 */

/**
 * Returns the CSS `display` value for a payment method's row.
 *
 * @since 4.17.8
 * @since 4.17.9 Shows an enabled payment method under the Popular filter.
 *
 * @param {Object}  paymentMethod               Payment method data.
 * @param {boolean} paymentMethod.recurring     If the payment method supports recurring payments.
 * @param {string}  paymentMethod.scope         Payment method scope, `popular` or `standard`.
 * @param {Object}  context                     List state.
 * @param {string}  context.filter              Selected filter, `popular` or `all`.
 * @param {boolean} context.multipleLineItems   If the form allows purchasing multiple line items.
 * @param {boolean} context.isSavedUnavailable  If the payment method is saved on the form, but can
 *                                              no longer be used by the Stripe account.
 * @param {boolean} context.isEnabled           If the payment method is enabled on the form.
 * @return {string} `block` or `none`.
 */
export function getPaymentMethodDisplay(
	{ recurring, scope } = {},
	{
		filter,
		multipleLineItems = false,
		isSavedUnavailable = false,
		isEnabled = false,
	} = {}
) {
	// Always show a saved payment method that can no longer be used, so it
	// does not go unnoticed.
	if ( isSavedUnavailable ) {
		return 'block';
	}

	// Forms with multiple line items only support recurring payment methods.
	if ( multipleLineItems ) {
		return recurring ? 'block' : 'none';
	}

	// Keep an enabled payment method in view, as the list is rendered, so it
	// does not look like the form no longer accepts it.
	if ( 'all' === filter || isEnabled ) {
		return 'block';
	}

	return 'popular' === scope ? 'block' : 'none';
}

/**
 * Returns the payment method rows that are shown inside of an element.
 *
 * @since 4.17.8
 *
 * @param {HTMLElement} containerEl Element containing payment method rows.
 * @return {HTMLElement[]} Shown payment method rows.
 */
export function getShownPaymentMethods( containerEl ) {
	if ( ! containerEl ) {
		return [];
	}

	return [
		...containerEl.querySelectorAll(
			'.simpay-panel-field-payment-method[data-payment-method]'
		),
	].filter( ( paymentMethod ) => 'none' !== paymentMethod.style.display );
}

/**
 * Returns the name of a payment method's row.
 *
 * @since 4.17.8
 *
 * @param {HTMLElement} paymentMethod Payment method row.
 * @return {string} Payment method name, or an empty string if it is not known.
 */
export function getPaymentMethodName( paymentMethod ) {
	try {
		const { name } = JSON.parse( paymentMethod.dataset.paymentMethod );

		return 'string' === typeof name ? name : '';
	} catch ( error ) {
		return '';
	}
}

/**
 * Updates the "Not available for your Stripe account" groups to match the
 * payment methods shown inside of them: the count, the list of names, and
 * hiding the group if nothing is shown.
 *
 * @since 4.17.8
 *
 * @param {Document|HTMLElement} rootEl Optional. Element to search for groups. Default document.
 * @return {void}
 */
export function syncUnavailablePaymentMethods( rootEl = document ) {
	const groups = rootEl.querySelectorAll(
		'.simpay-payment-methods-unavailable'
	);

	[ ...groups ].forEach( ( group ) => {
		const shown = getShownPaymentMethods( group );
		const countEl = group.querySelector(
			'.simpay-payment-methods-unavailable__count'
		);
		const namesEl = group.querySelector(
			'.simpay-payment-methods-unavailable__names'
		);

		if ( countEl ) {
			countEl.textContent = String( shown.length );
		}

		if ( namesEl ) {
			namesEl.textContent = shown
				.map( getPaymentMethodName )
				.filter( ( name ) => '' !== name )
				.join( ', ' );
		}

		group.hidden = 0 === shown.length;
	} );
}
