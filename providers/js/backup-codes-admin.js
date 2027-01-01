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

	$( '.button-two-factor-backup-codes-generate' ).on( 'click', function() {
		wp.apiRequest( {
			method: 'POST',
			path: twoFactorBackupCodes.restPath,
			data: {
				user_id: parseInt( twoFactorBackupCodes.userId, 10 )
			}
		} ).then( function( response ) {
			var $codesList = $( '.two-factor-backup-codes-unused-codes' ),
				i;

			$( '.two-factor-backup-codes-error' ).hide().text( '' );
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
		} ).fail( function( response, status ) {
			var message =
				( response &&
					response.responseJSON &&
					response.responseJSON.message ) ||
				twoFactorBackupCodes.error ||
				status ||
				'',
				data =
					response &&
					response.responseJSON &&
					response.responseJSON.data,
				$error = $( '.two-factor-backup-codes-error' );

			if ( ! $error.length ) {
				$error = $(
					'<p class="two-factor-backup-codes-error" style="color:#d63638;"></p>'
				).insertBefore( '.two-factor-backup-codes-wrapper' );
			}

			$error.empty().append( document.createTextNode( message ) ).show();

			if ( data && data.revalidate_url ) {
				$error
					.append( ' ' )
					.append(
						$( '<a></a>' )
							.attr( 'href', data.revalidate_url )
							.text( twoFactorBackupCodes.revalidate )
					);
			}
		} );
	} );
}( jQuery ) );
