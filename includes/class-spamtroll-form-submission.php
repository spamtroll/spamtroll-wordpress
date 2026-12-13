<?php

declare(strict_types=1);

/**
 * One contact-form submission, normalized for scanning.
 *
 * Every form-builder adapter produces the same small field list — a type, a
 * human-readable name and the submitted value — and this class decides what
 * that means for the API. Keeping the mapping here means Contact Form 7,
 * WPForms and the adapters T-240 adds all send the same content, email and
 * name, and a change to the rules only has to be made once.
 *
 * @package Spamtroll
 *
 * @since   1.1.0
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The visible parts of a form submission, as the scanner needs them.
 *
 * Only visible text is concatenated into `content`. E-mail and name fields
 * travel in their own request fields, exactly as comment author data does.
 * Hidden, password, file, consent and payment fields are deliberately absent:
 * they carry no prose to score, and a file path or a payment token is data
 * that should not leave the site in a scan request.
 */
final class Spamtroll_Form_Submission
{
    /**
     * Visible prose fields; concatenated into the scan content.
     */
    public const TYPE_TEXT = 'text';
    public const TYPE_TEXTAREA = 'textarea';

    /**
     * Identity fields; sent in the request's own email/username slots.
     */
    public const TYPE_EMAIL = 'email';
    public const TYPE_NAME = 'name';

    public readonly string $content;

    public readonly string $email;

    public readonly string $name;

    /**
     * @param array<int|string, array<string, mixed>> $fields Normalized fields: type, name, value.
     */
    private function __construct(
        public readonly string $integration,
        public readonly array $fields,
        public readonly string $ip_address = '',
        public readonly ?int $form_id = null,
    ) {
        [ $this->content, $this->email, $this->name ] = self::map($fields);
    }

    /**
     * Build a submission from an adapter's normalized field list.
     *
     * Field entries look like `[ 'type' => 'text', 'name' => 'message',
     * 'value' => 'Hello' ]`. Anything that is not a recognized TYPE_*
     * constant is ignored, so an adapter can pass every field it knows about
     * without having to filter twice.
     *
     * @param array<int|string, array<string, mixed>> $fields Normalized fields.
     * @param string $ip_address Visitor IP, or an empty string when unknown.
     * @param int|null $form_id Builder-side form identifier, for the log.
     */
    public static function from_fields(
        string $integration,
        array $fields,
        string $ip_address = '',
        ?int $form_id = null,
    ): self {
        return new self($integration, $fields, $ip_address, $form_id);
    }

    /**
     * True when there is something worth sending to the API.
     *
     * The API rejects an empty `content` with a 422, and a form with only a
     * name, an email or a consent box has no prose to classify. Letting such
     * a submission through unscanned is both cheaper and more honest than
     * fabricating content from fields the visitor did not write.
     */
    public function is_scannable(): bool
    {
        return '' !== $this->content;
    }

    /**
     * Map a builder's field type and name onto a scanner field type.
     *
     * Builders disagree about names far more than about types. A `text` tag
     * called `your-name` is still a name, and a text field called `email` is
     * still an email address, so the conventional names are recognized here
     * once instead of in every adapter. Anything that is not visible prose
     * or an identity field returns null and is skipped by the caller.
     */
    public static function type_for_label(string $type, string $name): ?string
    {
        $type = strtolower($type);

        if ('email' === $type || self::looks_like_email($name)) {
            return self::TYPE_EMAIL;
        }

        if ('name' === $type || self::looks_like_name($name)) {
            return self::TYPE_NAME;
        }

        return match ($type) {
            'text' => self::TYPE_TEXT,
            'textarea' => self::TYPE_TEXTAREA,
            default => null,
        };
    }

    /**
     * Conventional name fields.
     *
     * The stock Contact Form 7 template's `your-name` is the common case;
     * sites often use `name`, `full-name` or a `*-name` variant. A text field
     * called `company-name` is treated as the name too, which is the least
     * surprising reading of the field.
     */
    public static function looks_like_name(string $name): bool
    {
        $name = strtolower(str_replace('_', '-', $name));

        if (in_array($name, [ 'name', 'your-name', 'full-name', 'fullname', 'first-name', 'last-name', 'sender-name', 'contact-name' ], true)) {
            return true;
        }

        return 1 === preg_match('/(^|-)name$/', $name);
    }

    /**
     * Conventional email fields, for forms that use a text field.
     */
    public static function looks_like_email(string $name): bool
    {
        $name = strtolower(str_replace('_', '-', $name));

        if (in_array($name, [ 'email', 'your-email', 'e-mail', 'your-e-mail', 'contact-email' ], true)) {
            return true;
        }

        return 1 === preg_match('/(^|-)e?mail$/', $name);
    }

    /**
     * Concatenate visible prose, and pick the first email and name.
     *
     * Order follows the builder's field order, so the text reads the way the
     * visitor wrote it. Blank values are skipped rather than becoming blank
     * paragraphs in the middle of the content.
     *
     * @param array<int|string, array<string, mixed>> $fields
     *
     * @return array{0: string, 1: string, 2: string} Content, email, name.
     */
    private static function map(array $fields): array
    {
        $content = [];
        $email = '';
        $name = '';

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $type = isset($field['type']) && is_string($field['type']) ? strtolower($field['type']) : '';
            $value = isset($field['value']) && is_scalar($field['value']) ? trim((string) $field['value']) : '';

            if ('' === $value) {
                continue;
            }

            switch ($type) {
                case self::TYPE_TEXT:
                case self::TYPE_TEXTAREA:
                    $content[] = $value;
                    break;

                case self::TYPE_EMAIL:
                    if ('' === $email) {
                        $email = $value;
                    }
                    break;

                case self::TYPE_NAME:
                    if ('' === $name) {
                        $name = $value;
                    }
                    break;
            }
        }

        return [ implode("\n\n", $content), $email, $name ];
    }
}
