<?php

use Tests\TestCase;

uses(TestCase::class);

it('authorizes the internal phpMyAdmin session check only during an admin session', function () {
    $this->get('/_phpmyadmin_session')->assertUnauthorized();

    $this->withSession(['is_admin' => true])
        ->get('/_phpmyadmin_session')->assertNoContent();

    $this->withSession(['_token' => 'test-csrf-token'])
        ->post('/logout', ['_token' => 'test-csrf-token'])->assertRedirect('/login');
    $this->get('/_phpmyadmin_session')->assertUnauthorized();
});

it('returns to phpMyAdmin after successful Laravel login', function () {
    $this->withoutVite();

    config([
        'app.admin_login' => 'admin',
        'app.admin_password_hash' => password_hash('test-password', PASSWORD_DEFAULT),
    ]);

    $this->withSession(['_token' => 'test-csrf-token'])->post('/login', [
        '_token' => 'test-csrf-token',
        'login' => 'admin',
        'password' => 'wrong-password',
        'continue' => 'phpmyadmin',
    ])->assertOk()->assertSessionMissing('is_admin');

    $this->post('/login', [
        '_token' => 'test-csrf-token',
        'login' => 'admin',
        'password' => 'test-password',
        'continue' => 'phpmyadmin',
    ])->assertRedirect('/phpmyadmin/')->assertSessionHas('is_admin', true);
});
