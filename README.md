# Spamtroll Anti-Spam for WordPress

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-blue.svg)](https://wordpress.org)
[![PHP](https://img.shields.io/badge/PHP-8.2%2B-purple.svg)](https://php.net)

Real-time spam detection for WordPress comments, user registrations and contact forms, powered by the [Spamtroll API](https://spamtroll.io).

## Scan limits

See [Limits and quotas](https://spamtroll.io/faq#limits) for current scan allowances, reset times and
request limits.

## Features

- **Comment scanning** — automatically checks incoming comments for spam using the Spamtroll API
- **Observation mode** — scan comments and record what Spamtroll would do without changing WordPress moderation, then switch enforcement on when you trust the verdicts
- **Registration scanning** — blocks spam bots from creating accounts on your site
- **Contact form scanning** — native Jetpack Forms, Contact Form 7 (with Flamingo), Gravity Forms and WPForms integrations, each switched on independently, plus a public helper for your own form, with the same scanner, circuit breaker and fail-open behaviour as comments
- **The API's verdict, not a local guess** — the plugin acts on the `blocked` / `suspicious` / `safe` status the backend returns, so the thresholds you set for the platform in your Spamtroll dashboard are the thresholds your site enforces
- **One sensitivity preset** — decides only how borderline content is treated
- **Role-based bypass** — skip scanning for trusted roles (administrators, editors, etc.)
- **Fail-open architecture** — API errors never block legitimate content, and every path is covered by a test
- **Latency budget and circuit breaker** — an unreachable API costs a visitor one attempt, not sixteen seconds, and stops being called at all while it stays down
- **Visible failures** — a rejected key or a disabled platform raises a notice in wp-admin instead of a line in `debug.log`
- **Moderator feedback** — marking a comment or a form entry as spam (or restoring it) teaches the classifier for your platform
- **Privacy tooling** — scan records are wired into WordPress's own personal-data export and erasure, with configurable retention
- **Detailed logging** — view scan results with status, scores, and threat categories in the admin panel
- **Full i18n support** — translation-ready with included `.pot` template

## Requirements

- WordPress 6.0 or higher
- PHP 8.2 or higher (the plugin refuses to load on anything older and says so in wp-admin)
- A WordPress platform API key from the [Spamtroll setup wizard](https://spamtroll.io/dashboard/setup)

## Installation

### Manual Installation (ZIP Upload)

1. Download the latest release ZIP from the [Releases page](https://github.com/spamtroll/spamtroll-wordpress/releases)
2. In your WordPress admin panel, go to **Plugins → Add New → Upload Plugin**
3. Upload the ZIP file and click **Install Now**
4. Click **Activate Plugin**

### Manual Installation (FTP/File Manager)

1. Download and extract the latest release
2. Upload the extracted `spamtroll/` folder to `wp-content/plugins/`. Check that `wp-content/plugins/spamtroll/spamtroll.php` exists.
3. In your WordPress admin panel, go to **Plugins**
4. Find **Spamtroll Anti-Spam** in the list and click **Activate**

### Installation from Source

```bash
cd /path/to/wordpress/wp-content/plugins
git clone https://github.com/spamtroll/spamtroll-wordpress.git spamtroll
cd spamtroll
composer install --no-dev --optimize-autoloader
```

Then activate the plugin in your WordPress admin panel under **Plugins**.

## Configuration

Open **Spamtroll → Settings** in the WordPress admin sidebar. Paste the platform
API key, select **Enable Plugin**, and click **Save Changes**. Use **Test
Connection** to check the saved key and API URL.

### 1. API Configuration

| Setting | Description | Default |
|---|---|---|
| Enable Plugin | Turn spam scanning on/off | Disabled |
| API Key | Your Spamtroll API key | — |

Once a key is saved the field shows a masked placeholder; leave it alone to
keep the stored key, or type a new one to replace it. The **Test Connection**
button checks the key that is in the box, not the one in the database.

### 2. Detection Settings

| Setting | Description | Default |
|---|---|---|
| Check Comments | Enable comment spam scanning | Enabled |
| Check Registrations | Enable registration spam scanning | Enabled |
| Observation Mode | Log verdicts and proposed actions without changing comment moderation | Off |
| Sensitivity | How borderline content is treated | Balanced |

The API decides whether something is spam. Sensitivity only decides what this
site does about that decision:

| Preset | `blocked` | `suspicious` | `safe` |
|---|---|---|---|
| Lenient | Hold for moderation | Publish | Publish |
| Balanced | Mark as spam | Hold for moderation | Publish |
| Strict | Mark as spam | Mark as spam | Publish |

To make the plugin more or less aggressive about what counts as spam in the
first place, change the spam threshold for the platform in your Spamtroll
dashboard — the plugin follows it.

#### Observation mode

Turn on **Observation Mode** to watch the classifier work before it moderates
anything. Comments are still scanned and every verdict still appears in
**Spamtroll → Logs** with its score and the action Spamtroll would have taken
— `approve`, `hold` or `spam` — but WordPress approval is left exactly as it
was. The log shows the proposed action under the actual one, for example
“allow / Would be: spam (observation)”.

Observation applies to comments only. Registrations are still checked and
blocked as usual, because rejecting an account is not a moderation action.
The setting is off by default, and a site that has never saved it keeps
enforcing exactly as it did before the setting existed. Turning it off restores
the selected **Sensitivity** policy immediately.

### 3. Contact Form Integrations

The plugin can scan messages sent through Jetpack Forms, Contact Form 7,
Gravity Forms and WPForms. Each integration has its own toggle and is off by
default; the toggle only appears while the matching form plugin is active. An
existing installation therefore keeps behaving exactly as it did before the
integration existed.

| Setting | Description | Default |
|---|---|---|
| Jetpack Forms | Scan Jetpack Forms submissions | Off |
| Contact Form 7 | Scan Contact Form 7 submissions; Flamingo is used automatically when active | Off |
| Gravity Forms | Scan Gravity Forms submissions | Off |
| WPForms | Scan WPForms submissions | Off |

Supported versions:

- **Jetpack 16.5 or newer** with the Forms module (tested with 16.5). The
  adapter uses the `jetpack_contact_form_is_spam` filter and the `feedback`
  post type.
- **Contact Form 7 5.2 or newer** (tested with 6.2.6) and **Flamingo 2.6 or
  newer** (tested with 2.6.4). The adapter uses the `wpcf7_spam` filter,
  `WPCF7_Submission::add_spam_log()` and, when present, Flamingo's inbound
  message store.
- **Gravity Forms 2.7 or newer** for the entry note recorded through
  `GFCommon::set_spam_filter()`; older releases still get the spam status.
  The adapter uses the `gform_entry_is_spam` filter and the `spam`/`active`
  entry status.
- **WPForms Lite 1.8 or newer** (tested with 2.0.5.3). The adapter uses the
  `wpforms_process` action and WPForms' own form-error array.

The scan sends the visible `text` and `textarea` values as one message, the
first `email` field as the email address, and the first `name` field as the
name. Hidden, password, file, consent and payment fields are never sent. A
form with no visible text or textarea value is allowed through without an API
call. Jetpack Forms supplies the textarea, subject and text fields it already
prepared for its own spam filter; fields labelled as hidden or consent are
skipped.

All builders use the same scanner as comments: the same latency budget,
circuit breaker, 300-second verdict cache, role-based bypass and fail-open
guarantees. A submission is scanned once even if a builder fires more than one
hook for it.

The difference is what a builder can do with a borderline verdict:

- **Jetpack Forms, Gravity Forms, and Contact Form 7 with Flamingo** have a
  spam store and a moderation screen. A `blocked` verdict and a `moderate`
  verdict are both filed there, and no notification is sent. A moderator can
  mark the entry not spam, and that correction is sent back to the API when
  **Send moderator feedback** is on.
- **Contact Form 7 without Flamingo and WPForms Lite** have no persistent spam
  store. Only a `block` verdict is refused; a `moderate` verdict is delivered
  normally because there is nowhere to hold it. Install Flamingo with Contact
  Form 7 if you want borderline messages filed for review.

| Verdict | With a spam store (Jetpack, CF7 + Flamingo, Gravity Forms) | No spam store (CF7 alone, WPForms) |
|---|---|---|
| `safe` | Sent normally | Sent normally |
| `suspicious` under Lenient (`allow`) | Sent normally | Sent normally |
| `suspicious` under Balanced (`moderate`) | Filed in the builder's spam store, no notification | Sent normally — no moderation queue |
| `blocked`, or `suspicious` under Strict | Filed in the builder's spam store, no notification | Refused by the builder |
| API timeout, outage, bad key, quota or any other failure | Sent normally (fail-open) | Sent normally (fail-open) |

The log records the action the builder actually took. A `moderate` verdict
that was filed in a spam store is logged as `block`; the same verdict in a
builder without a store is logged as `allow`.

Observation mode does not change contact-form behaviour: it is a comment
moderation dry run, and forms continue to follow their integration's policy
while it is on.

#### Custom forms

A form plugin without a native adapter can call
`spamtroll_check_submission()` after its own validation and before it sends or
stores the message:

```php
$verdict = spamtroll_check_submission(
    [
        [ 'type' => 'name',     'name' => 'name',    'value' => $name ],
        [ 'type' => 'email',    'name' => 'email',   'value' => $email ],
        [ 'type' => 'textarea', 'name' => 'message', 'value' => $message ],
    ],
    [
        'integration' => 'my-form',
        'form_id'     => $form_id,
        'spam_store'  => false,
    ]
);

if ( $verdict->is_blocked() ) {
    // Refuse the submission.
} elseif ( $verdict->is_moderated() && $has_spam_folder ) {
    // File it in your spam folder; otherwise send it normally.
}
```

The field list uses the same normalized types the bundled adapters produce:
`text`, `textarea`, `email` and `name`. Anything else is ignored, and a list
with no text or textarea value is allowed without a scan. The optional context
accepts `integration` (the name shown in the log), `form_id`, `ip` and
`spam_store` (true when the caller files `moderate` verdicts in its own spam
folder, so the log records the action that actually happened). Every failure
path returns an allow verdict.

The verdict also passes through the `spamtroll_check_form_submission` filter,
which can replace it:

```php
add_filter( 'spamtroll_check_form_submission', function ( $verdict, $fields, $context ) {
    if ( 'my-form' === $context['integration'] && current_user_can( 'manage_options' ) ) {
        return Spamtroll_Verdict::allow( 'trusted_editor' );
    }

    return $verdict;
}, 10, 3 );
```

If your form has a spam folder and a stable entry id, attach it to the scan
row after saving:

```php
Spamtroll_Logger::attach_form_entry( 'my-form', $entry_id, $verdict->submission_id );
```

A later moderator spam/not-spam change for that entry can then be fed back to
the API through `Spamtroll_Feedback::queue()`, exactly like the bundled
integrations.

### 4. Bypass Settings

Select which WordPress user roles should bypass spam scanning entirely. By
default, **Administrator** and **Editor** roles are bypassed. Unticking every
role means exactly that: nobody bypasses the scan.

### 5. Advanced

| Setting | Description | Default |
|---|---|---|
| API URL | Spamtroll API endpoint — change only for a self-hosted instance | `https://api.spamtroll.io/api/v1` |
| Latency budget | Longest a visitor waits for the whole check, retries included | 3 seconds |
| Behind a proxy or CDN | Read the visitor IP from `X-Forwarded-For`, `X-Real-IP` or `CF-Connecting-IP` | Off |
| Send moderator feedback | Report spam/not-spam corrections back to the API | On |
| Log Retention | Number of days to keep log entries (1–365) | 30 |

Only tick **Behind a proxy or CDN** if the site really is behind one. Anyone
can send those headers, so on a directly exposed site it would let a spammer
choose their own reputation.

## Verify the first scan

Post a benign comment while signed out or as a user whose role is not on the
bypass list. Look for that comment in **Spamtroll → Logs** and a first scan in
the Spamtroll dashboard. To verify registration protection, submit a test
registration while signed out and check the same log.

To try the classifier without moderating anything, turn on **Observation
Mode**, post a benign comment and one containing the test token your platform
uses for spam, then compare the proposed actions in **Spamtroll → Logs**. Turn
it off when you are satisfied; the next comment follows the Sensitivity policy
again.

To verify a contact-form integration, enable it under **Contact Form
Integrations**, submit the form while signed out, and check the new row in
**Spamtroll → Logs**. The Integration column names the builder. A message
containing the platform's spam test token is refused or filed in the builder's
spam store; a normal message is sent.

WordPress moderators can mark comments as spam and restore them in **Comments**.
When feedback is enabled, the plugin queues the first correction for each
scanned comment through WP-Cron. If **Not Spam** moves a comment to Pending,
approve it to send a ham verdict. The same feedback is queued when a moderator
changes a Jetpack feedback post, Flamingo message or Gravity Forms entry
between spam and not spam.

## Viewing Logs

Navigate to **Spamtroll → Logs** to see all scan results. You can filter by status:

- **All** — every scanned item
- **Blocked** — items identified as spam
- **Suspicious** — items flagged for review
- **Safe** — items that passed scanning

Each log entry shows the date, content type, integration, IP address, status, spam score, action taken, and a content preview. In observation mode the Action column also shows the proposed action, such as “Would be: spam (observation)”.

## How It Works

1. When a comment is submitted, a user registers or a supported contact form is sent, the plugin sends the content, IP address, username and email to the Spamtroll API
2. The API answers with a verdict — **blocked**, **suspicious** or **safe** — plus the raw score, the detection symbols and the threat categories
3. The sensitivity preset turns that verdict into an action: mark as spam, hold for moderation, or publish. Contact forms with a spam store file `moderate` there; forms without one deliver it
4. In observation mode that action is recorded as a proposal instead of being applied, and the comment keeps the approval status WordPress would have given it; contact forms are not affected
5. The result is logged to the database for review, and the identifier of the scan is kept so a moderator's later correction can be fed back
6. Identical resubmissions from the same address reuse the verdict for five minutes, so a bot replaying one payload does not burn the scan quota

If the API is unreachable or returns an error, the content is **always allowed
through** (fail-open), so legitimate users are never blocked by connectivity
issues. Every one of the fourteen failure paths in the audit is covered by a
test that runs on each commit.

While the API stays down, a circuit breaker stops the plugin calling it at all
for a few minutes, so an outage on our side does not become slow comment forms
on yours. When the cause is a rejected key or a disabled platform, wp-admin
says so — silence is not an acceptable way for an anti-spam plugin to fail.

## Privacy

The plugin sends the submitted text, the visitor's IP address, their email
address and their chosen username — or, for a contact form, the name field —
to `api.spamtroll.io`, and keeps the result — including the IP, the email and a
500-character excerpt of the text — in its own table for the configured
retention period. When moderator feedback is enabled and a moderator marks a
comment or a form entry as spam or not spam, the plugin sends the original scan
identifier and that verdict; the submitted text is not re-sent.

Those records are wired into WordPress's own privacy tools, so
**Tools → Export Personal Data** and **Tools → Erase Personal Data** cover
them, and the plugin contributes suggested wording to
**Settings → Privacy**.

## Plugin Structure

```
spamtroll-wordpress/
├── spamtroll.php              # Main plugin file & bootstrap
├── uninstall.php              # Clean uninstall (removes all data)
├── includes/
│   ├── class-spamtroll-admin.php          # Admin settings & logs UI
│   ├── class-spamtroll-scanner.php        # Comment, registration & form scanning
│   ├── class-spamtroll-form-submission.php # Shared form field mapping
│   ├── class-spamtroll-forms.php          # Shared contact-form scan/log path
│   ├── class-spamtroll-contact-form-7.php # Contact Form 7 + Flamingo adapter
│   ├── class-spamtroll-jetpack-forms.php  # Jetpack Forms adapter
│   ├── class-spamtroll-gravity-forms.php  # Gravity Forms adapter
│   ├── class-spamtroll-wpforms.php        # WPForms adapter
│   ├── class-spamtroll-logger.php         # Database logging
│   ├── class-spamtroll-privacy.php        # Personal-data export & erasure
│   └── class-spamtroll-verdict.php        # Verdict type & fail-open guarantee
├── assets/
│   ├── css/admin.css          # Admin panel styles
│   └── js/admin.js            # Admin panel scripts (test connection)
└── languages/
    └── spamtroll.pot           # Translation template
```

## Uninstallation

When you delete the plugin through the WordPress admin panel, it performs a clean removal:

- Removes all plugin settings from the database
- Drops the `{prefix}spamtroll_logs` table
- Clears any scheduled cron jobs

Simply deactivating the plugin does **not** remove any data — only full deletion does.

## Frequently Asked Questions

### Where do I get an API key?

Visit [spamtroll.io](https://spamtroll.io) to create an account and obtain your API key.

### Will this plugin slow down my site?

The plugin makes a single API call per comment, registration or contact-form
submission. The default latency budget is 3 seconds, retries included. If the
API is slow or unreachable, the content is allowed through immediately without
blocking the user experience.

### Does this work with custom comment forms?

Yes, as long as the form uses WordPress's standard comment submission hooks (`preprocess_comment` and `pre_comment_approved`).

### Which contact form plugins are supported?

Jetpack Forms (Jetpack 16.5 or newer), Contact Form 7 5.2 or newer — with
optional Flamingo 2.6 or newer — Gravity Forms 2.7 or newer, and WPForms Lite
1.8 or newer are supported natively. Each integration has its own setting and
is off by default. The scan sees only visible text and textarea fields, the
email field and the name field; hidden, password, file, consent and payment
fields are skipped.

A form plugin without a native adapter can call
`spamtroll_check_submission()` with the same normalized field list and act on
the returned verdict. The `spamtroll_check_form_submission` filter can replace
that verdict.

### What happens to a blocked contact-form message?

Jetpack Forms files it in the Feedback spam folder, Gravity Forms marks the
entry as spam, and Contact Form 7 marks it as spam and records Spamtroll's
reason in its spam log. Contact Form 7 with Flamingo also stores the message in
Flamingo's spam folder. No notification is sent for a filed message. WPForms
shows a form error and does not store or email the entry; WPForms Lite has no
spam folder.

A `suspicious` verdict follows the same rule: it is filed in the builder's spam
store when there is one, and otherwise delivered normally under the Lenient and
Balanced presets because a form without a store has no moderation queue. Under
Strict it is blocked. An API failure never blocks a contact-form message.

### Can I use this alongside other anti-spam plugins?

Yes, Spamtroll works at the comment preprocessing level and is compatible with other anti-spam solutions. However, running multiple spam plugins may result in redundant checks.

### What happens if I deactivate the plugin?

Your settings and logs are preserved. Comments and registrations will proceed without spam checking. Reactivate the plugin to resume scanning.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for a full list of changes.

## License

This project is licensed under the MIT License — see the [LICENSE](LICENSE) file for details.
