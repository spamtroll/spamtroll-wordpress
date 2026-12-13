<?php

declare(strict_types=1);

/**
 * Gravity Forms adapter.
 *
 * Gravity Forms asks each spam check through `gform_entry_is_spam`, then
 * saves the entry anyway. Returning true marks it with the entry status
 * `spam` and skips notifications and add-on feeds, so the message is filed in
 * Gravity Forms' own spam view instead of being lost. A moderator can change
 * the status back to `active`.
 *
 * From Gravity Forms 2.7 the filter should also name itself with
 * `GFCommon::set_spam_filter()`, which records the check and the reason in
 * the entry. Older releases do not have that method; the adapter still
 * returns the boolean verdict there.
 *
 * `gform_update_status` reports a moderator's spam/not-spam change. The entry
 * id from `gform_after_submission` is attached to the scan row first, so the
 * correction can be sent back to the API exactly once.
 *
 * @package Spamtroll
 *
 * @since   1.1.0
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Turns a Gravity Forms submission into a Spamtroll scan.
 */
final class Spamtroll_Gravity_Forms
{
    private Spamtroll_Forms $forms;

    /**
     * Submission the API scored for the entry being processed.
     */
    private ?string $last_submission_id = null;

    /**
     * Form id that belonged to {@see $last_submission_id}.
     */
    private ?int $last_form_id = null;

    public function __construct(Spamtroll_Forms $forms)
    {
        $this->forms = $forms;
    }

    /**
     * Hook into Gravity Forms.
     */
    public function init(): void
    {
        add_filter('gform_entry_is_spam', [ $this, 'filter_is_spam' ], 10, 3);
        add_action('gform_after_submission', [ $this, 'attach_entry' ], 10, 2);
        add_action('gform_update_status', [ $this, 'on_status_change' ], 10, 3);
    }

    /**
     * Mark an entry as spam when Spamtroll files it.
     *
     * A submission another check already rejected is left alone: re-scanning
     * it would spend a request on a decision that cannot change.
     *
     * @param mixed $is_spam Whether Gravity Forms already considers the entry spam.
     * @param mixed $form The form object, as an array.
     * @param mixed $entry The entry being evaluated, as an array.
     *
     * @return bool
     */
    public function filter_is_spam($is_spam, $form, $entry): bool
    {
        if (! empty($is_spam)) {
            return true;
        }

        if (! is_array($form) || ! is_array($entry)) {
            return false;
        }

        try {
            $fields = $this->fields($form, $entry);

            if ([] === $fields) {
                return false;
            }

            $form_id = isset($form['id']) && is_numeric($form['id']) ? (int) $form['id'] : 0;

            $verdict = $this->forms->scan(
                Spamtroll_Form_Submission::from_fields(
                    Spamtroll_Forms::INTEGRATION_GRAVITY_FORMS,
                    $fields,
                    Spamtroll_Scanner::client_ip(),
                    $form_id > 0 ? $form_id : null,
                ),
                true,
            );

            $this->last_submission_id = $verdict->submission_id;
            $this->last_form_id = $form_id > 0 ? $form_id : null;

            if ($verdict->is_allowed()) {
                return false;
            }

            // Gravity Forms has a spam status, so both `block` and
            // `moderate` are filed there and a moderator can restore the
            // entry if this was a false positive.
            $this->note_spam_filter($form_id, $verdict);

            return true;
        } catch (\Throwable $e) {
            // The visitor's message must survive anything this plugin does.
            self::debug('Gravity Forms scan failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Attach the saved entry id to the scan row.
     *
     * @param mixed $entry The saved entry, as an array.
     * @param mixed $form The form object, as an array.
     */
    public function attach_entry($entry, $form): void
    {
        if (null === $this->last_submission_id || ! is_array($entry)) {
            return;
        }

        $entry_id = isset($entry['id']) && is_numeric($entry['id']) ? (int) $entry['id'] : 0;
        $form_id = is_array($form) && isset($form['id']) && is_numeric($form['id']) ? (int) $form['id'] : 0;

        if ($entry_id <= 0 || (null !== $this->last_form_id && $form_id !== $this->last_form_id)) {
            return;
        }

        try {
            Spamtroll_Logger::attach_form_entry(
                Spamtroll_Forms::INTEGRATION_GRAVITY_FORMS,
                $entry_id,
                $this->last_submission_id,
            );
        } catch (\Throwable $e) {
            self::debug('Gravity Forms entry attachment failed: ' . $e->getMessage());
        } finally {
            $this->last_submission_id = null;
            $this->last_form_id = null;
        }
    }

    /**
     * Feed a Gravity Forms spam/not-spam decision back to the API.
     *
     * @param mixed $entry_id Entry id.
     * @param mixed $new_status New entry status.
     * @param mixed $old_status Previous entry status.
     */
    public function on_status_change($entry_id, $new_status, $old_status): void
    {
        try {
            if (! is_numeric($entry_id) || (int) $entry_id <= 0) {
                return;
            }

            if (! is_scalar($new_status) || ! is_scalar($old_status)) {
                return;
            }

            $new_status = (string) $new_status;
            $old_status = (string) $old_status;

            $label = match (true) {
                'spam' === $new_status && 'active' === $old_status => Spamtroll_Feedback::LABEL_SPAM,
                'active' === $new_status && 'spam' === $old_status => Spamtroll_Feedback::LABEL_HAM,
                default => null,
            };

            if (null === $label) {
                return;
            }

            $submission_id = Spamtroll_Logger::submission_id_for_form(
                Spamtroll_Forms::INTEGRATION_GRAVITY_FORMS,
                (int) $entry_id,
            );

            if (null !== $submission_id) {
                Spamtroll_Feedback::queue($submission_id, $label);
            }
        } catch (\Throwable $e) {
            self::debug('Gravity Forms feedback lookup failed: ' . $e->getMessage());
        }
    }

    /**
     * The visible text, textarea, email and name values of an entry.
     *
     * Gravity Forms stores a Name field in its sub-input keys (`1.3`,
     * `1.6`, …), so those are joined back into one value. Hidden, password,
     * file, consent, payment, choice, address, phone, website, date and
     * number fields carry no prose to classify and are skipped.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $entry
     *
     * @return list<array{type: string, name: string, value: string}>
     */
    private function fields(array $form, array $entry): array
    {
        $form_fields = isset($form['fields']) && is_array($form['fields']) ? $form['fields'] : [];
        $fields = [];

        foreach ($form_fields as $field) {
            if (! is_object($field)) {
                continue;
            }

            $type = isset($field->type) && is_string($field->type) ? strtolower($field->type) : '';
            $id = isset($field->id) && is_numeric($field->id) ? (int) $field->id : 0;

            if ('' === $type || 0 === $id) {
                continue;
            }

            $semantic = match ($type) {
                'text' => Spamtroll_Form_Submission::TYPE_TEXT,
                'textarea' => Spamtroll_Form_Submission::TYPE_TEXTAREA,
                'email' => Spamtroll_Form_Submission::TYPE_EMAIL,
                'name' => Spamtroll_Form_Submission::TYPE_NAME,
                default => null,
            };

            if (null === $semantic) {
                continue;
            }

            $value = self::entry_value($entry, $id);
            if ('' === $value) {
                continue;
            }

            $label = isset($field->label) && is_scalar($field->label) && '' !== trim((string) $field->label)
                ? trim((string) $field->label)
                : (string) $id;

            $fields[] = [
                'type' => $semantic,
                'name' => $label,
                'value' => $value,
            ];
        }

        return $fields;
    }

    /**
     * One entry value as text, joining a Name field's sub-inputs.
     *
     * @param array<string, mixed> $entry
     */
    private static function entry_value(array $entry, int $field_id): string
    {
        $value = $entry[ (string) $field_id ] ?? null;
        $text = self::flatten($value);

        if ('' !== $text) {
            return $text;
        }

        $parts = [];
        foreach ($entry as $key => $item) {
            $key = (string) $key;
            if (! str_starts_with($key, $field_id . '.')) {
                continue;
            }

            $item = self::flatten($item);
            if ('' !== $item) {
                $parts[] = $item;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @param mixed $value
     */
    private static function flatten($value): string
    {
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        if (! is_array($value)) {
            return '';
        }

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

    /**
     * Name the check in Gravity Forms' own entry notes, when the release has
     * the API for it.
     */
    private function note_spam_filter(int $form_id, Spamtroll_Verdict $verdict): void
    {
        if ($form_id <= 0) {
            return;
        }

        $callback = [ 'GFCommon', 'set_spam_filter' ];
        if (! is_callable($callback)) {
            return;
        }

        $reason = sprintf(
            /* translators: %1$s: backend verdict, e.g. "blocked"; %2$s: raw spam score */
            __('Spamtroll classified this entry as %1$s (score %2$s).', 'spamtroll'),
            $verdict->status,
            (string) round($verdict->raw_score, 2),
        );

        call_user_func($callback, (string) $form_id, 'Spamtroll', $reason);
    }

    private static function debug(string $message): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('Spamtroll: ' . $message);
        }
    }
}
