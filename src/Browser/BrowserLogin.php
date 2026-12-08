<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Browser;

use CrossPeak\WpPest\Runtime\WpPest;
use LogicException;
use Pest\Browser\Configuration;

/**
 * The browser side of the actingAs*() helpers: real logins through wp-login.php
 * in the plugin browser sandbox.
 */
final class BrowserLogin
{
    /** Log in through wp-login.php and return the page WordPress redirected to. */
    public static function as(WpPest $runtime, string $login, string $password): WpPage
    {
        return self::visit($runtime, '/wp-login.php')
            ->fill('#user_login', $login)
            ->fill('#user_pass', $password)
            ->click('#wp-submit')
            ->waitForNavigationAwayFrom('/wp-login.php');
    }

    /** Open the home page in a new browser session that is not logged in. */
    public static function guest(WpPest $runtime): WpPage
    {
        return self::visit($runtime, '/');
    }

    private static function visit(WpPest $runtime, string $path): WpPage
    {
        if (! class_exists(Configuration::class)) {
            throw new LogicException('Logging in from a browser test requires pestphp/pest-plugin-browser.');
        }

        if ($runtime->target() !== 'plugin') {
            throw new LogicException('Logging in from a browser test requires a wp-pest plugin browser sandbox.');
        }

        $visit = 'visit';

        return new WpPage(
            $visit($runtime->urlFor($path)),
            static fn (string $path): string => $runtime->urlFor($path),
        );
    }
}
