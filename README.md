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
- **Contact form scanning** — native Contact Form 7 and WPForms integrations, each switched on independently, with the same scanner, circuit breaker and fail-open behaviour as comments
- **The API's verdict, not a local guess** — the plugin acts on the `blocked` / `suspicious` / `safe` status the backend returns, so the thresholds you set for the platform in your Spamtroll dashboard are the thresholds your site enforces
- **One sensitivity preset** — decides only how borderline content is treated
- **Role-based bypass** — skip scanning for trusted roles (administrators, editors, etc.)
- **Fail-open architecture** — API errors never block legitimate content, and every path is covered by a test
- **Latency budget and circuit breaker** — an unreachable API costs a visitor one attempt, not sixteen seconds, and stops being called at all while it stays down
- **Visible failures** — a rejected key or a disabled platform raises a notice in wp-admin instead of a line in `debug.log`
- **Moderator feedback** — marking a comment as spam (or restoring it) teaches the classifier for your platform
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

The plugin can scan messages sent through Contact Form 7 and WPForms. Each
integration has its own toggle and is off by default; the toggle only appears
while the matching form plugin is active.

| Setting | Description | Default |
|---|---|---|
| Contact Form 7 | Scan Contact Form 7 submissions | Off |
| WPForms | Scan WPForms submissions | Off |

Supported versions, verified against the versions in brackets:

- **Contact Form 7 5.2 or newer** (tested with 6.2.6). The adapter uses the
  `wpcf7_spam` filter and `WPCF7_Submission::add_spam_log()`.
- **WPForms Lite 1.8 or newer** (tested with 2.0.5.3). The adapter uses the
  `wpforms_process` action and WPForms' own form-error array.

The scan sends the visible `text` and `textarea` values as one message, the
first `email` field as the email address, and the first `name` field as the
name. Hidden, password, file, consent and payment fields are never sent. A
form with no visible text or textarea value is allowed through without an API
call.

Both builders use the same scanner as comments: the same latency budget,
circuit breaker, 300-second verdict cache, role-based bypass and fail-open
guarantees. A submission is scanned once even if a builder fires more than one
hook for it.

| Verdict | Contact Form 7 | WPForms |
|---|---|---|
| `safe` | Sent normally | Sent normally |
| `suspicious` under Lenient or Balanced (`moderate`) | Sent normally — contact forms have no moderation queue | Sent normally |
| `blocked`, or `suspicious` under Strict | Marked as spam, reason added to CF7's spam log, no notification sent | Form error shown, entry not stored and notification not sent |
| API timeout, outage, bad key, quota or any other failure | Sent normally (fail-open) | Sent normally (fail-open) |

Contact Form 7 stores a blocked submission in Flamingo's spam folder when
Flamingo is active. WPForms Lite has no persistent spam store, so a blocked
submission is refused with an error instead of being filed; the setting
description says so rather than implying a folder that does not exist.

Observation mode does not change contact-form behaviour: it is a comment
moderation dry run, and forms continue to block a `blocked` verdict while it is
on.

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
containing the platform's spam test token is refused by the form; a normal
message is sent.

WordPress moderators can mark comments as spam and restore them in **Comments**.
When feedback is enabled, the plugin queues the first correction for each
scanned comment through WP-Cron. If **Not Spam** moves a comment to Pending,
approve it to send a ham verdict.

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
3. The sensitivity preset turns that verdict into an action: mark as spam, hold for moderation, or publish. Contact forms have no moderation queue, so `moderate` is an allow there and only `block` refuses the message
4. In observation mode that action is recorded as a proposal instead of being applied, and the comment keeps the approval status WordPress would have given it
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
retention period.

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
│   ├── class-spamtroll-contact-form-7.php # Contact Form 7 adapter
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

Contact Form 7 5.2 or newer and WPForms Lite 1.8 or newer are supported
natively. Each integration has its own setting and is off by default. The scan
sees only visible text and textarea fields, the email field and the name field;
hidden, password, file, consent and payment fields are skipped.

### What happens to a blocked contact-form message?

Contact Form 7 marks the submission as spam, adds Spamtroll's reason to its own
spam log, and sends no notification. WPForms shows a form error and does not
store or email the entry; WPForms Lite has no spam folder. A suspicious verdict
is allowed through under the Lenient and Balanced presets because contact forms
have no moderation queue; under Strict it is blocked. An API failure never
blocks a contact-form message.

### Can I use this alongside other anti-spam plugins?

Yes, Spamtroll works at the comment preprocessing level and is compatible with other anti-spam solutions. However, running multiple spam plugins may result in redundant checks.

### What happens if I deactivate the plugin?

Your settings and logs are preserved. Comments and registrations will proceed without spam checking. Reactivate the plugin to resume scanning.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for a full list of changes.

## License

This project is licensed under the MIT License — see the [LICENSE](LICENSE) file for details.
