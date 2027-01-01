/* global twoFactorTotpAdmin, qrcode, jQuery */
( function( $ ) {
	var generateQrCode = function( totpUrl ) {
		var $qrLink = $( '#two-factor-qr-code a' ),
			qr,
			svg,
			title;

		if ( ! $qrLink.length || typeof qrcode === 'undefined' ) {
			return;
		}

		qr = qrcode( 0, 'L' );

		qr.addData( totpUrl );
		qr.make();
		$qrLink.html( qr.createSvgTag( 5 ) );

		svg = $qrLink.find( 'svg' )[ 0 ];
		if ( svg ) {
			var ariaLabel =
				typeof twoFactorTotpAdmin !== 'undefined' &&
				twoFactorTotpAdmin &&
				twoFactorTotpAdmin.qrCodeAriaLabel
					? twoFactorTotpAdmin.qrCodeAriaLabel
					: 'Authenticator App QR Code';
			title = document.createElement( 'title' );
			svg.setAttribute( 'role', 'img' );
			svg.setAttribute( 'aria-label', ariaLabel );
			title.innerText = ariaLabel;
			svg.appendChild( title );
		}
	};

	var checkbox = document.getElementById( 'enabled-Two_Factor_Totp' );

	// Focus the auth code input when the checkbox is clicked.
	if ( checkbox ) {
		checkbox.addEventListener( 'click', function( e ) {
			if ( e.target.checked ) {
				document.getElementById( 'two-factor-totp-authcode' ).focus();
			}
		} );
	}

	$( '#two-factor-totp-options' ).on(
		'click',
		'.totp-submit',
		function( e ) {
			var key = $( '#two-factor-totp-key' ).val(),
				code = $( '#two-factor-totp-authcode' ).val();

			e.preventDefault();

			wp.apiRequest( {
				method: 'POST',
				path: twoFactorTotpAdmin.restPath,
				data: {
					user_id: parseInt( twoFactorTotpAdmin.userId, 10 ),
					key: key,
					code: code,
					enable_provider: true
				}
			} )
				.fail( function( response, status ) {
					var errorMessage =
							( response &&
								response.responseJSON &&
								response.responseJSON.message ) ||
							( response && response.statusText ) ||
							status ||
							'',
						$error = $( '#totp-setup-error' );

					if ( ! $error.length ) {
						$error = $(
							'<div class="error" id="totp-setup-error"><p></p></div>'
						).insertAfter( $( '.totp-submit' ) );
					}

					$error.find( 'p' ).text( errorMessage );

					$( '#enabled-Two_Factor_Totp' )
						.prop( 'checked', false )
						.trigger( 'change' );
					$( '#two-factor-totp-authcode' ).val( '' );
				} )
				.then( function( response ) {
					$( '#enabled-Two_Factor_Totp' )
						.prop( 'checked', true )
						.trigger( 'change' );
					$( '#two-factor-totp-options' ).html( response.html );
				} );
		}
	);

	$( '#two-factor-totp-options' ).on(
		'click',
		'.button.reset-totp-key',
		function( e ) {
			e.preventDefault();

			wp.apiRequest( {
				method: 'DELETE',
				path: twoFactorTotpAdmin.restPath,
				data: {
					user_id: parseInt( twoFactorTotpAdmin.userId, 10 )
				}
			} ).then( function( response ) {
				var totpUrl;

				$( '#enabled-Two_Factor_Totp' ).prop( 'checked', false );
				$( '#two-factor-totp-options' ).html( response.html );

				totpUrl = $( '#two-factor-qr-code a' ).attr( 'href' );
				if ( totpUrl ) {
					generateQrCode( totpUrl );
				}
			} ).fail( function( response, status ) {
				var errorMessage =
						( response &&
							response.responseJSON &&
							response.responseJSON.message ) ||
						( response && response.statusText ) ||
						status ||
						'',
					data =
						response &&
						response.responseJSON &&
						response.responseJSON.data,
					$error = $( '#totp-reset-error' );

				if ( ! $error.length ) {
					$error = $(
						'<div class="error" id="totp-reset-error"><p></p></div>'
					).insertAfter( $( '.reset-totp-key' ).closest( 'p' ) );
				}

				$error.find( 'p' ).empty().append( document.createTextNode( errorMessage ) );

				if ( data && data.revalidate_url ) {
					$error
						.find( 'p' )
						.append( ' ' )
						.append(
							$( '<a></a>' )
								.attr( 'href', data.revalidate_url )
								.text( twoFactorTotpAdmin.revalidate )
						);
				}
			} );
		}
	);
}( jQuery ) );
