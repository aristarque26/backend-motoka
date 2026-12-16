<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_session_and_roles(): void
    {
        foreach (['superAdmin', 'adminAgence', 'adminSuccursale', 'dispatcher', 'chauffeur'] as $role) {
            $user = User::factory()->create(['role_enum' => $role, 'est_actif' => true]);
            $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
                ->assertOk()->assertJsonPath('role', $role)->json('token');
            $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('id', $user->id);
            $this->getJson('/api/agences')->assertStatus($role === 'superAdmin' ? 200 : 403);
            $this->postJson('/api/logout')->assertOk();
            $this->app['auth']->forgetGuards();
            $this->getJson('/api/me')->assertUnauthorized();
        }
    }

    public function test_disabled_account_cannot_resume(): void
    {
        $user = User::factory()->create(['role_enum' => 'dispatcher', 'est_actif' => false]);
        $token = $user->createToken('test')->plainTextToken;
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
    }
}
