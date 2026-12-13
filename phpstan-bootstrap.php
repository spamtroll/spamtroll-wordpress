<?php

declare(strict_types=1);

/**
 * Stub for static analysis only — never loaded at runtime.
 *
 * The plugin defines these constants at the top of `spamtroll.php`
 * via runtime helpers (`plugin_dir_path()`, `plugin_basename()`),
 * which PHPStan can't constant-fold. Declaring them here gives
 * PHPStan the types it needs without touching the production loader.
 */

if (! defined('SPAMTROLL_VERSION')) {
    define('SPAMTROLL_VERSION', '0.1.0');
}
if (! defined('SPAMTROLL_PLUGIN_DIR')) {
    define('SPAMTROLL_PLUGIN_DIR', '');
}
if (! defined('SPAMTROLL_PLUGIN_URL')) {
    define('SPAMTROLL_PLUGIN_URL', '');
}
if (! defined('SPAMTROLL_PLUGIN_BASENAME')) {
    define('SPAMTROLL_PLUGIN_BASENAME', '');
}

/*
 * Third-party plugin APIs used by the form adapters.
 *
 * Contact Form 7 and WPForms are not Composer dependencies and their classes
 * are not in wordpress-stubs, so PHPStan gets the small surface this plugin
 * touches. These declarations exist only in the analysis bootstrap; the
 * plugin loads the real plugins at runtime and guards every call with
 * `method_exists()`/`function_exists()`.
 */
if (! class_exists('WPCF7_FormTag')) {
    final class WPCF7_FormTag
    {
        public string $type = '';
        public string $basetype = '';
        public string $name = '';
    }
}

if (! class_exists('WPCF7_ContactForm')) {
    final class WPCF7_ContactForm
    {
        /**
         * @return list<WPCF7_FormTag>
         */
        public function scan_form_tags(array $args = []): array
        {
            unset($args);
            return [];
        }

        /**
         * @return int|string
         */
        public function id()
        {
            return 0;
        }
    }
}

if (! class_exists('WPCF7_Submission')) {
    final class WPCF7_Submission
    {
        public static function get_instance(?WPCF7_ContactForm $contact_form = null, $options = ''): ?WPCF7_Submission
        {
            unset($contact_form, $options);
            return null;
        }

        /**
         * @return array<string, mixed>
         */
        public function get_posted_data(): array
        {
            return [];
        }

        public function get_contact_form(): WPCF7_ContactForm
        {
            return new WPCF7_ContactForm();
        }

        /**
         * @param array<string, string>|string $data
         */
        public function add_spam_log($data = ''): void
        {
            unset($data);
        }
    }
}

if (! class_exists('WPForms_Process')) {
    final class WPForms_Process
    {
        /**
         * @var array<int|string, array<string, string>>
         */
        public array $errors = [];
    }
}

if (! class_exists('WPForms_WPForms')) {
    final class WPForms_WPForms
    {
        public WPForms_Process $process;

        public function __construct()
        {
            $this->process = new WPForms_Process();
        }

        public function obj(string $name): ?object
        {
            return 'process' === $name ? $this->process : null;
        }
    }
}

if (! function_exists('wpforms')) {
    function wpforms(): WPForms_WPForms
    {
        return new WPForms_WPForms();
    }
}
