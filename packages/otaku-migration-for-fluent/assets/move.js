/* Tools > Migrate to Fluent: Switch and Undo ask first, in the page, saying what will happen. */
( function () {
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.otaku-migration button[data-ask]' );
		if ( ! button || button.dataset.confirmed ) {
			return;
		}
		event.preventDefault();
		var old = button.form.querySelector( '.otaku-migration-confirm' );
		if ( old ) {
			old.remove();
		}
		var box = document.createElement( 'div' );
		box.className = 'otaku-migration-confirm' + ( button.value === 'undo' ? ' is-undo' : '' );
		box.setAttribute( 'role', 'alertdialog' );
		var text = document.createElement( 'p' );
		text.textContent = button.dataset.ask;
		var no = document.createElement( 'button' );
		no.type = 'button';
		no.className = 'button';
		no.textContent = button.form.dataset.no || 'Not now';
		var yes = document.createElement( 'button' );
		yes.type = 'button';
		yes.className = 'button ' + ( button.value === 'undo' ? 'button-link-delete' : 'button-primary' );
		yes.textContent = button.dataset.yes;
		no.addEventListener( 'click', function () {
			box.remove();
			button.focus();
		} );
		yes.addEventListener( 'click', function () {
			button.dataset.confirmed = '1';
			button.click();
		} );
		box.append( text, no, yes );
		button.parentNode.after( box );
		yes.focus();
	} );
	var report = document.getElementById( 'report' );
	if ( report ) {
		report.focus();
	}
} )();
