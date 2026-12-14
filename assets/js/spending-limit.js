/**
 * The pay sheet's spending-limit tick. Every checkbox in the sheet's form counts as the
 * consent tick there, which would answer an unticked limit tick with the consent
 * message; this says what the checkout would say instead. Runs in the capture phase,
 * ahead of the sheet's own submit handlers.
 */
( function () {
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form.matches || ! form.matches( '[data-saw-consent]' ) || '1' === form.getAttribute( 'data-saw-pay-step-current' ) ) {
			return;
		}
		var ack = form.querySelector( '[data-saw-limit-ack]' );
		if ( ! ack || ack.checked ) {
			return;
		}
		// An unticked consent box is the sheet's to name first.
		var others = form.querySelectorAll( 'input[type="checkbox"]:not([data-saw-limit-ack])' );
		if ( ! Array.prototype.every.call( others, function ( box ) { return box.checked; } ) ) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		ack.setAttribute( 'aria-invalid', 'true' );
		var errors = form.querySelector( '[data-saw-pay-errors]' );
		if ( errors ) {
			errors.textContent = ack.getAttribute( 'data-saw-limit-error' ) || '';
			errors.hidden = false;
		}
		ack.focus();
	}, true );

	document.addEventListener( 'change', function ( event ) {
		var ack = event.target;
		if ( ! ack.matches || ! ack.matches( '[data-saw-limit-ack]' ) || ! ack.checked ) {
			return;
		}
		ack.removeAttribute( 'aria-invalid' );
		var form = ack.closest( '[data-saw-consent]' );
		var errors = form ? form.querySelector( '[data-saw-pay-errors]' ) : null;
		if ( errors && errors.textContent === ack.getAttribute( 'data-saw-limit-error' ) ) {
			errors.textContent = '';
			errors.hidden = true;
		}
	} );
}() );
