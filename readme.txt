=== MUTE Spam Blocker ===
Contributors:      rrk14mat
Tags:              spam, contact form, spam blocker, bot, anti-spam
Requires at least: 5.5
Tested up to:      6.9
Requires PHP:      7.4
Stable tag:        1.0.0
License:           GPL-2.0-or-later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

Automatically blocks spam from contact forms. No CAPTCHA. No friction. Just one script.

== Description ==

**MUTE** silently blocks automated spam submissions from contact forms — without CAPTCHA, without changing your form, and without adding any friction for real visitors.

= How it works =

MUTE loads a lightweight JavaScript snippet on every page of your site. The script detects automated bot behavior and blocks spam before it reaches your inbox. Real visitors are never affected.

= Features =

* Blocks bot-generated spam from contact forms automatically
* No CAPTCHA — zero friction for real visitors
* Works with Contact Form 7, WPForms, Gravity Forms, and more
* Displays remaining trial days and blocked count in your WordPress dashboard
* Links directly to your MUTE dashboard for full stats and account management

= Requirements =

A free MUTE account is required. Sign up at [mute-it.com](https://mute-it.com/) — no credit card required for the 14-day free trial.

= External Services =

This plugin connects to **api.mute-it.com**, a service operated by Ryu-Raku Inc., for the following purposes:

1. **Spam detection** (`https://api.mute-it.com/client.js`): A JavaScript file is loaded on every page of your site. It detects automated bot submissions and blocks them before they are sent.
2. **Status check** (`https://api.mute-it.com/wp/status`): Once per hour, the plugin fetches your account status (trial/active/expired) and blocked submission count to display in your WordPress admin panel.

Your site's domain (origin) is sent with these requests for authentication purposes. No personal visitor data is transmitted.

* Service URL: https://mute-it.com/
* Terms of Service: https://mute-it.com/legal/terms/
* Privacy Policy: https://mute-it.com/legal/privacy/

== Installation ==

1. Upload the `mute-spam-blocker` folder to the `/wp-content/plugins/` directory, or install directly from the WordPress plugin directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **MUTE** in your WordPress admin menu.
4. If you haven\'t registered yet, click **"Start Free Trial"** and sign up at mute-it.com.
5. Once registered, the spam blocker activates automatically — no further configuration needed.

**Note:** If you previously added the MUTE script tag manually, please remove it after activating this plugin to avoid duplicate insertion.

== Frequently Asked Questions ==

= Do I need an account? =

Yes. A free MUTE account is required. Sign up at [mute-it.com](https://mute-it.com/) — no credit card needed for the 14-day free trial.

= Does it work with Contact Form 7? =

Yes. MUTE works with Contact Form 7, WPForms, Gravity Forms, and any other contact form plugin that uses standard JavaScript.

= Will it affect real visitors? =

No. Real visitors submitting your forms are never affected. Only automated bot submissions are blocked.

= Does it work on multisite? =

Each site (domain) requires its own MUTE account. If you run multiple sites under different domains, please register a separate account for each.

= What happens after the free trial ends? =

The spam blocker will stop working. Your WordPress admin panel will display a prompt to upgrade to a paid plan (¥330/month). Your contact forms will continue to work normally — they just won\'t be protected from spam.

= Can I cancel anytime? =

Yes. You can cancel your subscription at any time from the MUTE dashboard at mute-it.com/dashboard/.

== Screenshots ==

1. MUTE admin panel — trial status with days remaining
2. MUTE admin panel — active subscription view
3. MUTE admin panel — expired trial prompt

== Changelog ==

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
