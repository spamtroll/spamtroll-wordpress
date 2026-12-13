<?php

declare(strict_types=1);

/**
 * The shared contact-form scan path.
 *
 * Form-builder plugins differ in how they accept a submission and how they
 * refuse one; they do not differ in what a scan is. This class owns the part
 * that must stay identical for every adapter: skip an empty submission, reuse
 * the comment scanner's circuit breaker and verdict cache, write exactly one
 * log row, and never let a scan failure block the visitor.
 *
 * The adapters in `class-spamtroll-contact-form-7.php` and
 * `class-spamtroll-wpforms.php` only translate their builder's field list
 * into a {@see Spamtroll_Form_Submission} and translate a blocking verdict
 * back into that builder's own refusal mechanism.
 *
 * @package Spamtroll
 *
 * @since   1.1.0
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Coordinates the native form integrations.
 */
final class Spamtroll_Forms
{
    /**
     * `content_type` written to the scan log for every form submission.
     */
    public const CONTENT_TYPE = 'contact_form';

    /**
     * Values stored in the log's `integration` column.
     */
    public const INTEGRATION_CONTACT_FORM_7 = 'contact-form-7';
    public const INTEGRATION_WPFORMS = 'wpforms';

    /**
     * The API source name for a contact-form scan.
     *
     * The SDK pinned by this plugin (0.9.x) predates
     * `CheckSpamRequest::SOURCE_CONTACT_FORM`, but its request object passes
     * any source string through unchanged, so the backend receives the same
     * value the newer constant would produce. When the SDK constraint is
     * raised, this constant can become an alias of the SDK one without
     * changing the wire format.
     */
    public const SOURCE_CONTACT_FORM = 'contact_form';

    private Spamtroll_Scanner $scanner;

    /**
     * Verdicts already reached in this request, keyed by submission shape.
     *
     * A builder can fire more than one hook for the same submission, and a
     * second scan would both spend quota and write a second log row. The
     * cache in the scanner prevents a second HTTP call for identical content,
     * but it cannot prevent the second row, so the deduplication belongs
     * here.
     *
     * @var array<string, Spamtroll_Verdict>
     */
    private array $handled = [];

    public function __construct(?Spamtroll_Scanner $scanner = null)
    {
        $this->scanner = $scanner ?? new Spamtroll_Scanner();
    }

    /**
     * Register the adapters whose plugin is active and whose toggle is on.
     *
     * Nothing is registered when the plugin is disabled or when the builder
     * is absent, which is what keeps an installation that never opted in
     * indistinguishable from one that predates this feature.
     */
    public function init(): void
    {
        if (! Spamtroll_Settings::bool('enabled')) {
            return;
        }

        if (Spamtroll_Settings::bool('check_contact_form_7') && self::contact_form_7_active()) {
            (new Spamtroll_Contact_Form_7($this))->init();
        }

        if (Spamtroll_Settings::bool('check_wpforms') && self::wpforms_active()) {
            (new Spamtroll_Wpforms($this))->init();
        }
    }

    /**
     * Scan one normalized submission and log the result once.
     *
     * A submission without visible prose is allowed without an API call or a
     * log row: there is nothing to classify, and a row saying "safe" would
     * imply a scan that never happened.
     */
    public function scan(Spamtroll_Form_Submission $submission): Spamtroll_Verdict
    {
        if (! $submission->is_scannable()) {
            return Spamtroll_Verdict::allow(Spamtroll_Verdict::REASON_EMPTY_CONTENT);
        }

        $key = self::key($submission);
        if (isset($this->handled[ $key ])) {
            return $this->handled[ $key ];
        }

        $verdict = $this->scanner->scan_contact_form(
            $submission->content,
            $submission->ip_address,
            $submission->name,
            $submission->email,
        );

        $this->handled[ $key ] = $verdict;

        if (Spamtroll_Verdict::REASON_SCANNED === $verdict->reason) {
            $this->log($submission, $verdict);
        }

        return $verdict;
    }

    /**
     * Whether Contact Form 7 is loaded.
     */
    public static function contact_form_7_active(): bool
    {
        return defined('WPCF7_VERSION') || class_exists('WPCF7_Submission');
    }

    /**
     * Whether WPForms is loaded.
     *
     * The version constant and the namespaced main class are the markers the
     * plugin itself defines. Checking only the `wpforms()` helper would also
     * match a test double, and is unnecessary: no release of WPForms has ever
     * shipped without the constant.
     */
    public static function wpforms_active(): bool
    {
        return defined('WPFORMS_VERSION') || class_exists('WPForms\WPForms');
    }

    /**
     * Write the one row a contact-form scan is allowed to write.
     *
     * `action_taken` is the action the builder actually took, not the
     * verdict's abstract action: a `suspicious` verdict under the balanced
     * preset maps to `moderate`, but a contact form has no moderation queue,
     * so the message is allowed through and the log must say so. Only a
     * blocking verdict changes the outcome.
     */
    private function log(Spamtroll_Form_Submission $submission, Spamtroll_Verdict $verdict): void
    {
        $user_id = get_current_user_id();

        Spamtroll_Logger::log([
            'user_id' => 0 !== $user_id ? $user_id : null,
            'content_type' => self::CONTENT_TYPE,
            'content_id' => $submission->form_id,
            'integration' => $submission->integration,
            'submission_id' => $verdict->submission_id,
            'ip_address' => $submission->ip_address,
            'email' => $submission->email,
            'status' => $verdict->status,
            'spam_score' => $verdict->score,
            'raw_score' => $verdict->raw_score,
            'symbols' => $verdict->symbols,
            'threat_categories' => $verdict->categories,
            'action_taken' => $verdict->is_blocked() ? Spamtroll_Verdict::ACTION_BLOCK : Spamtroll_Verdict::ACTION_ALLOW,
            'content_preview' => $submission->content,
        ]);
    }

    /**
     * A stable identity for one in-request submission.
     *
     * Form id and integration separate two forms that happen to receive the
     * same text; content, email and name separate two submissions to one
     * form.
     */
    private static function key(Spamtroll_Form_Submission $submission): string
    {
        return md5(implode('|', [
            $submission->integration,
            (string) ($submission->form_id ?? ''),
            $submission->content,
            $submission->email,
            $submission->name,
        ]));
    }
}
