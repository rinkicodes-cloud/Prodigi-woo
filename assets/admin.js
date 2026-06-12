/* global jQuery, ProdigiWoo */
( function ( $ ) {
	'use strict';

	/**
	 * Upload a high-res print file into the private dir via admin-ajax.
	 */
	function handleUpload( e ) {
		e.preventDefault();
		var $btn   = $( this );
		var $field = $btn.closest( '.prodigi-asset-field' );
		var input  = $field.find( '.prodigi-asset-file' )[ 0 ];
		var $hidden = $field.find( '.prodigi-asset-input' );
		var $status = $field.find( '.prodigi-upload-status' );
		var $current = $field.find( '.prodigi-asset-current' );

		if ( ! input || ! input.files || ! input.files.length ) {
			$status.text( 'Choose a file first.' );
			return;
		}

		var data = new FormData();
		data.append( 'action', 'prodigi_upload_asset' );
		data.append( 'nonce', ProdigiWoo.uploadNonce );
		data.append( 'file', input.files[ 0 ] );

		$btn.prop( 'disabled', true );
		$status.text( ProdigiWoo.i18n.uploading );

		$.ajax( {
			url: ProdigiWoo.ajaxUrl,
			method: 'POST',
			data: data,
			processData: false,
			contentType: false
		} ).done( function ( res ) {
			if ( res && res.success ) {
				$hidden.val( res.data.file );
				$current.text( res.data.label ).addClass( 'is-set' );
				$status.text( '✓' );
			} else {
				$status.text( ( res && res.data && res.data.message ) || 'Upload failed.' );
			}
		} ).fail( function () {
			$status.text( 'Upload failed.' );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	}

	/** Read the Attributes JSON field into an object (tolerant of bad JSON). */
	function readAttrs( $field ) {
		var cur = $field && $field.length ? $.trim( $field.val() ) : '';
		if ( ! cur ) { return {}; }
		try { return JSON.parse( cur ) || {}; } catch ( err ) { return {}; }
	}

	/** Write an object back to the Attributes JSON field (or clear if empty). */
	function writeAttrs( $field, obj ) {
		if ( ! $field || ! $field.length ) { return; }
		var keys = Object.keys( obj );
		$field.val( keys.length ? JSON.stringify( obj ) : '' );
	}

	/**
	 * Render each attribute (paperType, colour, glaze…) as a labelled dropdown.
	 * Choosing a value writes it into the Attributes JSON field; "— none —"
	 * removes that key.
	 */
	/** Pretty attribute label: "mountColour" → "Mount colour". */
	function prettyName( name ) {
		var s = String( name ).replace( /([A-Z])/g, ' $1' ).replace( /[_-]+/g, ' ' ).toLowerCase().trim();
		return s.charAt( 0 ).toUpperCase() + s.slice( 1 );
	}

	function renderAttrs( $box, attrs, $attrField ) {
		$box.empty();
		if ( ! attrs || typeof attrs !== 'object' || Array.isArray( attrs ) ) { return; }

		var names = Object.keys( attrs );
		if ( ! names.length ) { return; }

		var shown = 0;

		names.forEach( function ( name ) {
			var values = attrs[ name ];
			values = Array.isArray( values ) ? values : ( values ? [ values ] : [] );

			// Single fixed value → set it silently, no dropdown (reduces clutter).
			if ( values.length <= 1 ) {
				if ( values.length === 1 ) {
					var seed = readAttrs( $attrField );
					if ( typeof seed[ name ] === 'undefined' ) {
						seed[ name ] = values[ 0 ];
						writeAttrs( $attrField, seed );
					}
				}
				return;
			}

			// Multi-value → a labelled dropdown the admin actually chooses from.
			if ( 0 === shown ) {
				$box.append( '<div class="prodigi-attr-hint">' + ( ProdigiWoo.i18n.chooseOptions || 'Choose options:' ) + '</div>' );
			}
			shown++;

			var current = readAttrs( $attrField );
			var $row = $( '<div class="prodigi-attr-row"></div>' );
			$row.append( '<label class="prodigi-attr-name">' + prettyName( name ) + '</label> ' );

			var $sel = $( '<select class="prodigi-attr-select"></select>' );
			$sel.append( '<option value="">' + ( ProdigiWoo.i18n.none || '— none —' ) + '</option>' );
			values.forEach( function ( v ) {
				var $opt = $( '<option></option>' ).attr( 'value', v ).text( v );
				if ( current[ name ] === v ) { $opt.prop( 'selected', true ); }
				$sel.append( $opt );
			} );

			$sel.on( 'change', function () {
				var obj = readAttrs( $attrField );
				var val = $( this ).val();
				if ( val === '' ) { delete obj[ name ]; } else { obj[ name ] = val; }
				writeAttrs( $attrField, obj );
			} );

			$row.append( $sel );
			$box.append( $row );
		} );
	}

	/**
	 * Validate a SKU against GET /products/{sku} and render its option dropdowns.
	 * Shared by the global "Load frame options" button and the variant builder.
	 *
	 * @param {string}  sku
	 * @param {jQuery}  $out       result text span
	 * @param {jQuery}  $box       container for option dropdowns
	 * @param {jQuery}  $attrField hidden Attributes JSON input
	 * @param {boolean} quiet      true = short note (frame defaults box)
	 * @param {jQuery}  $trigger   button to disable while running
	 */
	function runValidate( sku, $out, $box, $attrField, quiet, $trigger ) {
		if ( $trigger && $trigger.length ) { $trigger.prop( 'disabled', true ); }
		$out.removeClass( 'ok error' ).text( ProdigiWoo.i18n.validating );
		$box.empty();

		$.post( ProdigiWoo.ajaxUrl, {
			action: 'prodigi_validate_sku',
			nonce: ProdigiWoo.validateNonce,
			sku: sku
		} ).done( function ( res ) {
			if ( res && res.success ) {
				if ( quiet ) {
					$out.addClass( 'ok' ).text( ProdigiWoo.i18n.optionsLoaded || 'Options loaded — choose below.' );
				} else {
					$out.addClass( 'ok' ).text( res.data.message );
				}

				// Framed variation? Frame colour / glaze / mount come from the
				// product's global Frame defaults — don't offer them per variation
				// (a per-variation pick would override the global). Clear any saved
				// override so the global defaults always apply.
				var isFramed = /GLOBAL-CFP/i.test( sku || '' );
				if ( isFramed && ! quiet ) {
					// Framed: colour comes from the variation's Frame-colour axis and
					// is set by the wizard; glaze/mount use Prodigi defaults. Just show
					// a note — do NOT clear the saved attributes.
					$box.html( '<div class="prodigi-attr-hint">' + ( ProdigiWoo.i18n.frameGlobal || 'Frame colour comes from the variation; glaze / mount use Prodigi defaults.' ) + '</div>' );
				} else {
					renderAttrs( $box, res.data.attributes, $attrField );
				}
			} else {
				$out.addClass( 'error' ).text( ( res && res.data && res.data.message ) || 'Invalid SKU.' );
			}
		} ).fail( function () {
			$out.addClass( 'error' ).text( 'Validation failed.' );
		} ).always( function () {
			if ( $trigger && $trigger.length ) { $trigger.prop( 'disabled', false ); }
		} );
	}

	/** Global "Load frame options" button (frame-defaults box). */
	function handleValidate( e ) {
		e.preventDefault();
		var $btn = $( this );
		runValidate(
			$( '#' + $btn.attr( 'data-target' ) ).val(),
			$btn.siblings( '.prodigi-validate-result' ),
			$btn.siblings( '.prodigi-attr-options' ),
			$( '#' + $btn.attr( 'data-attr-target' ) ),
			!! $btn.attr( 'data-quiet' ),
			$btn
		);
	}

	/** Validate the SKU currently in a builder's field (no rebuild). */
	function validateBuilder( $btn ) {
		var $container = $btn.closest( '.prodigi-options' );
		runValidate(
			$( '#' + $btn.attr( 'data-target' ) ).val(),
			$container.find( '.prodigi-validate-result' ).first(),
			$container.find( '.prodigi-attr-options' ).first(),
			$( '#' + $btn.attr( 'data-attr-target' ) ),
			false,
			$btn
		);
	}

	/**
	 * Build a SKU from the global paper + framing + size, then validate it.
	 * One button does both — no separate Validate button needed.
	 */
	function handleBuild( e ) {
		e.preventDefault();
		var $btn     = $( this );
		var $row     = $btn.closest( '.prodigi-builder' );
		var framing  = $row.find( '.prodigi-framing' ).val();
		var size     = $.trim( $row.find( '.prodigi-size' ).val() );
		var $sku     = $( '#' + $btn.attr( 'data-target' ) );

		// Paper is global (one select on the General tab). Framed → Classic Frame.
		var paperPrefix = $( '.prodigi-paper' ).first().find( ':selected' ).attr( 'data-prefix' ) || 'GLOBAL-FAP';
		var prefix = ( framing === 'framed' ) ? 'GLOBAL-CFP' : paperPrefix;

		if ( ! size ) { return; }
		size = size.replace( /\s+/g, '' ).replace( /[×*]/g, 'X' ).toUpperCase();
		$sku.val( prefix + '-' + size );

		validateBuilder( $btn );
	}

	/**
	 * On load, re-render saved option dropdowns. The attribute lists live only at
	 * Prodigi, so we re-fetch them (via the Validate button) for any field that
	 * already has a saved value — renderAttrs then pre-selects from that value.
	 * Without this the saved frame colour / paper finish stays hidden until the
	 * admin clicks "Load frame options" again.
	 */
	function autoLoadSaved( $scope ) {
		// Global frame-defaults box: re-load if a frame default was saved.
		$scope.find( '.prodigi-validate' ).each( function () {
			var $btn = $( this );
			var $attrField = $( '#' + $btn.attr( 'data-attr-target' ) );
			if ( $attrField.length && $.trim( $attrField.val() ) ) {
				$btn.trigger( 'click' );
			}
		} );
		// Variant builders are not auto-validated on load — the wizard owns
		// generation, and auto-validating framed SKUs must not disturb their
		// saved attributes. Admin can still click "Build & validate" manually.
	}

	$( document ).on( 'click', '.prodigi-upload', handleUpload );
	$( document ).on( 'click', '.prodigi-validate', handleValidate );
	$( document ).on( 'click', '.prodigi-build', handleBuild );

	// Simple product + General tab on first paint.
	$( function () { autoLoadSaved( $( document ) ); } );
	// Variations load lazily via AJAX when the panel opens.
	$( document ).on( 'woocommerce_variations_loaded', function () {
		autoLoadSaved( $( '#variable_product_options' ) );
	} );

	/* ===================================================================
	 * Variation generator wizard
	 * =================================================================== */

	var wizard = { productId: 0, colorsLoaded: false, validation: {} };

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"]/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ c ];
		} );
	}

	/** Uppercase size token used in SKUs: "12x16" -> "12X16". */
	function sizeToken( size ) {
		return String( size ).replace( /\s+/g, '' ).replace( /[×*]/g, 'X' ).toUpperCase();
	}

	/** Resolve a paper key (e.g. "hpr") to its SKU prefix via the localized list. */
	function prefixForKey( key ) {
		var list = ProdigiWoo.papers || [];
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].key === key ) { return list[ i ].prefix; }
		}
		return 'GLOBAL-FAP';
	}

	/** Per-variation builder paper prefix — from the product's stored paper key. */
	function paperPrefix() {
		return prefixForKey( $( '#prodigi_product_paper' ).val() || 'fap' );
	}

	/** Wizard's selected paper prefix. */
	function wizardPaperPrefix() {
		return $( '#prodigi-wizard-modal .pw-paper' ).find( ':selected' ).attr( 'data-prefix' ) || 'GLOBAL-FAP';
	}

	/** Wizard's selected paper key. */
	function wizardPaperKey() {
		return $( '#prodigi-wizard-modal .pw-paper' ).val() || 'fap';
	}

	function wizardSizes() {
		return ( ProdigiWoo.sizes || [] );
	}

	/** Build the modal markup. Colours render empty until loaded / Framed ticked. */
	function renderWizard() {
		var sizes = wizardSizes().map( function ( s ) {
			return '<label class="pw-chk"><input type="checkbox" class="pw-size" value="' + esc( s ) + '"> ' + esc( s ) + '</label>';
		} ).join( '' );

		var papers = ( ProdigiWoo.papers || [] ).map( function ( p ) {
			return '<option value="' + esc( p.key ) + '" data-prefix="' + esc( p.prefix ) + '">' + esc( p.label ) + '</option>';
		} ).join( '' );

		return '' +
			'<div class="pw-overlay"></div>' +
			'<div class="pw-dialog" role="dialog" aria-modal="true">' +
				'<div class="pw-head"><h2>' + esc( ProdigiWoo.i18n.wizardTitle || 'Generate Prodigi variations' ) + '</h2>' +
					'<button type="button" class="pw-close" aria-label="Close">&times;</button></div>' +
				'<div class="pw-body">' +
					'<div class="pw-section"><h3>1. ' + esc( ProdigiWoo.i18n.paper || 'Paper' ) + '</h3>' +
						'<select class="pw-paper">' + papers + '</select>' +
						'<p class="pw-muted">' + esc( ProdigiWoo.i18n.paperNote || 'Unframed prints use this paper. Framed prints use the Classic Frame line.' ) + '</p></div>' +
					'<div class="pw-section"><h3>2. ' + esc( ProdigiWoo.i18n.sizes || 'Sizes' ) + '</h3>' +
						'<label class="pw-chk pw-all"><input type="checkbox" class="pw-size-all"> ' + esc( ProdigiWoo.i18n.selectAll || 'Select all' ) + '</label>' +
						'<div class="pw-grid">' + sizes + '</div></div>' +
					'<div class="pw-section"><h3>3. ' + esc( ProdigiWoo.i18n.framing || 'Framing' ) + '</h3>' +
						'<label class="pw-chk"><input type="checkbox" class="pw-framing" value="unframed" checked> ' + esc( ProdigiWoo.i18n.unframed || 'Unframed' ) + '</label>' +
						'<label class="pw-chk"><input type="checkbox" class="pw-framing" value="framed"> ' + esc( ProdigiWoo.i18n.framed || 'Framed' ) + '</label></div>' +
					'<div class="pw-section pw-colors-section" style="display:none;"><h3>4. ' + esc( ProdigiWoo.i18n.colours || 'Frame colours' ) + '</h3>' +
						'<div class="pw-colors"><span class="pw-muted">' + esc( ProdigiWoo.i18n.loading || 'Loading…' ) + '</span></div>' +
						'<p class="pw-muted">' + esc( ProdigiWoo.i18n.glazeNote || 'Glaze / mount use Prodigi defaults (Perspex glaze, no mount).' ) + '</p></div>' +
					'<div class="pw-section"><h3>5. ' + esc( ProdigiWoo.i18n.validate || 'Validate SKUs' ) + '</h3>' +
						'<button type="button" class="button pw-validate">' + esc( ProdigiWoo.i18n.validate || 'Validate SKUs' ) + '</button>' +
						'<div class="pw-results"></div></div>' +
				'</div>' +
				'<div class="pw-foot">' +
					'<label class="pw-chk pw-replace-wrap"><input type="checkbox" class="pw-replace"> ' + esc( ProdigiWoo.i18n.replace || 'Delete existing variations first' ) + '</label>' +
					'<span class="pw-status"></span>' +
					'<button type="button" class="button pw-cancel">' + esc( ProdigiWoo.i18n.cancel || 'Cancel' ) + '</button>' +
					'<button type="button" class="button button-primary pw-create" disabled>' + esc( ProdigiWoo.i18n.create || 'Create variations' ) + '</button>' +
				'</div>' +
			'</div>';
	}

	function openWizard( productId ) {
		wizard = { productId: productId, colorsLoaded: false, validation: {} };
		var $m = $( '#prodigi-wizard-modal' );
		// Detach from the WooCommerce options panel — its global `label` styles
		// (float/width/negative-margin) otherwise mangle our checkboxes.
		if ( $m.parent().get( 0 ) !== document.body ) {
			$m.appendTo( document.body );
		}
		$m.html( renderWizard() ).show();
	}

	function closeWizard() {
		$( '#prodigi-wizard-modal' ).hide().empty();
	}

	function selectedSizes() {
		return $( '#prodigi-wizard-modal .pw-size:checked' ).map( function () { return this.value; } ).get();
	}
	function selectedFramings() {
		return $( '#prodigi-wizard-modal .pw-framing:checked' ).map( function () { return this.value; } ).get();
	}
	function selectedColors() {
		return $( '#prodigi-wizard-modal .pw-color:checked' ).map( function () { return this.value; } ).get();
	}

	/** Unique SKUs for the current selection, mapped to their framing|size key. */
	function buildSkuList() {
		var sizes = selectedSizes();
		var framings = selectedFramings();
		var map = {}; // sku -> [ "framing|size", ... ]
		var prefix = wizardPaperPrefix();
		framings.forEach( function ( fr ) {
			sizes.forEach( function ( sz ) {
				var sku = ( fr === 'framed' ) ? 'GLOBAL-CFP-' + sizeToken( sz ) : prefix + '-' + sizeToken( sz );
				( map[ sku ] = map[ sku ] || [] ).push( fr + '|' + sz );
			} );
		} );
		return map;
	}

	function loadColors() {
		if ( wizard.colorsLoaded ) { return; }
		var $box = $( '#prodigi-wizard-modal .pw-colors' );
		$.post( ProdigiWoo.ajaxUrl, { action: 'prodigi_wizard_colors', nonce: ProdigiWoo.wizardNonce } )
			.done( function ( res ) {
				if ( res && res.success && res.data.colors.length ) {
					wizard.colorsLoaded = true;
					$box.html( res.data.colors.map( function ( c ) {
						return '<label class="pw-chk"><input type="checkbox" class="pw-color" value="' + esc( c ) + '"> ' + esc( c ) + '</label>';
					} ).join( '' ) );
				} else {
					$box.html( '<span class="pw-error">' + esc( ( res && res.data && res.data.message ) || 'Could not load colours.' ) + '</span>' );
				}
			} )
			.fail( function () { $box.html( '<span class="pw-error">Could not load colours.</span>' ); } );
	}

	function runValidation() {
		var map = buildSkuList();
		var skus = Object.keys( map );
		var $res = $( '#prodigi-wizard-modal .pw-results' );
		if ( ! skus.length ) { $res.html( '<span class="pw-error">Pick sizes + framing first.</span>' ); return; }

		$( '#prodigi-wizard-modal .pw-validate' ).prop( 'disabled', true );
		$res.html( '<span class="pw-muted">' + esc( ProdigiWoo.i18n.validating || 'Validating…' ) + '</span>' );

		$.post( ProdigiWoo.ajaxUrl, { action: 'prodigi_wizard_validate', nonce: ProdigiWoo.wizardNonce, skus: skus } )
			.done( function ( res ) {
				if ( ! res || ! res.success ) { $res.html( '<span class="pw-error">Validation failed.</span>' ); return; }
				wizard.validation = res.data.results || {};
				renderValidation( map );
			} )
			.fail( function () { $res.html( '<span class="pw-error">Validation failed.</span>' ); } )
			.always( function () { $( '#prodigi-wizard-modal .pw-validate' ).prop( 'disabled', false ); } );
	}

	function renderValidation( map ) {
		var rows = '';
		var anyOk = false;
		Object.keys( map ).forEach( function ( sku ) {
			var r = wizard.validation[ sku ] || { ok: false, message: 'No result' };
			if ( r.ok ) { anyOk = true; }
			rows += '<tr class="' + ( r.ok ? 'pw-ok' : 'pw-bad' ) + '">' +
				'<td>' + ( r.ok ? '✓' : '✗' ) + '</td>' +
				'<td><code>' + esc( sku ) + '</code></td>' +
				'<td>' + esc( r.message ) + '</td>' +
				'<td>' + ( r.ok ? '' : '<button type="button" class="button-link pw-retry" data-sku="' + esc( sku ) + '">' + esc( ProdigiWoo.i18n.retry || 'Retry' ) + '</button>' ) + '</td>' +
			'</tr>';
		} );
		$( '#prodigi-wizard-modal .pw-results' ).html(
			'<table class="pw-table"><tbody>' + rows + '</tbody></table>'
		);
		$( '#prodigi-wizard-modal .pw-create' ).prop( 'disabled', ! anyOk );
	}

	function retrySku( sku ) {
		var map = buildSkuList();
		$.post( ProdigiWoo.ajaxUrl, { action: 'prodigi_wizard_validate', nonce: ProdigiWoo.wizardNonce, skus: [ sku ] } )
			.done( function ( res ) {
				if ( res && res.success && res.data.results[ sku ] ) {
					wizard.validation[ sku ] = res.data.results[ sku ];
					renderValidation( map );
				}
			} );
	}

	/** "framing|size" combos whose SKU failed validation (to skip on create). */
	function failedCombos() {
		var map = buildSkuList();
		var skip = [];
		Object.keys( map ).forEach( function ( sku ) {
			var r = wizard.validation[ sku ];
			if ( ! r || ! r.ok ) { skip = skip.concat( map[ sku ] ); }
		} );
		return skip;
	}

	function runCreate() {
		var $status = $( '#prodigi-wizard-modal .pw-status' );
		var $btn = $( '#prodigi-wizard-modal .pw-create' );
		$btn.prop( 'disabled', true );
		$status.removeClass( 'pw-error' ).text( ProdigiWoo.i18n.creating || 'Creating…' );

		$.post( ProdigiWoo.ajaxUrl, {
			action: 'prodigi_wizard_generate',
			nonce: ProdigiWoo.wizardNonce,
			product_id: wizard.productId,
			paper: wizardPaperKey(),
			sizes: selectedSizes(),
			framings: selectedFramings(),
			colors: selectedColors(),
			skip: failedCombos(),
			replace: $( '#prodigi-wizard-modal .pw-replace' ).is( ':checked' ) ? 1 : ''
		} )
			.done( function ( res ) {
				if ( res && res.success ) {
					$status.text( res.data.message );
					setTimeout( function () { window.location.reload(); }, 1200 );
				} else {
					$status.addClass( 'pw-error' ).text( ( res && res.data && res.data.message ) || 'Failed.' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				$status.addClass( 'pw-error' ).text( 'Request failed.' );
				$btn.prop( 'disabled', false );
			} );
	}

	// Wizard events (delegated).
	$( document ).on( 'click', '.prodigi-wizard-open', function ( e ) {
		e.preventDefault();
		openWizard( parseInt( $( this ).attr( 'data-product' ), 10 ) || 0 );
	} );
	$( document ).on( 'click', '#prodigi-wizard-modal .pw-close, #prodigi-wizard-modal .pw-cancel, #prodigi-wizard-modal .pw-overlay', closeWizard );
	$( document ).on( 'change', '#prodigi-wizard-modal .pw-size-all', function () {
		$( '#prodigi-wizard-modal .pw-size' ).prop( 'checked', this.checked );
	} );
	$( document ).on( 'change', '#prodigi-wizard-modal .pw-framing', function () {
		var framed = $( '#prodigi-wizard-modal .pw-framing[value="framed"]' ).is( ':checked' );
		$( '#prodigi-wizard-modal .pw-colors-section' ).toggle( framed );
		if ( framed ) { loadColors(); }
	} );
	$( document ).on( 'click', '#prodigi-wizard-modal .pw-validate', runValidation );
	$( document ).on( 'click', '#prodigi-wizard-modal .pw-retry', function () { retrySku( $( this ).attr( 'data-sku' ) ); } );
	$( document ).on( 'click', '#prodigi-wizard-modal .pw-create', runCreate );
} )( jQuery );
