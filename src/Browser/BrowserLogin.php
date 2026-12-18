<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Browser;

use CrossPeak\WpPest\Runtime\WpPest;

/**
 * Explicit login-form authentication for tests of WordPress login behaviour.
 */
final class BrowserLogin
{
    /** Log in through wp-login.php and return the page WordPress redirected to. */
    public static function as(WpPest $runtime, string $login, string $password): WpPage
    {
        return BrowserSession::visit($runtime, '/wp-login.php')
            ->fill('#user_login', $login)
            ->fill('#user_pass', $password)
            ->click('#wp-submit')
            ->waitForNavigationAwayFrom('/wp-login.php');
    }

    /** Open the home page in a new browser session that is not logged in. */
    public static function guest(WpPest $runtime): WpPage
    {
        return BrowserSession::visit($runtime, '/');
    }
}
