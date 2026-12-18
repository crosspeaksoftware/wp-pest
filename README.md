# crosspeak/wp-pest

Pest tooling for testing WordPress sites and plugins.

## Modes

The package uses two independent settings instead of four hard-coded modes:

- `target`: `site` or `plugin`
- `tests`: `code`, `browser`, or both

That supports these common runs:

- Existing site browser tests: `target=site`, `tests=['browser']`, with `site.url`.
- Existing site code tests: `target=site`, `tests=['code']`, with auto-detected or configured `site.path`.
- Plugin code tests: `target=plugin`, `tests=['code']`, with `plugin.path`.
- Plugin browser tests: `target=plugin`, `tests=['browser']`, with Docker sandboxes generated from the matrix.

## Install

```bash
composer require --dev crosspeak/wp-pest
vendor/bin/wp-pest init --target=plugin   # or --target=site for a full WordPress site
vendor/bin/pest
```

Browser tests need a few more pieces. Pest Browser drives Chromium through
Playwright (a Node package), and the local sandbox installs WordPress with WP-CLI:

```bash
composer require --dev pestphp/pest-plugin-browser wp-cli/wp-cli-bundle
npm install --save-dev playwright
npx playwright install chromium
vendor/bin/wp-pest doctor   # checks PHP's sockets extension, Playwright, WP-CLI and the database
```

Use `wp-cli/wp-cli-bundle` 3.x or later: 2.x conflicts with the Symfony Process
version that Pest requires.

By default, `init` creates a site-mode config for a full WordPress site. You can also be explicit:

```bash
vendor/bin/wp-pest init --target=site
```

Use plugin mode when installing into a plugin repository:

```bash
vendor/bin/wp-pest init --target=plugin
```

Generate a code-only plugin setup and install a dependency in one command:

```bash
vendor/bin/wp-pest init --target=plugin --tests=code --dependency=woocommerce
```

`--tests` accepts `code`, `browser`, or `code,browser`. Browser examples and
configuration are only generated when browser tests are selected.

`init` creates example tests for the selected target:

- `tests/Code/SiteTest.php` and `tests/Browser/SiteTest.php` for site mode.
- `tests/Code/PluginTest.php` and `tests/Browser/PluginTest.php` for plugin mode.

Run the generated code and browser tests with:

```bash
vendor/bin/pest
vendor/bin/pest --testsuite=Code
vendor/bin/pest --testsuite=Browser
```

For plugin browser tests, `vendor/bin/pest --testsuite=Browser` automatically starts and stops the first generated matrix sandbox. Test runs remove the selected sandbox's WordPress and database volumes before setup so every run starts from a clean installation. The exact WordPress core and dependency plugin packages remain cached in the matrix fixture and are copied into the fresh runtime volume, avoiding repeat downloads after the first run. Use `vendor/bin/wp-pest run --matrix=<name> --testsuite=Browser` to run against a particular combination, or `--matrix=all` to run every combination. Manual `sandbox:start` remains non-destructive; use `sandbox:reset` when you explicitly want to recreate a manually managed sandbox.

Plugin browser tests use an automatic sandbox driver by default. A normal current-PHP/SQLite-compatible run uses the local sandbox; explicit MariaDB requirements, multiple PHP versions, or an explicit Docker selection use Docker. You can override the selection:

```bash
WP_PEST_SANDBOX=local vendor/bin/wp-pest run --matrix=<name> --testsuite=Browser
WP_PEST_SANDBOX=docker vendor/bin/wp-pest run --matrix=<name> --testsuite=Browser
```

The local driver copies the cached WordPress fixture (and copies it again whenever the fixture changes), uses the configured database driver (SQLite by default, see [MySQL / MariaDB](#mysql--mariadb)), runs PHP's built-in server, and executes WP-CLI locally. Dependencies and the plugin under test are activated in a single WP-CLI call. PHP notices are written to `debug.log` in the sandbox directory instead of being displayed, because WordPress refuses plugin activations that print output. It requires PHP CLI, the SQLite extension (or `mysqli` for MySQL), WP-CLI, and the browser test dependencies. A project-local WP-CLI (`composer require --dev wp-cli/wp-cli-bundle`) is preferred over a global `wp` and runs with the PHP that runs Pest; `--allow-root` is added automatically when running as root, as CI containers often do. Set `sandbox.driver` to `local`, `docker`, or `auto` in `tests/wp-pest.php`; `WP_PEST_SANDBOX` takes precedence over that setting.

The generated `tests/Pest.php` calls `wp_pest()->boot()`, which loads WordPress before Code test files are discovered (Browser-only runs skip it) and raises Pest Browser's default wait timeout from five seconds to one minute. Call `pest()->browser()->timeout()` after it to pick another timeout. If WordPress cannot be found, `boot()` fails with the path it tried.
The generated browser tests assert that the page source includes a document body and that there are no JavaScript errors.

Browser tests for plugin targets can run WP-CLI inside the active matrix sandbox and capture its standard output. Pass each argument separately so commands and PHP snippets are escaped safely:

```php
$formId = wp_pest()->wpCli([
    'eval',
    '$form_id = GFAPI::add_form(["title" => "Test Form"]); echo $form_id;',
]);
```

This is useful for seeding browser fixtures and inspecting raw WordPress or plugin database state after UI interactions.

For browser tests, wp-pest also provides namespaced helpers for the common sandbox operations:

```php
use function CrossPeak\WpPest\{actingAsAdmin, wpEval};

$form = wpEval(<<<'PHP'
$form_id = GFAPI::add_form(['title' => 'Test Form']);
$page_id = wp_insert_post([
    'post_title' => 'Test Form',
    'post_content' => '[gravityform id="'.$form_id.'" title="false"]',
    'post_status' => 'publish',
    'post_type' => 'page',
]);

return ['form_id' => $form_id, 'path' => wp_make_link_relative(get_permalink($page_id))];
PHP);

visit($form['path'])->assertSee('Test Form');
actingAsAdmin()->navigate('/wp-admin/plugins.php')->assertSee('Plugins');
```

Pass data separately from PHP source; it is exposed as `$args` inside the sandbox:

```php
use function CrossPeak\WpPest\{wpEval, wpEvalFile};

$name = wpEval('return get_option($args["option"]);', ['option' => 'blogname']);

$page = wpEvalFile(__DIR__.'/fixtures/create-page.php', [
    'title' => 'A page with "quotes" and Unicode 東京',
]);
visit($page['path'])->assertSee($page['title']);
```

The fixture `tests/fixtures/create-page.php` contains ordinary PHP:

```php
<?php

$id = wp_insert_post([
    'post_title' => $args['title'],
    'post_type' => 'page',
    'post_status' => 'publish',
], true);
if (is_wp_error($id)) {
    throw new RuntimeException($id->get_error_message());
}

return [
    'id' => $id,
    'title' => get_the_title($id),
    'path' => wp_make_link_relative(get_permalink($id)),
];
```

`wpEvalFile()` accepts a readable file inside the plugin under test. Absolute paths
and paths relative to Pest's working directory are supported. The corresponding
file is required from the sandbox's plugin copy in both local and Docker drivers,
so `__FILE__`, `__DIR__`, relative includes, and PHP error locations refer to the
fixture in that sandbox. Local sandboxes copy files at startup; restart the sandbox
after editing a fixture during a manually managed session. Fixture files should
explicitly return their result (`require` otherwise returns `1`).

Both helpers expose `$args` and the WordPress `$wpdb` global. Arguments and return
values must be JSON-compatible; objects cross the boundary as associative arrays.
Use arrays and scalar values rather than PHP services or closures. Resources,
recursive data, non-finite numbers, and invalid UTF-8 produce JSON encoding errors. Fixture output and plugin output are ignored around the
returned result. Existing single-argument `wpEval($code)` calls remain supported.

`wpEval()` runs the provided PHP body in the active plugin sandbox with `$wpdb` available and returns its JSON-compatible result. The WordPress site runs in a separate Docker/PHP process, unlike a Laravel app booted inside Pest's process, so WordPress objects and services cannot be used directly in the test process. `wpEval()` and `wpEvalFile()` are the RPC boundary for setup and inspection; keep returned values JSON-compatible and use `wp_pest()->wpCli()` when full WP-CLI output or a non-PHP CLI command is needed. These helpers require the optional Pest Browser plugin when used.

### Browser helpers

```php
use function CrossPeak\WpPest\{actingAs, actingAsAdmin, loginAs, wpCreateUser};

$customer = wpCreateUser('customer', ['first_name' => 'Ada', 'meta' => ['billing_city' => 'Boston']]);

actingAs($customer)                  // creates an authenticated browser session
    ->navigate('/my-account/')
    ->acceptDialogs()                // confirm() returns true from here on
    ->click('.delete-address')
    ->assertSee('Address deleted');

actingAsAdmin()->navigate('/wp-admin/plugins.php')->assertSee('Plugins');

// Exercise login-form behaviour explicitly when that is what the test covers.
loginAs($customer['login'], $customer['password'])->assertPathBeginsWith('/my-account');
```

- The `actingAs*()` helpers are the same functions Code tests use (see [Authentication](#authentication)). In a Browser test they create a WordPress session token and authentication cookies in a fresh browser context. `actingAs()` and `actingAsRole()` open the home page; `actingAsAdmin()` opens and checks the dashboard. Relative paths resolve against the sandbox. Passwords and login-form redirects are not involved.
- `loginAs($login, $password = 'password')` submits `wp-login.php` and returns the page WordPress redirects to. Use it for login-form behaviour, credential validation, login hooks, or login redirects. It is available only in Browser tests.
- `wpCreateUser($role, $data)` creates a user in the sandbox and returns its `id`, `login`, `password` and `email`. `$data` accepts `wp_insert_user()` fields plus a `meta` array.
- `acceptDialogs()` makes `confirm()` return true, `prompt()` return its default and `alert()` return immediately, on the current page and on every page loaded later. Pest Browser dismisses dialogs, so "Are you sure?" actions are silently cancelled without it.

Browser tests are not wrapped in a database transaction: the site runs in a separate process. Records created with `wpEval()` or `wpCreateUser()` persist until the sandbox is reset at the start of the next run, so give them unique names or look them up instead of assuming an empty site.

For plugin Code tests, the first run creates a real WordPress fixture under `<system-temp>/wp-pest-<project-hash>/fixtures`, backed by the WordPress SQLite integration so no external database service is required. Fixtures are cached separately for each project outside the plugin source tree, so symlinked plugins cannot cause WordPress to misidentify dependency paths. System temporary-directory cleanup may evict this cache; the next run recreates it. The fixture installs Twenty Twenty-Five from WordPress.org as its default theme, WordPress is installed, and the plugin under test is loaded before the Code suite runs.

Dependency plugins and the plugin under test are activated while the fixture is
prepared, then the fixture completes one normal WordPress request so deferred
installation work is ready before Pest starts. The Pest process loads plugins
through WordPress's normal lifecycle, so `plugins_loaded`, `after_setup_theme`,
and `init` callbacks run at their expected times. Set `plugins.activate` to
`false` to mark plugins active without invoking activation hooks.

Generated Code suites extend `CrossPeak\WpPest\WordPressTestCase`. Existing suites
can enable the same lifecycle in `tests/Pest.php`:

```php
wp_pest()->boot();

pest()->extend(\CrossPeak\WpPest\WordPressTestCase::class)->in('Code');
```

Remove any existing `beginDatabaseTransaction()` / `rollbackDatabaseTransaction()`
hooks when adopting this test case. It starts a transaction before Pest's
`beforeEach` hooks and rolls it back after `afterEach` hooks, even when a test or
cleanup callback fails. It also flushes the object cache and restores request
variables, hooks and action counts, the current user and screen, query globals,
admin menu globals, and script/style registries to their pre-test state.

### MySQL / MariaDB

Code fixtures use SQLite by default. Set `database.driver` to `mysql` to install
the fixture into a MySQL or MariaDB server instead, for example a CI database
service. wp-pest still downloads WordPress and dependencies, writes the fixture's
`wp-config.php`, installs WordPress, and activates plugins; only the database changes.

```php
'database' => [
    'driver' => 'mysql', // Default: 'sqlite'.
    'mysql' => [
        'host' => '127.0.0.1',   // Also host:port or host:/path/to/socket.
        'name' => 'wp_pest',     // Created when missing and the user may create it.
        'user' => 'root',
        'password' => '',
        'prefix' => 'wp_',
        'charset' => 'utf8mb4',
        'collate' => '',
    ],
],
```

Every value can be overridden with an environment variable, so a project can keep
SQLite locally and switch to a database service only in CI:

```yaml
services:
  - mariadb:latest
variables:
  MYSQL_DATABASE: wordpress
  MYSQL_USER: wordpress
  MYSQL_PASSWORD: secret
  MYSQL_ROOT_PASSWORD: secret
  WP_PEST_DB_DRIVER: mysql
  WP_PEST_DB_HOST: mariadb
  WP_PEST_DB_NAME: wordpress
  WP_PEST_DB_USER: wordpress
  WP_PEST_DB_PASSWORD: secret
```

Use a dedicated database: wp-pest drops every table with the configured prefix
when the plugin under test, its dependencies, constants, or the target database
change, then reinstalls WordPress. Tests run inside transactions as with SQLite, and
`wp_pest()->environment()->database` reports `mysql` or `mariadb`. MySQL fixtures are
cached in their own `<matrix>--mysql` directory, separate from the SQLite fixture.
The `mysqli` PHP extension is required.

Local browser sandboxes follow the same setting. They install into the same database
with the table prefix `sandbox_<prefix>` (for example `sandbox_wp_`), so they never
collide with the Code fixture, and a fresh sandbox start drops only those tables. This
runs Code and Browser suites against a CI database service without Docker. Docker
browser sandboxes keep using `matrix.browser.database`.

Disable database rollback with `database.transactions` when a test intentionally
commits or manages its own database lifecycle. Request-state restoration and cache
flushing still run. MySQL DDL and explicit commits can escape a transaction;
those tests need their own database cleanup.

Plugin singleton/static state and filesystem writes need explicit cleanup. Register
callbacks as soon as you change that state; callbacks run in reverse order while
WordPress and the test transaction are still available:

```php
$this->deferCleanup(static function () use ($path): void {
    if (is_file($path)) {
        unlink($path);
    }
});
```

These helpers isolate in-process Code tests. Browser tests execute in a separate
WordPress process and continue to use the sandbox lifecycle. Disposable SQLite fixtures default to `MEMORY` journaling
and `synchronous=OFF`; both settings are configurable.

## Configuration

Create `tests/wp-pest.php`:

```php
<?php

return [
    'target' => 'plugin',
    'tests' => ['code', 'browser'],
    'plugins' => [
        'dependencies' => [
            '../shared/local-plugin',
        ],
        'activate' => true,
    ],
    'database' => [
        'transactions' => true,
        'sqlite' => [
            'journal_mode' => 'MEMORY',
            'synchronous' => 'OFF',
        ],
    ],
    'sandbox' => [
        'path' => '.wp-pest/sandboxes',
        'driver' => 'auto',
    ],
    'matrix' => [
        'wordpress' => ['^6.9', '^7.0'],
        'php' => ['8.4', '8.5'],
        'plugins' => [
            // WordPress.org releases are installed through WPackagist.
            'query-monitor' => ['3.19.0', '3.20.0'],
            // ZIP variants may point at plugins that are not on WPackagist.
            'premium-plugin' => [
                [
                    'version' => '1.2.3',
                    'url' => 'https://example.test/premium-plugin-1.2.3.zip',
                ],
                [
                    'version' => '1.3.0',
                    'url' => 'https://example.test/premium-plugin-1.3.0.zip',
                ],
            ],
        ],
        'profiles' => [
            'default' => [
                'tests' => ['code', 'browser'],
            ],
            'compatibility' => [
                'tests' => ['code'],
                'plugins' => ['woocommerce'],
                'groups' => ['woocommerce'],
            ],
        ],
        'exclude' => [
            [
                'wordpress' => '^6.9',
                'plugins' => ['premium-plugin' => '1.3.0'],
            ],
            [
                'profile' => 'compatibility',
                'plugins' => ['query-monitor' => '3.19.0'],
            ],
        ],
        'browser' => [
            'database' => 'mariadb:11',
            'port' => 8080,
        ],
        'max_combinations' => 100,
    ],
];
```

For plugin targets, `plugin.path` defaults to the current directory. You may set it when the plugin under test is in another directory.

Plugin dependencies are installed and loaded before the plugin under test in both Code fixtures and browser sandboxes. Use a WordPress.org plugin slug, a local directory path, a ZIP URL, or an explicit array with `slug`, `version`, and `url` keys. Explicit ZIP definitions are recommended when the filename does not contain a reliable plugin slug and version.
Only configure ZIP URLs that you trust: the downloaded plugin code is loaded and executed during the test bootstrap.

Every WordPress value, PHP value, plugin-axis value, and profile is combined as a true Cartesian product. The example starts with 2 × 2 × 2 × 2 × 2 = 32 candidates and then applies the partial-match exclusion rules. `max_combinations` is checked after exclusions. Global `plugins.dependencies` are inherited by every profile; set `inherit_plugins` to `false`, add profile-only `plugins`, or remove inherited plugins with `exclude_plugins` when a compatibility suite needs a different environment.

The PHP process running Pest remains controlled by your CI job. Browser sandboxes may additionally define `matrix.php` as a list of PHP major.minor versions; each value becomes a matrix axis and selects the matching `wordpress:phpX.Y-apache` and `wordpress:cli-phpX.Y` images. If `matrix.php` is omitted, the current PHP minor is used. Code tests still execute in the PHP process running Pest.

Browser sandboxes use the official WordPress image for the selected PHP minor and then install the exact Composer-resolved WordPress matrix version into its shared volume. This avoids relying on Docker tags for every historical WordPress/PHP pairing.

## CLI

```bash
vendor/bin/wp-pest doctor
vendor/bin/pest
vendor/bin/pest --testsuite=Code
vendor/bin/pest --testsuite=Browser
vendor/bin/wp-pest matrix:list
vendor/bin/wp-pest run # first generated combination
vendor/bin/wp-pest run --matrix=all
vendor/bin/wp-pest run --matrix=default--wp-7.0--query-monitor-3.20.0--premium-plugin-1.3.0
vendor/bin/wp-pest run --matrix=all --testsuite=Browser --filter=checkout
vendor/bin/wp-pest sandbox:start default--wp-7.0--query-monitor-3.20.0--premium-plugin-1.3.0
vendor/bin/wp-pest sandbox:reset default--wp-7.0--query-monitor-3.20.0--premium-plugin-1.3.0
vendor/bin/wp-pest sandbox:destroy default--wp-7.0--query-monitor-3.20.0--premium-plugin-1.3.0
```

Select test types the way Pest does, with `--testsuite=Code`, `--testsuite=Browser`
or `tests/Code` and `tests/Browser` paths. Use `vendor/bin/pest` for a single
environment and `wp-pest run` to run against matrix combinations: `--matrix` is its
only option, and every other argument is passed to Pest. A combination whose
profile excludes the selected test type is skipped.

## Runtime helpers

```php
wp_pest()->target();
wp_pest()->hasCodeTests();
wp_pest()->hasBrowserTests();
wp_pest()->url();
wp_pest()->wordpressPath();
wp_pest()->pluginPath();
wp_pest()->matrixName();
wp_pest()->matrix();
wp_pest()->wpCli(['plugin', 'list']);
wp_pest()->phpVersion();
wp_pest()->phpVersionIs('>=8.3');
wp_pest()->wordpressVersion();
wp_pest()->wordpressVersionIs('>=6.9');
wp_pest()->hasPlugin('gravityforms');
wp_pest()->pluginVersion('gravityforms');
wp_pest()->pluginVersionIs('gravityforms', '>=2.10.5');
wp_pest()->boot(); // once, in tests/Pest.php
wp_pest()->factory()->user->create(['role' => 'editor']);
wp_pest()->actingAsAdmin();
```

Plugin fixtures can enforce WordPress options before the test process loads its
plugins and throughout each Code test. This is useful when plugin initialization
or a previous test changes an option value:

```php
'wordpress' => [
    'version' => '^6.5',
    'options' => [
        'woocommerce_checkout_company_field' => 'optional',
    ],
],
```

The same code-test helpers are available as namespaced functions:

```php
use function CrossPeak\WpPest\{actingAsAdmin, factory};

$customerId = factory()->user->create(['role' => 'customer']);
$administratorId = actingAsAdmin();
```

These Boolean helpers make version- or dependency-specific skips straightforward:

```php
test('integrates with Gravity Forms', function (): void {
    if (! wp_pest()->hasPlugin('gravityforms')) {
        $this->markTestSkipped('Gravity Forms is not active in this matrix combination.');
    }

    // Compatibility assertions...
});
```

## Data factories and authentication

Factories create real WordPress records and return IDs. Each factory supports
`createAndGet()` for a WordPress object and `createMany($count, $attributes)` for a
list of IDs. Attributes override the defaults:

```php
use function CrossPeak\WpPest\{factory, actingAs, actingAsRole, actingAsGuest};

$post = factory()->post->createAndGet(['post_title' => 'Private submission']);
$pageId = factory()->page->create(['post_content' => '[my-form]']);
$draftIds = factory()->post->createMany(3, ['post_status' => 'draft']);
$tagId = factory()->term->create(['taxonomy' => 'post_tag', 'name' => 'Encrypted']);
$user = factory()->user->createAndGet(['role' => 'editor']);
$attachmentId = factory()->attachment->create(['post_parent' => $post->ID]);

actingAs($user); // Accepts a user ID, login, WP_User, or wpCreateUser() result.
actingAsRole('subscriber'); // Creates a new user with an installed role.
actingAsGuest();
```

Posts/pages default to published records; attachment records default to `inherit`
and `text/plain`; terms default to `category`; users default to `subscriber`.
Post/page/attachment attributes are raw values: do not call `wp_slash()` on them.
Bulk creation gives each record unique defaults; explicitly duplicated unique
attributes (such as user logins) still produce WordPress errors. Negative counts,
unknown authentication roles, and nonexistent users are rejected.

For a real attachment file, copy a readable fixture into WordPress uploads:

```php
$id = factory()->attachment->createFromFile(__DIR__.'/fixtures/photo.png', [
    'post_parent' => $post->ID,
]);
$this->deferCleanup(static fn () => wp_delete_attachment($id, true));
```

The original fixture is preserved. WordPress generates attachment metadata; register
cleanup before the database rollback so uploaded files and generated image sizes
are deleted too. Database transactions alone cannot remove files. Creating an
attachment with `create()` only makes a record and does not copy a file.

### Authentication

The four `actingAs*()` helpers work in Code and Browser tests. wp-pest picks the behaviour
from where the calling test lives (`tests/Code` or `tests/Browser`, the same
detection `requireEnvironment()` uses):

| Helper | Code test | Browser test |
| --- | --- | --- |
| `actingAs($user)` | Sets the current user; returns its ID. | Creates an authenticated session and opens the home page. |
| `actingAsRole($role)` | Creates a user with the role and sets it. | Creates the user in the sandbox and opens an authenticated home page. |
| `actingAsAdmin()` | Reuses the seeded `admin` if it is still an administrator, otherwise creates one. | Reuses or creates an administrator, authenticates with session cookies, and checks the dashboard loaded. |
| `actingAsGuest()` | Clears the current user; returns 0. | Opens the home page in a new, logged-out session. |
| `loginAs($login, $password)` | Browser tests only. | Submits the login form and follows its redirect. |

`actingAs()` accepts a user ID, login, `WP_User`, or the array `wpCreateUser()`
returns. Browser session authentication does not require or check a password;
`loginAs()` uses the supplied credentials when a test needs the login form.
Because the return type is
`int|WpPage`, static analysers may ask you to narrow it before chaining browser
calls. Code-test users and factories live in Pest's process, browser users in the
sandbox: create users with `factory()` in Code tests and `wpCreateUser()` in
Browser tests.

### Expectations

`toBeWpError()` asserts that a value is a `WP_Error`, optionally with a given error code. Failures name the actual value or the codes the error carries:

```php
expect(wp_insert_user(['user_login' => '']))->toBeWpError('empty_user_login');
expect(my_plugin_save($valid))->not->toBeWpError();
```

## Admin screens and responses

Code-test bootstrap loads the WordPress admin APIs before test isolation starts.
Tests can use screens, templates, menus, and the base list table without manually
requiring admin include files.

```php
use function CrossPeak\WpPest\{actingAsAdmin, captureOutput, onAdminScreen};

actingAsAdmin();
onAdminScreen('dashboard'); // Lasts until WordPressTestCase restores state.
$html = captureOutput(fn () => render_my_settings_page());
expect($html)->toContain('Settings');

// A callback scopes the screen to this operation and returns the callback result.
$html = onAdminScreen('settings_page_my_plugin', fn () =>
    captureOutput(fn () => render_my_settings_page())
);
```

`onAdminScreen()` restores the previous screen, post type, and taxonomy after a
scoped callback, including when it throws. It does not authenticate a user or fire
`admin_init`, `admin_menu`, or `load-*` actions; invoke the lifecycle actions your
test needs explicitly. `captureOutput()` ignores the callback's return value,
collects printed output, and discards it on failure while closing nested removable
buffers. Callbacks should leave the helper's buffer and the caller's buffers intact.

If a plugin checks `is_admin()` while loading, select the context in
`tests/wp-pest.php`:

```php
'wordpress' => [
    'context' => 'admin', // Default: 'front'. Applies to Code tests.
],
```

This defines `WP_ADMIN` before plugins load, including during fixture preparation.

Code fixtures and browser sandboxes use `/%postname%/` permalinks, so URLs such as
`/my-account/` work in Browser tests and `get_permalink()` returns the same form in
Code tests. Choose another structure, or `''` for plain `?p=123` links:

```php
'wordpress' => [
    'permalink_structure' => '/%year%/%postname%/',
],
```
The choice lasts for the PHP process; run front-end and admin bootstrap tests in
separate processes/configurations. Selecting a screen later cannot rerun plugin
initialization. Browser requests select their context through WordPress normally.

Capture callbacks that call `wp_send_json_success()`, `wp_send_json_error()`, or
`wp_die()` without terminating Pest:

```php
use CrossPeak\WpPest\WpDieException;
use function CrossPeak\WpPest\{captureAjax, interceptWpDie};

$response = captureAjax(fn () => my_ajax_handler());
expect($response->json())->toBe(['success' => true, 'data' => ['saved' => true]])
    ->and($response->status)->toBe(200);

$response = captureAjax(fn () => wp_die(-1, '', ['response' => 403]));
expect($response->output)->toBe('-1')->and($response->status)->toBe(403);

expect(fn () => interceptWpDie(fn () => my_nonce_protected_action()))
    ->toThrow(WpDieException::class);
```

`captureAjax()` temporarily makes `wp_doing_ajax()` true and intercepts WordPress
termination handlers. The response exposes `output`, `status`, and `termination`
(the `WpDieException`, or `null` when the callback returns normally). `json()`
strictly decodes the body and throws `JsonException` for malformed JSON.
Status defaults to 200 and observes WordPress's `status_header()` and `wp_die()`
response arguments. When PHP has already sent headers, WordPress may skip setting
a JSON response's status; these are callback tests, not HTTP requests.

The exception preserves the original `wpMessage`, `title`, and `arguments`;
`getMessage()` provides a readable message, including for `WP_Error` values.
`interceptWpDie()` throws this exception to the test. `captureAjax()` catches it
and records the AJAX body. Nonterminating calls with `exit => false` continue
through the original handler. Other exceptions propagate normally.

Temporary hooks, output buffers, headers, and the HTTP status are restored on exit,
including nested captures and failures (PHP headers can only be restored before
they are sent). No immutable AJAX/admin constants are set by these scoped helpers.
They do not dispatch an action, modify request data, or bypass nonce/capability
checks; prepare the request and user explicitly. A direct `exit` or `die` outside
`wp_die()` still terminates the process.

## Mail capture and scoped filters

Capture `wp_mail()` attempts during a callback without invoking PHPMailer or an
external mail transport:

```php
use CrossPeak\WpPest\MailMessage;
use function CrossPeak\WpPest\captureMail;

$mail = captureMail(fn () => send_my_notification());
$mail->assertCount(1)
    ->assertSentTo('reader@example.test')
    ->assertSubject('Submission received')
    ->assertBodyContains('Thank you')
    ->assertAttachment($path);

// Require all conditions to match the same message.
$mail->assertSent(fn (MailMessage $message) =>
    $message->hasRecipient('reader@example.test') &&
    $message->subject === 'Submission received'
);

captureMail(fn () => run_without_notifications())->assertNothingSent();
```

`$mail->messages` contains immutable `MailMessage` objects with `to`, `subject`,
`body`, and `attachments`. Their `attributes` retain the original `pre_wp_mail`
arguments, including headers. Recipient matching handles comma-separated lists,
arrays, display names, and email casing. Subject assertions match exactly; body
assertions look for a substring; attachment assertions match a path.

These are attempted messages before WordPress validates recipients, processes
headers, or accesses attachment files. The recorder simulates a successful send
by short-circuiting `pre_wp_mail`; it does not verify deliverability or file
contents. Earlier filters still run, but their return value is overridden during
capture. Each convenience assertion searches any captured message; use
`assertSent()` to match several conditions on one message. An outer capture
includes messages attempted by nested captures. Filters restore immediately on
exit, and exceptions from the callback propagate normally.

Temporarily add or override a filter for one operation:

```php
use function CrossPeak\WpPest\withFilter;

$value = withFilter(
    'my_plugin_can_decrypt',
    '__return_false',
    fn () => render_my_entry()
);

withFilter('my_plugin_setting', $override, fn () => check_settings(), 10, 2);
```

The last two arguments are WordPress's priority and accepted argument count.
`withFilter()` returns the callback's result and restores the hook's complete
original callback registry, including priorities and accepted argument counts,
even after nested scopes or exceptions. Changes to other hooks remain intact.
These are in-process Code-test helpers; browser requests run in another process.

## Shared configuration and runtime requirements

Define plugin test constants once in `tests/wp-pest.php`:

```php
'wordpress' => [
    'constants' => [
        'MY_PLUGIN_TEST_KEY' => 'test-key',
        'MY_PLUGIN_FEATURE_ENABLED' => true,
    ],
],
```

They are defined before plugin loading in Code tests, fixture installation and
activation, local browser sandboxes, and Docker's WordPress/WP-CLI containers.
Remove duplicate definitions from `tests/Pest.php` and `WORDPRESS_CONFIG_EXTRA`.
A pre-existing definition with the same value is accepted; a different value fails
with the constant's name, without printing its value. Changing constants invalidates
the prepared fixture so activation and deferred setup use the new configuration.
Values may be finite scalars, null, or arrays of those values. Framework-managed
constants such as `ABSPATH`, `DB_NAME`, `WP_HOME`, `WP_ADMIN`, and debug settings
cannot be overridden through this map; use the corresponding framework settings.
Code tests against an existing site apply constants before loading its `wp-load.php`
and do not modify that site's configuration file. Constants cannot change later in
the same PHP process.

Inspect the environment a test actually uses:

```php
$environment = wp_pest()->environment();
$environment->php;
$environment->wordpress;
$environment->database;        // sqlite, mysql, or mariadb
$environment->databaseVersion;
$environment->hasPlugin('gravityforms');
$environment->pluginVersion('gravityforms');
```

The existing `phpVersion()`, `wordpressVersion()`, `hasPlugin()`, and
`pluginVersion()` runtime helpers now use actual runtime data. `hasPlugin()` means
active, and `pluginVersion()` reads the installed plugin's Version header (also
available for inactive plugins). Neither method guesses from the configured version
constraint. `expectsPlugin()` and `configuredPluginVersion()` expose configuration
when planning a matrix run before WordPress starts; `matrix()` remains configuration
metadata. The plugin under test is available as `plugin-under-test` or its source
directory's basename. Local dependency mount names are mapped back to configured slugs.

Code tests inspect the bootstrapped WordPress process. Browser tests query the
sandbox through WP-CLI, including its PHP version rather than Pest's PHP version.
Conventional `tests/Code` and `tests/Browser` call paths are detected independently,
so mixed runs use the right process for each test. For a custom directory layout,
use `environment('code')` / `environment('browser')` or pass `context` to the
requirements helper. Outside a test, selection falls back to the requested suites.
Each inspection is fresh; an `Environment` object is a snapshot. Browser inspection
is available for managed plugin sandboxes; a remote site URL alone cannot expose
PHP, database, or plugin metadata and produces an explicit error.

Declare requirements at the beginning of a test, or in `beforeEach()` for a file:

```php
use function CrossPeak\WpPest\requireEnvironment;

beforeEach(function () {
    requireEnvironment(
        plugins: ['gravityformspartialentries', 'gravityforms' => '>=2.10.3'],
        wordpress: '>=6.9',
        php: '>=8.4',
        database: 'mysql',
    );
});
```

The helper returns the observed `Environment`. Requirements accept a single version
comparison (`>=`, `>`, `<=`, `<`, `!=`, `=`, `==`, or an exact version); Composer-style
ranges such as `^6.9` are deliberately rejected rather than interpreted as a version.
`mysql` accepts both MySQL and MariaDB; `mariadb` and `sqlite` match exactly.

An optional plugin absent from the selected profile, an incompatible version, or a
different database causes a skip with the actual environment in the reason. A
configured dependency missing or inactive causes a setup error before any skips.
Code bootstrap also validates configured dependencies. An active plugin with no
Version header causes an error when a version requirement is specified. These
checks verify WordPress activation and installed headers; tests still need to
verify any plugin-specific service or feature initialization.

## CI overrides

- `WP_PEST_TARGET`
- `WP_PEST_URL`
- `WP_PEST_PLUGIN_PATH`
- `WP_PEST_WORDPRESS_VERSION`
- `WP_PEST_MATRIX`
- `WP_PEST_DB_DRIVER`, `WP_PEST_DB_HOST`, `WP_PEST_DB_NAME`, `WP_PEST_DB_USER`, `WP_PEST_DB_PASSWORD`, `WP_PEST_DB_PREFIX`
- `WP_PEST_BROWSER_HOST` (host used to reach a plugin browser sandbox; defaults to `127.0.0.1`)

### GitLab CI with MariaDB

Run Code and Browser tests against a MariaDB service; local runs keep SQLite
because the `WP_PEST_DB_*` variables only exist in CI:

```yaml
test:
  image: your-php-image-with-node   # PHP with the sockets and mysqli extensions, plus Node
  services:
    - name: mariadb:11
      alias: mariadb
  variables:
    MARIADB_DATABASE: wordpress
    MARIADB_USER: wordpress
    MARIADB_PASSWORD: secret
    MARIADB_ROOT_PASSWORD: secret
    WP_PEST_DB_DRIVER: mysql
    WP_PEST_DB_HOST: mariadb
    WP_PEST_DB_NAME: wordpress
    WP_PEST_DB_USER: wordpress
    WP_PEST_DB_PASSWORD: secret
  script:
    - composer install
    - npm ci
    - npx playwright install --with-deps chromium   # --with-deps needs a Debian/Ubuntu image
    - vendor/bin/pest
  artifacts:
    when: on_failure
    paths:
      - tests/Browser/Screenshots/
      - .wp-pest/sandboxes/*/debug.log
      - .wp-pest/sandboxes/*/server.log
```

`--allow-root` is added to WP-CLI automatically when the job runs as root. Code
tests and the browser sandbox share the database but use separate table prefixes.

### GitHub Actions with MySQL

```yaml
jobs:
  test:
    runs-on: ubuntu-latest
    services:
      mysql:
        image: mysql:8.4
        env:
          MYSQL_DATABASE: wordpress
          MYSQL_ROOT_PASSWORD: secret
        ports: ['3306:3306']
        options: --health-cmd="mysqladmin ping" --health-interval=5s --health-retries=10
    env:
      WP_PEST_DB_DRIVER: mysql
      WP_PEST_DB_HOST: 127.0.0.1:3306
      WP_PEST_DB_NAME: wordpress
      WP_PEST_DB_USER: root
      WP_PEST_DB_PASSWORD: secret
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: sockets, mysqli, pdo_sqlite
      - run: composer install
      - run: npm ci && npx playwright install --with-deps chromium
      - run: vendor/bin/pest
      - uses: actions/upload-artifact@v4
        if: failure()
        with:
          name: browser-failures
          path: |
            tests/Browser/Screenshots/
            .wp-pest/sandboxes/*/*.log
```

## Recipe: WooCommerce

WooCommerce changes several things on activation that get in the way of tests.
These options keep a fresh store usable:

```php
'wordpress' => [
    'options' => [
        // Do not redirect administrators to the onboarding wizard.
        'woocommerce_onboarding_profile' => ['skipped' => true],
        // Do not show "coming soon" to logged-out shoppers.
        'woocommerce_coming_soon' => 'no',
        // WooCommerce resets checkout field visibility unless all three are set.
        'woocommerce_checkout_company_field' => 'optional',
        'woocommerce_checkout_phone_field' => 'optional',
        'woocommerce_checkout_address_2_field' => 'optional',
    ],
],
'plugins' => [
    'dependencies' => ['woocommerce'],
],
```

Other things to know when testing a store in the browser:

- `actingAs($customer)` opens the home page. Navigate to `/my-account/` for
  account assertions. Use `loginAs()` when testing WooCommerce login redirects.
- The default Checkout page uses the Checkout block. Plugins that hook the classic
  checkout form need a page containing the `[woocommerce_checkout]` shortcode.
- Shipping fields only appear on checkout when a shipping method is available, for
  example a flat rate method on the "rest of the world" zone (zone 0).

Seed these once per run from a browser test helper:

```php
use function CrossPeak\WpPest\wpEval;

function seed_store(): void
{
    static $seeded = false;
    if ($seeded) {
        return;
    }

    wpEval(<<<'PHP'
        wp_update_post([
            'ID' => wc_get_page_id('checkout'),
            'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
        ]);
        $zone = new WC_Shipping_Zone(0);
        if (! $zone->get_shipping_methods()) {
            $zone->add_shipping_method('flat_rate');
        }
        PHP);
    $seeded = true;
}
```

## Troubleshooting

| Symptom | Where to look |
| --- | --- |
| A browser assertion fails | `tests/Browser/Screenshots/<test name>.png` shows the page at the moment of failure. |
| The page shows a PHP error, or a plugin did nothing | `.wp-pest/sandboxes/<matrix>/debug.log` receives PHP notices and errors from the browser sandbox. |
| Requests fail or the server never starts | `.wp-pest/sandboxes/<matrix>/server.log` is the PHP built-in server's log. |
| A click on a delete or reset link does nothing | Pest Browser dismisses `confirm()` dialogs; call `acceptDialogs()` on the page first. |
| An admin page shows a plugin's setup wizard | Set the plugin's "wizard completed" option under `wordpress.options`, as in the WooCommerce recipe. |
| Browser tests see records from an earlier test | Browser tests are not isolated by transactions; give seeded records unique names. |
| `socket_create_listen()` is unavailable | Enable PHP's `sockets` extension for the PHP that runs Pest. Code-only runs do not need it. |
| Setup fails on the first run | Run `vendor/bin/wp-pest doctor`; it checks the tools and database your configuration needs. |

## Contributing checks

```sh
composer install
composer test
composer analyse
composer test:integration

# Browser authentication integration tests (local SQLite sandbox).
npm ci
npx playwright install chromium
WP_PEST_SANDBOX=local composer test:integration:browser
```

The browser integration suite uses a disposable WordPress sandbox and verifies
session authentication, user roles, isolated guests, and explicit login-form
behaviour. Set `WP_PEST_DB_DRIVER=mysql` and the usual `WP_PEST_DB_*` variables to
run it against a dedicated MySQL or MariaDB database.
