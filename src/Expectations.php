<?php

declare(strict_types=1);

namespace CrossPeak\WpPest;

use Pest\Expectation;
use PHPUnit\Framework\Assert;

/**
 * WordPress-specific Pest expectations, registered when wp-pest boots as a Pest plugin.
 */
final class Expectations
{
    public static function register(): void
    {
        if (! function_exists('expect')) {
            return;
        }

        \expect()->extend('toBeWpError', function (?string $code = null): Expectation {
            /** @var Expectation<mixed> $this */
            $value = $this->value;
            $isError = is_object($value) && is_a($value, 'WP_Error');

            Assert::assertTrue($isError, 'Failed asserting that '.Expectations::describe($value).' is a WP_Error.');

            if ($code !== null) {
                /** @var object{get_error_codes: callable} $value */
                $codes = $value->get_error_codes();
                Assert::assertContains($code, $codes, sprintf(
                    'Failed asserting that the WP_Error has code "%s"; it has %s.',
                    $code,
                    $codes === [] ? 'no codes' : '"'.implode('", "', $codes).'"',
                ));
            }

            return $this;
        });
    }

    /** @internal */
    public static function describe(mixed $value): string
    {
        return is_object($value) ? 'an instance of '.$value::class : var_export($value, true);
    }
}
