<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Support;

/**
 * Reports slow setup steps (downloading WordPress, installing fixtures,
 * starting browser sandboxes) so a first run is not silent for minutes.
 *
 * Lines go to STDERR, prefixed with "wp-pest:", and are only written when a
 * step actually runs: cached runs stay quiet.
 */
final class Progress
{
    /** @var resource|null */
    private static $stream = null;

    private static bool $silenced = false;

    /** Report a step that is starting and return its start time for done(). */
    public static function step(string $message): float
    {
        self::write($message.'...');

        return microtime(true);
    }

    /** Report a finished step with the seconds it took since step(). */
    public static function done(string $message, float $started): void
    {
        self::write(sprintf('%s (%.1fs)', $message, microtime(true) - $started));
    }

    /**
     * Send progress to a stream instead of STDERR, or silence it with null.
     *
     * @param  resource|null  $stream
     */
    public static function writeTo($stream): void
    {
        self::$stream = $stream;
        self::$silenced = $stream === null;
    }

    private static function write(string $line): void
    {
        if (self::$silenced) {
            return;
        }

        $stream = self::$stream ?? (defined('STDERR') ? STDERR : null);
        if ($stream !== null) {
            fwrite($stream, 'wp-pest: '.$line.PHP_EOL);
        }
    }
}
