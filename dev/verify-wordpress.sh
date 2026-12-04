#!/bin/bash
# Disposable WordPress + MariaDB integration fixture. Never points at an existing site.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
: "${WP_TEST_DB_HOST:?Provide the isolated MariaDB host:port}"
: "${WP_TEST_DB_NAME:?Provide a disposable database name}"
: "${WP_TEST_DB_USER:?Provide the isolated database user}"

WP_QA_DIR=$(mktemp -d "${TMPDIR:-/tmp}/spamtroll-wordpress-qa.XXXXXX")
trap 'rm -rf "$WP_QA_DIR"' EXIT
export SPAMTROLL_QA=1
wpqa() { wp --path="$WP_QA_DIR" "$@"; }

wp_version="${WP_VERSION:-7.1.5}"
wpqa core download --version="$wp_version"
wpqa config create --dbname="$WP_TEST_DB_NAME" --dbuser="$WP_TEST_DB_USER" \
    --dbpass="${WP_TEST_DB_PASSWORD:-}" --dbhost="$WP_TEST_DB_HOST"
wpqa config set WP_ENVIRONMENT_TYPE local
wpqa core install --url=http://spamtroll-qa.test --title='Spamtroll isolated QA' \
    --admin_user=qa --admin_password=local-test-only --admin_email=qa@example.test --skip-email
wpqa plugin install "$PWD/build/spamtroll.zip" --activate
wpqa eval-file "$PWD/dev/verify-lifecycle.php" single --use-include
# Plugin Check 2.2.0 requires WordPress 6.3+. The minimum-version fixture still
# exercises installation and the full plugin lifecycle on 6.0.
if php -r 'exit(version_compare($argv[1], "6.3", ">=") ? 0 : 1);' "$wp_version"; then
    wpqa plugin install plugin-check --version=2.2.0 --activate
    report=build/plugin-check.json
    # Loading cli.php before WordPress enables the official runtime checks.
    # Check against the assigned WordPress.org slug even in the direct-download folder.
    wpqa --require="$WP_QA_DIR/wp-content/plugins/plugin-check/cli.php" --no-color plugin check spamtroll \
        --slug=spamtroll-anti-spam --mode=new --format=strict-json --fields=file,line,column,type,code,message > "$report"
    if grep -qx 'Success: Checks complete. No errors found.' "$report"; then
        printf '[]\n' > "$report"
    fi
    php -r '
        $findings = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($findings) || !array_is_list($findings)) {
            fwrite(STDERR, "Plugin Check did not return a JSON list.\n");
            exit(1);
        }
        $counts = ["ERROR" => 0, "WARNING" => 0];
        foreach ($findings as $finding) {
            $type = $finding["type"] ?? "";
            if (!isset($counts[$type])) {
                fwrite(STDERR, "Plugin Check returned an unknown finding type.\n");
                exit(1);
            }
            $counts[$type]++;
            printf("%s %s:%d %s — %s\n", $type, $finding["file"], $finding["line"], $finding["code"], $finding["message"]);
        }
        printf("Plugin Check: %d errors, %d warnings.\n", $counts["ERROR"], $counts["WARNING"]);
        exit($counts["ERROR"] === 0 ? 0 : 1);
    ' "$report"
    wpqa plugin deactivate plugin-check
fi
wpqa core multisite-convert --title='Spamtroll network QA' --base=/
wpqa site create --slug=before --email=qa@example.test
wpqa plugin deactivate spamtroll
wpqa plugin activate spamtroll --network
wpqa site create --slug=after --email=qa@example.test
wpqa eval-file "$PWD/dev/verify-lifecycle.php" network --use-include
wpqa plugin deactivate spamtroll --network
wpqa eval-file "$PWD/dev/verify-lifecycle.php" deactivated --use-include
wpqa plugin uninstall spamtroll
wpqa eval-file "$PWD/dev/verify-lifecycle.php" uninstalled --use-include
