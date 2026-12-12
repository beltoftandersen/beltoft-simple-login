=== Simple Google Login for WooCommerce ===
Contributors: beltoftnet
Tags: google, login, woocommerce, social login, bricks
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

"Continue with Google" login and registration for WooCommerce customers, with Google's own button. Bricks Builder ready.

== Description ==

Adds Google's official "Continue with Google" button (Google Identity Services) to WooCommerce:

* automatically after WooCommerce's login forms (My Account, checkout);
* anywhere with the shortcode `[sgl_google_button]`;
* as a native Bricks element, "Google Login".

The visitor's Google ID token is checked with Google: audience, issuer, expiry and a verified email. Each token is
accepted once. The plugin then logs in the customer linked to that Google account, links the existing customer
with the same email, or creates a new customer when WooCommerce allows registration. Only customer and subscriber
accounts can sign in this way; staff log in with their password.

There is no settings screen. The Google client ID goes in `wp-config.php`. Full setup, filters and troubleshooting
are in README.md.

== Installation ==

1. In Google Cloud Console, create an OAuth client ID of type "Web application". Add your site's address
   (for example `https://example.com`) under "Authorized JavaScript origins". No redirect URI is needed.
2. Add the client ID to `wp-config.php`:
   `define( 'SGL_CLIENT_ID', '1234567890-abc.apps.googleusercontent.com' );`
3. Upload the plugin to `wp-content/plugins/simple-google-login/` and activate it. WooCommerce is required.
4. Log out and open My Account: the Google button appears under the login form.

== Frequently Asked Questions ==

= The button doesn't show. =

`SGL_CLIENT_ID` isn't defined, you're logged in, or you're looking at the Bricks builder, where the element shows a
placeholder instead.

= Google says the origin is not allowed. =

Add the exact site origin (scheme and host, no path) to the OAuth client's Authorized JavaScript origins.

= Can administrators sign in with Google? =

No. Only the roles in the `sgl_allowed_roles` filter (default: customer, subscriber) can.

== Changelog ==

= 1.4.0 =
* New redirect sign-in mode (Settings, Google login): our own button goes to Google and back to one address on the site, with state, nonce and PKCE, and no Google script in the browser. Needs SGL_CLIENT_SECRET in wp-config.php. The default stays the button script.

= 1.3.10 =
* The stand-in for Google's button is dimmed and pulses while Google loads, so it reads as loading and not as a button that does not respond.

= 1.3.9 =
* While Google draws its button (which can take seconds for a visitor who is signed in to Google, because Google looks up their account first), a stand-in that looks like the button fills the spot. It is not clickable, is hidden from screen readers, and goes when the real button is ready or an error is shown.

= 1.3.8 =
* A login page opened with a redirect_to address (a "Log in" link from the checkout, for example) now goes on to that address after the Google login, also when a two-factor step comes in between.


= 1.3.7 =
* The button appears as soon as Google's script is ready. It no longer waits for the whole page, such as payment fields and images, to finish loading.

= 1.3.6 =
* The button text follows the site language. Google could show it in the language of the visitor's location.

= 1.3.5 =
* The button fills its container up to Google's 400 px limit and is centred when the container is wider.

= 1.3.4 =
* The Google button no longer reports "could not load" when its iframe is already drawn; the message only appears when Google rendered nothing in the container.

= 1.3.3 =
* Register the Bricks element before controls and editing permissions are loaded, so full-access administrators can edit it. Preserve loaded controls on repeated loading.
* Apply native Bricks Layout styles to the element root, enabling width and max-width adjustments in the Builder.

= 1.3.2 =
* Refresh the frontend script version so browsers with a cached staging build load the completed rendering fix.

= 1.3.1 =
* Wait for a visible container before drawing the Google button. Reserve its height and reveal its loaded iframe after fonts settle, avoiding the temporary button flash and redraw when a checkout step opens.

= 1.3.0 =
* The login finishes as a normal page load (a form post from this site, like WooCommerce's login form) instead of a background call: a two-factor plugin that hooks the login (WP 2FA) now shows its code step, and Google sign-in no longer fails for customers who use two-factor login. The REST route sgl/v1/login is gone; login CSRF is checked by the page the post comes from.

= 1.2.8 =
* Google sign-in fills the empty account and WooCommerce billing first and last name (and billing email), so checkout is pre-filled. Typed names are never overwritten. Filter: sgl_fill_names.

= 1.2.7 =
* A redraw keeps the button's height while Google draws it again, so the page below does not jump.

= 1.2.6 =
* Linking a Google account to an existing customer ends that account's other logins (the password reset alone did not).
* The button measures its container's content width, skips the 0 width seen while it is redrawn, and stops watching containers the page removed.

= 1.2.5 =
* The Google button is as wide as its container (200 to 400 px), so it lines up with the form fields, and is drawn again when the container's width changes.

= 1.2.4 =
* License header and readme.txt added. An escaping comment added in the Bricks element's builder preview. No
  behaviour change.

= 1.2.3 =
* Removed the unused one-time nonce route and helper. Login behaviour is unchanged.

= 1.2.2 =
* First version in its own repository.
