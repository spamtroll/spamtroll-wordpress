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
