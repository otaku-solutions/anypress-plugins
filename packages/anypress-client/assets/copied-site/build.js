/**
 * "A copy of my website", step 2: runs in the page editor (the import's build link, with its token). Makes each
 * copied page with the blocks' own createBlock and serialize, checks every block parses back as valid, saves it, then
 * runs step 3 and shows the result. window.anypressCopyResult holds the result for tests.
 */
( function () {
	const { blocks, apiFetch } = window.wp;
	const cfg = window.anypressCopyBuild;

	const box = document.createElement( 'div' );
	box.setAttribute( 'role', 'status' );
	box.style.cssText = 'position:fixed;inset:auto 24px 24px auto;z-index:100000;background:#1e1e1e;color:#fff;padding:16px 20px;border-radius:8px;font:14px/1.5 system-ui,sans-serif;max-width:360px';
	const say = ( text ) => {
		box.textContent = text;
		if ( ! box.isConnected ) document.body.appendChild( box );
	};

	const ready = () => blocks.getBlockType( 'core/paragraph' ) && blocks.getBlockType( 'core/navigation' );
	const wait = () => new Promise( ( resolve ) => {
		const tick = () => ( ready() ? resolve() : setTimeout( tick, 200 ) );
		tick();
	} );

	/** One copied page's blocks, made with each block's own createBlock. */
	const make = ( plan, key, page, missing ) => {
		let formAt = 0;
		const ids = Object.fromEntries( plan.media.map( ( m ) => [ m.url, m.id ] ) );
		const one = ( b ) => {
			const attrs = { ...b.attrs };
			// Rich text drops an empty <span> (a coloured dot, a divider): a zero-width space inside keeps it, unseen.
			if ( typeof attrs.content === 'string' ) attrs.content = attrs.content.replace( /(<span\b[^>]*>)(<\/span>)/g, '$1\u200B$2' );
			if ( [ 'core/image', 'core/video', 'gb/lottieplayer' ].includes( b.name ) ) {
				const id = ids[ attrs.url || attrs.src ];
				if ( id ) attrs.id = b.name === 'gb/lottieplayer' ? String( id ) : id;
			}
			if ( attrs.anypressSources ) attrs.anypressAttrs = { ...( attrs.anypressAttrs || {} ), sources: attrs.anypressSources };
			delete attrs.anypressSources;
			if ( b.name === 'core/navigation' ) {
				const which = attrs.anypressAttrs && attrs.anypressAttrs.menu;
				// A page that draws its menu its own way has a menu of its own.
				attrs.ref = ( plan.pageMenus && plan.pageMenus[ key ] && plan.pageMenus[ key ][ which ] ) || plan.menus[ which ];
				if ( which === 'phone' ) {
					// eslint-disable-next-line no-unused-vars
					const { items, images, ...look } = ( page.menus && page.menus.phone ) || {};
					attrs.anypressAttrs = { ...look, ...attrs.anypressAttrs };
				}
				return blocks.createBlock( 'core/navigation', attrs );
			}
			if ( b.name === 'fluentfom/guten-block' ) {
				const form = ( plan.forms[ key ] || [] )[ formAt++ ];
				if ( ! form || ! blocks.getBlockType( b.name ) ) {
					missing.push( 'form' );
					return null;
				}
				return blocks.createBlock( b.name, { formId: String( form ), className: ( 'anypress-copy-form ' + ( ( b.form && b.form.row ) || '' ) ).trim(), metadata: attrs.metadata } );
			}
			if ( ! blocks.getBlockType( b.name ) ) {
				missing.push( 'block type ' + b.name );
				return null;
			}
			return blocks.createBlock( b.name, attrs, ( b.inner || [] ).map( one ).filter( Boolean ) );
		};
		return page.blocks.map( one ).filter( Boolean );
	};

	/** Blocks that would not open as themselves in the editor, and Custom HTML blocks. */
	const check = ( content ) => {
		const all = [];
		const walk = ( list ) => list.forEach( ( b ) => {
			all.push( b );
			walk( b.innerBlocks || [] );
		} );
		walk( blocks.parse( content ) );
		return {
			total: all.length,
			invalid: all.filter( ( b ) => b.isValid === false ).length,
			html: all.filter( ( b ) => [ 'core/html', 'core/freeform', 'core/missing' ].includes( b.name ) ).length,
		};
	};

	const run = async () => {
		say( cfg.working + '…' );
		await wait();
		const plan = await apiFetch( { path: cfg.route + '/plan?token=' + encodeURIComponent( cfg.token ) } );
		const keys = Object.keys( plan.pages );
		const pages = {};
		// Every page is made and checked before any is saved: a page missing a piece, or with a block the editor
		// can't open, stops the build and nothing is published.
		for ( const key of keys ) {
			const missing = [];
			const content = blocks.serialize( make( plan, key, plan.pages[ key ], missing ) );
			pages[ key ] = { ...check( content ), missing, content };
		}
		const wrong = keys.filter( ( key ) => pages[ key ].missing.length || pages[ key ].invalid || pages[ key ].html );
		if ( wrong.length ) {
			window.anypressCopyResult = { pages };
			throw new Error( cfg.stopped + ' ' + wrong.map( ( key ) => `${ key } (${ [ ...pages[ key ].missing, pages[ key ].invalid && `${ pages[ key ].invalid } invalid`, pages[ key ].html && `${ pages[ key ].html } HTML` ].filter( Boolean ).join( ', ' ) })` ).join( '; ' ) );
		}
		for ( const [ i, key ] of keys.entries() ) {
			say( `${ cfg.working }: ${ i + 1 } / ${ keys.length }` );
			const { content, ...counts } = pages[ key ];
			const saved = await apiFetch( { path: cfg.route + '/page', method: 'POST', data: { key, content, invalid: counts.invalid, html: counts.html, token: cfg.token } } );
			pages[ key ] = { ...counts, id: saved.id, link: saved.link };
		}
		const finished = await apiFetch( { path: cfg.route + '/finish', method: 'POST', data: { token: cfg.token } } );
		window.anypressCopyResult = { pages, finished };
		say( cfg.done );
		if ( new URLSearchParams( window.location.search ).get( 'then' ) === 'home' ) window.location.href = cfg.home;
	};

	window.addEventListener( 'load', () => run().catch( ( error ) => {
		window.anypressCopyResult = { ...( window.anypressCopyResult || {} ), error: String( ( error && error.message ) || error ) };
		say( window.anypressCopyResult.error );
	} ) );
}() );
