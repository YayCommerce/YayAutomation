/**
 * The order screen's Tags box: WooCommerce's selectWoo over the order's tags, searched through admin-ajax. A typed name the list
 * doesn't have is sent as `new:<name>`; the server finds or makes the tag on save.
 */
( function ( $ ) {
	var config = window.yayMatikOrderTags;
	if ( ! $ || ! $.fn.selectWoo || ! config ) {
		return;
	}
	$( function () {
		$( 'select.yaymatik-order-tags' ).selectWoo( {
			tags: true,
			width: '100%',
			placeholder: config.placeholder,
			minimumInputLength: 0,
			createTag: function ( params ) {
				var name = $.trim( params.term ).replace( /\s+/g, ' ' );
				return name ? { id: config.newPrefix + name, text: name, newTag: true } : null;
			},
			templateResult: function ( item ) {
				return item.newTag ? config.create.replace( '%s', item.text ) : item.text;
			},
			ajax: {
				url: config.ajaxUrl,
				dataType: 'json',
				delay: 250,
				data: function ( params ) {
					return { action: config.action, nonce: config.nonce, term: params.term || '' };
				},
				processResults: function ( data ) {
					var items = ( data && data.items ) || [];
					return {
						results: items.map( function ( item ) {
							return { id: item.key, text: item.name };
						} ),
					};
				},
			},
		} );
	} );
} )( window.jQuery );
