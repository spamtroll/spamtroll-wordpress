<?php

declare(strict_types=1);

/**
 * WPForms adapter.
 *
 * WPForms validates and formats every field, then fires `wpforms_process`
 * with the formatted fields, the raw entry and the form settings. At that
 * point its own error array is still open: adding a `header` error makes
 * `WPForms_Process::process()` return before the entry is saved and before
 * any notification e-mail is sent, and the front end renders that error
 * instead of a confirmation. That is WPForms' documented custom-validation
 * route, not a synthetic success.
 *
 * WPForms Lite has no persistent entry store, so there is no spam folder to
 * file a blocked message into: the submission is simply rejected with the
 * error. WPForms Pro with "store spam entries" enabled also takes the error
 * path here, because this adapter refuses before the entry reaches the store.
 * The README says so, rather than implying a spam folder that does not exist.
 *
 * @package Spamtroll
 *
 * @since   1.1.0
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Turns a WPForms submission into a Spamtroll scan.
 */
final class Spamtroll_Wpforms
{
    private Spamtroll_Forms $forms;

    public function __construct(Spamtroll_Forms $forms)
    {
        $this->forms = $forms;
    }

    /**
     * Hook into WPForms.
     */
    public function init(): void
    {
        add_action('wpforms_process', [ $this, 'process' ], 10, 3);
    }

    /**
     * Scan the formatted entry and reject it when Spamtroll blocks it.
     *
     * @param array<int|string, array<string, mixed>> $fields Formatted fields.
     * @param array<string, mixed> $entry Raw entry; unused, the formatted fields are safer.
     * @param array<string, mixed> $form_data Form settings.
     */
    public function process(array $fields, array $entry, array $form_data): void
    {
        unset($entry);

        try {
            $form_id = isset($form_data['id']) && is_numeric($form_data['id']) ? (int) $form_data['id'] : 0;
            $process = self::process_object();

            // WPForms' own anti-spam checks run before this hook and may
            // already have rejected the submission. Scanning it again would
            // spend a request to reach a decision that cannot change, and a
            // second error would only obscure the first.
            if (null !== $process && property_exists($process, 'errors')) {
                /** @var \WPForms_Process $process */
                if (is_array($process->errors) && ! empty($process->errors[ $form_id ])) {
                    return;
                }
            }

            $normalized = $this->fields($fields);
            if ([] === $normalized) {
                return;
            }

            $verdict = $this->forms->scan(Spamtroll_Form_Submission::from_fields(
                Spamtroll_Forms::INTEGRATION_WPFORMS,
                $normalized,
                Spamtroll_Scanner::client_ip(),
                $form_id > 0 ? $form_id : null,
            ));

            if (! $verdict->is_blocked()) {
                // Safe, and "suspicious under the balanced preset", are both
                // sent normally. A contact form has no pending queue to hold.
                return;
            }

            $this->reject($form_id, $process);
        } catch (\Throwable $e) {
            // The visitor's message must survive anything this plugin does.
            self::debug('WPForms scan failed: ' . $e->getMessage());
        }
    }

    /**
     * The normalized fields WPForms handed to `wpforms_process`.
     *
     * `value` is already formatted and sanitized by WPForms by this point.
     * Only text, textarea, email and name fields are used; hidden, password,
     * file-upload, consent, payment, select and similar fields are skipped
     * because they carry no prose to classify.
     *
     * @param array<int|string, array<string, mixed>> $fields
     *
     * @return list<array{type: string, name: string, value: string}>
     */
    private function fields(array $fields): array
    {
        $normalized = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $type = isset($field['type']) && is_string($field['type']) ? strtolower($field['type']) : '';
            $name = isset($field['name']) && is_scalar($field['name']) ? (string) $field['name'] : '';
            $value = self::field_value($field);

            if ('' === $type || '' === $value) {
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

            $normalized[] = [
                'type' => $semantic,
                'name' => $name,
                'value' => $value,
            ];
        }

        return $normalized;
    }

    /**
     * A formatted field value as text.
     *
     * WPForms stores a Name field as a joined string in `value`, but older
     * versions and some addons leave the first/middle/last parts in place.
     * Accepting both keeps a name out of the message body in either case.
     *
     * @param array<string, mixed> $field
     */
    private static function field_value(array $field): string
    {
        $value = $field['value'] ?? '';

        if (is_array($value)) {
            $parts = [];
            foreach ([ 'first', 'middle', 'last' ] as $part) {
                if (isset($value[ $part ]) && is_scalar($value[ $part ])) {
                    $text = trim((string) $value[ $part ]);
                    if ('' !== $text) {
                        $parts[] = $text;
                    }
                }
            }

            if ([] !== $parts) {
                return implode(' ', $parts);
            }

            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $text = trim((string) $item);
                    if ('' !== $text) {
                        $parts[] = $text;
                    }
                }
            }

            return implode(' ', $parts);
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    /**
     * The live `WPForms_Process` object, if WPForms exposes one.
     *
     * `obj()` is the current accessor; the property fallback covers older
     * versions whose `WPForms` object still used the magic getter. Both are
     * checked because this adapter runs on whatever version the site has.
     */
    private static function process_object(): ?object
    {
        if (! function_exists('wpforms')) {
            return null;
        }

        $wpforms = wpforms();
        if (! is_object($wpforms)) {
            return null;
        }

        if (method_exists($wpforms, 'obj')) {
            $process = $wpforms->obj('process');
            if (is_object($process)) {
                return $process;
            }
        }

        if (isset($wpforms->process) && is_object($wpforms->process)) {
            return $wpforms->process;
        }

        return null;
    }

    /**
     * Add WPForms' own header error so the submission is not saved or mailed.
     *
     * If the process object is somehow unavailable, the scan is still logged
     * and the submission is allowed: a fail-open path is the only acceptable
     * answer when the refusal mechanism itself is missing.
     */
    private function reject(int $form_id, ?object $process): void
    {
        if (null === $process || ! property_exists($process, 'errors')) {
            self::debug('WPForms process object is missing; blocked verdict not enforced');
            return;
        }

        /** @var \WPForms_Process $process */
        if (! is_array($process->errors)) {
            $process->errors = [];
        }

        // The visitor does not need the backend's internal word for it; the
        // log row and the administrator can see the verdict.
        $process->errors[ $form_id ]['header'] = __(
            'Your message was flagged as spam and was not sent. If you believe this is a mistake, please contact the site administrator.',
            'spamtroll',
        );
    }

    private static function debug(string $message): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('Spamtroll: ' . $message);
        }
    }
}
