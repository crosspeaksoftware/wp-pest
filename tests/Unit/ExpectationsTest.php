<?php

declare(strict_types=1);

use CrossPeak\WpPest\Expectations;
use PHPUnit\Framework\ExpectationFailedException;

beforeEach(function (): void {
    if (! class_exists('WP_Error')) {
        eval('class WP_Error { public function __construct(private string $code = "", private string $message = "") {} public function get_error_codes(): array { return $this->code === "" ? [] : [$this->code]; } }');
    }
    Expectations::register();
});

it('passes for a WP_Error with the expected code', function (): void {
    expect(new WP_Error('invalid_email', 'Invalid email.'))
        ->toBeWpError()
        ->toBeWpError('invalid_email');
});

it('names the value when it is not a WP_Error', function (): void {
    expect(fn () => expect(42)->toBeWpError())
        ->toThrow(ExpectationFailedException::class, 'Failed asserting that 42 is a WP_Error.');
});

it('lists the actual codes when the code does not match', function (): void {
    expect(fn () => expect(new WP_Error('invalid_email'))->toBeWpError('existing_user_login'))
        ->toThrow(ExpectationFailedException::class, 'has code "existing_user_login"; it has "invalid_email"');
});

it('supports negation', function (): void {
    expect(7)->not->toBeWpError();
});
