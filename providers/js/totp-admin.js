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

	var showError = function( response, status, $after, hint ) {
		var json = ( response && response.responseJSON ) || {},
			$error = $( '#totp-setup-error' ),
			$message;

		if ( ! $error.length ) {
			$error = $(
				'<div class="error" id="totp-setup-error" role="alert"><p></p></div>'
			).insertAfter( $after );
		}

		$message = $error.find( 'p' );
		$message.text(
			json.message || ( response && response.statusText ) || status || ''
		);

		if ( 'revalidation_required' === json.code && json.data && json.data.revalidate_url ) {
			if ( hint ) {
				$message.append( ' ', document.createTextNode( hint ) );
			}

			$message.append(
				' ',
				$( '<a class="button"></a>' )
					.attr(
						'href',
						json.data.revalidate_url +
							'&redirect_to=' +
							encodeURIComponent( window.location.href.split( '#' )[ 0 ] + '#two-factor-options' )
					)
					.text( twoFactorTotpAdmin.revalidateLabel )
			);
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
					showError( response, status, $( '.totp-submit' ), twoFactorTotpAdmin.rescanHint );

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

	// "Verify" is not a submit button, so handle Enter in the code field here.
	$( '#two-factor-totp-options' ).on(
		'keydown',
		'#two-factor-totp-authcode',
		function( e ) {
			if ( 'Enter' === e.key ) {
				e.preventDefault();
				$( '.totp-submit' ).trigger( 'click' );
			}
		}
	);

	$( '#two-factor-totp-options' ).on(
		'click',
		'.button.reset-totp-key',
		function( e ) {
			var $button = $( this );

			e.preventDefault();

			wp.apiRequest( {
				method: 'DELETE',
				path: twoFactorTotpAdmin.restPath,
				data: {
					user_id: parseInt( twoFactorTotpAdmin.userId, 10 )
				}
			} ).fail( function( response, status ) {
				showError( response, status, $button );
			} ).then( function( response ) {
				var totpUrl;

				$( '#enabled-Two_Factor_Totp' ).prop( 'checked', false );
				$( '#two-factor-totp-options' ).html( response.html );

				totpUrl = $( '#two-factor-qr-code a' ).attr( 'href' );
				if ( totpUrl ) {
					generateQrCode( totpUrl );
				}
			} );
		}
	);
}( jQuery ) );
