<?php

declare(strict_types=1);

/*
 * The one field-mapping rule every form adapter shares.
 *
 * Contact forms have no structured API of their own: the scanner receives
 * one content string plus an email and a name. The mapping is therefore the
 * place where a hidden token or a password could accidentally leave the
 * site, and where a name could end up scored as prose.
 */

it('concatenates text and textarea values in form order', function (): void {
    $submission = Spamtroll_Form_Submission::from_fields('test', [
        [ 'type' => Spamtroll_Form_Submission::TYPE_TEXT, 'name' => 'subject', 'value' => 'Hello' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_TEXTAREA, 'name' => 'message', 'value' => '  The body.  ' ],
    ]);

    expect($submission->content)->toBe("Hello\n\nThe body.");
});

it('takes the email and the name out of the content', function (): void {
    $submission = Spamtroll_Form_Submission::from_fields('test', [
        [ 'type' => Spamtroll_Form_Submission::TYPE_NAME, 'name' => 'your-name', 'value' => 'Jane Doe' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_EMAIL, 'name' => 'your-email', 'value' => 'jane@example.com' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_TEXTAREA, 'name' => 'your-message', 'value' => 'A question.' ],
    ]);

    expect($submission->content)->toBe('A question.');
    expect($submission->email)->toBe('jane@example.com');
    expect($submission->name)->toBe('Jane Doe');
});

it('ignores hidden, password, file, consent and payment fields', function (): void {
    $submission = Spamtroll_Form_Submission::from_fields('test', [
        [ 'type' => 'hidden', 'name' => 'token', 'value' => 'do-not-send' ],
        [ 'type' => 'password', 'name' => 'password', 'value' => 'hunter2' ],
        [ 'type' => 'file', 'name' => 'cv', 'value' => '/tmp/cv.pdf' ],
        [ 'type' => 'consent', 'name' => 'terms', 'value' => '1' ],
        [ 'type' => 'payment', 'name' => 'amount', 'value' => '10.00' ],
    ]);

    expect($submission->content)->toBe('');
    expect($submission->email)->toBe('');
    expect($submission->name)->toBe('');
    expect($submission->is_scannable())->toBeFalse();
});

it('skips blank values instead of creating empty paragraphs', function (): void {
    $submission = Spamtroll_Form_Submission::from_fields('test', [
        [ 'type' => Spamtroll_Form_Submission::TYPE_TEXT, 'name' => 'first', 'value' => 'One' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_TEXT, 'name' => 'blank', 'value' => '   ' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_TEXT, 'name' => 'second', 'value' => 'Two' ],
    ]);

    expect($submission->content)->toBe("One\n\nTwo");
});

it('keeps the first email and name when a form repeats the field', function (): void {
    $submission = Spamtroll_Form_Submission::from_fields('test', [
        [ 'type' => Spamtroll_Form_Submission::TYPE_NAME, 'name' => 'name', 'value' => 'First Person' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_NAME, 'name' => 'name-2', 'value' => 'Second Person' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_EMAIL, 'name' => 'email', 'value' => 'first@example.com' ],
        [ 'type' => Spamtroll_Form_Submission::TYPE_EMAIL, 'name' => 'email-2', 'value' => 'second@example.com' ],
    ]);

    expect($submission->name)->toBe('First Person');
    expect($submission->email)->toBe('first@example.com');
});

it('is not scannable with an email but no visible prose', function (): void {
    // A subscription form has nothing the API can classify. Sending the
    // email as content would score a field the visitor did not write, and an
    // empty content sends the API a 422.
    $submission = Spamtroll_Form_Submission::from_fields('test', [
        [ 'type' => Spamtroll_Form_Submission::TYPE_EMAIL, 'name' => 'email', 'value' => 'reader@example.com' ],
        [ 'type' => 'consent', 'name' => 'newsletter', 'value' => '1' ],
    ]);

    expect($submission->is_scannable())->toBeFalse();
});
