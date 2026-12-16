<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Agence;
use Database\Seeders\AbonnementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgencyTest extends TestCase
{
    use RefreshDatabase;

    private function loginAsManager(): void
    {
        $admin = User::factory()->create(['role_enum' => 'superAdmin', 'est_actif' => true]);
        $this->withToken($admin->createToken('test')->plainTextToken);
    }

    public function test_agency_lifecycle(): void
    {
        $this->loginAsManager();
        $this->seed(AbonnementSeeder::class);
        $data = ['nom' => 'Test', 'slug' => 'test', 'email' => 'agency@example.org', 'telephone' => '+243999888777'];
        $id = $this->postJson('/api/agences', $data)->assertCreated()->assertJsonPath('agence.plan_enum', 'starter')->json('agence.Idagence');
        $this->postJson('/api/agences', $data)->assertUnprocessable()->assertJsonValidationErrors(['slug', 'email']);
        $uri = "/api/agences/$id";
        $this->putJson($uri, ['nom' => 'Beni', 'email' => $data['email'], 'ExpirationDate' => '2030-05-05'])->assertOk();
        $this->putJson("$uri/update-plan", ['plan_enum' => 'business'])->assertOk();
        $this->assertSame('business', Agence::find($id)->abonnement->slug);
        $this->getJson('/api/agences?q=beni&plan_enum=business&statut_enum=actif')->assertJsonPath('total', 1);
        $this->getJson('/api/agences?q=888&plan_enum=starter')->assertJsonPath('total', 0);
        $this->getJson($uri)->assertOk()->assertJsonPath('courses_count', 0)->assertJsonPath('administrateurs', []);
        $this->putJson($uri, ['statut_enum' => 'suspendu'])->assertJsonPath('agence.statut_enum', 'suspendu');
        $this->putJson($uri, ['statut_enum' => 'actif'])->assertOk();
        $this->deleteJson($uri)->assertOk();
        $this->getJson($uri)->assertNotFound();
    }

    public function test_linked_admin_prevents_deletion_and_cannot_login_during_suspension(): void
    {
        $this->loginAsManager();
        $id = $this->postJson('/api/agences', ['nom' => 'Test', 'slug' => 'test', 'email' => 'agency@example.org', 'telephone' => '123456789'])->assertCreated()->json('agence.Idagence');
        $credentials = ['email' => 'staff@example.org', 'password' => 'demo-password'];
        $this->postJson('/api/admin/users/admin-agence', $credentials + [
            'name' => 'Staff', 'telephone' => '123456789', 'Idagence' => $id, 'password_confirmation' => $credentials['password'],
        ])->assertCreated();
        $this->getJson("/api/agences/$id")->assertJsonCount(1, 'administrateurs');
        $this->deleteJson("/api/agences/$id")->assertConflict();
        $this->putJson("/api/agences/$id", ['statut_enum' => 'suspendu'])->assertOk();
        $this->postJson('/api/login', $credentials)->assertForbidden();
        $this->putJson("/api/agences/$id", ['statut_enum' => 'actif'])->assertOk();
        $this->postJson('/api/login', $credentials)->assertOk();
    }
}
