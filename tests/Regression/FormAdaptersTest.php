<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Spamtroll\Tests\Support\ApiFixtures;
use Spamtroll\Tests\Support\FormFixtures;
use Spamtroll\Tests\Support\WpEnv;
use Spamtroll\Tests\Support\WpErrorStub;

/*
 * T-240 — Jetpack Forms, Contact Form 7 + Flamingo, Gravity Forms and the
 * public custom-form hook.
 *
 * Each adapter is tested through the hook it really uses, with the shared
 * scan path underneath: field mapping, source, breaker, cache, one log row
 * and fail-open all come from the same code T-220 introduced.
 */

/**
 * @return array{tags: list<array{type: string, name: string}>, posted: array<string, mixed>}
 */
$cf7_form = static fn (): array => [
    'tags' => [
        [ 'type' => 'text*', 'name' => 'your-name' ],
        [ 'type' => 'email*', 'name' => 'your-email' ],
        [ 'type' => 'text*', 'name' => 'subject' ],
        [ 'type' => 'textarea*', 'name' => 'your-message' ],
        [ 'type' => 'hidden', 'name' => 'hidden-1' ],
        [ 'type' => 'acceptance', 'name' => 'consent' ],
    ],
    'posted' => [
        'your-name' => 'Jane Doe',
        'your-email' => 'jane@example.com',
        'subject' => 'Hello',
        'your-message' => 'This is the message.',
        'hidden-1' => 'do-not-send',
        'consent' => '1',
    ],
];

/**
 * @return list<array{type: string, name: string, value: string}>
 */
$custom_fields = static fn (): array => [
    [ 'type' => 'name', 'name' => 'name', 'value' => 'Jane Doe' ],
    [ 'type' => 'email', 'name' => 'email', 'value' => 'jane@example.com' ],
    [ 'type' => 'textarea', 'name' => 'message', 'value' => 'This is the message.' ],
    [ 'type' => 'hidden', 'name' => 'token', 'value' => 'do-not-send' ],
];

it('scans a Jetpack Forms submission once with the visible fields', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.70';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, FormFixtures::jetpackValues()))->toBeFalse();

    expect($env->requestCount())->toBe(1);
    $body = json_decode((string) $env->requests[0]['args']['body'], true);
    expect($body['source'])->toBe('contact_form');
    expect($body['content'])->toBe("This is the message.\n\nHello\n\nVisible extra detail.");
    expect($body['email'])->toBe('jane@example.com');
    expect($body['username'])->toBe('Jane Doe');
    expect($body['content'])->not->toContain('do-not-send');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['content_type'])->toBe('contact_form');
    expect($rows[0]['integration'])->toBe('jetpack-forms');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('leaves a Jetpack Forms submission another filter already rejected alone', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(true, FormFixtures::jetpackValues()))->toBeTrue();
    expect($env->requestCount())->toBe(0);
    expect($env->loggedRows())->toBe([]);
});

it('preserves another Jetpack filter\'s WP_Error', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());
    $error = new WpErrorStub('Akismet aborted the request');

    expect($adapter->filter_spam($error, FormFixtures::jetpackValues()))->toBe($error);
    expect($env->requestCount())->toBe(0);
});

it('files a blocked Jetpack Forms submission as spam', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.71';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, FormFixtures::jetpackValues()))->toBeTrue();

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['status'])->toBe('blocked');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('files a suspicious Jetpack Forms submission in the Feedback spam folder', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.72';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, FormFixtures::jetpackValues()))->toBeTrue();

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['status'])->toBe('suspicious');
    // The builder filed it as spam, so the log records the action that
    // actually happened rather than the verdict's abstract `moderate`.
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('lets a suspicious Jetpack Forms submission through on the lenient preset', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1, 'sensitivity' => 'lenient' ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.73';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, FormFixtures::jetpackValues()))->toBeFalse();
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('fails open when the API is down during a Jetpack Forms submission', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $env->willRespond(new WpErrorStub('cURL error 28: Operation timed out after 3001 milliseconds'), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.74';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, FormFixtures::jetpackValues()))->toBeFalse();
    expect($env->loggedRows())->toBe([]);
    expect($env->lastVerdict()?->reason)->toBe(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
});

it('does not scan a Jetpack Forms submission with no visible prose', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.75';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, [
        'comment_author' => 'Jane Doe',
        'comment_author_email' => 'jane@example.com',
        'contact_form_field_consent' => '1',
    ]))->toBeFalse();

    expect($env->requestCount())->toBe(0);
    expect($env->loggedRows())->toBe([]);
});

it('scans a Jetpack Forms submission exactly once if the filter runs twice', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.76';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());
    $adapter->filter_spam(false, FormFixtures::jetpackValues());
    $adapter->filter_spam(false, FormFixtures::jetpackValues());

    expect($env->requestCount())->toBe(1);
    expect($env->loggedRows())->toHaveCount(1);
});

it('attaches the Jetpack feedback post and queues a moderator correction', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 1);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.77';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());
    $adapter->filter_spam(false, FormFixtures::jetpackValues());
    $adapter->attach_feedback_post(321);

    $updates = $GLOBALS['wpdb']->updates;
    $last = end($updates);
    expect($last['data']['content_id'])->toBe(321);
    expect($last['where']['submission_id'])->toBe('sub-1234');
    expect($last['where']['integration'])->toBe('jetpack-forms');

    $GLOBALS['wpdb']->var = 'sub-1234';
    $adapter->on_post_status_change('spam', 'publish', FormFixtures::post(321, 'feedback', 'publish'));

    expect($env->scheduled)->toHaveCount(1);
    expect($env->scheduled[0])->toBe('spamtroll_send_feedback:sub-1234,spam');
});

it('ignores the initial Jetpack feedback insertion and sends ham when it is restored', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.78';

    $GLOBALS['wpdb']->var = 'sub-1234';
    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    // Jetpack creates the post directly with `spam`; that is not a moderator.
    $adapter->on_post_status_change('spam', 'new', FormFixtures::post(321, 'feedback', 'spam'));
    expect($env->scheduled)->toBe([]);

    $adapter->on_post_status_change('publish', 'spam', FormFixtures::post(321, 'feedback', 'spam'));
    expect($env->scheduled)->toHaveCount(1);
    expect($env->scheduled[0])->toBe('spamtroll_send_feedback:sub-1234,ham');
});

it('scans a Gravity Forms submission once with the visible fields', function (): void {
    $env = WpEnv::boot([ 'check_gravity_forms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.80';

    $fixture = FormFixtures::gravityForm();
    $adapter = new Spamtroll_Gravity_Forms(new Spamtroll_Forms());

    expect($adapter->filter_is_spam(false, $fixture['form'], $fixture['entry']))->toBeFalse();

    expect($env->requestCount())->toBe(1);
    $body = json_decode((string) $env->requests[0]['args']['body'], true);
    expect($body['source'])->toBe('contact_form');
    expect($body['content'])->toBe("Hello\n\nThis is the message.\n\nAcme");
    expect($body['email'])->toBe('jane@example.com');
    expect($body['username'])->toBe('Jane Doe');
    expect($body['content'])->not->toContain('do-not-send');
    expect($body['content'])->not->toContain('private.pdf');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['content_type'])->toBe('contact_form');
    expect($rows[0]['integration'])->toBe('gravity-forms');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('marks a blocked Gravity Forms entry as spam', function (): void {
    $env = WpEnv::boot([ 'check_gravity_forms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.81';

    $fixture = FormFixtures::gravityForm();
    $adapter = new Spamtroll_Gravity_Forms(new Spamtroll_Forms());

    expect($adapter->filter_is_spam(false, $fixture['form'], $fixture['entry']))->toBeTrue();

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['status'])->toBe('blocked');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('marks a suspicious Gravity Forms entry as spam for moderator review', function (): void {
    $env = WpEnv::boot([ 'check_gravity_forms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.82';

    $fixture = FormFixtures::gravityForm();
    $adapter = new Spamtroll_Gravity_Forms(new Spamtroll_Forms());

    expect($adapter->filter_is_spam(false, $fixture['form'], $fixture['entry']))->toBeTrue();
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('fails open when the API is down during a Gravity Forms submission', function (): void {
    $env = WpEnv::boot([ 'check_gravity_forms' => 1 ]);
    $env->willRespond(new WpErrorStub('cURL error 28: Operation timed out after 3001 milliseconds'), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.83';

    $fixture = FormFixtures::gravityForm();
    $adapter = new Spamtroll_Gravity_Forms(new Spamtroll_Forms());

    expect($adapter->filter_is_spam(false, $fixture['form'], $fixture['entry']))->toBeFalse();
    expect($env->loggedRows())->toBe([]);
    expect($env->lastVerdict()?->reason)->toBe(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
});

it('does not scan a Gravity Forms entry with no visible prose', function (): void {
    $env = WpEnv::boot([ 'check_gravity_forms' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.84';

    $adapter = new Spamtroll_Gravity_Forms(new Spamtroll_Forms());
    $form = [
        'id' => 7,
        'fields' => [
            (object) [ 'id' => 1, 'type' => 'email', 'label' => 'Email' ],
            (object) [ 'id' => 2, 'type' => 'hidden', 'label' => 'Token' ],
            (object) [ 'id' => 3, 'type' => 'consent', 'label' => 'Consent' ],
        ],
    ];

    expect($adapter->filter_is_spam(false, $form, [
        'id' => 99,
        'form_id' => 7,
        '1' => 'reader@example.com',
        '2' => 'do-not-send',
        '3.1' => '1',
    ]))->toBeFalse();

    expect($env->requestCount())->toBe(0);
    expect($env->loggedRows())->toBe([]);
});

it('scans a Gravity Forms entry exactly once if the filter runs twice', function (): void {
    $env = WpEnv::boot([ 'check_gravity_forms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.85';

    $fixture = FormFixtures::gravityForm();
    $adapter = new Spamtroll_Gravity_Forms(new Spamtroll_Forms());

    $adapter->filter_is_spam(false, $fixture['form'], $fixture['entry']);
    $adapter->filter_is_spam(false, $fixture['form'], $fixture['entry']);

    expect($env->requestCount())->toBe(1);
    expect($env->loggedRows())->toHaveCount(1);
});

it('attaches a Gravity Forms entry and queues both moderator corrections', function (): void {
    $env = WpEnv::boot([ 'check_gravity_forms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 1);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.86';

    $fixture = FormFixtures::gravityForm();
    $adapter = new Spamtroll_Gravity_Forms(new Spamtroll_Forms());
    $adapter->filter_is_spam(false, $fixture['form'], $fixture['entry']);
    $adapter->attach_entry($fixture['entry'], $fixture['form']);

    $updates = $GLOBALS['wpdb']->updates;
    $last = end($updates);
    expect($last['data']['content_id'])->toBe(99);
    expect($last['where']['submission_id'])->toBe('sub-1234');
    expect($last['where']['integration'])->toBe('gravity-forms');

    $GLOBALS['wpdb']->var = 'sub-1234';
    $adapter->on_status_change(99, 'active', 'spam');
    expect($env->scheduled[0])->toBe('spamtroll_send_feedback:sub-1234,ham');

    $GLOBALS['wpdb']->update_result = 1;
    $adapter->on_status_change(99, 'spam', 'active');
    expect($env->scheduled)->toHaveCount(2);
    expect($env->scheduled[1])->toBe('spamtroll_send_feedback:sub-1234,spam');
});

it('lets a safe Contact Form 7 submission through and attaches its Flamingo message', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.89';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms(), true);

    expect($adapter->filter_spam(false, $submission))->toBeFalse();
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);

    $adapter->attach_flamingo_entry(FormFixtures::flamingoResult(299));

    $updates = $GLOBALS['wpdb']->updates;
    $last = end($updates);
    expect($last['data']['content_id'])->toBe(299);
    expect($last['where']['integration'])->toBe('contact-form-7');
});

it('files a blocked Contact Form 7 submission in Flamingo and records the inbound id', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.90';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms(), true);

    expect($adapter->filter_spam(false, $submission))->toBeTrue();
    expect($submission->spam_log[0]['agent'])->toBe('spamtroll');

    $adapter->attach_flamingo_entry(FormFixtures::flamingoResult(300));

    $updates = $GLOBALS['wpdb']->updates;
    $last = end($updates);
    expect($last['data']['content_id'])->toBe(300);
    expect($last['where']['submission_id'])->toBe('sub-1234');
    expect($last['where']['integration'])->toBe('contact-form-7');
});

it('files a suspicious Contact Form 7 submission in Flamingo', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.91';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms(), true);

    expect($adapter->filter_spam(false, $submission))->toBeTrue();
    expect($submission->spam_log)->toHaveCount(1);
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('lets a suspicious Contact Form 7 submission through without Flamingo', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.92';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms(), false);

    expect($adapter->filter_spam(false, $submission))->toBeFalse();
    expect($submission->spam_log)->toBe([]);
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('fails open when the API is down during a Flamingo-backed Contact Form 7 submission', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(new WpErrorStub('cURL error 28: Operation timed out after 3001 milliseconds'), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.93';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms(), true);

    expect($adapter->filter_spam(false, $submission))->toBeFalse();
    expect($submission->spam_log)->toBe([]);
    expect($env->loggedRows())->toBe([]);
    expect($env->lastVerdict()?->reason)->toBe(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
});

it('queues Flamingo spam and not-spam corrections', function (): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.94';

    $GLOBALS['wpdb']->var = 'sub-1234';
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms(), true);

    // Initial storage: Flamingo inserts a spam message from `new`.
    $adapter->on_flamingo_status_change('flamingo-spam', 'new', FormFixtures::post(300, 'flamingo_inbound', 'flamingo-spam'));
    expect($env->scheduled)->toBe([]);

    $adapter->on_flamingo_status_change('publish', 'flamingo-spam', FormFixtures::post(300, 'flamingo_inbound', 'flamingo-spam'));
    expect($env->scheduled)->toHaveCount(1);
    expect($env->scheduled[0])->toBe('spamtroll_send_feedback:sub-1234,ham');

    $GLOBALS['wpdb']->update_result = 1;
    $adapter->on_flamingo_status_change('flamingo-spam', 'publish', FormFixtures::post(300, 'flamingo_inbound', 'publish'));
    expect($env->scheduled)->toHaveCount(2);
    expect($env->scheduled[1])->toBe('spamtroll_send_feedback:sub-1234,spam');
});

it('scans a custom form once and logs its integration name', function () use ($custom_fields): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.95';
    new Spamtroll_Forms();

    $verdict = spamtroll_check_submission($custom_fields(), [
        'integration' => 'My Form!',
        'form_id' => 12,
        'ip' => '198.51.100.44',
        'spam_store' => true,
    ]);

    expect($verdict->status)->toBe('blocked');
    expect($env->requestCount())->toBe(1);

    $body = json_decode((string) $env->requests[0]['args']['body'], true);
    expect($body['source'])->toBe('contact_form');
    expect($body['content'])->toBe('This is the message.');
    expect($body['email'])->toBe('jane@example.com');
    expect($body['username'])->toBe('Jane Doe');
    expect($body['content'])->not->toContain('do-not-send');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['integration'])->toBe('my-form');
    expect($rows[0]['content_type'])->toBe('contact_form');
    expect($rows[0]['content_id'])->toBe(12);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('scans a custom form exactly once when the helper runs twice', function () use ($custom_fields): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.102';
    new Spamtroll_Forms();

    spamtroll_check_submission($custom_fields(), [ 'integration' => 'acme-form' ]);
    spamtroll_check_submission($custom_fields(), [ 'integration' => 'acme-form' ]);

    expect($env->requestCount())->toBe(1);
    expect($env->loggedRows())->toHaveCount(1);
});

it('passes the custom-form verdict through the public filter', function () use ($custom_fields): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.96';
    new Spamtroll_Forms();

    $captured = null;
    Functions\when('apply_filters')->alias(
        static function (string $hook, $value = null, $fields = [], $context = []) use (&$captured) {
            if ('spamtroll_check_form_submission' === $hook) {
                $captured = [ $value, $fields, $context ];
            }
            return $value;
        },
    );

    $verdict = spamtroll_check_submission($custom_fields(), [ 'integration' => 'acme-form' ]);

    expect($verdict->reason)->toBe(Spamtroll_Verdict::REASON_SCANNED);
    expect($captured)->not->toBeNull();
    expect($captured[0])->toBeInstanceOf(Spamtroll_Verdict::class);
    expect($captured[1])->toBe($custom_fields());
    expect($captured[2]['integration'])->toBe('acme-form');
});

it('lets the public filter replace a custom-form verdict', function () use ($custom_fields): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.97';
    new Spamtroll_Forms();

    Functions\when('apply_filters')->alias(
        static fn (string $hook, $value = null) => 'spamtroll_check_form_submission' === $hook
            ? Spamtroll_Verdict::allow('whitelisted')
            : $value,
    );

    $verdict = spamtroll_check_submission($custom_fields());

    expect($verdict->reason)->toBe('whitelisted');
    expect($verdict->is_allowed())->toBeTrue();
});

it('fails open when a custom form scan raises', function () use ($custom_fields): void {
    $env = WpEnv::boot();
    $_SERVER['REMOTE_ADDR'] = '198.51.100.98';
    new Spamtroll_Forms();

    Functions\when('get_transient')->alias(static function (): void {
        throw new RuntimeException('transient store unavailable');
    });

    $verdict = spamtroll_check_submission($custom_fields());

    expect($verdict->is_allowed())->toBeTrue();
    expect($verdict->reason)->toBe(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
    expect($env->loggedRows())->toBe([]);
});

it('does not scan a custom form when the plugin is disabled', function () use ($custom_fields): void {
    $env = WpEnv::boot([ 'enabled' => 0 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.99';
    new Spamtroll_Forms();

    $verdict = spamtroll_check_submission($custom_fields());

    expect($verdict->reason)->toBe(Spamtroll_Verdict::REASON_BYPASSED);
    expect($env->requestCount())->toBe(0);
    expect($env->loggedRows())->toBe([]);
});

it('does not scan a custom form with no visible prose', function (): void {
    $env = WpEnv::boot();
    $_SERVER['REMOTE_ADDR'] = '198.51.100.100';
    new Spamtroll_Forms();

    $verdict = spamtroll_check_submission([
        [ 'type' => 'email', 'name' => 'email', 'value' => 'reader@example.com' ],
        [ 'type' => 'hidden', 'name' => 'token', 'value' => 'do-not-send' ],
    ]);

    expect($verdict->reason)->toBe(Spamtroll_Verdict::REASON_EMPTY_CONTENT);
    expect($env->requestCount())->toBe(0);
    expect($env->loggedRows())->toBe([]);
});

it('lets a suspicious custom form submission through without a spam store', function () use ($custom_fields): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.101';
    new Spamtroll_Forms();

    $verdict = spamtroll_check_submission($custom_fields(), [ 'integration' => 'acme-form' ]);

    expect($verdict->is_moderated())->toBeTrue();
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('keeps observation mode from changing a form submission', function (): void {
    $env = WpEnv::boot([ 'check_jetpack' => 1, 'observation_mode' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.102';

    $adapter = new Spamtroll_Jetpack_Forms(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, FormFixtures::jetpackValues()))->toBeTrue();

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
    expect($rows[0]['proposed_action'])->toBeNull();
});

it('does not register a new adapter while its builder is absent', function (): void {
    $env = WpEnv::boot([
        'check_jetpack' => 1,
        'check_gravity_forms' => 1,
    ]);

    (new Spamtroll_Forms())->init();

    expect(Spamtroll_Forms::jetpack_active())->toBeFalse();
    expect(Spamtroll_Forms::gravity_forms_active())->toBeFalse();
    expect(Spamtroll_Forms::flamingo_active())->toBeFalse();
    expect($env->hooks)->toBe([]);
});

it('defaults the new form toggles to off for existing installations', function (): void {
    WpEnv::boot();

    expect(Spamtroll_Settings::bool('check_jetpack'))->toBeFalse();
    expect(Spamtroll_Settings::bool('check_gravity_forms'))->toBeFalse();
});

it('does not write a new form toggle while its builder is inactive', function (): void {
    WpEnv::boot();
    Functions\when('wp_roles')->justReturn((object) [ 'roles' => [] ]);

    $sanitized = (new Spamtroll_Admin())->sanitize_settings([
        'enabled' => 1,
        'check_jetpack' => 1,
        'check_gravity_forms' => 1,
    ]);

    expect($sanitized['check_jetpack'])->toBe(0);
    expect($sanitized['check_gravity_forms'])->toBe(0);
});
