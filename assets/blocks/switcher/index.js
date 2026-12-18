/**
 * zero-lingua/switcher — editor side, unbuilt (createElement, no JSX). Placements only say where
 * the switcher appears; shape, labels, position and appearance live in Settings → language switcher.
 * The canvas preview is a ServerSideRender of Frontend\Switcher::render.
 */
( function ( wp ) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;

	var brand = window.ZL_SWITCHER_BRAND || null;
	var icon = ( brand && brand.body )
		? el( 'svg', { viewBox: brand.viewBox || '0 0 24 24', dangerouslySetInnerHTML: { __html: brand.body } } )
		: 'translation';

	var note = ( brand && brand.placementNote )
		? brand.placementNote
		: __( 'Shape, labels, position and appearance are configured once in Settings → language switcher.', 'zero-lingua' );

	function settingsLink() {
		if ( ! brand || ! brand.settingsUrl ) {
			return null;
		}
		var label = __( 'Open language switcher settings', 'zero-lingua' );
		if ( wp.components && wp.components.ExternalLink ) {
			return el( wp.components.ExternalLink, { href: brand.settingsUrl }, label );
		}
		return el( 'a', { href: brand.settingsUrl, target: '_blank', rel: 'noopener noreferrer' }, label );
	}

	function hasLegacy( attrs ) {
		return !! attrs && (
			undefined !== attrs.design
			|| undefined !== attrs.showFlags
			|| undefined !== attrs.showNames
			|| undefined !== attrs.hideActive
		);
	}

	function legacyNotice( props ) {
		if ( ( brand && brand.switcherConfigured ) || ! hasLegacy( props.attributes ) ) {
			return null;
		}
		var Btn = wp.components && wp.components.Button;
		return el(
			'div',
			{ style: { marginTop: '12px', paddingTop: '12px', borderTop: '1px solid #e0e0e0' } },
			el( 'p', { style: { marginTop: 0 } }, __( 'This block still uses older per-block settings.', 'zero-lingua' ) ),
			Btn
				? el( Btn, {
					variant: 'secondary',
					isSmall: true,
					onClick: function () {
						props.setAttributes( { design: undefined, showFlags: undefined, showNames: undefined, hideActive: undefined } );
					}
				}, __( 'Use site settings', 'zero-lingua' ) )
				: null
		);
	}

	wp.blocks.registerBlockType( 'zero-lingua/switcher', {
		icon: icon,
		edit: function ( props ) {
			var blockProps = wp.blockEditor.useBlockProps();
			return el(
				wp.element.Fragment,
				null,
				el(
					wp.blockEditor.InspectorControls,
					null,
					el(
						wp.components.PanelBody,
						{ title: __( 'Language switcher', 'zero-lingua' ) },
						el( 'p', null, note ),
						settingsLink(),
						legacyNotice( props )
					)
				),
				el(
					'div',
					blockProps,
					el( wp.serverSideRender, {
						block: 'zero-lingua/switcher',
						attributes: props.attributes,
						EmptyResponsePlaceholder: function () {
							return el( 'p', null, __( 'Language switcher — add a target language in Zerø Lingua to see it.', 'zero-lingua' ) );
						}
					} )
				)
			);
		},
		save: function () {
			return null; // dynamic: the server renders it
		}
	} );
} )( window.wp );
