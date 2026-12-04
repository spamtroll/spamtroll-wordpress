# WordPress.org submission package

The installable artifact is `build/spamtroll.zip`, built with
`bash dev/build-zip.sh` and checked with `bash dev/verify-zip.sh`.
Version 1.0.2 has a matching plugin header and readme stable tag, a PHP 8.2
minimum, and compatibility verified on WordPress 7.1.5 (readme: `Tested up to: 7.1`).
Runtime Composer dependencies, their MIT licenses, and the original dependency
manifests are bundled. Developer tools and Plugin Check are excluded.
The build preserves checkout dependencies and normalizes timestamps and ZIP
entry ordering; `SOURCE_DATE_EPOCH` can pin the timestamp for exported checkouts.

## Listing

- Name: Spamtroll Anti-Spam.
- Assigned directory slug and text domain: `spamtroll-anti-spam`. The direct-download ZIP uses the existing `spamtroll/` folder for upgrades.
- Description, installation, FAQ, external services, privacy links, changelog:
  `readme.txt` is the authoritative ready-to-upload listing.
- Service: scanning is enabled by default on a fresh install and begins after
  an administrator saves an API key from https://spamtroll.io.
- External requests: comment text or registration username, visitor IP, email,
  author/username, and source are sent for scanning. Optional moderator feedback
  sends the scan identifier and moderator verdict. No analytics, remote assets,
  or visitor requests are sent solely by activating the plugin.
- Account terms: https://spamtroll.io/terms; privacy: https://spamtroll.io/privacy.
- `Contributors: huanpl` is the WordPress.org username shown for the submitting
  maintainer. Use the publisher account authorized to represent Spamtroll.

## Verification

The QA workflow runs the existing PHP 8.2–8.4 unit/regression and quality gates,
archive checks, and a real disposable WordPress/MariaDB fixture. The fixture
tests fresh activation, no scanning without a saved key, saved opt-outs, schema
upgrade without settings loss, comment verdict hooks, persistent scan logs, privacy export/erasure,
network activation including a newly created site, network deactivation, and
uninstall across all sites. Synthetic HTTP responses prevent outbound scans;
no service credentials or customer data are used.

To repeat the database checks, provide a dedicated disposable MariaDB database
and `wp` CLI with PHP 8.2+, then run:

```sh
WP_TEST_DB_HOST=127.0.0.1:3306 WP_TEST_DB_NAME=spamtroll_qa \
WP_TEST_DB_USER=root WP_TEST_DB_PASSWORD=qa-only bash dev/verify-wordpress.sh
```

CI installs the ZIP produced by the package job and runs
[WordPress Plugin Check 2.2.0](https://wordpress.org/plugins/plugin-check/) on
WordPress 7.1.5. WP-CLI loads the checker bootstrap for static and runtime
checks in new-submission mode with the assigned directory slug. CI reports all findings and attaches the JSON
report for review. A failed check command, an invalid report, or a reported
error fails the job. Existing warnings mostly concern custom-table
queries, read-only admin URL parameters, and conditional `WP_DEBUG` diagnostics;
they require reviewer context, not a claim of directory approval. The internal
SDK transport exceptions are intentionally unescaped until the HTML output
boundary and include targeted comments explaining why they are never page output.
`load_plugin_textdomain()` remains for downloadable/self-hosted distributions.

## Submission and remaining external step

1. Review the public [directory guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/).
2. Sign in to the authorized owner account at the [submission page](https://wordpress.org/plugins/developers/add/).
3. Select the verified ZIP in the existing Spamtroll Anti-Spam submission and upload it for review.
4. Record the review identifier and respond to the Plugins Team's specific findings.
5. After approval, publish the same reviewed files to the assigned SVN repository
   and record the public listing and version.

The publisher submits the verified package for manual review by the WordPress.org
Plugins Team.
