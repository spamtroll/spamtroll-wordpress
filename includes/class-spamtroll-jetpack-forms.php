<?php

declare(strict_types=1);

/**
 * Jetpack Forms adapter.
 *
 * Jetpack decides whether a contact-form submission is spam with the
 * `jetpack_contact_form_is_spam` filter. Returning true marks the feedback
 * post as `spam`, suppresses the notification e-mail by default and leaves
 * the message in Jetpack's own Feedback screen, where a moderator can mark it
 * not spam. That folder is a real moderation queue, so this adapter files a
 * `moderate` verdict there as well instead of delivering borderline content
 * unchecked.
 *
 * The filter runs before the feedback post is created; the post id arrives
 * later in `grunion_after_feedback_post_inserted`. The two hooks are tied
 * together by the submission id the API returned during the scan, so a later
 * moderator decision can be sent back through `/scan/feedback`.
 *
 * @package Spamtroll
 *
 * @since   1.1.0
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Turns a Jetpack Forms submission into a Spamtroll scan.
 */
final class Spamtroll_Jetpack_Forms
{
    private Spamtroll_Forms $forms;

    /**
     * Submission the API scored for the Jetpack request being processed.
     *
     * The filter knows the submission but not the feedback post; the
     * post-insert action knows the post but has never seen the response.
     * The window between them is one request.
     */
    private ?string $last_submission_id = null;

    public function __construct(Spamtroll_Forms $forms)
    {
        $this->forms = $forms;
    }

    /**
     * Hook into Jetpack Forms.
     */
    public function init(): void
    {
        add_filter('jetpack_contact_form_is_spam', [ $this, 'filter_spam' ], 10, 3);
        add_action('grunion_after_feedback_post_inserted', [ $this, 'attach_feedback_post' ], 10, 4);
        add_action('transition_post_status', [ $this, 'on_post_status_change' ], 10, 3);
    }

    /**
     * Mark a submission as spam when Spamtroll files it.
     *
     * Jetpack's filter is documented with two arguments in current releases
     * and three in older ones; the third is accepted but not needed. A
     * submission another protection already rejected is left alone.
     *
     * @param mixed $is_spam Whether Jetpack already considers the submission spam.
     * @param mixed $form The Akismet-style field values Jetpack prepared.
     * @param mixed $feedback Unused legacy argument.
     *
     * @return bool|WP_Error
     */
    public function filter_spam($is_spam, $form = [], $feedback = null)
    {
        unset($feedback);

        if (is_wp_error($is_spam)) {
            return $is_spam;
        }

        if (! empty($is_spam)) {
            return true;
        }

        try {
            $values = is_array($form) ? $form : [];
            $fields = $this->fields($values);

            if ([] === $fields) {
                return false;
            }

            $verdict = $this->forms->scan(
                Spamtroll_Form_Submission::from_fields(
                    Spamtroll_Forms::INTEGRATION_JETPACK,
                    $fields,
                    Spamtroll_Scanner::client_ip(),
                ),
                true,
            );

            $this->last_submission_id = $verdict->submission_id;

            if ($verdict->is_allowed()) {
                return false;
            }

            // Both `block` and `moderate` mean "file it in the Feedback spam
            // folder". Jetpack has no separate pending state, and filing a
            // borderline message for review is better than delivering it
            // unchecked now that a store exists.
            return true;
        } catch (\Throwable $e) {
            // The visitor's message must survive anything this plugin does.
            self::debug('Jetpack Forms scan failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Attach the feedback post id to the scan row.
     *
     * Fires for every inserted feedback post, including one Jetpack did not
     * mark as spam. Older releases may pass different arguments; only the
     * post id is needed.
     *
     * @param mixed $post_id The feedback post id.
     * @param mixed $visible_fields Unused.
     * @param mixed $is_spam Unused.
     * @param mixed $entry_values Unused.
     */
    public function attach_feedback_post($post_id, $visible_fields = [], $is_spam = false, $entry_values = []): void
    {
        unset($visible_fields, $is_spam, $entry_values);

        if (null === $this->last_submission_id || ! is_numeric($post_id) || (int) $post_id <= 0) {
            return;
        }

        try {
            Spamtroll_Logger::attach_form_entry(
                Spamtroll_Forms::INTEGRATION_JETPACK,
                (int) $post_id,
                $this->last_submission_id,
            );
        } catch (\Throwable $e) {
            self::debug('Jetpack feedback post attachment failed: ' . $e->getMessage());
        } finally {
            $this->last_submission_id = null;
        }
    }

    /**
     * Feed a Jetpack spam/not-spam decision back to the API.
     *
     * Jetpack creates a non-spam feedback post as `publish` and a spam one
     * as `spam`. The initial insert goes from `new` to either status and is
     * deliberately not treated as a moderator decision.
     *
     * @param string $new_status New post status.
     * @param string $old_status Previous post status.
     * @param mixed $post The feedback post.
     */
    public function on_post_status_change($new_status, $old_status, $post): void
    {
        try {
            if (! is_object($post) || ! isset($post->post_type) || 'feedback' !== $post->post_type) {
                return;
            }

            $new_status = (string) $new_status;
            $old_status = (string) $old_status;

            $label = match (true) {
                'spam' === $new_status && 'publish' === $old_status => Spamtroll_Feedback::LABEL_SPAM,
                'publish' === $new_status && 'spam' === $old_status => Spamtroll_Feedback::LABEL_HAM,
                default => null,
            };

            if (null === $label || ! isset($post->ID) || ! is_numeric($post->ID)) {
                return;
            }

            $submission_id = Spamtroll_Logger::submission_id_for_form(
                Spamtroll_Forms::INTEGRATION_JETPACK,
                (int) $post->ID,
            );

            if (null !== $submission_id) {
                Spamtroll_Feedback::queue($submission_id, $label);
            }
        } catch (\Throwable $e) {
            self::debug('Jetpack Forms feedback lookup failed: ' . $e->getMessage());
        }
    }

    /**
     * The visible values Jetpack prepared for its Akismet-style filter.
     *
     * Jetpack already excluded choice and file fields. Its `comment_content`
     * is only the first textarea, so the subject and the remaining text-like
     * fields are appended here. Values that duplicate the author, the email
     * or the textarea are skipped, and fields that carry consent or a hidden
     * token are never treated as prose.
     *
     * @param array<string, mixed> $values Akismet values from Jetpack.
     *
     * @return list<array{type: string, name: string, value: string}>
     */
    private function fields(array $values): array
    {
        $fields = [];
        $name = self::string_value($values, 'comment_author');
        $email = self::string_value($values, 'comment_author_email');
        $content = self::string_value($values, 'comment_content');
        $subject = self::string_value($values, 'contact_form_subject');

        if ('' !== $name) {
            $fields[] = [ 'type' => Spamtroll_Form_Submission::TYPE_NAME, 'name' => 'comment_author', 'value' => $name ];
        }

        if ('' !== $email) {
            $fields[] = [ 'type' => Spamtroll_Form_Submission::TYPE_EMAIL, 'name' => 'comment_author_email', 'value' => $email ];
        }

        if ('' !== $content) {
            $fields[] = [ 'type' => Spamtroll_Form_Submission::TYPE_TEXTAREA, 'name' => 'comment_content', 'value' => $content ];
        }

        if ('' !== $subject && $subject !== $content) {
            $fields[] = [ 'type' => Spamtroll_Form_Submission::TYPE_TEXT, 'name' => 'contact_form_subject', 'value' => $subject ];
        }

        foreach ($values as $key => $value) {
            if (! is_string($key) || ! str_starts_with($key, 'contact_form_field_')) {
                continue;
            }

            if (! is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);
            if ('' === $value || in_array($value, [ $name, $email, $content, $subject ], true)) {
                continue;
            }

            $label = substr($key, strlen('contact_form_field_'));
            if (1 === preg_match('/consent|password|hidden|file|payment|recaptcha|duration/i', $label)) {
                continue;
            }

            $semantic = Spamtroll_Form_Submission::type_for_label('text', $label);
            $fields[] = [
                'type' => $semantic ?? Spamtroll_Form_Submission::TYPE_TEXT,
                'name' => $label,
                'value' => $value,
            ];
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function string_value(array $values, string $key): string
    {
        return isset($values[ $key ]) && is_scalar($values[ $key ])
            ? trim((string) $values[ $key ])
            : '';
    }

    private static function debug(string $message): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('Spamtroll: ' . $message);
        }
    }
}
