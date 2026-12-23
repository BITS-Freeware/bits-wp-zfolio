/**
 * zFolio Navigation and zFolio Sidebar block editors. Plain wp.* JavaScript,
 * no build step. Both blocks are rendered on the server.
 */
( function ( wp ) {
	const { registerBlockType } = wp.blocks;
	const { createElement: el, useEffect, useState } = wp.element;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, SelectControl, ToggleControl } = wp.components;
	const ServerSideRender = wp.serverSideRender;
	const apiFetch = wp.apiFetch;
	const { __ } = wp.i18n;

	function useConnections() {
		const [ items, setItems ] = useState( [] );

		useEffect( () => {
			let live = true;

			apiFetch( { path: '/bristlecone-zfolio/v1/connections' } )
				.then( ( result ) => live && setItems( result ) )
				.catch( () => live && setItems( [] ) );

			return () => {
				live = false;
			};
		}, [] );

		return items;
	}

	function connectionControl( attributes, setAttributes, connections ) {
		return el( SelectControl, {
			label: __( 'Connection', 'bristlecone-zfolio' ),
			help: __( 'Leave on Automatic to use the page being viewed, or else the connection in site mode.', 'bristlecone-zfolio' ),
			value: attributes.connection,
			options: [ { value: '', label: __( 'Automatic', 'bristlecone-zfolio' ) } ].concat(
				connections.map( ( item ) => ( { value: item.id, label: item.label } ) )
			),
			onChange: ( connection ) => setAttributes( { connection } ),
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
		} );
	}

	function edit( name, title, extra ) {
		return function Edit( { attributes, setAttributes } ) {
			const blockProps = useBlockProps();
			const connections = useConnections();

			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title },
						connectionControl( attributes, setAttributes, connections ),
						extra ? extra( attributes, setAttributes ) : null
					)
				),
				el( ServerSideRender, {
					block: name,
					attributes,
					EmptyResponsePlaceholder: () =>
						el(
							'p',
							{ className: 'zfolio-note' },
							__( 'Nothing to show yet: choose a connection, or view a zFolio page.', 'bristlecone-zfolio' )
						),
				} )
			);
		};
	}

	registerBlockType( 'bristlecone-zfolio/navigation', {
		edit: edit( 'bristlecone-zfolio/navigation', __( 'zFolio Navigation', 'bristlecone-zfolio' ) ),
		save: () => null,
	} );

	registerBlockType( 'bristlecone-zfolio/sidebar', {
		edit: edit( 'bristlecone-zfolio/sidebar', __( 'zFolio Sidebar', 'bristlecone-zfolio' ), ( attributes, setAttributes ) =>
			el( ToggleControl, {
				label: __( 'Show previous and next links', 'bristlecone-zfolio' ),
				checked: attributes.showPager,
				onChange: ( showPager ) => setAttributes( { showPager } ),
				__nextHasNoMarginBottom: true,
			} )
		),
		save: () => null,
	} );
} )( window.wp );
