<?php

declare(strict_types=1);

use Spamtroll\Tests\Support\ApiFixtures;
use Spamtroll\Tests\Support\WpEnv;

/*
 * The API key must not leave the host it was issued for.
 *
 * wp_remote_request() follows five redirects by default, and Requests replays
 * the request headers on each hop — X-API-Key included. A redirect this
 * client never sees, from a hijacked DNS record or a compromised
 * intermediary, would hand the platform's key to whatever host answered.
 * Platform keys have no TTL, so the leak is permanent.
 *
 * There is no legitimate redirect on this API: every endpoint answers
 * directly. A 3xx is therefore something to fail open on, not to chase.
 */

it('never follows a redirect on a scan', function (): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.70';

    (new Spamtroll_Scanner())->check_comment([
        'comment_content' => 'hello there',
        'comment_author_email' => 'a@example.com',
    ]);

    expect($env->requests)->toHaveCount(1);
    expect($env->requests[0]['args']['redirection'])->toBe(0);
    expect($env->requests[0]['args']['headers']['X-API-Key'])->toBe('test-key');
});

it('never follows a redirect when sending feedback either', function (): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, [ 'success' => true, 'data' => [] ]), 2);

    (new Spamtroll_Feedback())->send('sub-abc-123', 'spam');

    expect($env->requests[0]['args']['redirection'])->toBe(0);
});

it('caps how much of a misrouted response it will read', function (): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::json(200, ApiFixtures::verdictBody('safe', 0.0)), 2);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.71';

    (new Spamtroll_Scanner())->check_comment([
        'comment_content' => 'hello there',
        'comment_author_email' => 'a@example.com',
    ]);

    expect($env->requests[0]['args']['limit_response_size'])
        ->toBe(Spamtroll_Wp_Http_Client::MAX_RESPONSE_BYTES);
});

it('fails open on a redirect rather than chasing it', function (): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::wpResponse(302, '', [ 'location' => 'https://evil.example/scan' ]), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.72';

    $commentdata = [ 'comment_content' => 'hello there', 'comment_author_email' => 'a@example.com' ];
    $scanner = new Spamtroll_Scanner();

    expect($scanner->check_comment($commentdata))->toBe($commentdata);
    expect($scanner->filter_comment_approved(1, $commentdata))->toBe(1);
    expect($env->lastVerdict()->reason)->toBe(Spamtroll_Verdict::REASON_REDIRECTED);
});

it('names every redirect status as a redirect', function (int $status): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::wpResponse($status, '', [ 'location' => 'https://api.spamtroll.io/api/v1/scan/check' ]), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.73';

    (new Spamtroll_Scanner())->check_comment([
        'comment_content' => 'hello there ' . $status,
        'comment_author_email' => 'a@example.com',
    ]);

    expect($env->lastVerdict()->reason)->toBe(Spamtroll_Verdict::REASON_REDIRECTED);
    // One attempt. A redirect answers identically forever; retrying it buys
    // nothing and costs the visitor the wait.
    expect($env->requestCount())->toBe(1);
})->with([ 301, 302, 303, 307, 308 ]);

it('tells the admin which field to edit rather than blaming the network', function (): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::wpResponse(301, '', [ 'location' => 'https://api.spamtroll.io/api/v1/scan/check' ]), 3);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.74';

    (new Spamtroll_Scanner())->check_comment([
        'comment_content' => 'hello there',
        'comment_author_email' => 'a@example.com',
    ]);

    // A misconfigured URL is not "an unexpected answer from the API", and it
    // is not a captive portal either: it is permanent, and the person reading
    // the notice is the person who can fix it in ten seconds.
    expect(Spamtroll_Health::status()['state'])->toBe(Spamtroll_Health::STATE_REDIRECTED);
    expect(Spamtroll_Health::status()['state'])->not->toBe(Spamtroll_Health::STATE_API_ERROR);
    expect(Spamtroll_Health::describe()['severity'])->toBe('error');
    expect(Spamtroll_Health::describe()['body'])->toContain('API URL');
});

it('stops calling a redirecting URL after the first attempt', function (): void {
    $env = WpEnv::boot();
    $env->willRespond(ApiFixtures::wpResponse(301, '', [ 'location' => 'https://elsewhere.example/' ]), 6);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.75';

    $scanner = new Spamtroll_Scanner();
    $scanner->check_comment([ 'comment_content' => 'one', 'comment_author_email' => 'a@example.com' ]);
    $scanner->check_comment([ 'comment_content' => 'two', 'comment_author_email' => 'a@example.com' ]);

    // Not the three-strike transport rule: the setting is wrong and will
    // answer identically until somebody edits it.
    expect($env->requestCount())->toBe(1);
});
