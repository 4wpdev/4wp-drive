/**
 * Materials: the Sync from Drive button.
 */
( function () {
	const button = document.getElementById( 'forwp-drive-materials-sync' );
	const notice = document.getElementById( 'forwp-drive-materials-sync-error' );
	const config = window.forwpDriveAdmin;
	if ( ! button || ! notice || ! config ) {
		return;
	}

	// Same origin as the admin page: WordPress may be served from another host or port than its REST URL.
	const base = config.restPath ? window.location.origin + config.restPath : config.restUrl;

	button.addEventListener( 'click', async () => {
		const label = button.textContent;
		button.disabled = true;
		button.textContent = button.dataset.busy;
		notice.hidden = true;

		try {
			const response = await fetch( base + 'sync/run', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce },
			} );
			if ( ! response.ok ) {
				const data = await response.json().catch( () => ( {} ) );
				throw new Error( data.message || button.dataset.error );
			}
			window.location.reload();
		} catch ( error ) {
			notice.querySelector( 'p' ).textContent = error.message || button.dataset.error;
			notice.hidden = false;
			button.disabled = false;
			button.textContent = label;
		}
	} );
}() );
