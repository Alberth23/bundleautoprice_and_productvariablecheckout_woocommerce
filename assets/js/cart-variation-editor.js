( function ( $ ) {
    'use strict';

    var cfg = window.YithBundleAutoPriceCart || {};
    if ( ! cfg.ajaxUrl || ! cfg.nonce ) {
        return;
    }

    function onChangeSelect( ev ) {
        var $select = $( ev.currentTarget );
        var $wrap   = $select.closest( '.yith-bundle-auto-price-cart-editor' );
        var cartKey = $wrap.data( 'parent-key' ) || '';
        var baseId  = $select.data( 'child-base-id' ) || 0;
        var varId   = parseInt( $select.val(), 10 ) || 0;

        if ( ! cartKey || ! baseId || ! varId ) {
            return;
        }

        $select.prop( 'disabled', true );

        $.ajax( {
            url: cfg.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'ybap_update_child_variation',
                nonce: cfg.nonce,
                cart_key: cartKey,
                child_base_id: baseId,
                variation_id: varId
            }
        } )
        .always( function () {
            $select.prop( 'disabled', false );
        } )
        .done( function ( res ) {
            // Recarrega sempre para garantir que totais/preços sejam recalculados.
            window.setTimeout( function(){ window.location.reload(); }, 50 );
        } )
        .fail( function () {
            // Silent fallback.
        } );
    }

    $( document ).on( 'change', '.yith-bundle-auto-price-cart-editor .ybap-variation-select', onChangeSelect );
} )( window.jQuery );
