<?php

use CrossPeak\WpPest\Browser\WpPage;

use function CrossPeak\WpPest\actingAs;
use function CrossPeak\WpPest\actingAsAdmin;
use function CrossPeak\WpPest\actingAsGuest;
use function CrossPeak\WpPest\actingAsRole;
use function CrossPeak\WpPest\loginAs;
use function CrossPeak\WpPest\wpCreateUser;
use function CrossPeak\WpPest\wpEval;

function browser_user(WpPage $page): array
{
    return $page->navigate('/?wp_pest_auth_probe=1')
        ->script('JSON.parse(document.querySelector("#wp-pest-user").textContent)');
}

it('authenticates every supported user reference without a password or login-form request', function () {
    $user = wpCreateUser('subscriber', ['user_pass' => 'custom-'.bin2hex(random_bytes(12))]);
    // A login-form request would fail; session authentication must not touch it.
    wpEval(<<<'PHP'
file_put_contents(WP_CONTENT_DIR.'/mu-plugins/wp-pest-block-login.php', '<?php add_action("login_init", static function () { wp_die("Login form disabled for this test."); });');
PHP);

    try {
        foreach ([$user['id'], $user['login'], ['id' => $user['id']], ['login' => $user['login']], (object) ['user_login' => $user['login']], array_replace($user, ['password' => 'unused'])] as $reference) {
            $page = actingAs($reference);
            expect(parse_url($page->url(), PHP_URL_PATH))->toBe('/');
            $state = browser_user($page);
            expect($state['id'])->toBe($user['id'])
                ->and($state['manage_options'])->toBeFalse();
        }
    } finally {
        wpEval('unlink(WP_CONTENT_DIR."/mu-plugins/wp-pest-block-login.php");');
    }
});

it('keeps authenticated contexts and guests isolated', function () {
    $first = wpCreateUser('subscriber');
    $second = wpCreateUser('editor');
    $firstPage = actingAs($first);
    $secondPage = actingAs($second);
    expect(browser_user($firstPage)['id'])->toBe($first['id'])
        ->and(browser_user($secondPage)['id'])->toBe($second['id'])
        ->and(browser_user(actingAsGuest())['id'])->toBe(0)
        ->and(browser_user($firstPage)['id'])->toBe($first['id']);
});

it('authenticates a created role without granting administrator capabilities', function () {
    $state = browser_user(actingAsRole('editor'));
    expect($state['roles'])->toContain('editor')
        ->and($state['edit_posts'])->toBeTrue()
        ->and($state['manage_options'])->toBeFalse();
});

it('opens the dashboard for the seeded administrator without knowing its password', function () {
    wpEval('$user = get_user_by("login", "admin"); wp_set_password(wp_generate_password(32), $user->ID);');
    $page = actingAsAdmin()->assertPathBeginsWith('/wp-admin')->assertSee('Dashboard');
    expect(browser_user($page)['manage_options'])->toBeTrue();
});

it('creates an administrator when the seeded admin has a different role', function () {
    $id = wpEval('$user = get_user_by("login", "admin"); $user->set_role("subscriber"); return $user->ID;');
    try {
        $state = browser_user(actingAsAdmin());
        expect($state['id'])->not->toBe($id)
            ->and($state['manage_options'])->toBeTrue();
    } finally {
        wpEval('(new WP_User($args["id"]))->set_role("administrator");', ['id' => $id]);
    }
});

it('rejects missing browser users before navigating', function () {
    expect(fn () => actingAs(99999999))->toThrow(InvalidArgumentException::class, 'does not exist')
        ->and(fn () => actingAs('no-such-login'))->toThrow(InvalidArgumentException::class, 'does not exist');
});

it('can explicitly authenticate through the login form with custom credentials', function () {
    $user = wpCreateUser('subscriber', ['user_pass' => 'login-form-'.bin2hex(random_bytes(12))]);
    $page = loginAs($user['login'], $user['password']);
    expect(parse_url($page->url(), PHP_URL_PATH))->not->toBe('/wp-login.php')
        ->and(browser_user($page)['id'])->toBe($user['id']);
});
