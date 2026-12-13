<?php

declare(strict_types=1);

/**
 * Contact Form 7 adapter.
 *
 * Contact Form 7 decides whether a submission is spam in
 * `WPCF7_Submission::spam()`, which ends with the `wpcf7_spam` filter. Returning
 * true there marks the submission as spam before any mail is sent; CF7 then
 * shows its own "There was an error trying to send your message" response and
 * stores the submission in Flamingo's spam folder when Flamingo is active.
 *
 * `WPCF7_Submission::add_spam_log()` is the documented place to record why.
 * It is the same mechanism CF7's own checks use, so the reason appears next to
 * the submission instead of only in this plugin's log.
 *
 * @package Spamtroll
 *
 * @since   1.1.0
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Turns a Contact Form 7 submission into a Spamtroll scan.
 */
final class Spamtroll_Contact_Form_7
{
    private Spamtroll_Forms $forms;

    public function __construct(Spamtroll_Forms $forms)
    {
        $this->forms = $forms;
    }

    /**
     * Hook into Contact Form 7.
     */
    public function init(): void
    {
        add_filter('wpcf7_spam', [ $this, 'filter_spam' ], 10, 2);
    }

    /**
     * Mark a submission as spam when Spamtroll blocks it.
     *
     * CF7 calls this filter once per submission. A submission another
     * protection has already rejected is left alone: re-scanning it would
     * spend a request to reinforce a decision that has already been made, and
     * an allow here could not undo it anyway.
     *
     * Older CF7 releases pass only `$spam`; the singleton lookup keeps those
     * versions working instead of raising an ArgumentCountError on every
     * submission. The documented minimum is the first release that passes
     * the submission as the second argument.
     *
     * @param bool $spam Whether CF7 already considers the submission spam.
     * @param object|null $submission The `WPCF7_Submission` being processed.
     */
    public function filter_spam($spam, $submission = null): bool
    {
        $spam = (bool) $spam;

        if (! is_object($submission)) {
            $submission = self::current_submission();
        }

        if ($spam || ! is_object($submission)) {
            return $spam;
        }

        try {
            $fields = $this->fields($submission);

            if ([] === $fields) {
                return false;
            }

            $verdict = $this->forms->scan(Spamtroll_Form_Submission::from_fields(
                Spamtroll_Forms::INTEGRATION_CONTACT_FORM_7,
                $fields,
                Spamtroll_Scanner::client_ip(),
                $this->form_id($submission),
            ));

            if (! $verdict->is_blocked()) {
                // Safe and "suspicious under the balanced preset" both mean
                // the message is sent. CF7 has no pending queue, so there is
                // nothing to hold and no reason to touch the submission.
                return false;
            }

            $this->add_spam_log($submission, $verdict);

            return true;
        } catch (\Throwable $e) {
            // A form builder is not allowed to lose a visitor's message
            // because this plugin raised. CF7's own verdict stands.
            self::debug('Contact Form 7 scan failed: ' . $e->getMessage());
            return $spam;
        }
    }

    /**
     * The visible fields of a submitted form, in form order.
     *
     * CF7 has no dedicated "name" tag type; the default template uses
     * `[text* your-name]` and `[email* your-email]`. The email tag is
     * identified by its type, and the conventional name tags by their
     * basename. Everything else that is not text or textarea — hidden,
     * password, file, acceptance, quiz, payment and so on — is skipped.
     *
     * @param object $submission The `WPCF7_Submission`.
     *
     * @return list<array{type: string, name: string, value: string}>
     */
    private function fields(object $submission): array
    {
        if (! method_exists($submission, 'get_posted_data') || ! method_exists($submission, 'get_contact_form')) {
            return [];
        }

        $posted = $submission->get_posted_data();
        $contact_form = $submission->get_contact_form();

        if (! is_array($posted) || ! is_object($contact_form) || ! method_exists($contact_form, 'scan_form_tags')) {
            return [];
        }

        $tags = $contact_form->scan_form_tags();
        if (! is_array($tags)) {
            return [];
        }

        $fields = [];

        foreach ($tags as $tag) {
            if (! is_object($tag)) {
                continue;
            }

            /** @var \WPCF7_FormTag $tag */
            $type = isset($tag->basetype) && is_string($tag->basetype) && '' !== $tag->basetype
                ? strtolower($tag->basetype)
                : (isset($tag->type) && is_string($tag->type) ? strtolower(rtrim($tag->type, '*')) : '');

            $name = isset($tag->name) && is_string($tag->name) ? $tag->name : '';
            if ('' === $type || '' === $name) {
                continue;
            }

            $value = self::posted_value($posted, $name);
            if ('' === $value) {
                continue;
            }

            $semantic = self::semantic_type($type, $name);
            if (null === $semantic) {
                continue;
            }

            $fields[] = [
                'type' => $semantic,
                'name' => $name,
                'value' => $value,
            ];
        }

        return $fields;
    }

    /**
     * Map a CF7 tag type and name onto the scanner's semantic field types.
     */
    private static function semantic_type(string $type, string $name): ?string
    {
        if ('email' === $type || self::looks_like_email($name)) {
            return Spamtroll_Form_Submission::TYPE_EMAIL;
        }

        if ('name' === $type || self::looks_like_name($name)) {
            return Spamtroll_Form_Submission::TYPE_NAME;
        }

        return match ($type) {
            'text' => Spamtroll_Form_Submission::TYPE_TEXT,
            'textarea' => Spamtroll_Form_Submission::TYPE_TEXTAREA,
            default => null,
        };
    }

    /**
     * Conventional CF7 name fields.
     *
     * The stock template's `your-name` is the common case; sites often use
     * `name`, `full-name` or a `*-name` variant. A text field called
     * `company-name` is treated as the name too, which is the least
     * surprising reading of the field.
     */
    private static function looks_like_name(string $name): bool
    {
        $name = strtolower(str_replace('_', '-', $name));

        if (in_array($name, [ 'name', 'your-name', 'full-name', 'fullname', 'first-name', 'last-name', 'sender-name', 'contact-name' ], true)) {
            return true;
        }

        return 1 === preg_match('/(^|-)name$/', $name);
    }

    /**
     * Conventional CF7 email fields, for forms that use a text tag.
     */
    private static function looks_like_email(string $name): bool
    {
        $name = strtolower(str_replace('_', '-', $name));

        if (in_array($name, [ 'email', 'your-email', 'e-mail', 'your-e-mail', 'contact-email' ], true)) {
            return true;
        }

        return 1 === preg_match('/(^|-)e?mail$/', $name);
    }

    /**
     * One posted value as text.
     *
     * Text and textarea tags are scalar, but a site can reuse a tag name for
     * a multi-value field. Joining those values is better than dropping the
     * field, and the API receives one content string either way.
     *
     * @param array<string, mixed> $posted
     */
    private static function posted_value(array $posted, string $name): string
    {
        if (! array_key_exists($name, $posted)) {
            return '';
        }

        $value = $posted[ $name ];

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $item = trim((string) $item);
                    if ('' !== $item) {
                        $parts[] = $item;
                    }
                }
            }
            return implode(' ', $parts);
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * The submission CF7 is currently processing, for releases that do not
     * pass it to `wpcf7_spam`.
     */
    private static function current_submission(): ?object
    {
        if (! class_exists('WPCF7_Submission') || ! method_exists('WPCF7_Submission', 'get_instance')) {
            return null;
        }

        $submission = \WPCF7_Submission::get_instance();

        return is_object($submission) ? $submission : null;
    }

    /**
     * The contact form's post ID, for the log's content_id column.
     *
     * @param object $submission The `WPCF7_Submission`.
     */
    private function form_id(object $submission): ?int
    {
        if (! method_exists($submission, 'get_contact_form')) {
            return null;
        }

        $contact_form = $submission->get_contact_form();
        if (! is_object($contact_form) || ! method_exists($contact_form, 'id')) {
            return null;
        }

        $id = $contact_form->id();

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Record Spamtroll's reason in CF7's own spam log.
     *
     * The method exists in every CF7 version this integration supports; the
     * guard keeps an unusual build or a test double from turning a spam
     * verdict into an exception after the scan has already been logged.
     *
     * @param object $submission The `WPCF7_Submission`.
     */
    private function add_spam_log(object $submission, Spamtroll_Verdict $verdict): void
    {
        if (! method_exists($submission, 'add_spam_log')) {
            return;
        }

        $reason = sprintf(
            /* translators: %1$s: backend verdict, e.g. "blocked"; %2$s: raw spam score */
            __('Spamtroll blocked this submission (verdict: %1$s, score: %2$s).', 'spamtroll'),
            $verdict->status,
            (string) round($verdict->raw_score, 2),
        );

        $submission->add_spam_log([
            'agent' => 'spamtroll',
            'reason' => $reason,
        ]);
    }

    private static function debug(string $message): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('Spamtroll: ' . $message);
        }
    }
}
