( function ( $ ) {
	'use strict';

	var settings = window.YithBundleAutoPrice || {};
	var labels = settings.labels || {};
	var productId = settings.productId || 0;

	if ( ! settings.ajaxUrl || ! settings.nonce || ! productId ) {
		return;
	}

	var selectors = [
		'#_regular_price',
		'input[name="_regular_price"]',
		'input[name="bundle_regular_price"]',
		'input.yith-wcpb-bundle-price'
	];

	function findRegularInput() {
		for ( var i = 0; i < selectors.length; i++ ) {
			var field = document.querySelector( selectors[ i ] );
			if ( field ) {
				return field;
			}
		}
		return null;
	}

	function buildInterface() {
		var field = findRegularInput();

		if ( ! field || field.dataset.yithBundleAutoPriceReady ) {
			return;
		}

		field.dataset.yithBundleAutoPriceReady = '1';

		var $field = $( field );
		var $button = $( '<button type="button" class="button button-secondary yith-bundle-auto-price-admin-refresh"></button>' );
		var $notice = $( '<span class="yith-bundle-auto-price-admin-notice" aria-live="polite"></span>' );

		$button.text( labels.button || 'Update price' );

		$button.on( 'click', function ( event ) {
			event.preventDefault();

			if ( $button.prop( 'disabled' ) ) {
				return;
			}

			$notice.text( '' );
			$button.prop( 'disabled', true ).text( labels.updating || 'Updating...' );

			$.ajax( {
				url: settings.ajaxUrl,
				method: 'POST',
				dataType: 'json',
				data: {
					action: 'yith_bundle_auto_price_refresh',
					nonce: settings.nonce,
					product_id: productId
				}
			} )
				.done( function ( response ) {
					if ( response && response.success && response.data ) {
						if ( typeof response.data.price !== 'undefined' ) {
							$field.val( response.data.price );
							$field.trigger( 'change' );
						}

						var message = labels.success || 'Price updated successfully.';
						$notice.text( message );
					} else {
						var fallback = labels.failed || 'Failed to update.';
						$notice.text( fallback );
					}
				} )
				.fail( function () {
					var fallback = labels.failed || 'Failed to update.';
					$notice.text( fallback );
				} )
				.always( function () {
					$button.prop( 'disabled', false ).text( labels.button || 'Update price' );
				} );
		} );

		$button.insertAfter( $field );
		$notice.insertAfter( $button );
	}

	$( document ).ready( function () {
		buildInterface();
	} );

	$( document ).on( 'woocommerce-product-type-change', function ( event, type ) {
		if ( 'yith_bundle' === type ) {
			window.setTimeout( buildInterface, 200 );
		}
	} );
}( window.jQuery ) );
