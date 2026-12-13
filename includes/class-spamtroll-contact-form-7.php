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
 * Flamingo is the one form store this adapter can use. Without it, a contact
 * form has no moderation queue, so only a `block` verdict is enforced and a
 * `moderate` verdict is delivered. With it, a `moderate` verdict is filed in
 * Flamingo's spam folder as well: a human can review the message there, which
 * is a better outcome than delivering borderline content unchecked. The
 * Flamingo entry id is attached to the scan row, so marking it "not spam"
 * (or back to spam) in Flamingo can feed the correction back to the API.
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
    /**
     * Flamingo stores inbound messages with this post status.
     */
    private const FLAMINGO_SPAM_STATUS = 'flamingo-spam';

    private Spamtroll_Forms $forms;

    /**
     * Set when Flamingo is active, so the adapter can use its spam folder.
     *
     * Explicit rather than inferred on every call: the value decides whether
     * a `moderate` verdict is filed or delivered, and flipping it between
     * two hooks for the same submission would produce an inconsistent log.
     */
    private bool $flamingo_active;

    /**
     * Submission the API scored for the CF7 request being processed.
     *
     * `wpcf7_spam` runs before Flamingo saves the entry, so the entry id is
     * attached by `wpcf7_after_flamingo` afterwards. The window is one
     * request.
     */
    private ?string $last_submission_id = null;

    public function __construct(Spamtroll_Forms $forms, ?bool $flamingo_active = null)
    {
        $this->forms = $forms;
        $this->flamingo_active = $flamingo_active ?? Spamtroll_Forms::flamingo_active();
    }

    /**
     * Hook into Contact Form 7 and, when present, Flamingo.
     */
    public function init(): void
    {
        add_filter('wpcf7_spam', [ $this, 'filter_spam' ], 10, 2);

        if ($this->flamingo_active) {
            add_action('wpcf7_after_flamingo', [ $this, 'attach_flamingo_entry' ], 10, 1);
            add_action('transition_post_status', [ $this, 'on_flamingo_status_change' ], 10, 3);
        }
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

            $verdict = $this->forms->scan(
                Spamtroll_Form_Submission::from_fields(
                    Spamtroll_Forms::INTEGRATION_CONTACT_FORM_7,
                    $fields,
                    Spamtroll_Scanner::client_ip(),
                    $this->form_id($submission),
                ),
                $this->flamingo_active,
            );

            $this->last_submission_id = $verdict->submission_id;

            if ($verdict->is_allowed()) {
                // Safe content, and any verdict the configured preset maps
                // to allow, is delivered normally.
                return false;
            }

            if ($verdict->is_moderated() && ! $this->flamingo_active) {
                // CF7 has no pending queue. Without Flamingo there is
                // nowhere to hold a borderline message, so it is delivered.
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

            $semantic = Spamtroll_Form_Submission::type_for_label($type, $name);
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
     * Attach the Flamingo inbound message to the scan row.
     *
     * CF7 fires `wpcf7_after_flamingo` after Flamingo has saved the message,
     * including a spam message. The inbound id is what a moderator later
     * changes status on, so it is the identifier the feedback lookup needs.
     *
     * @param array<string, mixed> $result Flamingo submission result.
     */
    public function attach_flamingo_entry($result): void
    {
        if (null === $this->last_submission_id || ! is_array($result)) {
            return;
        }

        $inbound_id = isset($result['flamingo_inbound_id']) && is_numeric($result['flamingo_inbound_id'])
            ? (int) $result['flamingo_inbound_id']
            : 0;

        if ($inbound_id <= 0) {
            return;
        }

        try {
            Spamtroll_Logger::attach_form_entry(
                Spamtroll_Forms::INTEGRATION_CONTACT_FORM_7,
                $inbound_id,
                $this->last_submission_id,
            );
        } catch (\Throwable $e) {
            self::debug('Flamingo entry attachment failed: ' . $e->getMessage());
        } finally {
            $this->last_submission_id = null;
        }
    }

    /**
     * Feed a Flamingo spam/not-spam decision back to the API.
     *
     * Flamingo's own `unspam()` and `spam()` both save the post, so a real
     * status change is the moderator's judgement. The initial insert goes
     * from `new` to a status and is deliberately not treated as one.
     *
     * @param string $new_status New post status.
     * @param string $old_status Previous post status.
     * @param mixed $post The inbound message post.
     */
    public function on_flamingo_status_change($new_status, $old_status, $post): void
    {
        try {
            if (! is_object($post) || ! isset($post->post_type) || 'flamingo_inbound' !== $post->post_type) {
                return;
            }

            $new_status = (string) $new_status;
            $old_status = (string) $old_status;

            $label = match (true) {
                self::FLAMINGO_SPAM_STATUS === $new_status && 'publish' === $old_status => Spamtroll_Feedback::LABEL_SPAM,
                'publish' === $new_status && self::FLAMINGO_SPAM_STATUS === $old_status => Spamtroll_Feedback::LABEL_HAM,
                default => null,
            };

            if (null === $label || ! isset($post->ID) || ! is_numeric($post->ID)) {
                return;
            }

            $submission_id = Spamtroll_Logger::submission_id_for_form(
                Spamtroll_Forms::INTEGRATION_CONTACT_FORM_7,
                (int) $post->ID,
            );

            if (null !== $submission_id) {
                Spamtroll_Feedback::queue($submission_id, $label);
            }
        } catch (\Throwable $e) {
            // Moderating a message must never fail because feedback could
            // not be prepared. The status change itself is already saved.
            self::debug('Flamingo feedback lookup failed: ' . $e->getMessage());
        }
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
