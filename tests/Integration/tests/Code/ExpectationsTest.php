<?php

it('asserts WordPress errors without a manual registration step', function (): void {
    expect(wp_insert_user(['user_login' => '', 'user_pass' => 'password']))
        ->toBeWpError('empty_user_login');

    expect(wp_insert_user(['user_login' => 'expectations-user', 'user_pass' => 'password']))
        ->not->toBeWpError();
});
