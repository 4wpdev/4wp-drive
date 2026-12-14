/**
 * 4WP Drive: Reimport button on the post edit screen.
 * The same markup goes into the block editor panel and the classic meta box.
 */
( function ( wp, config ) {
	if ( ! wp || ! config ) {
		return;
	}

	const t = config.i18n;

	const isDirty = () => {
		const editor = wp.data && wp.data.select( 'core/editor' );
		return !! ( editor && editor.isEditedPostDirty && editor.isEditedPostDirty() );
	};

	const reload = () => {
		// The stored post is newer than the editor: skip the "unsaved changes" prompt.
		window.addEventListener( 'beforeunload', ( event ) => event.stopImmediatePropagation(), true );
		window.location.reload();
	};

	const add = ( parent, tag, text, style ) => {
		const node = document.createElement( tag );
		node.textContent = text;
		node.style.cssText = style;
		parent.append( node );
		return node;
	};

	const mount = ( root ) => {
		if ( ! root || root.dataset.ready ) {
			return;
		}
		root.dataset.ready = '1';

		const button = add( root, 'button', t.button, 'display:block;width:100%;min-height:48px;font-size:15px;font-weight:600;text-align:center;justify-content:center;' );
		button.type = 'button';
		button.className = 'components-button is-primary button button-primary';

		add( root, 'p', config.package, 'margin:8px 0 0;font-size:12px;color:#50575e;overflow-wrap:anywhere;' );
		if ( config.sourceTitle ) {
			add( root, 'p', t.whole.replace( '%s', () => config.sourceTitle ), 'margin:4px 0 0;font-size:12px;color:#50575e;' );
		}
		const status = add( root, 'p', '', 'margin:8px 0 0;' );
		status.setAttribute( 'role', 'status' );

		const say = ( text, isError ) => {
			status.textContent = text;
			status.style.color = isError ? '#b32d2e' : '';
		};

		button.addEventListener( 'click', async () => {
			// eslint-disable-next-line no-alert
			if ( isDirty() && ! window.confirm( t.dirty ) ) {
				return;
			}

			button.disabled = true;
			say( t.working );

			try {
				const result = await wp.apiFetch( { path: config.path, method: 'POST' } );

				if ( result.warning ) {
					// Imported, but something needs attention: let the user read it first.
					say( result.warning, true );
					button.disabled = false;
					const link = add( status, 'button', t.reload, 'display:block;margin-top:8px;' );
					link.type = 'button';
					link.className = 'button';
					link.addEventListener( 'click', reload );
				} else if ( result.source_id !== result.post_id ) {
					say( t.background );
				} else {
					say( t.done );
					reload();
				}
			} catch ( error ) {
				// A gateway timeout answers with HTML, not JSON.
				const noAnswer = ! error || ! error.message || [ 'invalid_json', 'fetch_error' ].includes( error.code );
				say( noAnswer ? t.timeout : error.message, true );
				button.disabled = false;
			}
		} );
	};

	const Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( wp.plugins && wp.element && Panel ) {
		const el = wp.element.createElement;
		wp.plugins.registerPlugin( 'forwp-drive-reimport', {
			icon: 'cloud-upload',
			render: () => el( Panel, { name: 'forwp-drive-reimport', title: t.panel, initialOpen: true }, el( 'div', { ref: mount } ) ),
		} );
	}

	document.querySelectorAll( '[data-forwp-drive-reimport]' ).forEach( mount );
} )( window.wp, window.forwpDriveReimport );
