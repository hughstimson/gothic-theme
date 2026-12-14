<?php
/**
 * Cloudflare Turnstile on the comment form and the login form.
 *
 * Keys are never stored in the theme. Define them in wp-config.php:
 *
 *     define( 'TURNSTILE_SITE_KEY', '...' );
 *     define( 'TURNSTILE_SECRET_KEY', '...' );
 *
 * or supply them with the 'gothic_turnstile_site_key' and
 * 'gothic_turnstile_secret_key' filters. Until both keys are set, nothing
 * here runs and comments and logins behave as before.
 *
 * Comments: logged-in users are not challenged. They are already
 * authenticated, and replies posted from the dashboard go through the same
 * comment pipeline without the front-end form.
 *
 * Login: only the wp-login.php form is challenged. XML-RPC, the REST API
 * (application passwords), WP-CLI and the auth-cookie check never carry a
 * token, so they are left alone. Turn the login check off on its own with
 * add_filter( 'gothic_turnstile_login_enabled', '__return_false' ).
 *
 * The file only depends on WordPress core, so it can be dropped into another
 * theme as is: rename the gothic_ prefix if that theme has its own.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function gothic_turnstile_site_key() {
	$key = defined( 'TURNSTILE_SITE_KEY' ) ? TURNSTILE_SITE_KEY : '';
	return (string) apply_filters( 'gothic_turnstile_site_key', $key );
}

function gothic_turnstile_secret_key() {
	$key = defined( 'TURNSTILE_SECRET_KEY' ) ? TURNSTILE_SECRET_KEY : '';
	return (string) apply_filters( 'gothic_turnstile_secret_key', $key );
}

function gothic_turnstile_enabled() {
	return '' !== gothic_turnstile_site_key() && '' !== gothic_turnstile_secret_key();
}

/**
 * Load Cloudflare's script. Cloudflare asks that api.js be loaded from this
 * exact URL, so no ?ver.
 */
function gothic_turnstile_enqueue_api() {
	wp_enqueue_script(
		'cf-turnstile',
		'https://challenges.cloudflare.com/turnstile/v0/api.js',
		array(),
		null,
		array(
			'in_footer' => true,
			'strategy'  => 'async',
		)
	);
}

/**
 * Markup for one widget.
 */
function gothic_turnstile_widget_html( $action, $class, $size = 'normal' ) {
	return sprintf(
		'<div class="cf-turnstile %s" data-sitekey="%s" data-action="%s" data-size="%s" data-theme="light"></div>',
		esc_attr( $class ),
		esc_attr( gothic_turnstile_site_key() ),
		esc_attr( $action ),
		esc_attr( $size )
	);
}

/**
 * Check the token the widget posted with the form.
 *
 * @return true|WP_Error WP_Error codes: turnstile_missing, turnstile_unreachable,
 *                       turnstile_failed.
 */
function gothic_turnstile_check_request() {
	$token = isset( $_POST['cf-turnstile-response'] )
		? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) )
		: '';

	if ( '' === $token ) {
		return new WP_Error( 'turnstile_missing' );
	}

	// remoteip is optional and left out: behind Cloudflare, REMOTE_ADDR is
	// usually an edge address, not the visitor's.
	$response = wp_remote_post(
		'https://challenges.cloudflare.com/turnstile/v0/siteverify',
		array(
			'timeout' => 10,
			'body'    => array(
				'secret'   => gothic_turnstile_secret_key(),
				'response' => $token,
			),
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return new WP_Error( 'turnstile_unreachable' );
	}

	$result = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( empty( $result['success'] ) ) {
		return new WP_Error( 'turnstile_failed' );
	}

	return true;
}

/* ------------------------------------------------------------------------
 * Comment form
 * --------------------------------------------------------------------- */

/**
 * Whether the current visitor needs to pass the challenge to comment.
 */
function gothic_turnstile_applies() {
	return gothic_turnstile_enabled() && ! is_user_logged_in();
}

/**
 * Load the Turnstile script on single posts and pages whose comments are open.
 */
add_action( 'wp_enqueue_scripts', 'gothic_turnstile_enqueue' );
function gothic_turnstile_enqueue() {
	if ( ! gothic_turnstile_applies() || ! is_singular() || ! comments_open() ) {
		return;
	}
	gothic_turnstile_enqueue_api();
}

/**
 * Render the widget just above the submit button.
 */
add_filter( 'comment_form_submit_field', 'gothic_turnstile_widget' );
function gothic_turnstile_widget( $submit_field ) {
	if ( ! gothic_turnstile_applies() ) {
		return $submit_field;
	}
	return gothic_turnstile_widget_html( 'comment', 'comment-form-turnstile' ) . $submit_field;
}

/**
 * Verify the token server-side before WordPress saves the comment.
 */
add_filter( 'preprocess_comment', 'gothic_turnstile_verify' );
function gothic_turnstile_verify( $commentdata ) {
	if ( ! gothic_turnstile_applies() ) {
		return $commentdata;
	}

	// Trackbacks and pingbacks have no form to carry a token.
	$type = isset( $commentdata['comment_type'] ) ? $commentdata['comment_type'] : '';
	if ( in_array( $type, array( 'pingback', 'trackback' ), true ) ) {
		return $commentdata;
	}

	$check = gothic_turnstile_check_request();
	if ( is_wp_error( $check ) ) {
		switch ( $check->get_error_code() ) {
			case 'turnstile_missing':
				gothic_turnstile_reject( 'Please complete the "verify you are human" check before submitting your comment.' );
				break;
			case 'turnstile_unreachable':
				gothic_turnstile_reject( 'The spam check could not be reached. Please go back and try again in a moment.' );
				break;
			default:
				gothic_turnstile_reject( 'The "verify you are human" check failed. Please go back and try again.' );
		}
	}

	return $commentdata;
}

function gothic_turnstile_reject( $message ) {
	wp_die(
		esc_html( $message ),
		esc_html__( 'Comment Submission Failure' ),
		array(
			'response'  => 403,
			'back_link' => true,
		)
	);
}

/* ------------------------------------------------------------------------
 * Login form (wp-login.php)
 * --------------------------------------------------------------------- */

function gothic_turnstile_login_enabled() {
	return gothic_turnstile_enabled() && (bool) apply_filters( 'gothic_turnstile_login_enabled', true );
}

/**
 * Whether this request is a submission of the wp-login.php login form, the
 * only login that carries a Turnstile token.
 */
function gothic_turnstile_is_login_form_post() {
	if ( ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return false;
	}
	return isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow']
		&& isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD']
		&& isset( $_POST['log'] );
}

add_action( 'login_enqueue_scripts', 'gothic_turnstile_login_enqueue' );
function gothic_turnstile_login_enqueue() {
	if ( ! gothic_turnstile_login_enabled() ) {
		return;
	}
	gothic_turnstile_enqueue_api();

	// The widget's contents need 300px, and core's login box leaves 272px
	// for the inputs. Widen the box by 28px so the inputs are 300px and the
	// flexible-size widget lines up with them exactly. On phones, trade some
	// of the form's side padding for width instead. The min-height keeps the
	// button from jumping when the widget loads.
	wp_add_inline_style(
		'login',
		'#login{width:348px;max-width:calc(100% - 16px)}'
		. '.login form .login-turnstile{margin:0 0 16px;min-height:65px}'
		. '@media (max-width:380px){#login{max-width:100%}.login form{padding-left:10px;padding-right:10px}}'
	);
}

add_action( 'login_form', 'gothic_turnstile_login_widget' );
function gothic_turnstile_login_widget() {
	if ( ! gothic_turnstile_login_enabled() ) {
		return;
	}
	echo gothic_turnstile_widget_html( 'login', 'login-turnstile', 'flexible' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the helper.
}

/**
 * Verify the token before WordPress looks at the username or password.
 *
 * Core checks the password on 'authenticate' at priority 20, and a later
 * callback can replace an earlier error, so a failed check here also takes
 * core's password callbacks off this request and is enforced again at the
 * end of the filter. The error is the same whether or not the username
 * exists, and a password is never checked without a valid token.
 */
add_filter( 'authenticate', 'gothic_turnstile_login_check', 5, 3 );
add_filter( 'authenticate', 'gothic_turnstile_login_enforce', PHP_INT_MAX, 3 );

function gothic_turnstile_login_error( $set = null ) {
	static $error = null;
	if ( null !== $set ) {
		$error = $set;
	}
	return $error;
}

function gothic_turnstile_login_check( $user, $username, $password ) {
	if ( ! gothic_turnstile_login_enabled() || ! gothic_turnstile_is_login_form_post() ) {
		return $user;
	}

	// An empty form gets core's own "field is empty" errors.
	if ( '' === trim( (string) $username ) && '' === (string) $password ) {
		return $user;
	}

	$check = gothic_turnstile_check_request();
	if ( true === $check ) {
		return $user;
	}

	if ( 'turnstile_unreachable' === $check->get_error_code() ) {
		$message = __( '<strong>Error:</strong> The "verify you are human" check could not be reached. Please try again in a moment.' );
	} else {
		$message = __( '<strong>Error:</strong> Please complete the "verify you are human" check and try again.' );
	}
	$error = new WP_Error( 'turnstile_failed', $message );
	gothic_turnstile_login_error( $error );

	remove_filter( 'authenticate', 'wp_authenticate_username_password', 20 );
	remove_filter( 'authenticate', 'wp_authenticate_email_password', 20 );

	return $error;
}

function gothic_turnstile_login_enforce( $user, $username, $password ) {
	$error = gothic_turnstile_login_error();
	return $error ? $error : $user;
}

/**
 * Shake the login box on a failed check, as core does for a wrong password.
 */
add_filter( 'shake_error_codes', 'gothic_turnstile_shake' );
function gothic_turnstile_shake( $codes ) {
	$codes[] = 'turnstile_failed';
	return $codes;
}
