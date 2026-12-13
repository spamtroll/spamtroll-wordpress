=== Spamtroll Anti-Spam ===
Contributors: spamtroll
Tags: spam, antispam, comments, registration, moderation
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Real-time spam detection for comments, user registrations and contact forms, powered by the Spamtroll API.

== Description ==

Spamtroll checks incoming comments, registrations and contact-form messages against the Spamtroll API and acts on the verdict it gets back: mark as spam, hold for moderation, or publish. The scoring happens on the server side, where it can see traffic across every site using the service, so the thresholds you set for your platform in the Spamtroll dashboard are the thresholds this plugin enforces.

= What it does =

* Scans comments, user registrations and supported contact forms
* Acts on the API's verdict — `blocked`, `suspicious` or `safe` — rather than re-deriving one locally
* Offers an observation mode that logs what Spamtroll would do to comments without changing WordPress moderation
* One sensitivity preset decides only how borderline content is treated
* Skips scanning for the user roles you trust
* Feeds a moderator's "Spam" and "Not spam" corrections back to the API, so detection improves for your platform
* Keeps a searchable log of every scan, pruned automatically
* Ships an admin notice when scanning has stopped working, instead of failing quietly

= Contact forms =

Jetpack Forms (Jetpack 16.5 or newer), Contact Form 7 (5.2 or newer, tested with 6.2.6) with optional Flamingo (2.6 or newer, tested with 2.6.4), Gravity Forms (2.7 or newer) and WPForms Lite (1.8 or newer, tested with 2.0.5.3) are supported natively. Each integration has its own setting and is off by default; the toggle appears only while the matching form plugin is active.

The scan sends the visible `text` and `textarea` values as one message, the first `email` field as the email address, and the first `name` field as the name. Hidden, password, file, consent and payment fields are not sent. A form with no visible text or textarea value is allowed through without a scan.

A `blocked` verdict is filed in the builder's own spam store when it has one. Jetpack Forms uses its Feedback spam folder, Gravity Forms sets the entry status to spam, and Contact Form 7 with Flamingo stores the message in Flamingo's spam folder; no notification is sent. Contact Form 7 without Flamingo marks the submission as spam and adds Spamtroll's reason to its spam log. WPForms shows a form error and does not store or email the entry; WPForms Lite has no persistent spam folder.

A `suspicious` verdict follows the same rule: it is filed in the builder's spam store when there is one, and otherwise delivered normally under the Lenient and Balanced presets because a form without a store has no moderation queue. Under Strict it is blocked. Any API failure lets the message through unscanned. A moderator marking a filed entry not spam sends that correction back to the API when "Send moderator feedback" is enabled.

A form plugin without a native adapter can call `spamtroll_check_submission()` with a normalized field list and act on the returned verdict. The `spamtroll_check_form_submission` filter can replace the verdict. See the plugin's README for the full example.

= Fail-open by design =

If the API cannot answer — a timeout, an outage, a rejected key, an exhausted quota — the content is allowed through unscanned. An anti-spam plugin that blocks legitimate comments during its own outage is worse than one that misses spam.

A latency budget caps how long a visitor can be kept waiting, and a circuit breaker stops the plugin calling an API it already knows is down, so an outage on our side does not turn into slow comment forms on yours.

= Observation mode =

Turn on **Observation Mode** under Detection Settings to watch the classifier before it moderates. Comments are still scanned, and the log records the verdict, the score and the action Spamtroll would have taken — approve, hold or mark as spam — but the comment's approval status is left exactly as WordPress would have handled it. The Logs screen shows the proposal under the actual action.

Observation covers comments only; registrations are still checked and blocked as usual. The setting is off by default, so existing installations keep their previous behaviour until an administrator turns it on. Switching it off restores the selected Sensitivity policy immediately.

== External services ==

This plugin sends data to the Spamtroll API at `https://api.spamtroll.io` (or to a self-hosted instance, if you configure one), which is required for it to work at all.

**What is sent, and when:** every time a visitor submits a comment or registers an account, the plugin sends the submitted text, the visitor's IP address, their email address, their chosen username, and a label saying whether this was a comment or a registration.

When a contact-form integration is enabled and a visitor submits that form, the plugin sends the visible text and textarea values as one message, the email address from the email field, the name from the name field, the visitor's IP address, and a `contact_form` label. Hidden, password, file, consent and payment fields are not sent. The form plugin's name is stored in the local log, not sent to the API. This applies to the native Jetpack Forms, Contact Form 7, Gravity Forms and WPForms integrations and to forms that call `spamtroll_check_submission()`.

If you leave "Send moderator feedback" enabled, then when a moderator marks a comment or a form entry as spam or restores it, the plugin also sends the identifier of the earlier scan and the moderator's verdict. The submitted text is not re-sent.

Spamtroll is operated by Spamtroll: [terms of service](https://spamtroll.io/terms), [privacy policy](https://spamtroll.io/privacy).

**What is stored locally:** the result of each scan — the score, the reason codes, the visitor's IP address, their email address and a 500-character excerpt of the submitted text — is kept in a table on your own site for the retention period you configure (30 days by default) and then deleted automatically. Those records are covered by WordPress's own Tools → Export Personal Data and Tools → Erase Personal Data.

== Installation ==

1. Upload the plugin ZIP through **Plugins → Add New → Upload Plugin**, or extract it into `wp-content/plugins/`.
2. Activate it through the **Plugins** screen.
3. Go to **Spamtroll → Settings**, paste your API key, press **Test Connection**, and tick **Enable Plugin**.

You need a Spamtroll API key. [Get one at spamtroll.io](https://spamtroll.io).

If you install from a git checkout rather than a release ZIP, run `composer install --no-dev` in the plugin directory first — the release ZIP already contains its dependencies.

== Frequently Asked Questions ==

= Does it work alongside Akismet? =

Yes. Spamtroll runs after Akismet and never softens Akismet's verdict: if Akismet has already called a comment spam, Spamtroll leaves it there.

= What happens when the API is down? =

Content is allowed through unscanned. Every failure path is covered by an automated test on every commit.

= My site is behind Cloudflare. Will it see the right IP? =

Only if you tick **Behind a proxy or CDN** under Advanced. Leave it off otherwise: those headers can be sent by anyone, so trusting them on a directly exposed site would let a spammer choose their own reputation.

= Can I make it more aggressive? =

Change the spam threshold for your platform in the Spamtroll dashboard. The **Sensitivity** setting here only decides what this site does with the verdict — whether borderline content is published, moderated, or treated as spam.

= Can I try it before it moderates anything? =

Yes. Turn on **Observation Mode** under Detection Settings. Comments are scanned and the verdict, score and proposed action appear in **Spamtroll → Logs**, but WordPress moderation is unchanged. Turn it off to enforce Spamtroll's decisions again. Registrations are not covered by observation mode and are still blocked when the API says so.

= Does it work with Contact Form 7, Jetpack Forms, Gravity Forms and WPForms? =

Yes. Jetpack Forms, Contact Form 7 — with optional Flamingo — Gravity Forms and WPForms Lite are supported natively, each with its own setting under **Contact Form Integrations**. A blocked submission is filed in the builder's spam store when it has one; Contact Form 7 without Flamingo marks it as spam with the reason in its spam log, and WPForms shows a form error and does not store or email the entry. WPForms Lite has no spam folder. A suspicious submission is filed in the builder's spam store when there is one; otherwise it is sent normally under the Lenient and Balanced presets because there is no moderation queue. If the API is unavailable, the message is sent unscanned.

= Can I scan a form my plugin does not support? =

Yes. Call `spamtroll_check_submission()` with the visible fields and act on the returned verdict: refuse a blocked submission, and file a `moderate` verdict if your form has a spam folder. Every failure path returns an allow verdict. The `spamtroll_check_form_submission` filter can replace the verdict.

= What fields from a contact form are scanned? =

The visible text and textarea values, the email address and the name. Hidden, password, file, consent and payment fields are skipped, and a form with no visible text or textarea value is not scanned.

== Changelog ==

= 1.1.0 =
* Add native Jetpack Forms, Contact Form 7 (with optional Flamingo), Gravity Forms and WPForms integrations, plus the public `spamtroll_check_submission()` helper and `spamtroll_check_form_submission` filter for other forms. Each native integration is off by default and visible only while its plugin is active.
* File blocked and borderline form submissions in the builder's own spam store when it has one (Jetpack Forms, Flamingo, Gravity Forms); builders without one refuse only a block verdict and deliver borderline messages.
* Send the first moderator spam/not-spam correction for Jetpack, Flamingo and Gravity Forms entries back to the API when feedback is enabled.
* Add an `integration` column to the scan log and include it in personal-data exports.
* Add an observation mode that logs what Spamtroll would do to comments without changing WordPress moderation; off by default, so existing sites keep their current behaviour.

= 1.0.1 =
* Prepare the first submission to the WordPress.org Plugin Directory.

= 0.2.2 =
* Link quota notices to the [current Spamtroll limits](https://spamtroll.io/faq#limits).

= 0.2.1 =
* Verify compatibility with WordPress 7.1
* Clear scheduled log cleanup on every site during network deactivation
* Escape quota notice output at rendering time
* Include Composer dependency manifests in the installable package

= 0.2.0 =
* Act on the API's verdict instead of re-deriving one from the score
* Require PHP 8.2, which is what the code has needed all along
* Cap scan latency and add a circuit breaker
* Put the visitor's IP in the verdict cache key
* Show an admin notice when the API rejects the key or the platform
* Send moderator spam/not-spam corrections back to the API
* Wire the scan log into WordPress's personal-data export and erasure
* Make log retention, the API URL and the latency budget configurable again

= 0.1.1 =
* Fail open on HTTP 402 quota exhaustion, with an admin notice

= 0.1.0 =
* Initial release

== Upgrade Notice ==

= 1.1.0 =
Adds Jetpack Forms, Contact Form 7 with Flamingo and Gravity Forms scanning, plus a helper for custom forms. New integrations are off by default; existing settings and log data are unchanged.

= 0.2.1 =
WordPress 7.1 compatibility, multisite cleanup and directory package improvements.

= 0.2.0 =
Requires PHP 8.2. Spam verdicts now come from the API rather than a local score calculation, so content the backend calls spam is treated as spam.
