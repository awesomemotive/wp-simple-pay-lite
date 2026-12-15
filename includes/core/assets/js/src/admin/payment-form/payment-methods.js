/**
 * WordPress dependencies
 */
import domReady from '@wordpress/dom-ready';
import {
	maybeBlockButtonWithUpgradeModal,
	maybeBlockCheckboxWithUpgradeModal,
} from '@wpsimplepay/utils';
import { enableDisableOneTimePaymentMethods } from './payment';

/**
 * Toggles Payment Method visibility when filtering Payment Methods.
 *
 * @since 4.4.7
 * @since 4.17.8 Uses the same visibility rules as the multiple line item setting.
 */
function onFilter() {
	enableDisableOneTimePaymentMethods(
		document.getElementById( '_allow_purchasing_multiple_line_items' )
	);
}

domReady( () => {
	// Filter.
	const filters = document.querySelectorAll(
		'.simpay-panel-field-payment-method-filter'
	);

	if ( 0 !== filters.length ) {
		[ ...filters ].forEach( ( filter ) => {
			filter.addEventListener( 'change', onFilter );
		} );
	}

	// Education.
	const paymentMethods = document.querySelectorAll(
		'.simpay-payment-method-lite'
	);

	if ( paymentMethods ) {
		paymentMethods.forEach( ( paymentMethod ) =>
			paymentMethod.addEventListener(
				'change',
				maybeBlockCheckboxWithUpgradeModal
			)
		);
	}

	const paymentMethodsFeeRecovery = document.querySelectorAll(
		'.simpay-payment-method-fee-recovery-lite'
	);

	if ( paymentMethodsFeeRecovery ) {
		paymentMethodsFeeRecovery.forEach( ( paymentMethod ) =>
			paymentMethod.addEventListener(
				'click',
				maybeBlockButtonWithUpgradeModal
			)
		);
	}
} );
