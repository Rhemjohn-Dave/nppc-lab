<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_user_with_two_roles(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@nppc.local')->firstOrFail();

        $this->actingAs($admin)
            ->post('/admin/users', [
                'name' => 'Dual Role Staff',
                'email' => 'dual@nppc.local',
                'password' => 'password',
                'roles' => ['receiving', 'analyst'],
            ])
            ->assertRedirect();

        $user = User::where('email', 'dual@nppc.local')->firstOrFail();
        $this->assertTrue($user->hasAllRoles(['receiving', 'analyst']));
        $this->assertCount(2, $user->getRoleNames());
    }

    public function test_admin_can_update_user_to_two_roles(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@nppc.local')->firstOrFail();
        $user = User::where('email', 'receiving@nppc.local')->firstOrFail();

        $this->assertTrue($user->hasRole('receiving'));
        $this->assertFalse($user->hasRole('analyst'));

        $this->actingAs($admin)
            ->patch("/admin/users/{$user->id}", [
                'name' => $user->name,
                'email' => $user->email,
                'roles' => ['receiving', 'analyst'],
            ])
            ->assertRedirect();

        $user->refresh();
        $this->assertTrue($user->hasAllRoles(['receiving', 'analyst']));
    }

    public function test_user_roles_require_at_least_one(): void
    {
        $this->seed();

        $admin = User::where('email', 'admin@nppc.local')->firstOrFail();

        $this->actingAs($admin)
            ->from('/admin/users')
            ->post('/admin/users', [
                'name' => 'No Role Staff',
                'email' => 'norole@nppc.local',
                'password' => 'password',
                'roles' => [],
            ])
            ->assertRedirect('/admin/users')
            ->assertSessionHasErrors('roles');
    }
}
