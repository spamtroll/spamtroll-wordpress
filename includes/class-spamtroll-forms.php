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
 * The adapter files only translate their builder's field list into a
 * {@see Spamtroll_Form_Submission} and translate a blocking verdict back into
 * that builder's own refusal mechanism. A builder without an adapter can call
 * `spamtroll_check_submission()` and follow the same path.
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
    public const INTEGRATION_JETPACK = 'jetpack-forms';
    public const INTEGRATION_GRAVITY_FORMS = 'gravity-forms';
    public const INTEGRATION_CUSTOM = 'custom';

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
     * The coordinator the public helper uses.
     *
     * One instance per request keeps the in-request deduplication working
     * for third-party forms, which call `spamtroll_check_submission()`
     * directly instead of going through an adapter object.
     */
    private static ?self $instance = null;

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
        self::$instance = $this;
    }

    /**
     * The coordinator for the current request.
     *
     * A custom form integration calls the public helper rather than owning a
     * coordinator, so it needs a shared instance to reuse the scanner and
     * the in-request deduplication. The most recently constructed instance
     * wins, which is the one the plugin bootstrapped.
     */
    public static function instance(): self
    {
        return self::$instance ??= new self();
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

        if (Spamtroll_Settings::bool('check_jetpack') && self::jetpack_active()) {
            (new Spamtroll_Jetpack_Forms($this))->init();
        }

        if (Spamtroll_Settings::bool('check_gravity_forms') && self::gravity_forms_active()) {
            (new Spamtroll_Gravity_Forms($this))->init();
        }
    }

    /**
     * Scan one normalized submission and log the result once.
     *
     * A submission without visible prose is allowed without an API call or a
     * log row: there is nothing to classify, and a row saying "safe" would
     * imply a scan that never happened.
     *
     * `$has_spam_store` is true for builders that can file a borderline
     * message where a moderator will see it (Flamingo, Jetpack Forms, Gravity
     * Forms). Such a builder treats `moderate` as a spam-file action, and the
     * log records the action that actually happened. A builder without a
     * store can only deliver or refuse, so `moderate` is an allow there.
     */
    public function scan(Spamtroll_Form_Submission $submission, bool $has_spam_store = false): Spamtroll_Verdict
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
            $this->log($submission, $verdict, $has_spam_store);
        }

        return $verdict;
    }

    /**
     * Scan a submission from a form plugin without a native adapter.
     *
     * This is the implementation behind `spamtroll_check_submission()`. It
     * accepts the same normalized field list every adapter produces and
     * applies the same fail-open, breaker, cache and logging rules as the
     * native integrations.
     *
     * @param array<int|string, array<string, mixed>> $fields Normalized fields.
     * @param array<string, mixed> $context Integration name, form id, IP and spam-store flag.
     */
    public function check_external(array $fields, array $context = []): Spamtroll_Verdict
    {
        try {
            if (! Spamtroll_Settings::bool('enabled')) {
                return Spamtroll_Verdict::allow(Spamtroll_Verdict::REASON_BYPASSED);
            }

            $integration = self::integration_name(
                isset($context['integration']) && is_string($context['integration'])
                    ? $context['integration']
                    : self::INTEGRATION_CUSTOM,
            );

            $form_id = isset($context['form_id']) && is_numeric($context['form_id'])
                ? (int) $context['form_id']
                : null;

            $ip = isset($context['ip']) && is_string($context['ip']) && false !== filter_var($context['ip'], FILTER_VALIDATE_IP)
                ? $context['ip']
                : Spamtroll_Scanner::client_ip();

            $submission = Spamtroll_Form_Submission::from_fields($integration, $fields, $ip, $form_id);
            $has_spam_store = isset($context['spam_store']) && (bool) $context['spam_store'];

            return $this->scan($submission, $has_spam_store);
        } catch (\Throwable $e) {
            self::debug('External form scan failed: ' . $e->getMessage());
            return Spamtroll_Verdict::allow(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
        }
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
     * Whether Jetpack and its Forms module are loaded.
     *
     * `JETPACK__VERSION` is the plugin's own marker. The packaged Forms
     * class is not autoloaded until Jetpack boots, so checking only the
     * class would miss a normal activation on some releases.
     */
    public static function jetpack_active(): bool
    {
        $callback = [ 'Jetpack', 'is_module_active' ];
        if (is_callable($callback)) {
            return (bool) call_user_func($callback, 'contact-form');
        }

        return defined('JETPACK__VERSION') || class_exists('Automattic\Jetpack\Forms\ContactForm\Contact_Form');
    }

    /**
     * Whether Gravity Forms is loaded.
     */
    public static function gravity_forms_active(): bool
    {
        return defined('GF_VERSION') || class_exists('GFCommon') || class_exists('GFForms');
    }

    /**
     * Whether Flamingo is loaded and can store CF7 submissions.
     */
    public static function flamingo_active(): bool
    {
        return defined('FLAMINGO_VERSION') || class_exists('Flamingo_Inbound_Message');
    }

    /**
     * Write the one row a contact-form scan is allowed to write.
     *
     * `action_taken` is the action the builder actually took, not the
     * verdict's abstract action: a `suspicious` verdict under the balanced
     * preset maps to `moderate`, but a form without a spam store has no
     * moderation queue, so the message is delivered and the log must say so.
     * A builder that can file a borderline message as spam does exactly
     * that, and the log records the same action a reader would see in the
     * builder.
     */
    private function log(Spamtroll_Form_Submission $submission, Spamtroll_Verdict $verdict, bool $has_spam_store = false): void
    {
        $user_id = get_current_user_id();
        $filed = $verdict->is_blocked() || ($has_spam_store && $verdict->is_moderated());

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
            'action_taken' => $filed ? Spamtroll_Verdict::ACTION_BLOCK : Spamtroll_Verdict::ACTION_ALLOW,
            'content_preview' => $submission->content,
        ]);
    }

    /**
     * A safe value for the log's 50-character `integration` column.
     *
     * Third-party callers choose this string, so it is normalized rather
     * than trusted: lower-case ASCII, digits, hyphen and underscore, and a
     * non-empty fallback. The column truncates anyway; doing it here keeps
     * the value the logger sees equal to the value the caller meant.
     */
    private static function integration_name(string $integration): string
    {
        $integration = strtolower(trim($integration));
        $integration = preg_replace('/[^a-z0-9_-]+/', '-', $integration) ?? '';
        $integration = trim($integration, '-');

        if ('' === $integration) {
            return self::INTEGRATION_CUSTOM;
        }

        return substr($integration, 0, 50);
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

    private static function debug(string $message): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('Spamtroll: ' . $message);
        }
    }
}

if (! function_exists('spamtroll_check_submission')) {
    /**
     * Scan a submission from a form plugin that has no native adapter.
     *
     * The fields use the same normalized shape every adapter produces:
     *
     *     [
     *         [ 'type' => 'name',     'name' => 'name',    'value' => 'Jane' ],
     *         [ 'type' => 'email',    'name' => 'email',   'value' => 'jane@example.com' ],
     *         [ 'type' => 'textarea', 'name' => 'message', 'value' => 'Hello' ],
     *     ]
     *
     * Visible `text` and `textarea` values become the scan content; the first
     * `email` and first `name` value travel in their own request fields.
     * Anything else in the list is ignored. A list with no visible prose is
     * allowed without an API call or a log row.
     *
     * The context accepts:
     *
     * - `integration` (string) a short name shown in the log; default `custom`
     * - `form_id` (int) the builder's form identifier
     * - `ip` (string) the visitor's address; defaults to the request address
     * - `spam_store` (bool) true when the caller files a `moderate` verdict
     *   in its own spam folder. It changes the logged action, not the verdict.
     *
     * The caller still decides what to do: `is_blocked()` means refuse,
     * `is_moderated()` means file it if the form has a spam folder and
     * deliver it otherwise. Every failure, including a plugin that is
     * disabled or an unexpected exception, returns an allow verdict.
     *
     * @param array<int|string, array<string, mixed>> $fields Normalized fields.
     * @param array<string, mixed> $context Integration, form id, IP and spam-store flag.
     */
    function spamtroll_check_submission(array $fields, array $context = []): Spamtroll_Verdict
    {
        try {
            $verdict = Spamtroll_Forms::instance()->check_external($fields, $context);

            /**
             * Filters the verdict for a submission from a custom form.
             *
             * Fires after the normal scan, including when the scan was
             * skipped. Return a {@see Spamtroll_Verdict} to replace the
             * verdict; any other value leaves it unchanged. The scan log
             * records the original result, so a filter that overrides a
             * block should explain the change to the site some other way.
             *
             * @param Spamtroll_Verdict $verdict Scan result.
             * @param array<int|string, array<string, mixed>> $fields Normalized fields.
             * @param array<string, mixed> $context Caller-supplied context.
             */
            $filtered = apply_filters('spamtroll_check_form_submission', $verdict, $fields, $context);

            return $filtered instanceof Spamtroll_Verdict ? $filtered : $verdict;
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('Spamtroll: custom form scan failed: ' . $e->getMessage());
            }

            return Spamtroll_Verdict::allow(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
        }
    }
}
