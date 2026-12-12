<?php
/**
 * Settings screen: the sign-in mode and what the redirect mode needs.
 *
 * @package SimpleGoogleLogin
 */

defined( 'ABSPATH' ) || exit;

final class SGL_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	public static function menu() {
		add_options_page(
			__( 'Google login', 'simple-google-login' ),
			__( 'Google login', 'simple-google-login' ),
			'manage_options',
			'simple-google-login',
			array( __CLASS__, 'page' )
		);
	}

	public static function register() {
		register_setting(
			'sgl',
			'sgl_mode',
			array(
				'type'              => 'string',
				'default'           => 'button',
				'sanitize_callback' => static function ( $value ) {
					return 'redirect' === $value ? 'redirect' : 'button';
				},
			)
		);
	}

	/**
	 * What is missing for the redirect mode.
	 *
	 * @return string[] Plain sentences, empty when all is in place.
	 */
	public static function problems() {
		$problems = array();

		if ( '' === Simple_Google_Login::client_id() ) {
			$problems[] = __( 'SGL_CLIENT_ID is not defined in wp-config.php.', 'simple-google-login' );
		}
		if ( '' === SGL_Redirect::client_secret() ) {
			$problems[] = __( 'SGL_CLIENT_SECRET is not defined in wp-config.php.', 'simple-google-login' );
		}
		if ( 0 !== strpos( SGL_Redirect::redirect_uri(), 'https://' ) ) {
			$problems[] = __( 'The site address is not https, which Google requires for the redirect URI.', 'simple-google-login' );
		}

		return $problems;
	}

	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) || ! SGL_Redirect::is_active() || ! self::problems() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Google login is in redirect mode but is not complete, so the button is hidden. See Settings, Google login.', 'simple-google-login' )
		);
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$locked = defined( 'SGL_MODE' );
		$mode   = SGL_Redirect::mode();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Google login', 'simple-google-login' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'sgl' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Mode', 'simple-google-login' ); ?></th>
						<td>
							<label><input type="radio" name="sgl_mode" value="button" <?php checked( 'button', $mode ); ?> <?php disabled( $locked ); ?>> <?php esc_html_e( 'Google button script (loads Google\'s script in the browser)', 'simple-google-login' ); ?></label><br>
							<label><input type="radio" name="sgl_mode" value="redirect" <?php checked( 'redirect', $mode ); ?> <?php disabled( $locked ); ?>> <?php esc_html_e( 'Redirect (our own button, no Google script)', 'simple-google-login' ); ?></label>
							<?php if ( $locked ) : ?>
								<p class="description"><?php esc_html_e( 'Set by SGL_MODE in wp-config.php.', 'simple-google-login' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Authorized redirect URI', 'simple-google-login' ); ?></th>
						<td>
							<code><?php echo esc_html( SGL_Redirect::redirect_uri() ); ?></code>
							<p class="description"><?php esc_html_e( 'Add exactly this address in the Google Cloud console, under the OAuth client, Authorized redirect URIs. One address serves every language.', 'simple-google-login' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'wp-config.php', 'simple-google-login' ); ?></th>
						<td>
							<?php if ( self::problems() ) : ?>
								<?php foreach ( self::problems() as $problem ) : ?>
									<p><?php echo esc_html( $problem ); ?></p>
								<?php endforeach; ?>
							<?php else : ?>
								<p><?php esc_html_e( 'SGL_CLIENT_ID and SGL_CLIENT_SECRET are defined.', 'simple-google-login' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
