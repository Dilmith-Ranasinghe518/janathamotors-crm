<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UsernameLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
    }

    private function user(array $attributes): User
    {
        return tap(User::create($attributes + ['name' => 'Staff', 'password' => 'Secret-pass-9', 'is_active' => true]), fn ($u) => $u->assignRole('Cashier'));
    }

    public function test_signs_in_with_username_or_email(): void
    {
        $this->user(['username' => 'kasun']);                                  // no email at all
        $this->user(['username' => 'nimal', 'email' => 'nimal@example.com']);

        $this->postJson('/api/login', ['login' => 'kasun', 'password' => 'Secret-pass-9'])
            ->assertOk()->assertJsonPath('user.username', 'kasun')->assertJsonPath('user.email', null);
        $this->postJson('/api/login', ['login' => '  Kasun ', 'password' => 'Secret-pass-9'])->assertOk();   // case and spaces ignored
        $this->postJson('/api/login', ['login' => 'nimal@example.com', 'password' => 'Secret-pass-9'])->assertOk();
        $this->postJson('/api/login', ['login' => 'nimal', 'password' => 'Secret-pass-9'])->assertOk();
        // Older app versions send "email"
        $this->postJson('/api/login', ['email' => 'nimal@example.com', 'password' => 'Secret-pass-9'])->assertOk();

        $this->postJson('/api/login', ['login' => 'kasun', 'password' => 'wrong'])
            ->assertStatus(422)->assertJsonPath('message', 'The username/email or password is incorrect.');
        $this->postJson('/api/login', ['login' => 'nobody', 'password' => 'Secret-pass-9'])->assertStatus(422);
        $this->postJson('/api/login', ['password' => 'Secret-pass-9'])->assertStatus(422)->assertJsonValidationErrors('login');
    }

    public function test_deactivated_username_account_cannot_sign_in(): void
    {
        $this->user(['username' => 'old.staff', 'is_active' => false]);
        $this->postJson('/api/login', ['login' => 'old.staff', 'password' => 'Secret-pass-9'])
            ->assertStatus(422)->assertJsonPath('message', 'This account has been deactivated.');
    }

    public function test_admin_creates_users_with_username_email_or_both(): void
    {
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Admin')));
        $base = ['name' => 'New Staff', 'password' => 'Strong-pass-123', 'role' => 'Cashier'];

        // Username only (stored lower-case), email left empty
        $id = $this->postJson('/api/users', $base + ['username' => 'Ruwan_01', 'email' => ''])
            ->assertCreated()->assertJsonPath('username', 'ruwan_01')->assertJsonPath('email', null)->json('id');
        // Email only
        $this->postJson('/api/users', $base + ['email' => 'staff2@example.com'])->assertCreated()->assertJsonPath('username', null);
        // Neither
        $this->postJson('/api/users', $base)->assertStatus(422)->assertJsonValidationErrors(['username', 'email']);
        // Taken, or not a valid username
        $this->postJson('/api/users', $base + ['username' => 'ruwan_01'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->postJson('/api/users', $base + ['username' => 'ruwan silva'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->postJson('/api/users', $base + ['username' => 'a@b'])->assertStatus(422)->assertJsonValidationErrors('username');

        // Editing keeps its own username, and can drop the email
        $this->putJson("/api/users/{$id}", ['name' => 'Ruwan', 'username' => 'ruwan_01', 'email' => '', 'role' => 'Cashier'])
            ->assertOk()->assertJsonPath('username', 'ruwan_01');

        $this->postJson('/api/login', ['login' => 'ruwan_01', 'password' => 'Strong-pass-123'])->assertOk();
    }
}
