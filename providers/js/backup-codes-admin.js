/* global twoFactorBackupCodes, jQuery */
( function( $ ) {
	$( '.button-two-factor-backup-codes-copy' ).on( 'click', function() {
		var codesText = $( '.two-factor-backup-codes-wrapper' ).data(
				'codesText'
			),
			$temp;

		if ( ! codesText ) {
			return;
		}

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( codesText );
			return;
		}

		$temp = $( '<textarea>' )
			.val( codesText )
			.css( { position: 'absolute', left: '-9999px' } );
		$( 'body' ).append( $temp );
		$temp[ 0 ].select();
		document.execCommand( 'copy' );
		$temp.remove();
	} );

	var showError = function( response, status ) {
		var json = response.responseJSON || {},
			$error = $( '#two-factor-backup-codes-error' ),
			$message;

		if ( ! $error.length ) {
			$error = $(
				'<div class="error" id="two-factor-backup-codes-error" role="alert"><p></p></div>'
			).appendTo( '#two-factor-backup-codes' );
		}

		$message = $error.find( 'p' );
		$message.text( json.message || response.statusText || status || '' );

		if ( 'revalidation_required' === json.code && json.data && json.data.revalidate_url ) {
			$message.append(
				' ',
				$( '<a class="button"></a>' )
					.attr(
						'href',
						json.data.revalidate_url +
							'&redirect_to=' +
							encodeURIComponent( window.location.href.split( '#' )[ 0 ] + '#two-factor-options' )
					)
					.text( twoFactorBackupCodes.revalidateLabel )
			);
		}
	};

	$( '.button-two-factor-backup-codes-generate' ).on( 'click', function() {
		wp.apiRequest( {
			method: 'POST',
			path: twoFactorBackupCodes.restPath,
			data: {
				user_id: parseInt( twoFactorBackupCodes.userId, 10 )
			}
		} ).fail( showError ).then( function( response ) {
			var $codesList = $( '.two-factor-backup-codes-unused-codes' ),
				i;

			$( '#two-factor-backup-codes-error' ).remove();
			$( '.two-factor-backup-codes-wrapper' ).show();
			$codesList.html( '' );
			$codesList.css( {
				'column-count': 2,
				'column-gap': '80px',
				'max-width': '420px'
			} );
			$( '.two-factor-backup-codes-wrapper' ).data(
				'codesText',
				response.codes_text
			);

			// Append the codes.
			for ( i = 0; i < response.codes.length; i++ ) {
				$codesList.append(
					'<li class="two-factor-backup-codes-token">' +
						response.codes[ i ] +
						'</li>'
				);
			}

			// Update counter.
			$( '.two-factor-backup-codes-count' ).html( response.i18n.count );
			$( '#two-factor-backup-codes-download-link' ).attr(
				'href',
				response.download_link
			);
		} );
	} );
}( jQuery ) );
