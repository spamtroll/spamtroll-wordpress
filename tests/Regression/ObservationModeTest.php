<?php

declare(strict_types=1);

use Spamtroll\Tests\Support\ApiFixtures;
use Spamtroll\Tests\Support\WpEnv;
use Spamtroll\Tests\Support\WpErrorStub;

/*
 * T-219 — observation mode.
 *
 * The setting is a dry run for comments: the scan still happens and the
 * existing log still gets exactly one row, but WordPress's approval status is
 * returned untouched and the action the verdict asked for is recorded next to
 * it. The last tests are the important ones: absent or switched off, the
 * plugin must enforce precisely as it did before the setting existed.
 */

$comment = static fn (string $body): array => [
    'comment_content' => $body,
    'comment_author' => 'someone',
    'comment_author_email' => 'someone@example.com',
];

it('logs an ordinary comment without changing its approval', function () use ($comment): void {
    $env = WpEnv::boot([ 'observation_mode' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 1.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.70';

    $data = $comment('Thanks, this was useful.');
    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment($data);

    expect($scanner->filter_comment_approved(1, $data))->toBe(1);

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['status'])->toBe('safe');
    expect($rows[0]['raw_score'])->toBe(1.0);
    expect($rows[0]['spam_score'])->toEqualWithDelta(1.0 / 30.0, 0.0001);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
    expect($rows[0]['proposed_action'])->toBe(Spamtroll_Verdict::PROPOSAL_APPROVE);
});

it('logs a suspicious comment as a proposal to hold it, and publishes nothing new', function () use ($comment): void {
    $env = WpEnv::boot([ 'observation_mode' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.71';

    $data = $comment('A borderline comment');
    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment($data);

    expect($scanner->filter_comment_approved(1, $data))->toBe(1);

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['status'])->toBe('suspicious');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
    expect($rows[0]['proposed_action'])->toBe(Spamtroll_Verdict::PROPOSAL_HOLD);
});

it('logs a blocked comment as a proposal to mark it spam, and leaves it alone', function () use ($comment): void {
    $env = WpEnv::boot([ 'observation_mode' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.72';

    $data = $comment('Buy cheap watches at example.com');
    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment($data);

    expect($scanner->filter_comment_approved(1, $data))->toBe(1);

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['status'])->toBe('blocked');
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_ALLOW);
    expect($rows[0]['proposed_action'])->toBe(Spamtroll_Verdict::PROPOSAL_SPAM);
});

it('does not rescue an Akismet spam verdict while observing', function () use ($comment): void {
    $env = WpEnv::boot([ 'observation_mode' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.73';

    $data = $comment('a comment Akismet already rejected');
    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment($data);

    expect($scanner->filter_comment_approved('spam', $data))->toBe('spam');
});

it('enforces again when observation is switched off', function () use ($comment): void {
    $env = WpEnv::boot([ 'observation_mode' => 0 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.74';

    $data = $comment('Buy cheap watches at example.com');
    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment($data);

    expect($scanner->filter_comment_approved(1, $data))->toBe('spam');

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_BLOCK);
    expect($rows[0]['proposed_action'])->toBeNull();
});

it('keeps enforcing on an installation that predates the setting', function () use ($comment): void {
    // No observation_mode key at all: the state every existing site is in
    // until an administrator deliberately changes it.
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('suspicious', 8.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.75';

    $data = $comment('A borderline comment');
    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment($data);

    expect($scanner->filter_comment_approved(1, $data))->toBe(0);

    $rows = $env->loggedRows();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['action_taken'])->toBe(Spamtroll_Verdict::ACTION_MODERATE);
    expect($rows[0]['proposed_action'])->toBeNull();
});

it('leaves registration enforcement alone while observing comments', function (): void {
    $env = WpEnv::boot([ 'observation_mode' => 1 ]);
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('blocked', 30.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.77';

    $errors = new WP_Error();
    (new Spamtroll_Scanner())->check_registration($errors, 'labfixturebad', 'bad@example.com');

    // Observation is a comment-moderation dry run; rejecting an account is
    // not a moderation action and stays enforced.
    expect($errors->get_error_codes())->toBe([ 'spamtroll_blocked' ]);
});

it('stays fail-open when the API errors during observation', function () use ($comment): void {
    $env = WpEnv::boot([ 'observation_mode' => 1 ]);
    $env->willRespond(new WpErrorStub('cURL error 28: Operation timed out after 3001 milliseconds'), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.76';

    $data = $comment('a comment during an outage');
    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment($data);

    expect($scanner->filter_comment_approved(1, $data))->toBe(1);
    expect($env->requestCount())->toBe(1);
    expect($env->loggedRows())->toBe([]);
    expect($env->lastVerdict()?->reason)->toBe(Spamtroll_Verdict::REASON_TRANSPORT_ERROR);
});
