<?php
/**
 * The redirect sign-in: our own button goes to Google's authorization endpoint (OpenID Connect, authorization code
 * flow with PKCE) and Google returns to one endpoint on this site. No Google script runs in the browser.
 *
 * Docs relied on (read 2026-12-12):
 * - https://developers.google.com/identity/protocols/oauth2/web-server (parameters, redirect URI rules, token request)
 * - https://developers.google.com/identity/openid-connect/openid-connect (ID token checks, nonce, discovery document)
 * - https://accounts.google.com/.well-known/openid-configuration (endpoints, S256 supported)
 *
 * After the checks the login is handed to Simple_Google_Login::complete_login(), the same code the form post uses, so a
 * two-factor plugin (WP 2FA, on wp_login) takes over exactly as before.
 *
 * @package SimpleGoogleLogin
 */

defined( 'ABSPATH' ) || exit;

final class SGL_Redirect {

	// The __Host- prefix: only this exact host can set the cookie, over HTTPS, so a sibling subdomain cannot plant a state of its own.
	const COOKIE        = '__Host-sgl_oauth';
	const MAX_URL       = 1000;
	const LIFETIME      = 600;
	const DISCOVERY_URL = 'https://accounts.google.com/.well-known/openid-configuration';

	public static function init() {
		// The endpoints exist only in redirect mode: the default mode changes nothing.
		if ( ! self::is_active() ) {
			return;
		}

		add_action( 'woocommerce_api_sgl_google_start', array( __CLASS__, 'handle_start' ) );
		add_action( 'woocommerce_api_sgl_google', array( __CLASS__, 'handle_return' ) );
	}

	/**
	 * The mode: 'button' (Google's script, the default) or 'redirect'.
	 *
	 * @return string
	 */
	public static function mode() {
		$mode = defined( 'SGL_MODE' ) ? (string) SGL_MODE : (string) get_option( 'sgl_mode', 'button' );

		return 'redirect' === $mode ? 'redirect' : 'button';
	}

	public static function is_active() {
		return 'redirect' === self::mode();
	}

	public static function client_secret() {
		return defined( 'SGL_CLIENT_SECRET' ) ? trim( (string) SGL_CLIENT_SECRET ) : '';
	}

	/**
	 * The one address registered with Google as "Authorized redirect URI". Language-neutral.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return home_url( '/wc-api/sgl_google/' );
	}

	/**
	 * The address of our button: sets up the state and sends the visitor to Google.
	 *
	 * @param string $redirect Where to go after login ('' for the account page).
	 * @param string $back     The page the button is on, where an error is shown.
	 * @return string
	 */
	public static function start_url( $redirect, $back ) {
		return add_query_arg(
			array_filter(
				array(
					'redirect_to' => $redirect,
					'back'        => $back,
				)
			),
			home_url( '/wc-api/sgl_google_start/' )
		);
	}

	// --- Start ---------------------------------------------------------------------------------------------------

	public static function handle_start() {
		nocache_headers();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Starting a sign-in changes nothing; the return is checked with state.
		$redirect = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? self::same_site_url( wp_unslash( $_GET['redirect_to'] ) ) : '';
		$back     = isset( $_GET['back'] ) && is_string( $_GET['back'] ) ? self::same_site_url( wp_unslash( $_GET['back'] ) ) : '';
		// phpcs:enable

		// Both addresses travel in the state cookie: an overlong one would push it past what a browser or the front proxy accepts.
		$redirect = strlen( $redirect ) <= self::MAX_URL ? $redirect : '';
		$back     = strlen( $back ) <= self::MAX_URL ? $back : '';

		$back = '' !== $back ? $back : self::account_url();

		if ( is_user_logged_in() ) {
			self::go( '' !== $redirect ? $redirect : $back );
			return;
		}

		if ( '' === Simple_Google_Login::client_id() || '' === self::client_secret() ) {
			self::go( self::with_error( $back, 'sgl_not_configured' ) );
			return;
		}

		$verifier = self::random();
		$state    = self::random();
		$nonce    = self::random();
		$expires  = time() + self::LIFETIME;

		self::send_cookie(
			self::sign(
				array(
					's' => $state,
					'n' => $nonce,
					'v' => $verifier,
					'r' => $redirect,
					'b' => $back,
					'e' => $expires,
				)
			),
			$expires
		);

		$endpoint = self::endpoint( 'authorization_endpoint' );

		self::go_external(
			add_query_arg(
				array(
					'client_id'             => Simple_Google_Login::client_id(),
					'redirect_uri'          => self::redirect_uri(),
					'response_type'         => 'code',
					'scope'                 => 'openid email profile',
					'state'                 => $state,
					'nonce'                 => $nonce,
					'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
					'code_challenge_method' => 'S256',
					'prompt'                => 'select_account',
				),
				$endpoint
			)
		);
	}

	// --- Return --------------------------------------------------------------------------------------------------

	public static function handle_return() {
		nocache_headers();

		$data = self::read_cookie();
		self::clear_cookie();

		$redirect = '';
		$back     = self::account_url();

		if ( is_array( $data ) ) {
			$redirect = self::same_site_url( (string) ( $data['r'] ?? '' ) );
			$back     = '' !== self::same_site_url( (string) ( $data['b'] ?? '' ) ) ? self::same_site_url( (string) $data['b'] ) : $back;
		}

		if ( is_user_logged_in() ) {
			self::go( '' !== $redirect ? $redirect : $back );
			return;
		}

		$user = self::check_return( $data );

		if ( is_wp_error( $user ) ) {
			self::go( self::with_error( $back, $user->get_error_code() ) );
			return;
		}

		$target = '' !== $redirect ? $redirect : ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' ) );

		Simple_Google_Login::complete_login( $user, Simple_Google_Login::$claims, $target );
		self::go( $target );
	}

	/**
	 * Every check between Google's answer and a customer account.
	 *
	 * @param array<string, mixed>|false $data The verified state cookie.
	 * @return WP_User|WP_Error
	 */
	private static function check_return( $data ) {
		$state = self::param( 'state' );
		$code  = self::param( 'code' );
		$error = sanitize_key( self::param( 'error' ) );

		if ( ! is_array( $data ) || '' === $state || ! hash_equals( (string) ( $data['s'] ?? '' ), $state ) ) {
			return new WP_Error( 'sgl_state' );
		}

		if ( (int) ( $data['e'] ?? 0 ) < time() ) {
			return new WP_Error( 'sgl_expired' );
		}

		// A state is accepted once, even if the cookie is copied.
		if ( ! Simple_Google_Login::first_use( 'state-' . $state, (int) $data['e'] ) ) {
			return new WP_Error( 'sgl_state' );
		}

		if ( '' !== $error ) {
			return new WP_Error( 'access_denied' === $error ? 'sgl_cancelled' : 'sgl_invalid' );
		}

		if ( '' === $code || '' === Simple_Google_Login::client_id() || '' === self::client_secret() ) {
			return new WP_Error( 'sgl_invalid' );
		}

		if ( Simple_Google_Login::throttled() ) {
			return new WP_Error( 'sgl_throttled' );
		}

		$token = self::exchange( $code, (string) ( $data['v'] ?? '' ) );
		if ( '' === $token ) {
			return new WP_Error( 'sgl_invalid' );
		}

		$claims = self::validate_id_token( $token, (string) ( $data['n'] ?? '' ) );
		if ( ! $claims ) {
			return new WP_Error( 'sgl_invalid' );
		}

		Simple_Google_Login::$claims = $claims;

		return Simple_Google_Login::customer( $claims );
	}

	/**
	 * The token endpoint call. The code is single use; the client secret and the PKCE verifier prove who asks.
	 *
	 * @return string The raw ID token, '' on any failure.
	 */
	private static function exchange( $code, $verifier ) {
		$response = wp_remote_post(
			self::endpoint( 'token_endpoint' ),
			array(
				'timeout' => 8,
				'body'    => array(
					'code'          => $code,
					'client_id'     => Simple_Google_Login::client_id(),
					'client_secret' => self::client_secret(),
					'redirect_uri'  => self::redirect_uri(),
					'grant_type'    => 'authorization_code',
					'code_verifier' => $verifier,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) && ! empty( $body['id_token'] ) && is_string( $body['id_token'] ) && strlen( $body['id_token'] ) <= 8192 ? $body['id_token'] : '';
	}

	/**
	 * The ID token checks from Google's OpenID Connect page: signature (keys from jwks_uri), iss, aud, exp, plus the
	 * nonce of this browser and a verified email.
	 *
	 * @param string $token JWT.
	 * @param string $nonce The nonce this browser's sign-in started with.
	 * @return array<string, mixed>|false
	 */
	public static function validate_id_token( $token, $nonce ) {
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) || '' === $nonce ) {
			return false;
		}

		$header = json_decode( (string) self::base64url_decode( $parts[0] ), true );
		$claims = json_decode( (string) self::base64url_decode( $parts[1] ), true );
		$sig    = self::base64url_decode( $parts[2] );

		if ( ! is_array( $header ) || ! is_array( $claims ) || false === $sig || 'RS256' !== ( $header['alg'] ?? '' ) || empty( $header['kid'] ) ) {
			return false;
		}

		if ( ! self::signature_ok( $parts[0] . '.' . $parts[1], $sig, (string) $header['kid'] ) ) {
			return false;
		}

		$aud = $claims['aud'] ?? '';
		$aud = is_array( $aud ) ? $aud : array( $aud );

		$valid = in_array( $claims['iss'] ?? '', array( 'accounts.google.com', 'https://accounts.google.com' ), true )
			&& in_array( Simple_Google_Login::client_id(), $aud, true )
			&& (int) ( $claims['exp'] ?? 0 ) > time()
			&& is_string( $claims['nonce'] ?? null ) && hash_equals( $nonce, $claims['nonce'] )
			&& filter_var( $claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN )
			&& ! empty( $claims['sub'] )
			&& ! empty( $claims['email'] )
			&& Simple_Google_Login::first_use( $token, (int) ( $claims['exp'] ?? 0 ) );

		return $valid ? $claims : false;
	}

	private static function signature_ok( $signed, $signature, $kid ) {
		$jwk = self::jwk( $kid, false );
		if ( ! $jwk ) {
			$jwk = self::jwk( $kid, true ); // Google rotates keys: look again once.
		}
		if ( ! $jwk ) {
			return false;
		}

		$pem = self::jwk_to_pem( $jwk );

		return '' !== $pem && 1 === openssl_verify( $signed, $signature, $pem, OPENSSL_ALGO_SHA256 );
	}

	/**
	 * @return array<string, string>|null
	 */
	private static function jwk( $kid, $refresh ) {
		$keys = $refresh ? false : get_transient( 'sgl_jwks' );

		if ( ! is_array( $keys ) ) {
			$response = wp_remote_get( self::endpoint( 'jwks_uri' ), array( 'timeout' => 8 ) );
			$body     = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			$keys     = is_array( $body ) && isset( $body['keys'] ) && is_array( $body['keys'] ) ? $body['keys'] : array();
			if ( $keys ) {
				set_transient( 'sgl_jwks', $keys, HOUR_IN_SECONDS );
			}
		}

		foreach ( $keys as $key ) {
			if ( is_array( $key ) && ( $key['kid'] ?? '' ) === $kid && 'RSA' === ( $key['kty'] ?? '' ) && ! empty( $key['n'] ) && ! empty( $key['e'] ) ) {
				return $key;
			}
		}

		return null;
	}

	/**
	 * An RSA public key (JWK n and e) as a PEM for openssl_verify().
	 */
	private static function jwk_to_pem( array $jwk ) {
		$n = self::base64url_decode( (string) $jwk['n'] );
		$e = self::base64url_decode( (string) $jwk['e'] );
		if ( false === $n || false === $e || '' === $n || '' === $e ) {
			return '';
		}

		$int = static function ( $bytes ) {
			$bytes = ord( $bytes[0] ) > 0x7f ? "\x00" . $bytes : $bytes;
			return "\x02" . self::der_length( strlen( $bytes ) ) . $bytes;
		};
		$seq = static function ( $content ) {
			return "\x30" . self::der_length( strlen( $content ) ) . $content;
		};

		$rsa  = $seq( $int( $n ) . $int( $e ) );
		$algo = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
		$bits = "\x03" . self::der_length( strlen( $rsa ) + 1 ) . "\x00" . $rsa;
		$der  = $seq( $algo . $bits );

		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	private static function der_length( $length ) {
		if ( $length < 128 ) {
			return chr( $length );
		}
		$bytes = ltrim( pack( 'N', $length ), "\x00" );

		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}

	/**
	 * An endpoint from Google's discovery document (cached a day), with the documented address as a fallback.
	 */
	private static function endpoint( $name ) {
		$fallback = array(
			'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token_endpoint'         => 'https://oauth2.googleapis.com/token',
			'jwks_uri'               => 'https://www.googleapis.com/oauth2/v3/certs',
		);

		$doc = get_transient( 'sgl_discovery' );
		if ( ! is_array( $doc ) ) {
			$response = wp_remote_get( self::DISCOVERY_URL, array( 'timeout' => 5 ) );
			$doc      = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			$doc      = is_array( $doc ) ? $doc : array();
			set_transient( 'sgl_discovery', $doc, $doc ? DAY_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		}

		$url = isset( $doc[ $name ] ) && is_string( $doc[ $name ] ) ? $doc[ $name ] : '';

		// Only Google's own hosts, over HTTPS, whatever the document says.
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$ok   = 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && ( 'accounts.google.com' === $host || '.googleapis.com' === substr( $host, -15 ) );

		return $ok ? $url : $fallback[ $name ];
	}

	/**
	 * A parameter of Google's return. WordPress core removes "error" from $_GET before the endpoint runs (found on
	 * staging: a cancelled sign-in looked like a failed one), so the raw query string is read when $_GET lacks it.
	 *
	 * @param string $name Parameter name.
	 * @return string
	 */
	private static function param( $name ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The state parameter is the nonce here.
		if ( isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ) {
			return sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
		}

		$query = array();
		wp_parse_str( isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : '', $query );
		// phpcs:enable

		return isset( $query[ $name ] ) && is_string( $query[ $name ] ) ? sanitize_text_field( $query[ $name ] ) : '';
	}

	// --- The state cookie ----------------------------------------------------------------------------------------

	private static function sign( array $data ) {
		$payload = self::base64url( (string) wp_json_encode( $data ) );

		return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/**
	 * @return array<string, mixed>|false
	 */
	private static function read_cookie() {
		$raw = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		$bits = explode( '.', $raw );

		if ( 2 !== count( $bits ) || ! hash_equals( hash_hmac( 'sha256', $bits[0], wp_salt( 'auth' ) ), $bits[1] ) ) {
			return false;
		}

		$data = json_decode( (string) self::base64url_decode( $bits[0] ), true );

		return is_array( $data ) ? $data : false;
	}

	private static function send_cookie( $value, $expires ) {
		do_action( 'sgl_state_cookie', $value, $expires );

		if ( headers_sent() ) {
			return;
		}

		// Lax, because Google sends the visitor back with a top-level GET.
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	private static function clear_cookie() {
		unset( $_COOKIE[ self::COOKIE ] );
		self::send_cookie( '', time() - HOUR_IN_SECONDS );
	}

	// --- Small helpers -------------------------------------------------------------------------------------------

	/**
	 * A web address that is on this site, or ''. Never an outside address (open redirect).
	 */
	private static function same_site_url( $url ) {
		$url = esc_url_raw( (string) $url );

		return '' !== $url ? (string) wp_validate_redirect( $url, '' ) : '';
	}

	private static function account_url() {
		return function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' );
	}

	private static function with_error( $url, $code ) {
		return add_query_arg( 'sgl_error', rawurlencode( $code ), remove_query_arg( 'sgl_error', $url ) );
	}

	private static function random() {
		return self::base64url( random_bytes( 32 ) );
	}

	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	private static function base64url_decode( $text ) {
		return base64_decode( strtr( $text, '-_', '+/' ), true );
	}

	private static function go( $url ) {
		wp_safe_redirect( $url );
		if ( apply_filters( 'sgl_exit', true ) ) {
			exit;
		}
	}

	private static function go_external( $url ) {
		// Only Google's authorization endpoint, which endpoint() has checked.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- A fixed Google address.
		wp_redirect( $url );
		if ( apply_filters( 'sgl_exit', true ) ) {
			exit;
		}
	}
}
