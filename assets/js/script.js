/**
 * Attendance Manager — Frontend & Admin JavaScript v1.1
 *
 * Features:
 *  - Live selfie camera modal with real-time date/time stamp on video
 *  - Canvas capture with timestamp burned into image
 *  - Geolocation capture at punch-in
 *  - Punch In / Punch Out AJAX submission
 *  - Flatpickr date-range picker for leave form
 *  - Leave form AJAX submission
 *  - Admin approve / reject leave (AJAX + inline DOM update)
 *  - Admin expandable employee log rows
 *
 * @package AttendanceManager
 * @version 1.1.0
 */

( function ( $ ) {
	'use strict';

	/* =========================================================
	   State
	   ========================================================= */
	var cameraStream      = null;  // MediaStream from getUserMedia
	var capturedImageData = null;  // base64 data URI after capture
	var currentAction     = null;  // 'checkin' or 'checkout'
	var currentLogId      = null;  // log row ID (checkout only)
	var timestampInterval = null;  // setInterval handle for live clock overlay
	var pendingCoords     = null;  // { latitude, longitude } from Geolocation API

	var i18n = ( typeof atm_frontend !== 'undefined' ) ? atm_frontend.i18n : {};

	/* =========================================================
	   Utility helpers
	   ========================================================= */

	/**
	 * Show a message in a container element.
	 */
	function showMessage( $el, text, type ) {
		var cls = ( $el.attr( 'id' ) === 'atm-leave-message' )
			? 'atm-' + type
			: 'atm-msg-' + type;

		$el.removeClass( 'atm-msg-success atm-msg-error atm-success atm-error' )
			.addClass( cls )
			.html( text )
			.show();

		if ( type === 'success' ) {
			setTimeout( function () { $el.fadeOut( 400 ); }, 6000 );
		}
	}

	/**
	 * Format a Date object as "DD/MM/YYYY HH:MM:SS".
	 */
	function formatTimestamp( d ) {
		var pad = function ( n ) { return String( n ).padStart( 2, '0' ); };
		return pad( d.getDate() ) + '/' + pad( d.getMonth() + 1 ) + '/' + d.getFullYear()
			+ '  ' + pad( d.getHours() ) + ':' + pad( d.getMinutes() ) + ':' + pad( d.getSeconds() );
	}

	/**
	 * Restores the Punch In / Punch Out button to its original enabled state.
	 */
	function resetActionBtn() {
		var $btn = $( '#atm-action-btn' );
		if ( ! $btn.length ) { return; }
		var action = $btn.data( 'action' );
		$btn.prop( 'disabled', false ).html(
			action === 'checkin' ? '📷 Punch In' : '📷 Punch Out'
		);
	}

	/* =========================================================
	   Camera Modal
	   ========================================================= */

	var $modal       = $( '#atm-camera-modal' );
	var $video       = $( '#atm-video' );
	var $canvas      = $( '#atm-canvas' );
	var $overlay     = $( '#atm-video-timestamp' );
	var $captureBtn  = $( '#atm-capture-btn' );
	var $retakeBtn   = $( '#atm-retake-btn' );
	var $confirmBtn  = $( '#atm-confirm-btn' );
	var $cancelBtn   = $( '#atm-cancel-camera' );
	var $modalTitle  = $( '#atm-modal-title' );
	var $actionBtn   = $( '#atm-action-btn' );

	/**
	 * Entry point: checks camera permission status first, then opens the modal.
	 *
	 * Flow:
	 *  - If Permissions API says 'granted'  → open modal + start stream immediately.
	 *  - If Permissions API says 'prompt'   → show a friendly permission-request screen,
	 *    call getUserMedia (browser shows its native dialog), then open modal on grant.
	 *  - If Permissions API says 'denied'   → show error, never open modal.
	 *  - If Permissions API is unsupported  → fall through to getUserMedia directly
	 *    (older browsers will show the native dialog on their own).
	 *
	 * @param {string} action  'checkin' or 'checkout'.
	 * @param {number} logId   Existing log row ID (checkout only).
	 */
	function requestCameraPermissionThenOpen( action, logId ) {
		var $msg = $( '#atm-message' );

		// Guard: getUserMedia must be available.
		if ( ! navigator.mediaDevices || ! navigator.mediaDevices.getUserMedia ) {
			showMessage( $msg, i18n.camera_unavailable || 'Camera is not available on this device.', 'error' );
			resetActionBtn();
			return;
		}

		// Try the Permissions API first (Chrome/Edge/Firefox 96+).
		if ( navigator.permissions && navigator.permissions.query ) {
			navigator.permissions.query( { name: 'camera' } ).then( function ( result ) {

				if ( result.state === 'granted' ) {
					// Permission already granted — open modal straight away.
					openCameraModal( action, logId );

				} else if ( result.state === 'denied' ) {
					// Permanently blocked — tell the user how to fix it.
					showMessage(
						$msg,
						( i18n.camera_denied || 'Camera access is blocked.' ) +
						' <br><small>Please allow camera access in your browser / device settings and try again.</small>',
						'error'
					);
					resetActionBtn();

				} else {
					// 'prompt' state — show a friendly explanation, then trigger the
					// native browser dialog by calling getUserMedia.
					showPermissionPromptUI( action, logId );
				}

				// Keep listening; if the user changes permission in browser settings
				// while the page is open, reflect that instantly.
				result.onchange = function () {
					if ( result.state === 'denied' ) {
						closeCamera();
						showMessage(
							$msg,
							( i18n.camera_denied || 'Camera access has been blocked.' ) +
							' <br><small>Please update your browser settings and refresh the page.</small>',
							'error'
						);
					}
				};

			} ).catch( function () {
				// Permissions API threw (e.g. Firefox < 96 with camera not in API).
				// Fall through to direct getUserMedia.
				openCameraModal( action, logId );
			} );

		} else {
			// Permissions API not available — call getUserMedia directly.
			// The browser will show its own native permission dialog.
			openCameraModal( action, logId );
		}
	}

	/**
	 * Shows an in-page permission explanation overlay inside the modal,
	 * then fires getUserMedia. On grant → transitions to live viewfinder.
	 * On deny → closes modal and shows error.
	 *
	 * @param {string} action
	 * @param {number} logId
	 */
	function showPermissionPromptUI( action, logId ) {
		currentAction     = action;
		currentLogId      = logId;
		capturedImageData = null;

		// Build a lightweight permission-request screen inside the modal.
		$modalTitle.text( i18n.camera_permission_title || 'Camera Access Needed' );

		// Temporarily replace the camera area with an explanation card.
		$( '.atm-camera-wrap' ).hide();
		$( '.atm-camera-instructions' ).hide();
		$( '.atm-modal-actions' ).hide();

		var $permScreen = $( [
			'<div id="atm-permission-screen" style="padding:28px 24px;text-align:center;">',
			'  <div style="font-size:3rem;margin-bottom:12px;">📷</div>',
			'  <h4 style="margin:0 0 8px;font-size:1rem;color:#111827;">',
			     ( i18n.camera_permission_heading || 'Allow Camera Access' ),
			'  </h4>',
			'  <p style="margin:0 0 20px;font-size:.88rem;color:#6b7280;line-height:1.5;">',
			     ( i18n.camera_permission_body ||
			       'This app needs your camera to take a selfie for attendance verification. ' +
			       'Click <strong>Allow</strong> when your browser asks for permission.' ),
			'  </p>',
			'  <div id="atm-permission-spinner" style="margin-bottom:16px;">',
			'    <span style="display:inline-block;width:22px;height:22px;border:3px solid #e5e7eb;',
			          'border-top-color:#2563eb;border-radius:50%;animation:atmSpin .7s linear infinite;"></span>',
			'    <span style="margin-left:8px;font-size:.88rem;color:#6b7280;">',
			       ( i18n.camera_waiting || 'Waiting for your response…' ),
			'    </span>',
			'  </div>',
			'  <button id="atm-cancel-permission" class="atm-btn atm-btn-danger-outline" style="font-size:.88rem;padding:8px 18px;">',
			     ( i18n.cancel || 'Cancel' ),
			'  </button>',
			'</div>',
		].join( '' ) );

		// Inject spinner keyframe once.
		if ( ! $( '#atm-spin-style' ).length ) {
			$( '<style id="atm-spin-style">@keyframes atmSpin{to{transform:rotate(360deg);}}</style>' ).appendTo( 'head' );
		}

		// Insert before the camera wrap so layout stays intact.
		$( '.atm-modal-header' ).after( $permScreen );

		$modal.show();
		$( 'body' ).css( 'overflow', 'hidden' );

		// Cancel button on the permission screen.
		$( '#atm-cancel-permission' ).on( 'click', function () {
			$permScreen.remove();
			$( '.atm-camera-wrap' ).show();
			$( '.atm-camera-instructions' ).show();
			$( '.atm-modal-actions' ).show();
			closeCamera();
			resetActionBtn();
		} );

		// Now call getUserMedia — this is what triggers the browser's native dialog.
		navigator.mediaDevices.getUserMedia( {
			video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } },
			audio: false,
		} ).then( function ( stream ) {
			// Granted — remove the permission screen and switch to live viewfinder.
			$permScreen.remove();
			$( '.atm-camera-wrap' ).show();
			$( '.atm-camera-instructions' ).show();
			$( '.atm-modal-actions' ).show();

			cameraStream = stream;
			$video.show();
			$canvas.hide();
			$captureBtn.show();
			$retakeBtn.hide();
			$confirmBtn.hide();
			$modalTitle.text(
				action === 'checkin'
					? ( i18n.confirm_punch_in  || 'Confirm Punch In' )
					: ( i18n.confirm_punch_out || 'Confirm Punch Out' )
			);

			$video[ 0 ].srcObject = stream;
			$overlay.show();
			timestampInterval = setInterval( function () {
				$overlay.text( formatTimestamp( new Date() ) );
			}, 1000 );
			$overlay.text( formatTimestamp( new Date() ) );

		} ).catch( function ( err ) {
			// Denied or dismissed.
			$permScreen.remove();
			$( '.atm-camera-wrap' ).show();
			$( '.atm-camera-instructions' ).show();
			$( '.atm-modal-actions' ).show();
			closeCamera();
			resetActionBtn();

			var msg = ( err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError' )
				? ( i18n.camera_denied || 'Camera access was denied.' ) +
				  ' <br><small>Please allow camera access in your browser settings and try again.</small>'
				: ( i18n.camera_unavailable || 'Camera is not available on this device.' );

			showMessage( $( '#atm-message' ), msg, 'error' );
		} );
	}

	/**
	 * Opens the camera modal and starts the live viewfinder directly.
	 * Called only when we already know permission is granted.
	 *
	 * @param {string} action  'checkin' or 'checkout'.
	 * @param {number} logId   Existing log row ID (checkout only).
	 */
	function openCameraModal( action, logId ) {
		currentAction     = action;
		currentLogId      = logId;
		capturedImageData = null;

		$modalTitle.text(
			action === 'checkin'
				? ( i18n.confirm_punch_in  || 'Confirm Punch In' )
				: ( i18n.confirm_punch_out || 'Confirm Punch Out' )
		);

		$video.show();
		$canvas.hide();
		$captureBtn.show();
		$retakeBtn.hide();
		$confirmBtn.hide();
		$overlay.show();

		$modal.show();
		$( 'body' ).css( 'overflow', 'hidden' );

		navigator.mediaDevices.getUserMedia( {
			video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } },
			audio: false,
		} ).then( function ( stream ) {
			cameraStream = stream;
			$video[ 0 ].srcObject = stream;

			timestampInterval = setInterval( function () {
				$overlay.text( formatTimestamp( new Date() ) );
			}, 1000 );
			$overlay.text( formatTimestamp( new Date() ) );

		} ).catch( function ( err ) {
			closeCamera();
			resetActionBtn();
			var msg = ( err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError' )
				? ( i18n.camera_denied || 'Camera access denied.' ) +
				  ' <br><small>Please allow camera access in your browser settings and try again.</small>'
				: ( i18n.camera_unavailable || 'Camera not available.' );
			showMessage( $( '#atm-message' ), msg, 'error' );
		} );
	}

	/**
	 * Alias kept for internal use — actual camera open is now split into
	 * openCameraModal (granted) and showPermissionPromptUI (prompt state).
	 *
	 * @param {string} action
	 * @param {number} logId
	 */
	function openCamera( action, logId ) {
		requestCameraPermissionThenOpen( action, logId );
	}

	/**
	 * Stops the camera stream and hides the modal.
	 */
	function closeCamera() {
		if ( cameraStream ) {
			cameraStream.getTracks().forEach( function ( t ) { t.stop(); } );
			cameraStream = null;
		}
		if ( timestampInterval ) {
			clearInterval( timestampInterval );
			timestampInterval = null;
		}
		$modal.hide();
		$( 'body' ).css( 'overflow', '' );
		$video[ 0 ].srcObject = null;
	}

	/**
	 * Captures the current video frame to the canvas and burns in the timestamp.
	 */
	function captureFrame() {
		var video    = $video[ 0 ];
		var canvas   = $canvas[ 0 ];
		var vw       = video.videoWidth  || 640;
		var vh       = video.videoHeight || 480;

		canvas.width  = vw;
		canvas.height = vh;

		var ctx = canvas.getContext( '2d' );

		// Mirror the canvas draw to match the mirrored CSS on the video.
		ctx.save();
		ctx.scale( -1, 1 );
		ctx.drawImage( video, -vw, 0, vw, vh );
		ctx.restore();

		// Burn timestamp onto the captured image.
		var ts        = formatTimestamp( new Date() );
		var fontSize  = Math.max( 14, Math.round( vw * 0.028 ) );
		var padding   = 10;

		ctx.font         = 'bold ' + fontSize + 'px monospace';
		ctx.textAlign    = 'center';
		ctx.textBaseline = 'bottom';

		// Shadow for readability on any background.
		ctx.shadowColor   = 'rgba(0,0,0,0.85)';
		ctx.shadowBlur    = 6;
		ctx.shadowOffsetX = 1;
		ctx.shadowOffsetY = 1;
		ctx.fillStyle     = '#ffffff';
		ctx.fillText( ts, vw / 2, vh - padding );

		// Flash effect.
		var $flashEl = $( '<div class="atm-capture-flash"></div>' );
		$( '.atm-camera-wrap' ).append( $flashEl );
		setTimeout( function () { $flashEl.remove(); }, 450 );

		// Store data URI.
		capturedImageData = canvas.toDataURL( 'image/jpeg', 0.88 );

		// Switch UI to preview mode.
		$video.hide();
		$canvas.show();
		$captureBtn.hide();
		$retakeBtn.show();
		$confirmBtn.show();
		$overlay.hide();
	}

	/**
	 * Resets to live viewfinder so the user can retake.
	 */
	function retakePhoto() {
		capturedImageData = null;
		$canvas.hide();
		$video.show();
		$captureBtn.show();
		$retakeBtn.hide();
		$confirmBtn.hide();
		$overlay.show();
	}

	// Bind modal buttons.
	$captureBtn.on( 'click', captureFrame );
	$retakeBtn.on(  'click', retakePhoto );
	$cancelBtn.on(  'click', closeCamera );
	$( '.atm-modal-backdrop' ).on( 'click', closeCamera );

	$confirmBtn.on( 'click', function () {
		if ( ! capturedImageData ) { return; }

		closeCamera();

		if ( currentAction === 'checkin' ) {
			doCheckIn( capturedImageData, pendingCoords );
		} else {
			doCheckOut( capturedImageData, currentLogId );
		}
	} );

	/* =========================================================
	   Geolocation
	   ========================================================= */

	/**
	 * Requests GPS coordinates. Resolves with coords or null on failure.
	 *
	 * @param {Function} callback  Called with { latitude, longitude } or null.
	 */
	function requestGeolocation( callback ) {
		if ( ! navigator.geolocation ) {
			callback( null );
			return;
		}
		navigator.geolocation.getCurrentPosition(
			function ( pos ) {
				callback( { latitude: pos.coords.latitude, longitude: pos.coords.longitude } );
			},
			function () {
				showMessage( $( '#atm-message' ), i18n.geo_denied || 'Location denied.', 'error' );
				callback( null );
			},
			{ enableHighAccuracy: true, timeout: 8000, maximumAge: 0 }
		);
	}

	/* =========================================================
	   Main action button → open camera (after geo for check-in)
	   ========================================================= */

	$( document ).on( 'click', '#atm-action-btn', function () {
		var $btn   = $( this );
		var action = $btn.data( 'action' );
		var logId  = $btn.data( 'log-id' ) || null;

		if ( action === 'checkin' ) {
			// Get location first, then open camera.
			$btn.prop( 'disabled', true ).text( '📍 Getting location…' );
			requestGeolocation( function ( coords ) {
				pendingCoords = coords;
				$btn.prop( 'disabled', false ).html( '📷 ' + ( i18n.punching_in || 'Punch In' ) );
				openCamera( 'checkin', null );
			} );
		} else {
			openCamera( 'checkout', logId );
		}
	} );

	/* =========================================================
	   AJAX — Punch In
	   ========================================================= */

	function doCheckIn( selfieData, coords ) {
		var $msg = $( '#atm-message' );

		$( '#atm-action-btn' ).prop( 'disabled', true ).text( i18n.processing || 'Processing…' );

		// Build FormData so binary-safe base64 isn't mangled by jQuery's
		// default application/x-www-form-urlencoded encoding (which turns + into space).
		var fd = new FormData();
		fd.append( 'action',    'atm_check_in' );
		fd.append( 'nonce',     atm_frontend.checkin_nonce );
		fd.append( 'selfie_in', selfieData );

		if ( coords ) {
			fd.append( 'latitude',  coords.latitude );
			fd.append( 'longitude', coords.longitude );
		}

		$.ajax( {
			url:         atm_frontend.ajax_url,
			type:        'POST',
			data:        fd,
			processData: false,   // Do NOT let jQuery re-encode FormData.
			contentType: false,   // Let browser set multipart/form-data boundary.
		} )
			.done( function ( response ) {
				if ( response.success ) {
					showMessage( $msg, response.data.message, 'success' );
					setTimeout( function () { window.location.reload(); }, 2000 );
				} else {
					showMessage( $msg, response.data.message || i18n.error, 'error' );
					$( '#atm-action-btn' ).prop( 'disabled', false ).html( '📷 Punch In' );
				}
			} )
			.fail( function () {
				showMessage( $msg, i18n.error || 'Error.', 'error' );
				$( '#atm-action-btn' ).prop( 'disabled', false ).html( '📷 Punch In' );
			} );
	}

	/* =========================================================
	   AJAX — Punch Out
	   ========================================================= */

	function doCheckOut( selfieData, logId ) {
		var $msg = $( '#atm-message' );

		var postData = {
			action:     'atm_check_out',
			nonce:      atm_frontend.checkin_nonce,
			log_id:     logId,
			selfie_out: selfieData,
		};

		$( '#atm-action-btn' ).prop( 'disabled', true ).text( i18n.processing || 'Processing…' );

		$.post( atm_frontend.ajax_url, postData )
			.done( function ( response ) {
				if ( response.success ) {
					showMessage( $msg, response.data.message, 'success' );
					setTimeout( function () { window.location.reload(); }, 2000 );
				} else {
					showMessage( $msg, response.data.message || i18n.error, 'error' );
					$( '#atm-action-btn' ).prop( 'disabled', false ).html( '📷 Punch Out' );
				}
			} )
			.fail( function () {
				showMessage( $msg, i18n.error || 'Error.', 'error' );
				$( '#atm-action-btn' ).prop( 'disabled', false ).html( '📷 Punch Out' );
			} );
	}

	/* =========================================================
	   Flatpickr — Leave Date Range
	   ========================================================= */

	if ( typeof flatpickr !== 'undefined' && $( '#atm-leave-date-from' ).length ) {

		var fpFrom = flatpickr( '#atm-leave-date-from', {
			dateFormat:  'Y-m-d',
			minDate:     'today',
			allowInput:  false,
			disableMobile: true,
			onChange: function ( selectedDates ) {
				if ( selectedDates.length ) {
					fpTo.set( 'minDate', selectedDates[ 0 ] );
				}
			},
		} );

		var fpTo = flatpickr( '#atm-leave-date-to', {
			dateFormat:  'Y-m-d',
			minDate:     'today',
			allowInput:  false,
			disableMobile: true,
		} );
	}

	/* =========================================================
	   Leave Form AJAX Submission
	   ========================================================= */

	$( document ).on( 'submit', '#atm-leave-form', function ( e ) {
		e.preventDefault();

		var $form     = $( this );
		var $btn      = $form.find( 'button[type="submit"]' );
		var $msg      = $( '#atm-leave-message' );
		var origText  = $btn.text();

		var leaveDate   = $( '#atm-leave-date-from' ).val().trim();
		var leaveDateTo = $( '#atm-leave-date-to' ).val().trim();
		var leaveType   = $( '#atm-leave-type' ).val();
		var reason      = $( '#atm-leave-reason' ).val().trim();

		if ( ! leaveDate ) {
			showMessage( $msg, 'Please select a start date.', 'error' );
			return;
		}

		$btn.prop( 'disabled', true ).text( i18n.submitting || 'Submitting…' );

		$.post( atm_frontend.ajax_url, {
			action:        'atm_submit_leave',
			nonce:         atm_frontend.leave_nonce,
			leave_date:    leaveDate,
			leave_date_to: leaveDateTo || leaveDate,
			leave_type:    leaveType,
			reason:        reason,
		} )
			.done( function ( response ) {
				if ( response.success ) {
					showMessage( $msg, response.data.message, 'success' );
					$form[ 0 ].reset();
					if ( fpFrom ) { fpFrom.clear(); }
					if ( fpTo )   { fpTo.clear(); }
				} else {
					showMessage( $msg, response.data.message || i18n.error, 'error' );
				}
			} )
			.fail( function () {
				showMessage( $msg, i18n.error || 'Error.', 'error' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false ).text( origText );
			} );
	} );

	/* =========================================================
	   Admin — Approve / Reject Leave
	   ========================================================= */

	if ( typeof atm_admin !== 'undefined' ) {

		function handleLeaveAction( e, status ) {
			e.preventDefault();
			var $btn    = $( e.currentTarget );
			var leaveId = $btn.data( 'id' );
			var $msgBox = $( '#atm-leave-message' );
			var confirm_msg = status === 'approved'
				? ( atm_admin.i18n.confirm_approve || 'Approve this leave request?' )
				: ( atm_admin.i18n.confirm_reject  || 'Reject this leave request?' );

			if ( ! window.confirm( confirm_msg ) ) { return; }

			$btn.prop( 'disabled', true ).text( atm_admin.i18n.processing || 'Processing…' );

			$.post( atm_admin.ajax_url, {
				action:   'atm_update_leave',
				nonce:    atm_admin.nonce,
				leave_id: leaveId,
				status:   status,
			} )
				.done( function ( response ) {
					if ( response.success ) {
						var $row    = $( '#atm-leave-row-' + leaveId );
						var labels  = { approved: 'Approved', rejected: 'Rejected' };
						$row.find( '.atm-status-badge' )
							.removeClass( 'atm-status-pending atm-status-approved atm-status-rejected' )
							.addClass( 'atm-status-' + status )
							.text( labels[ status ] );
						$row.find( 'td:last-child' ).html( '<em>Updated</em>' );
						showMessage( $msgBox, response.data.message, 'success' );
					} else {
						showMessage( $msgBox, response.data.message || 'Error.', 'error' );
						$btn.prop( 'disabled', false );
					}
				} )
				.fail( function () {
					showMessage( $msgBox, 'Error.', 'error' );
					$btn.prop( 'disabled', false );
				} );
		}

		$( document ).on( 'click', '.atm-approve-leave', function ( e ) { handleLeaveAction( e, 'approved' ); } );
		$( document ).on( 'click', '.atm-reject-leave',  function ( e ) { handleLeaveAction( e, 'rejected' ); } );

		/* Admin — Expandable Employee Log Rows */
		$( document ).on( 'click', '.atm-toggle-details', function () {
			var $btn     = $( this );
			var uid      = $btn.data( 'uid' );
			var $logRow  = $( '#atm-log-' + uid );
			var expanded = $btn.attr( 'aria-expanded' ) === 'true';
			if ( expanded ) {
				$logRow.hide();
				$btn.text( 'View Logs ▼' ).attr( 'aria-expanded', 'false' );
			} else {
				$logRow.show();
				$btn.text( 'Hide Logs ▲' ).attr( 'aria-expanded', 'true' );
			}
		} );
	}

} )( jQuery );