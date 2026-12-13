<?php

declare(strict_types=1);

namespace Spamtroll\Tests\Support;

/**
 * Minimal stand-ins for the form builders' objects.
 *
 * The adapters are deliberately duck-typed: they check `method_exists()` and
 * never load a builder's classes themselves. These fixtures exercise that
 * contract without booting Contact Form 7 or WPForms.
 */
final class FormFixtures
{
    /**
     * A Contact Form 7 submission plus its form and tags.
     *
     * @param list<array{type: string, name: string}> $tags Tag types and names, in form order.
     * @param array<string, mixed> $posted Posted values keyed by tag name.
     */
    public static function cf7Submission(array $tags, array $posted, int $form_id = 42): object
    {
        $tag_objects = [];

        foreach ($tags as $tag) {
            $tag_objects[] = new class ($tag['type'], $tag['name']) {
                public string $type;
                public string $basetype;
                public string $name;

                public function __construct(string $type, string $name)
                {
                    $this->type = $type;
                    $this->basetype = rtrim($type, '*');
                    $this->name = $name;
                }
            };
        }

        $contact_form = new class ($tag_objects, $form_id) {
            /**
             * @param list<object> $tags
             */
            public function __construct(private array $tags, private int $form_id)
            {
            }

            /**
             * @return list<object>
             */
            public function scan_form_tags(array $args = []): array
            {
                unset($args);
                return $this->tags;
            }

            public function id(): int
            {
                return $this->form_id;
            }
        };

        return new class ($contact_form, $posted) {
            /** @var list<array<string, string>|string> */
            public array $spam_log = [];

            /**
             * @param array<string, mixed> $posted
             */
            public function __construct(private object $contact_form, private array $posted)
            {
            }

            public function get_contact_form(): object
            {
                return $this->contact_form;
            }

            /**
             * @return array<string, mixed>
             */
            public function get_posted_data(): array
            {
                return $this->posted;
            }

            /**
             * @param array<string, string>|string $data
             */
            public function add_spam_log($data = ''): void
            {
                $this->spam_log[] = $data;
            }
        };
    }

    /**
     * The Akismet-style values Jetpack Forms passes to its spam filter.
     *
     * Current Jetpack builds this from the response object; the keys are the
     * ones `get_akismet_vars()` produces. Choice and file fields are absent
     * because Jetpack already excludes them, and the duplicate author fields
     * mirror what a real form with Name/Email blocks produces.
     *
     * @return array<string, mixed>
     */
    public static function jetpackValues(): array
    {
        return [
            'comment_author' => 'Jane Doe',
            'comment_author_email' => 'jane@example.com',
            'comment_author_url' => 'https://example.test/',
            'contact_form_subject' => 'Hello',
            'comment_author_ip' => '198.51.100.80',
            'comment_content' => 'This is the message.',
            'permalink' => 'https://example.test/contact/',
            'contact_form_field_name' => 'Jane Doe',
            'contact_form_field_email' => 'jane@example.com',
            'contact_form_field_subject' => 'Hello',
            'contact_form_field_message' => 'This is the message.',
            'contact_form_field_notes' => 'Visible extra detail.',
            'contact_form_field_consent' => '1',
            'contact_form_field_hidden_token' => 'do-not-send',
            'HTTP_X_SECRET' => 'do-not-send',
        ];
    }

    /**
     * A Gravity Forms form object and entry array.
     *
     * The name field uses sub-input keys (`1.3`, `1.6`) as Gravity Forms
     * stores them. Hidden, consent, file and choice fields carry values a
     * scan must never see.
     *
     * @return array{form: array<string, mixed>, entry: array<string, mixed>}
     */
    public static function gravityForm(): array
    {
        $field = static fn (int $id, string $type, string $label): object => (object) [
            'id' => $id,
            'type' => $type,
            'label' => $label,
        ];

        return [
            'form' => [
                'id' => 7,
                'fields' => [
                    $field(1, 'name', 'Name'),
                    $field(2, 'email', 'Email'),
                    $field(3, 'text', 'Subject'),
                    $field(4, 'textarea', 'Message'),
                    $field(5, 'hidden', 'Hidden'),
                    $field(6, 'consent', 'Consent'),
                    $field(7, 'fileupload', 'File'),
                    $field(8, 'text', 'Company'),
                    $field(9, 'checkbox', 'Choices'),
                    $field(10, 'payment', 'Total'),
                ],
            ],
            'entry' => [
                'id' => 99,
                'form_id' => 7,
                '1.3' => 'Jane',
                '1.6' => 'Doe',
                '2' => 'jane@example.com',
                '3' => 'Hello',
                '4' => 'This is the message.',
                '5' => 'do-not-send',
                '6.1' => '1',
                '7' => 'https://example.test/private.pdf',
                '8' => 'Acme',
                '9.1' => 'One',
                '10' => '10.00',
            ],
        ];
    }

    /**
     * A post-like object for `transition_post_status` callbacks.
     */
    public static function post(int $id, string $type, string $status): object
    {
        return (object) [
            'ID' => $id,
            'post_type' => $type,
            'post_status' => $status,
        ];
    }

    /**
     * The result CF7 passes to `wpcf7_after_flamingo`.
     *
     * @return array<string, int>
     */
    public static function flamingoResult(int $inbound_id): array
    {
        return [
            'flamingo_contact_id' => 55,
            'flamingo_inbound_id' => $inbound_id,
        ];
    }

    /**
     * A WPForms plugin/process pair whose error array a test can inspect.
     *
     * @return array{plugin: object, process: object}
     */
    public static function wpformsProcess(): array
    {
        $process = new class () {
            /** @var array<int|string, array<string, string>> */
            public array $errors = [];
        };

        $plugin = new class ($process) {
            public object $process;

            public function __construct(object $process)
            {
                $this->process = $process;
            }

            public function obj(string $name): ?object
            {
                return 'process' === $name ? $this->process : null;
            }
        };

        return [ 'plugin' => $plugin, 'process' => $process ];
    }
}
