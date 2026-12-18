<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Browser;

use CrossPeak\WpPest\Runtime\SandboxEvaluator;
use CrossPeak\WpPest\Runtime\WpPest;
use InvalidArgumentException;
use LogicException;
use Pest\Browser\Configuration;

/** Browser contexts authenticated with WordPress-generated session cookies. */
final class BrowserSession
{
    /** Authenticate an existing sandbox user without submitting the login form. */
    public static function as(WpPest $runtime, string $login, string $path = '/'): WpPage
    {
        self::assertAvailable($runtime);
        $url = $runtime->urlFor('/');
        $cookies = (new SandboxEvaluator($runtime->wpCli(...)))->evaluate(<<<'PHP'
$user = get_user_by('login', $args['login']);
if (! $user) {
    return null;
}
$expiration = time() + HOUR_IN_SECONDS;
$token = WP_Session_Tokens::get_instance($user->ID)->create($expiration);
$secure = $args['secure'];

return [
    [
        'name' => $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE,
        'value' => wp_generate_auth_cookie($user->ID, $expiration, $secure ? 'secure_auth' : 'auth', $token),
        'url' => $args['url'],
        'secure' => $secure,
        'httpOnly' => true,
        'sameSite' => 'Lax',
    ],
    [
        'name' => LOGGED_IN_COOKIE,
        'value' => wp_generate_auth_cookie($user->ID, $expiration, 'logged_in', $token),
        'url' => $args['url'],
        'secure' => $secure,
        'httpOnly' => true,
        'sameSite' => 'Lax',
    ],
];
PHP, ['login' => $login, 'url' => $url, 'secure' => parse_url($url, PHP_URL_SCHEME) === 'https']);

        if (! is_array($cookies)) {
            throw new InvalidArgumentException('The requested WordPress user does not exist in the browser sandbox.');
        }

        return self::visit($runtime, $path, $cookies);
    }

    /**
     * Open a fresh browser context, optionally with authentication cookies.
     *
     * @param  list<array<string, mixed>>  $cookies
     */
    public static function visit(WpPest $runtime, string $path, array $cookies = []): WpPage
    {
        self::assertAvailable($runtime);
        $visit = 'visit';
        $page = $visit($runtime->urlFor($path));
        if ($cookies !== []) {
            $page = $page->withCookies($cookies);
        }

        return new WpPage($page, static fn (string $path): string => $runtime->urlFor($path));
    }

    private static function assertAvailable(WpPest $runtime): void
    {
        if (! class_exists(Configuration::class)) {
            throw new LogicException('Browser authentication requires pestphp/pest-plugin-browser.');
        }
        if ($runtime->target() !== 'plugin') {
            throw new LogicException('Browser authentication requires a wp-pest plugin browser sandbox.');
        }
    }
}
