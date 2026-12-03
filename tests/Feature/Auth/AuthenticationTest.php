<?php

use App\Models\User;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post('/login', [
        'login' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'login' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});

test('users can authenticate using their username', function () {
    $user = User::factory()->create(['username' => 'pengurus.ampel']);

    $this->post('/login', [
        'login' => 'pengurus.ampel',
        'password' => 'password',
    ]);

    $this->assertAuthenticatedAs($user);
});

test('admin can create and update a user with a username', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $data = [
        'name' => 'Pengurus Baru',
        'username' => 'pengurus.baru',
        'email' => 'baru@example.com',
        'role' => 'pengurus_pusat',
        'password' => 'password',
    ];

    $this->actingAs($admin)->post('/admin/users', $data)->assertSessionHasNoErrors();

    $user = User::where('username', 'pengurus.baru')->firstOrFail();

    $this->actingAs($admin)
        ->put("/admin/users/{$user->id}", [...$data, 'username' => 'pengurus.lama'])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->username)->toBe('pengurus.lama');
});

test('invalid or taken usernames are rejected', function (string $username) {
    User::factory()->create(['username' => 'terpakai']);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/profile', ['name' => $user->name, 'email' => $user->email, 'username' => $username])
        ->assertSessionHasErrors('username');
})->with(['terpakai', 'a@b.com', 'ada spasi', 'HurufBesar', 'ab']);
