<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Spamtroll\Tests\Support\ApiFixtures;
use Spamtroll\Tests\Support\FormFixtures;
use Spamtroll\Tests\Support\WpEnv;
use Spamtroll\Tests\Support\WpErrorStub;

/*
 * T-220 — Contact Form 7 and WPForms adapters.
 *
 * The builder-specific part is only where a verdict turns into a refusal.
 * Everything before that — field mapping, source, breaker, cache, one log
 * row — is the shared path, and these tests exercise it through each adapter
 * rather than through an internal helper.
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
 * @return array<int, array<string, mixed>>
 */
$wpforms_fields = static fn (): array => [
    1 => [ 'type' => 'name', 'name' => 'Name', 'value' => 'Jane Doe' ],
    2 => [ 'type' => 'email', 'name' => 'Email', 'value' => 'jane@example.com' ],
    3 => [ 'type' => 'text', 'name' => 'Subject', 'value' => 'Hello' ],
    4 => [ 'type' => 'textarea', 'name' => 'Message', 'value' => 'This is the message.' ],
    5 => [ 'type' => 'hidden', 'name' => 'Hidden', 'value' => 'do-not-send' ],
    6 => [ 'type' => 'checkbox', 'name' => 'Consent', 'value' => [ 'Yes' ] ],
    7 => [ 'type' => 'payment-single', 'name' => 'Amount', 'value' => '10.00' ],
];

it('scans a Contact Form 7 submission once with the documented fields', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.80';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, $submission))->toBeFalse();

    expect($env->requestCount())->toBe(1);
    $body = json_decode((string) $env->requests[0]['args']['body'], true);
    expect($body['source'])->toBe('contact_form');
    expect($body['content'])->toBe("Hello\n\nThis is the message.");
    expect($body['email'])->toBe('jane@example.com');
    expect($body['username'])->toBe('Jane Doe');
    expect($body['content'])->not->toContain('do-not-send');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['content_type'])->toBe('contact_form');
    expect($rows[0]['integration'])->toBe('contact-form-7');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('marks a blocked Contact Form 7 submission as spam and records the reason', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.81';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, $submission))->toBeTrue();
    expect($submission->spam_log)->toHaveCount(1);
    expect($submission->spam_log[0]['agent'])->toBe('spamtroll');
    expect($submission->spam_log[0]['reason'])->toContain('blocked');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
    expect($rows[0]['status'])->toBe('blocked');
});

it('lets a suspicious Contact Form 7 submission through on the balanced preset', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.82';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms());

    expect($adapter->filter_spam(false, $submission))->toBeFalse();
    expect($submission->spam_log)->toBe([]);

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    // Moderate is a comment action. A form has no pending queue, so the
    // message is sent and the log records the action that actually happened.
    expect($rows[0]['status'])->toBe('suspicious');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('blocks a suspicious Contact Form 7 submission on the strict preset', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1, 'sensitivity' => 'strict' ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.83';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);

    expect((new Spamtroll_Contact_Form_7(new Spamtroll_Forms()))->filter_spam(false, $submission))->toBeTrue();
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('fails open when the API is down during a Contact Form 7 submission', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(new WpErrorStub('cURL error 28: Operation timed out after 3001 milliseconds'), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.84';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);

    expect((new Spamtroll_Contact_Form_7(new Spamtroll_Forms()))->filter_spam(false, $submission))->toBeFalse();
    expect($submission->spam_log)->toBe([]);
    expect($env->loggedRows())->toBe([]);
    expect($env->lastVerdict()?->reason)->toBe(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
});

it('does not scan a Contact Form 7 submission with no visible prose', function (): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.85';

    $submission = FormFixtures::cf7Submission(
        [
            [ 'type' => 'email*', 'name' => 'your-email' ],
            [ 'type' => 'hidden', 'name' => 'token' ],
            [ 'type' => 'acceptance', 'name' => 'terms' ],
        ],
        [ 'your-email' => 'reader@example.com', 'token' => 'secret', 'terms' => '1' ],
    );

    expect((new Spamtroll_Contact_Form_7(new Spamtroll_Forms()))->filter_spam(false, $submission))->toBeFalse();
    expect($env->requestCount())->toBe(0);
    expect($env->loggedRows())->toBe([]);
});

it('checks a Contact Form 7 submission exactly once even if the filter runs twice', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.86';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);
    $adapter = new Spamtroll_Contact_Form_7(new Spamtroll_Forms());

    $adapter->filter_spam(false, $submission);
    $adapter->filter_spam(false, $submission);

    expect($env->requestCount())->toBe(1);
    expect($env->loggedRows())->toHaveCount(1);
});

it('leaves a Contact Form 7 submission another protection already rejected alone', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.87';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);

    expect((new Spamtroll_Contact_Form_7(new Spamtroll_Forms()))->filter_spam(true, $submission))->toBeTrue();
    expect($env->requestCount())->toBe(0);
});

it('scans a WPForms submission once with the documented fields', function () use ($wpforms_fields): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.90';

    $stub = FormFixtures::wpformsProcess();
    Functions\when('wpforms')->justReturn($stub['plugin']);

    (new Spamtroll_Wpforms(new Spamtroll_Forms()))->process($wpforms_fields(), [], [ 'id' => 7 ]);

    expect($stub['process']->errors)->toBe([]);
    expect($env->requestCount())->toBe(1);

    $body = json_decode((string) $env->requests[0]['args']['body'], true);
    expect($body['source'])->toBe('contact_form');
    expect($body['content'])->toBe("Hello\n\nThis is the message.");
    expect($body['email'])->toBe('jane@example.com');
    expect($body['username'])->toBe('Jane Doe');
    expect($body['content'])->not->toContain('do-not-send');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['content_type'])->toBe('contact_form');
    expect($rows[0]['integration'])->toBe('wpforms');
});

it('refuses a blocked WPForms submission with a form error instead of a success', function () use ($wpforms_fields): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.91';

    $stub = FormFixtures::wpformsProcess();
    Functions\when('wpforms')->justReturn($stub['plugin']);

    (new Spamtroll_Wpforms(new Spamtroll_Forms()))->process($wpforms_fields(), [], [ 'id' => 7 ]);

    expect($stub['process']->errors[7]['header'] ?? '')->toContain('flagged as spam');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('lets a suspicious WPForms submission through on the balanced preset', function () use ($wpforms_fields): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.92';

    $stub = FormFixtures::wpformsProcess();
    Functions\when('wpforms')->justReturn($stub['plugin']);

    (new Spamtroll_Wpforms(new Spamtroll_Forms()))->process($wpforms_fields(), [], [ 'id' => 7 ]);

    expect($stub['process']->errors)->toBe([]);
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
});

it('fails open when the API is down during a WPForms submission', function () use ($wpforms_fields): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1 ]);
    $env->willRespond(new WpErrorStub('cURL error 28: Operation timed out after 3001 milliseconds'), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.93';

    $stub = FormFixtures::wpformsProcess();
    Functions\when('wpforms')->justReturn($stub['plugin']);

    (new Spamtroll_Wpforms(new Spamtroll_Forms()))->process($wpforms_fields(), [], [ 'id' => 7 ]);

    expect($stub['process']->errors)->toBe([]);
    expect($env->loggedRows())->toBe([]);
    expect($env->lastVerdict()?->reason)->toBe(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
});

it('does not scan a WPForms submission with no visible prose', function (): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.98';

    $stub = FormFixtures::wpformsProcess();
    Functions\when('wpforms')->justReturn($stub['plugin']);

    (new Spamtroll_Wpforms(new Spamtroll_Forms()))->process([
        1 => [ 'type' => 'email', 'name' => 'Email', 'value' => 'reader@example.com' ],
        2 => [ 'type' => 'hidden', 'name' => 'Token', 'value' => 'secret' ],
        3 => [ 'type' => 'checkbox', 'name' => 'Consent', 'value' => [ 'Yes' ] ],
    ], [], [ 'id' => 7 ]);

    expect($stub['process']->errors)->toBe([]);
    expect($env->requestCount())->toBe(0);
    expect($env->loggedRows())->toBe([]);
});

it('blocks a suspicious WPForms submission on the strict preset', function () use ($wpforms_fields): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1, 'sensitivity' => 'strict' ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.99';

    $stub = FormFixtures::wpformsProcess();
    Functions\when('wpforms')->justReturn($stub['plugin']);

    (new Spamtroll_Wpforms(new Spamtroll_Forms()))->process($wpforms_fields(), [], [ 'id' => 7 ]);

    expect($stub['process']->errors[7]['header'] ?? '')->toContain('flagged as spam');
    expect($env->loggedRows()[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
});

it('does not scan a WPForms submission that another check already rejected', function () use ($wpforms_fields): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1 ]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.94';

    $stub = FormFixtures::wpformsProcess();
    $stub['process']->errors[7]['header'] = 'Native anti-spam';
    Functions\when('wpforms')->justReturn($stub['plugin']);

    (new Spamtroll_Wpforms(new Spamtroll_Forms()))->process($wpforms_fields(), [], [ 'id' => 7 ]);

    expect($stub['process']->errors[7]['header'])->toBe('Native anti-spam');
    expect($env->requestCount())->toBe(0);
});

it('checks a WPForms submission exactly once even if the action runs twice', function () use ($wpforms_fields): void {
    $env = WpEnv::boot([ 'check_wpforms' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.95';

    $stub = FormFixtures::wpformsProcess();
    Functions\when('wpforms')->justReturn($stub['plugin']);

    $adapter = new Spamtroll_Wpforms(new Spamtroll_Forms());
    $adapter->process($wpforms_fields(), [], [ 'id' => 7 ]);
    $adapter->process($wpforms_fields(), [], [ 'id' => 7 ]);

    expect($env->requestCount())->toBe(1);
    expect($env->loggedRows())->toHaveCount(1);
});

it('does not register any adapter when neither builder is present', function (): void {
    $env = WpEnv::boot([
        'check_contact_form_7' => 1,
        'check_wpforms' => 1,
    ]);

    (new Spamtroll_Forms())->init();

    expect(Spamtroll_Forms::contact_form_7_active())->toBeFalse();
    expect(Spamtroll_Forms::wpforms_active())->toBeFalse();
    expect($env->hooks)->toBe([]);
});

it('keeps form scanning independent of comment observation mode', function () use ($cf7_form): void {
    $env = WpEnv::boot([ 'check_contact_form_7' => 1, 'observation_mode' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.96';

    $form = $cf7_form();
    $submission = FormFixtures::cf7Submission($form['tags'], $form['posted']);

    expect((new Spamtroll_Contact_Form_7(new Spamtroll_Forms()))->filter_spam(false, $submission))->toBeTrue();

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
    expect($rows[0]['proposed_action'])->toBeNull();
});

it('defaults both form toggles to off for existing installations', function (): void {
    WpEnv::boot();

    expect(Spamtroll_Settings::bool('check_contact_form_7'))->toBeFalse();
    expect(Spamtroll_Settings::bool('check_wpforms'))->toBeFalse();
});

it('does not write a form toggle while its builder is inactive', function (): void {
    WpEnv::boot();
    Functions\when('wp_roles')->justReturn((object) [ 'roles' => [] ]);

    $sanitized = (new Spamtroll_Admin())->sanitize_settings([
        'enabled' => 1,
        'check_contact_form_7' => 1,
        'check_wpforms' => 1,
    ]);

    // The fields are not on the page when the builder is absent; a posted
    // 1 cannot have come from an admin who saw the checkbox.
    expect($sanitized['check_contact_form_7'])->toBe(0);
    expect($sanitized['check_wpforms'])->toBe(0);
});

it('exports the integration name with a contact-form log row', function (): void {
    WpEnv::boot();
    $GLOBALS['wpdb']->rows = [
        [
            'id' => '8',
            'created_at' => '2026-12-13 10:00:00',
            'content_type' => 'contact_form',
            'integration' => 'contact-form-7',
            'ip_address' => '198.51.100.97',
            'email' => 'jane@example.com',
            'status' => 'safe',
            'spam_score' => '0.0000',
            'action_taken' => 'allow',
            'content_preview' => 'A question.',
        ],
    ];

    $export = (new Spamtroll_Privacy())->export('jane@example.com');

    $values = array_column($export['data'][0]['data'], 'value');
    $labels = array_column($export['data'][0]['data'], 'name');

    expect($values)->toContain('contact-form-7');
    expect($labels)->toContain('Form integration');
});
