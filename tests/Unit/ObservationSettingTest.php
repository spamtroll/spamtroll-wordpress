<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use Spamtroll\Tests\Support\WpEnv;

/*
 * T-219 — the setting itself.
 *
 * Observation mode must be off for a site that has never saved it, must
 * survive a settings save as an actual on/off value, and must appear on the
 * Detection Settings screen. The scanner's behaviour is covered separately in
 * tests/Regression/ObservationModeTest.php.
 */

beforeEach(function (): void {
    Functions\when('wp_roles')->alias(static function () {
        $roles = new stdClass();
        $roles->roles = [
            'administrator' => [ 'name' => 'Administrator' ],
            'editor' => [ 'name' => 'Editor' ],
        ];
        return $roles;
    });
});

it('is off when the option has never contained the key', function (): void {
    WpEnv::boot();

    expect(Spamtroll_Settings::bool('observation_mode'))->toBeFalse();
});

it('stores an explicit on or off value on save', function (): void {
    $env = WpEnv::boot();
    $admin = new Spamtroll_Admin();

    $on = $admin->sanitize_settings([ 'observation_mode' => '1' ]);
    expect($on['observation_mode'])->toBe(1);

    $env->options[ Spamtroll_Settings::OPTION_KEY ] = $on;
    expect(Spamtroll_Settings::bool('observation_mode'))->toBeTrue();

    $off = $admin->sanitize_settings([]);
    expect($off['observation_mode'])->toBe(0);

    $env->options[ Spamtroll_Settings::OPTION_KEY ] = $off;
    expect(Spamtroll_Settings::bool('observation_mode'))->toBeFalse();
});

it('puts the observation field on the Detection Settings screen', function (): void {
    WpEnv::boot();
    Functions\when('register_setting')->justReturn(null);
    Functions\when('add_settings_section')->justReturn(null);

    $fields = [];
    Functions\when('add_settings_field')->alias(
        static function (string $id, string $title, $callback, string $page, string $section) use (&$fields): void {
            unset($title, $callback);
            $fields[ $id ] = [ $page, $section ];
        },
    );

    (new Spamtroll_Admin())->register_settings();

    expect($fields)->toHaveKey('observation_mode');
    expect($fields['observation_mode'])->toBe([ 'spamtroll', 'spamtroll_detection' ]);
});
