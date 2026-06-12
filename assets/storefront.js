/* global jQuery */
/**
 * Art-print product page: show the "Frame colour" dropdown only when Frame =
 * Framed. Unframed variations carry an empty (any) colour, so hiding it never
 * blocks Add to cart.
 */
( function ( $ ) {
	'use strict';

	function frameSelect( $form ) { return $form.find( 'select[name="attribute_frame"]' ); }
	function colourSelect( $form ) { return $form.find( 'select[name="attribute_frame-colour"]' ); }

	function isFramed( val ) {
		val = String( val || '' ).toLowerCase();
		return val.indexOf( 'fram' ) !== -1 && val.indexOf( 'un' ) === -1;
	}

	function toggleColour( $form ) {
		var $colour = colourSelect( $form );
		if ( ! $colour.length ) { return; }
		var $row = $colour.closest( 'tr' );
		if ( isFramed( frameSelect( $form ).val() ) ) {
			$row.show();
		} else {
			$row.hide();
			if ( $colour.val() ) {
				$colour.val( '' ).trigger( 'change' );
			}
		}
	}

	$( function () {
		$( '.prodigi-art-page form.variations_form' ).each( function () {
			var $form = $( this );
			toggleColour( $form );
			$form.on( 'change', 'select[name="attribute_frame"]', function () { toggleColour( $form ); } );
			$form.on( 'woocommerce_update_variation_values reset_data', function () { toggleColour( $form ); } );
		} );
	} );
} )( jQuery );
