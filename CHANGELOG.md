# Changelog

All notable changes to wp-pest are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). wp-pest is pre-1.0:
minor releases may contain breaking changes, which are listed under
"Upgrade notes".

## [0.6.1] - 2026-12-18

### Changed

- Browser `actingAs()`, `actingAsRole()`, and `actingAsAdmin()` authenticate with
  WordPress-generated session cookies in a fresh browser context. Passwords are
  not required and the login form is not submitted. Roles and capabilities are
  checked by WordPress normally.
- Browser `actingAsAdmin()` creates an administrator when the seeded `admin`
  is missing or no longer has the administrator role, matching Code tests.

### Added

- `loginAs($login, $password = 'password')` explicitly submits the WordPress login
  form in Browser tests and returns its redirect destination.

### Upgrade notes

- Browser `actingAs()` and `actingAsRole()` now open the home page. Navigate to
  the page under test explicitly. Tests that need credential validation,
  `wp_login` hooks, or login redirects should call `loginAs()` instead.
- Code-test authentication behaviour and the `int|WpPage` return types are
  unchanged. Browser `actingAsAdmin()` still opens and checks the dashboard.

## [0.6.0] - 2026-12-10

### Added

- `wp_pest()->boot()`, a single call for `tests/Pest.php`: it loads WordPress
  when Code tests are selected, sets a Pest Browser timeout suited to
  WordPress, and names the `wp-load.php` path it tried when WordPress cannot be
  found.
- `wpCreateUser($role, $data)` creates a user (with meta) in the browser sandbox
  and returns its ID, login, password and email.
- `WpPage::acceptDialogs()` accepts `confirm()`, `prompt()` and `alert()` on the
  current page and on every page loaded afterwards. Pest Browser dismisses
  dialogs, which silently cancels "Are you sure?" actions.
- `WpPage::waitForNavigationAwayFrom($path)` waits until a form submission has
  left a page and the next page has loaded.
- A `toBeWpError($code)` expectation, registered automatically. Failures show
  the actual value or the error codes.
- `wordpress.permalink_structure`, applied to Code fixtures and both browser
  sandbox drivers.
- Progress output: slow setup steps (downloading WordPress, installing the
  fixture, starting a browser sandbox) print labelled `wp-pest:` lines with
  their duration. Cached runs stay quiet.
- Local browser sandboxes follow `database.driver`. With `mysql` they install
  into the configured server under the table prefix `sandbox_<prefix>`, and a
  fresh start drops only those tables.
- `doctor` checks Playwright, WP-CLI for the local sandbox, and a real
  connection to the configured MySQL database.
- Documentation: browser prerequisites, GitLab CI (MariaDB) and GitHub Actions
  (MySQL) setups, a WooCommerce recipe, and a troubleshooting table.

### Changed

- `actingAs()`, `actingAsRole()`, `actingAsAdmin()` and `actingAsGuest()` now
  work in Code and Browser tests. They choose their behaviour from where the
  calling test lives: in `tests/Code` they set the current user and return its
  ID, and in `tests/Browser` they log in through `wp-login.php` and return the
  page. `actingAs()` also accepts a login or a `wpCreateUser()` result.
- `wp-pest run` takes only `--matrix` and passes every other argument to Pest.
  Test types are selected with `--testsuite=Code`, `--testsuite=Browser`, or
  `tests/Code` and `tests/Browser` paths.
- Sandboxes and fixtures use `/%postname%/` permalinks by default instead of
  plain permalinks.
- `init` generates a minimal configuration (target, tests and dependencies)
  instead of the README's demonstration matrix, which could pair a dependency
  with a WordPress version it does not support.
- `doctor` checks only what the configuration needs: Docker Compose only for
  Docker sandboxes, WP-CLI only for the local driver. Passed checks are
  reported as `[ok]` lines.
- `WpPage::click()` hands off to Pest Browser's `click()`, so clicking by
  visible text works on pages returned by the login helpers. Requires
  `pestphp/pest-plugin-browser` ^5.3.
- A failed WordPress install or plugin activation in the local sandbox names
  the step, the plugins involved and the sandbox `debug.log`.
- The local sandbox activates dependencies and the plugin under test in one
  WP-CLI call, logs PHP notices to its `debug.log` instead of displaying them,
  prefers the project's `wp-cli/wp-cli-bundle` run with the PHP running Pest,
  and adds `--allow-root` when running as root.
- Fixture Composer commands no longer print progress bars.

### Removed

- `loginAsAdmin()`: use `actingAsAdmin()`.
- `actingAsAdministrator()`: use `actingAsAdmin()`.
- `wp-pest run --tests` and `wp-pest run --target`. Both now fail with a message
  naming the replacement.
- The `WP_PEST_TESTS` environment variable.

### Fixed

- A separate activation call in the local sandbox fired WooCommerce's
  setup-wizard redirect, and WP-CLI exited silently with plugins left inactive.
- Plugins that print notices during activation were refused with "The plugin
  generated unexpected output".
- The local sandbox reused a stale copy of the fixture after WordPress, plugin
  or option changes.
- Probing for a missing executable (such as Docker) printed `proc_open()`
  warnings.
- README examples called a nonexistent `loginAsAdministrator()`.

### Upgrade notes

- Replace the bootstrap code in `tests/Pest.php` with `wp_pest()->boot();`,
  keeping `pest()->extend(WordPressTestCase::class)->in('Code');`.
- Rename `loginAsAdmin()` and `actingAsAdministrator()` to `actingAsAdmin()`.
  In Browser tests, `actingAs($user)` replaces custom login helpers.
- Replace `wp-pest run --tests=browser` with `wp-pest run --testsuite=Browser`.
  Remove `WP_PEST_TESTS` from CI configuration.
- Tests that expect plain permalinks (`?p=123` links) must set
  `'permalink_structure' => ''` under `wordpress` in `tests/wp-pest.php`.
- Require `pestphp/pest-plugin-browser` ^5.3.
- Static analysers may need the `int|WpPage` return type of the `actingAs*()`
  helpers narrowed before browser calls are chained.

## [0.5.1] - 2026-12-07

### Added

- Support for running tests against MySQL or MariaDB instead of SQLite.

## [0.5.0] - 2026-10-29

### Added

- `WordPressTestCase` with automatic database rollback, WordPress state
  restoration, cache flushing, and `deferCleanup()` callbacks.
- Factories for posts, pages, terms, and attachments, plus shared `createMany()`
  and `createAndGet()` methods.
- Authentication helpers: `actingAs()`, `actingAsRole()`, and `actingAsGuest()`.
- Admin testing helpers: `onAdminScreen()`, `captureOutput()`,
  `interceptWpDie()`, and `captureAjax()`.
- Mail capture and assertions through `captureMail()`, plus temporary filters
  through `withFilter()`.
- `wpEvalFile()` for running plugin fixtures inside browser sandboxes.
  `wpEval()` now accepts structured arguments and preserves return types.
- Shared `wordpress.constants` configuration for code tests and browser
  sandboxes.
- Environment inspection and `requireEnvironment()` for declaring plugin,
  WordPress, PHP, and database requirements.
- `wordpress.context` configuration to load plugins in a frontend or admin
  context.

### Changed

- Fixtures now live outside plugin source directories, avoiding plugin path and
  symlink conflicts.
- Runtime version helpers report actual installed versions. `hasPlugin()` now
  checks activation state.
- Added `expectsPlugin()` and `configuredPluginVersion()` for inspecting
  configuration separately.
- Browser authentication now uses `loginAsAdmin()`; `actingAsAdmin()` remains
  an alias.
- Replaced the custom Pest Browser fork with upstream
  `pestphp/pest-plugin-browser` ^5.2.

### Fixed

- SQLite transaction handling and cleanup after failed tests.
- Docker Compose interpolation of dollar signs in generated configuration.
- Unit tests that depended on local socket-extension and PHP error-reporting
  settings.

### Upgrade notes

- Existing code suites must extend `WordPressTestCase` to enable automatic
  isolation; remove manual transaction hooks when adopting it.
- Update checks that previously used `hasPlugin()` or version helpers to inspect
  configured dependencies.
- Version checks accept individual comparisons such as `>=6.9`; Composer-style
  ranges such as `^6.9` are rejected.

## [0.4.0] - 2026-10-20

### Changed

- `wp-pest.php` must now be in the `tests/` directory.

## [0.3.2] - 2026-10-07

### Added

- `init` options for test types and plugin dependencies.
- User factories, administrator login, configured options, and database
  isolation.
- `WpPage::url()` to expose the page's current URL.

### Changed

- Plugins are prepared and activated through the normal WordPress lifecycle.
- Fixture setup is rebuilt when local plugin files or resolved packages change.

## [0.3.1] - 2026-09-25

### Fixed

- WordPress volume permissions in Docker sandboxes. WP-CLI now runs as a
  configurable non-root user by default, and sandbox setup prepares the shared
  WordPress volume so it can write where needed. Docker-backed tests also
  explicitly use the Docker sandbox.

### Added

- `WP_PEST_WPCLI_USER` to override the default `33:33` WP-CLI user and group.

## [0.3.0] - 2026-09-18

### Added

- A local browser sandbox driver using PHP's built-in server, SQLite, and local
  WP-CLI.
- Browser tests automatically use the local sandbox when compatible with the
  current PHP/SQLite environment. Docker remains available automatically for
  MariaDB/MySQL, multiple PHP versions, or explicitly selected Docker runs.
- `sandbox.driver` configuration (`auto`, `local`, or `docker`) and the
  `WP_PEST_SANDBOX` environment variable for per-run overrides.
- Runtime detection through `wp_pest()->sandboxDriver()`.

### Changed

- Local sandboxes copy cached WordPress fixtures for faster startup.
- Local browser sandboxes support plugin activation, dependency plugins,
  WP-CLI, SQLite compatibility, and fresh resets.
- `actingAsAdmin()` works whether WordPress requires a login redirect or the
  session is already authenticated.

### Fixed

- Deadlocks when commands produce substantial stdout and stderr output.
- Handling of stale or mounted `wp-config.php` paths in fixtures.

### Upgrade notes

- Browser tests may now use local PHP/SQLite instead of Docker. Run
  `WP_PEST_SANDBOX=docker vendor/bin/wp-pest run --tests=browser`, or set
  `sandbox.driver` to `docker` in `wp-pest.php`, to keep Docker.

## [0.2.1] - 2026-09-17

### Fixed

- `WpPage::click()` restores Pest Browser's default behavior.

## [0.2.0] - 2026-09-16

### Added

- Optional matrix configuration for PHP major/minor versions
  (`'php' => ['8.4', '8.5']`).

## [0.1.0] - 2026-09-15

First alpha release.

[0.6.1]: https://codeberg.org/crosspeak/wp-pest/compare/0.6.0...0.6.1
[0.6.0]: https://codeberg.org/crosspeak/wp-pest/compare/0.5.1...0.6.0
[0.5.1]: https://codeberg.org/crosspeak/wp-pest/compare/0.5.0...0.5.1
[0.5.0]: https://codeberg.org/crosspeak/wp-pest/compare/0.4.0...0.5.0
[0.4.0]: https://codeberg.org/crosspeak/wp-pest/compare/0.3.2...0.4.0
[0.3.2]: https://codeberg.org/crosspeak/wp-pest/compare/0.3.1...0.3.2
[0.3.1]: https://codeberg.org/crosspeak/wp-pest/compare/0.3.0...0.3.1
[0.3.0]: https://codeberg.org/crosspeak/wp-pest/compare/0.2.1...0.3.0
[0.2.1]: https://codeberg.org/crosspeak/wp-pest/compare/0.2.0...0.2.1
[0.2.0]: https://codeberg.org/crosspeak/wp-pest/compare/0.1.0...0.2.0
[0.1.0]: https://codeberg.org/crosspeak/wp-pest/releases/tag/0.1.0
