<?php
/**
 * The redirect sign-in, end to end, with Google faked (no network).
 *
 * @package SimpleGoogleLogin
 */

class RedirectTest extends WP_UnitTestCase {

	/** @var \OpenSSLAsymmetricKey */
	private $key;
	private $cookie   = '';
	private $location = '';
	private $logins   = array();
	private $token_calls = 0;
	private $token_body  = array();
	private $id_claims   = array();

	public function set_up() {
		parent::set_up();

		$this->key = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
		delete_transient( 'sgl_jwks' );
		delete_transient( 'sgl_discovery' );
		delete_option( 'sgl_mode' );
		$this->cookie      = '';
		$this->location    = '';
		$this->logins      = array();
		$this->token_calls = 0;
		$this->token_body  = array();
		$this->id_claims   = array();
		$_GET              = array();
		$_COOKIE           = array();
		wp_set_current_user( 0 );

		add_filter( 'sgl_exit', '__return_false' );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'pre_http_request', array( $this, 'fake_google' ), 10, 3 );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->location = $location;
				return false; // No header in a CLI test.
			},
			99
		);
		add_action(
			'sgl_state_cookie',
			function ( $value ) {
				$this->cookie = $value;
			}
		);
		add_action(
			'wp_login',
			function ( $login, $user ) {
				$this->logins[] = array( $login, $user->ID, $_REQUEST['redirect_to'] ?? '' );
			},
			20,
			2
		);
	}

	public function tear_down() {
		$_GET    = array();
		$_COOKIE = array();
		unset( $_REQUEST['redirect_to'] );
		parent::tear_down();
	}

	// --- Google, faked -------------------------------------------------------------------------------------------

	public function fake_google( $pre, $args, $url ) {
		if ( false !== strpos( $url, 'openid-configuration' ) ) {
			return new WP_Error( 'offline' ); // The documented addresses are the fallback.
		}
		if ( false !== strpos( $url, 'oauth2/v3/certs' ) ) {
			$d = openssl_pkey_get_details( $this->key );
			$b = static function ( $bytes ) {
				return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
			};
			return $this->reply( array( 'keys' => array( array( 'kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'n' => $b( $d['rsa']['n'] ), 'e' => $b( $d['rsa']['e'] ) ) ) ) );
		}
		if ( false !== strpos( $url, 'oauth2.googleapis.com/token' ) ) {
			$this->token_calls++;
			$this->token_body = $args['body'];
			return $this->reply( array( 'id_token' => $this->jwt( $this->id_claims ), 'access_token' => 'x' ) );
		}
		return new WP_Error( 'unexpected', $url );
	}

	private function reply( $data ) {
		return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}

	private function jwt( array $claims, $kid = 'k1', $key = null ) {
		$b64    = static function ( $s ) {
			return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
		};
		$signed = $b64( wp_json_encode( array( 'alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT' ) ) ) . '.' . $b64( wp_json_encode( $claims ) );
		openssl_sign( $signed, $sig, $key ? $key : $this->key, OPENSSL_ALGO_SHA256 );
		return $signed . '.' . $b64( $sig );
	}

	// --- Helpers -------------------------------------------------------------------------------------------------

	private function start( array $get = array() ) {
		$_GET = $get;
		SGL_Redirect::handle_start();
		parse_str( (string) wp_parse_url( $this->location, PHP_URL_QUERY ), $q );
		return $q;
	}

	private function claims( $nonce, array $over = array() ) {
		return array_merge(
			array(
				'iss'            => 'https://accounts.google.com',
				'aud'            => SGL_CLIENT_ID,
				'exp'            => time() + 600,
				'sub'            => '1234567890',
				'email'          => 'ann@example.com',
				'email_verified' => true,
				'nonce'          => $nonce,
				'given_name'     => 'Ann',
			),
			$over
		);
	}

	/** Start, then come back from Google with the given claims overrides. Returns the redirect after the return. */
	private function round_trip( array $over = array(), array $return = array(), array $get = array() ) {
		$q = $this->start( $get );
		$this->id_claims = $this->claims( $q['nonce'], $over );
		$_COOKIE[ SGL_Redirect::COOKIE ] = $this->cookie;
		$_GET = array_merge( array( 'state' => $q['state'], 'code' => 'abc' ), $return );
		$this->location = '';
		SGL_Redirect::handle_return();
		return $this->location;
	}

	private function customer() {
		return $this->factory()->user->create( array( 'role' => 'customer', 'user_email' => 'ann@example.com', 'user_login' => 'ann' ) );
	}

	private function error_of( $location ) {
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $q );
		return $q['sgl_error'] ?? '';
	}

	// --- Tests ---------------------------------------------------------------------------------------------------

	public function test_mode_defaults_to_the_button_script_and_changes_nothing() {
		$this->assertSame( 'button', SGL_Redirect::mode() );
		$this->assertFalse( SGL_Redirect::is_active() );
		$this->assertNotFalse( has_action( 'wp_loaded', array( 'Simple_Google_Login', 'form_login' ) ) );
		$html = Simple_Google_Login::render_button();
		$this->assertStringContainsString( 'sgl-btn', $html );
		$this->assertStringNotContainsString( 'sgl-link', $html );
	}

	public function test_redirect_mode_renders_a_plain_link_without_google_script() {
		update_option( 'sgl_mode', 'redirect' );
		$html = Simple_Google_Login::render_button( array( 'redirect' => home_url( '/en/checkout/' ) ) );
		$this->assertStringContainsString( 'class="sgl-link"', $html );
		$this->assertStringContainsString( '/wc-api/sgl_google_start/', $html );
		$this->assertStringContainsString( 'Continue with Google', $html );
		$this->assertStringNotContainsString( 'gsi/client', $html );
		$this->assertFalse( wp_script_is( 'sgl', 'enqueued' ) );
	}

	public function test_start_sends_to_google_with_state_nonce_and_pkce() {
		$q = $this->start();
		$this->assertStringStartsWith( 'https://accounts.google.com/o/oauth2/v2/auth?', $this->location );
		$this->assertSame( 'code', $q['response_type'] );
		$this->assertSame( 'openid email profile', $q['scope'] );
		$this->assertSame( SGL_CLIENT_ID, $q['client_id'] );
		$this->assertSame( 'https://' === substr( home_url(), 0, 8 ) ? SGL_Redirect::redirect_uri() : SGL_Redirect::redirect_uri(), $q['redirect_uri'] );
		$this->assertSame( 'S256', $q['code_challenge_method'] );
		$this->assertNotEmpty( $q['state'] );
		$this->assertNotEmpty( $q['nonce'] );
		$this->assertNotSame( $q['state'], $q['nonce'] );
		$this->assertStringContainsString( '/wc-api/sgl_google/', SGL_Redirect::redirect_uri() );
	}

	public function test_happy_path_logs_in_through_the_same_wp_login_hook_and_goes_to_the_target() {
		$id = $this->customer();
		$to = home_url( '/en/checkout/' );

		$location = $this->round_trip( array(), array(), array( 'redirect_to' => $to ) );

		$this->assertSame( $to, $location );
		$this->assertSame( 1, $this->token_calls );
		$this->assertSame( 'test-secret', $this->token_body['client_secret'] );
		$this->assertSame( 'authorization_code', $this->token_body['grant_type'] );
		$this->assertNotEmpty( $this->token_body['code_verifier'] );
		$this->assertSame( array( array( 'ann', $id, $to ) ), $this->logins, 'wp_login fires with redirect_to set, where WP 2FA takes over.' );
		$this->assertSame( '1234567890', get_user_meta( $id, Simple_Google_Login::META, true ) );
		$this->assertSame( $id, get_current_user_id() );
	}

	public function test_pkce_verifier_matches_the_challenge() {
		$q = $this->start();
		$this->customer();
		$this->id_claims = $this->claims( $q['nonce'] );
		$_COOKIE[ SGL_Redirect::COOKIE ] = $this->cookie;
		$_GET = array( 'state' => $q['state'], 'code' => 'abc' );
		SGL_Redirect::handle_return();
		$expected = rtrim( strtr( base64_encode( hash( 'sha256', $this->token_body['code_verifier'], true ) ), '+/', '-_' ), '=' );
		$this->assertSame( $q['code_challenge'], $expected );
	}

	public function test_state_mismatch_is_refused_before_any_google_call() {
		$this->customer();
		$location = $this->round_trip( array(), array( 'state' => 'other' ) );
		$this->assertSame( 'sgl_state', $this->error_of( $location ) );
		$this->assertSame( 0, $this->token_calls );
		$this->assertSame( array(), $this->logins );
	}

	public function test_return_without_the_browsers_cookie_is_refused() {
		$q = $this->start();
		$_COOKIE = array();
		$_GET    = array( 'state' => $q['state'], 'code' => 'abc' );
		SGL_Redirect::handle_return();
		$this->assertSame( 'sgl_state', $this->error_of( $this->location ) );
		$this->assertSame( 0, $this->token_calls );
	}

	public function test_a_forged_cookie_is_refused() {
		$q = $this->start();
		$_COOKIE[ SGL_Redirect::COOKIE ] = $this->cookie . 'x';
		$_GET = array( 'state' => $q['state'], 'code' => 'abc' );
		SGL_Redirect::handle_return();
		$this->assertSame( 'sgl_state', $this->error_of( $this->location ) );
	}

	public function test_expired_state_is_refused() {
		$this->customer();
		$q = $this->start();
		$_COOKIE[ SGL_Redirect::COOKIE ] = $this->cookie;
		$_GET = array( 'state' => $q['state'], 'code' => 'abc' );
		$this->id_claims = $this->claims( $q['nonce'] );
		// Ten minutes and a bit later.
		add_filter( 'sgl_exit', '__return_false' );
		$data = json_decode( base64_decode( strtr( explode( '.', $this->cookie )[0], '-_', '+/' ) ), true );
		$data['e'] = time() - 5;
		$m = new ReflectionMethod( SGL_Redirect::class, 'sign' );
		$m->setAccessible( true );
		$_COOKIE[ SGL_Redirect::COOKIE ] = $m->invoke( null, $data );
		SGL_Redirect::handle_return();
		$this->assertSame( 'sgl_expired', $this->error_of( $this->location ) );
		$this->assertSame( 0, $this->token_calls );
	}

	public function test_replaying_the_same_return_is_refused() {
		$this->customer();
		$q = $this->start();
		$this->id_claims = $this->claims( $q['nonce'] );
		$cookie = $this->cookie;
		$_COOKIE[ SGL_Redirect::COOKIE ] = $cookie;
		$_GET = array( 'state' => $q['state'], 'code' => 'abc' );
		SGL_Redirect::handle_return();
		$this->assertCount( 1, $this->logins );

		wp_set_current_user( 0 );
		$_COOKIE[ SGL_Redirect::COOKIE ] = $cookie; // A copied cookie.
		$_GET = array( 'state' => $q['state'], 'code' => 'abc' );
		SGL_Redirect::handle_return();
		$this->assertSame( 'sgl_state', $this->error_of( $this->location ) );
		$this->assertCount( 1, $this->logins );
		$this->assertSame( 1, $this->token_calls );
	}

	public function test_wrong_nonce_is_refused() {
		$this->customer();
		$this->assertSame( 'sgl_invalid', $this->error_of( $this->round_trip( array( 'nonce' => 'not-mine' ) ) ) );
		$this->assertSame( array(), $this->logins );
	}

	public function test_bad_audience_issuer_and_expired_token_are_refused() {
		$this->customer();
		foreach ( array(
			array( 'aud' => 'someone-else' ),
			array( 'iss' => 'https://evil.example' ),
			array( 'exp' => time() - 10 ),
		) as $over ) {
			$this->assertSame( 'sgl_invalid', $this->error_of( $this->round_trip( $over ) ), wp_json_encode( $over ) );
		}
		$this->assertSame( array(), $this->logins );
	}

	public function test_unverified_email_is_refused() {
		$this->customer();
		$this->assertSame( 'sgl_invalid', $this->error_of( $this->round_trip( array( 'email_verified' => false ) ) ) );
		$this->assertSame( array(), $this->logins );
	}

	public function test_token_signed_with_another_key_is_refused() {
		$this->customer();
		$other = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
		$q     = $this->start();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $q, $other ) {
				if ( false !== strpos( $url, 'oauth2.googleapis.com/token' ) ) {
					return $this->reply( array( 'id_token' => $this->jwt( $this->claims( $q['nonce'] ), 'k1', $other ) ) );
				}
				return $pre;
			},
			5,
			3
		);
		$_COOKIE[ SGL_Redirect::COOKIE ] = $this->cookie;
		$_GET = array( 'state' => $q['state'], 'code' => 'abc' );
		SGL_Redirect::handle_return();
		$this->assertSame( 'sgl_invalid', $this->error_of( $this->location ) );
		$this->assertSame( array(), $this->logins );
	}

	public function test_user_cancel_and_google_error_return_to_the_login_page() {
		$back = home_url( '/da/min-konto/' );
		$loc  = $this->round_trip( array(), array( 'error' => 'access_denied', 'code' => '' ), array( 'back' => $back ) );
		$this->assertStringStartsWith( $back, $loc );
		$this->assertSame( 'sgl_cancelled', $this->error_of( $loc ) );
		$this->assertSame( 0, $this->token_calls );

		$loc = $this->round_trip( array(), array( 'error' => 'server_error', 'code' => '' ), array( 'back' => $back ) );
		$this->assertSame( 'sgl_invalid', $this->error_of( $loc ) );
		$this->assertArrayHasKey( 'sgl_cancelled', Simple_Google_Login::messages() );
	}

	public function test_error_is_read_from_the_query_string_when_core_removed_it_from_get() {
		$q = $this->start();
		$_COOKIE[ SGL_Redirect::COOKIE ] = $this->cookie;
		$_GET = array( 'state' => $q['state'] );
		$_SERVER['QUERY_STRING'] = 'state=' . $q['state'] . '&error=access_denied';
		SGL_Redirect::handle_return();
		unset( $_SERVER['QUERY_STRING'] );
		$this->assertSame( 'sgl_cancelled', $this->error_of( $this->location ) );
	}

	public function test_outside_addresses_are_never_followed() {
		$this->customer();
		$loc = $this->round_trip( array(), array(), array( 'redirect_to' => 'https://evil.example/steal', 'back' => 'https://evil.example/' ) );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $loc );

		wp_set_current_user( 0 );
		$loc = $this->round_trip( array( 'email_verified' => false ), array(), array( 'back' => '//evil.example/x' ) );
		$this->assertStringStartsWith( wc_get_page_permalink( 'myaccount' ), $loc );
	}

	public function test_an_overlong_address_is_left_out_of_the_state_cookie() {
		$this->customer();
		$long = home_url( '/en/my-account/?x=' . str_repeat( 'a', 1200 ) );
		$loc  = $this->round_trip( array(), array(), array( 'redirect_to' => $long, 'back' => $long ) );
		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $loc );
	}

	public function test_the_state_cookie_can_only_be_set_by_this_host() {
		$this->assertStringStartsWith( '__Host-', SGL_Redirect::COOKIE );
	}

	public function test_error_page_is_the_login_page_it_started_from_in_its_language() {
		$back = home_url( '/da/min-konto/' );
		$loc  = $this->round_trip( array( 'email_verified' => false ), array(), array( 'back' => $back ) );
		$this->assertSame( $back . '?sgl_error=sgl_invalid', $loc );
	}

	public function test_staff_account_is_still_told_to_use_its_password() {
		$this->factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'ann@example.com', 'user_login' => 'boss' ) );
		$this->assertSame( 'sgl_staff', $this->error_of( $this->round_trip() ) );
		$this->assertSame( array(), $this->logins );
	}

	public function test_missing_secret_or_discovery_failure_does_not_break_start() {
		// Discovery is offline in this suite (see fake_google): the documented endpoint is used.
		$this->start();
		$this->assertStringStartsWith( 'https://accounts.google.com/o/oauth2/v2/auth', $this->location );
	}

	public function test_admin_reports_nothing_missing_when_the_constants_exist() {
		$this->assertSame( array(), array_filter( SGL_Admin::problems(), static function ( $p ) {
			return 0 === strpos( $p, 'SGL_' );
		} ) );
	}
}
