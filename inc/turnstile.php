<?php
/**
 * Cloudflare Turnstile on the comment form.
 *
 * Keys are never stored in the theme. Define them in wp-config.php:
 *
 *     define( 'TURNSTILE_SITE_KEY', '...' );
 *     define( 'TURNSTILE_SECRET_KEY', '...' );
 *
 * or supply them with the 'gothic_turnstile_site_key' and
 * 'gothic_turnstile_secret_key' filters. Until both keys are set, nothing
 * here runs and comments behave as before.
 *
 * Logged-in users are not challenged: they are already authenticated, and
 * replies posted from the dashboard go through the same comment pipeline
 * without the front-end form.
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
 * Whether the current visitor needs to pass the challenge.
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
	// Cloudflare asks that api.js be loaded from this exact URL, so no ?ver.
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
 * Render the widget just above the submit button.
 */
add_filter( 'comment_form_submit_field', 'gothic_turnstile_widget' );
function gothic_turnstile_widget( $submit_field ) {
	if ( ! gothic_turnstile_applies() ) {
		return $submit_field;
	}
	$widget = sprintf(
		'<div class="cf-turnstile comment-form-turnstile" data-sitekey="%s" data-action="comment" data-theme="light"></div>',
		esc_attr( gothic_turnstile_site_key() )
	);
	return $widget . $submit_field;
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

	$token = isset( $_POST['cf-turnstile-response'] )
		? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) )
		: '';

	if ( '' === $token ) {
		gothic_turnstile_reject( 'Please complete the "verify you are human" check before submitting your comment.' );
	}

	// remoteip is optional and left out: behind Cloudflare, REMOTE_ADDR is
	// usually an edge address, not the visitor's.
	$body = array(
		'secret'   => gothic_turnstile_secret_key(),
		'response' => $token,
	);

	$response = wp_remote_post(
		'https://challenges.cloudflare.com/turnstile/v0/siteverify',
		array(
			'timeout' => 10,
			'body'    => $body,
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		gothic_turnstile_reject( 'The spam check could not be reached. Please go back and try again in a moment.' );
	}

	$result = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( empty( $result['success'] ) ) {
		gothic_turnstile_reject( 'The "verify you are human" check failed. Please go back and try again.' );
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
