<?php

declare(strict_types=1);

namespace CrossPeak\WpPest;

use CrossPeak\WpPest\Browser\WpPage;
use CrossPeak\WpPest\Runtime\AdminScreen;
use CrossPeak\WpPest\Runtime\Factory;
use CrossPeak\WpPest\Runtime\Requirements;
use CrossPeak\WpPest\Runtime\ResponseCapture;
use CrossPeak\WpPest\Runtime\SandboxEvaluator;
use CrossPeak\WpPest\Runtime\ScopedFilter;
use JsonException;
use LogicException;
use Pest\Browser\Configuration;
use RuntimeException;

/**
 * Evaluate PHP in the active wp-pest plugin sandbox and return its JSON-compatible result.
 *
 * The supplied code runs inside a closure with $args and the WordPress database global available.
 * Return a scalar or array from the code to receive it in the test process.
 *
 * @param  array<array-key, mixed>  $arguments  JSON-compatible input exposed as $args.
 *
 * @throws JsonException When arguments cannot be encoded or the response cannot be decoded.
 * @throws RuntimeException When sandbox execution fails or WP-CLI does not return result markers.
 */
function wpEval(string $code, array $arguments = []): mixed
{
    return (new SandboxEvaluator(wp_pest()->wpCli(...)))->evaluate($code, $arguments);
}

/**
 * Require a plugin-local PHP fixture inside the active sandbox with $args and $wpdb available.
 *
 * The file executes from the sandbox's plugin directory, preserving __DIR__ and relative includes.
 * Return a JSON-compatible value from the fixture to receive it in the test process.
 *
 * @param  array<array-key, mixed>  $arguments
 */
function wpEvalFile(string $path, array $arguments = []): mixed
{
    $runtime = wp_pest();
    $pluginPath = $runtime->pluginPath();
    if ($runtime->target() !== 'plugin' || $pluginPath === null) {
        throw new LogicException('wpEvalFile() requires a plugin browser sandbox.');
    }

    return (new SandboxEvaluator($runtime->wpCli(...)))->evaluateFile($path, $arguments, $pluginPath);
}

/**
 * Log in to the active browser sandbox through wp-login.php as any user.
 *
 * Users created with wpCreateUser() share the default password. The returned
 * page is wherever WordPress redirected after login (for example the
 * dashboard, or a plugin's account page for customers).
 *
 * @return WpPage The Pest Browser page, allowing further chained interactions.
 *
 * @throws LogicException When Pest Browser or a plugin browser sandbox is unavailable.
 */
function loginAs(string $login, string $password = 'password'): WpPage
{
    if (! class_exists(Configuration::class)) {
        throw new LogicException('loginAs() requires pestphp/pest-plugin-browser.');
    }

    $runtime = wp_pest();

    if ($runtime->target() !== 'plugin') {
        throw new LogicException('loginAs() is only available for wp-pest plugin browser sandboxes.');
    }

    $visit = 'visit';

    return (new WpPage(
        $visit($runtime->urlFor('/wp-login.php')),
        static fn (string $path): string => wp_pest()->urlFor($path),
    ))
        ->fill('#user_login', $login)
        ->fill('#user_pass', $password)
        ->click('#wp-submit')
        ->waitForNavigationAwayFrom('/wp-login.php');
}

/**
 * Log in to the active browser sandbox as its seeded administrator (admin / password).
 *
 * @return WpPage The dashboard page, allowing further chained interactions.
 */
function loginAsAdmin(): WpPage
{
    return loginAs('admin')
        ->assertPathBeginsWith('/wp-admin')
        ->assertSee('Dashboard');
}

/**
 * Create a user in the active browser sandbox and return its credentials.
 *
 * The password defaults to "password", matching loginAs(). Additional
 * wp_insert_user() fields and user meta (under "meta") may be supplied.
 *
 * @param  array<string, mixed>  $data
 * @return array{id: int, login: string, password: string, email: string}
 */
function wpCreateUser(string $role = 'subscriber', array $data = []): array
{
    /** @var array{id: int, login: string, password: string, email: string} */
    return wpEval(<<<'PHP'
        $meta = $args['data']['meta'] ?? [];
        unset($args['data']['meta']);
        $login = $args['data']['user_login'] ?? 'user_'.wp_generate_password(8, false);
        $user = array_merge([
            'user_login' => $login,
            'user_pass' => 'password',
            'user_email' => $login.'@example.test',
            'role' => $args['role'],
        ], $args['data']);
        $id = wp_insert_user($user);
        if (is_wp_error($id)) {
            throw new RuntimeException($id->get_error_message());
        }
        foreach ($meta as $key => $value) {
            update_user_meta($id, $key, $value);
        }

        return ['id' => $id, 'login' => $user['user_login'], 'password' => $user['user_pass'], 'email' => $user['user_email']];
        PHP, ['role' => $role, 'data' => $data]);
}

/**
 * Access lightweight WordPress data factories for code tests.
 */
function factory(): Factory
{
    return wp_pest()->factory();
}

/**
 * Create and authenticate an administrator for a code test.
 */
function actingAsAdministrator(): int
{
    return wp_pest()->actingAsAdministrator();
}

/** Capture printed output, closing any buffers opened by the callback on failure. */
function captureOutput(callable $callback): string
{
    $level = ob_get_level();
    ob_start();
    try {
        $callback();
        while (ob_get_level() > $level + 1) {
            if (! ob_end_flush()) {
                throw new RuntimeException('The callback opened an output buffer that cannot be removed.');
            }
        }
        if (ob_get_level() !== $level + 1) {
            throw new RuntimeException('The callback closed the captureOutput() buffer.');
        }

        return (string) ob_get_contents();
    } finally {
        while (ob_get_level() > $level) {
            if (! ob_end_clean()) {
                break;
            }
        }
    }
}

/** Set an admin screen for this test, or restore it after the supplied callback. */
function onAdminScreen(string $screen, ?callable $callback = null): mixed
{
    return AdminScreen::run($screen, $callback);
}

/** Run a callback with terminating wp_die() calls converted to WpDieException. */
function interceptWpDie(callable $callback): mixed
{
    return ResponseCapture::intercept($callback);
}

/** Capture an AJAX callback's output, JSON, status, and wp_die() termination. */
function captureAjax(callable $callback): AjaxResponse
{
    return ResponseCapture::ajax($callback);
}

/** Authenticate an existing user in the code-test process. */
function actingAs(int|object $user): int
{
    return wp_pest()->actingAs($user);
}

/** Create and authenticate a user with an installed WordPress role. */
function actingAsRole(string $role): int
{
    return wp_pest()->actingAsRole($role);
}

/** Clear the current code-test user. */
function actingAsGuest(): void
{
    wp_pest()->actingAsGuest();
}

/** Restore a hook's original callbacks immediately after the callback, including on failure. */
function withFilter(string $hook, callable $filter, callable $callback, int $priority = 10, int $acceptedArgs = 1): mixed
{
    return ScopedFilter::run($hook, $filter, $callback, $priority, $acceptedArgs);
}

/** Capture attempted wp_mail calls and simulate success without invoking a mail transport. */
function captureMail(callable $callback): MailRecorder
{
    $messages = [];
    withFilter('pre_wp_mail', static function ($result, array $attributes) use (&$messages): bool {
        $messages[] = new MailMessage($attributes);

        return true;
    }, $callback, PHP_INT_MAX, 2);

    return new MailRecorder($messages);
}

/** Check actual runtime requirements, skipping intentional matrix mismatches.
 * @param  array<int|string, string|null>  $plugins  Slugs or slug => version comparison pairs.
 */
function requireEnvironment(array $plugins = [], ?string $wordpress = null, ?string $php = null, ?string $database = null, string $context = 'auto'): Environment
{
    return Requirements::check(wp_pest(), $plugins, $wordpress, $php, $database, $context);
}
