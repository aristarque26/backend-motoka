<?php

namespace Tests\Feature;

use App\Models\Agence;
use App\Models\Succursale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $root;
    private int $agency;
    private int $other;
    private int $branch;
    private array $fields = ['name' => 'Anne', 'telephone' => '123456789', 'email' => 'anne@example.org',
        'password' => 'test-account', 'password_confirmation' => 'test-account'];

    public function test_branch_manager_can_manage_local_staff_but_not_branch(): void
    {
        $this->actingAs(User::factory()->create(['role_enum'=>'adminAgence', 'est_actif'=>true, 'Idagence'=>$this->agency]), 'sanctum');
        $input = $this->fields + ['Idsuccursale'=>$this->branch, 'responsable'=>true];
        $id = $this->postJson('/api/admin/users/admin-succursale', $input)->assertCreated()->json('user.id');
        $this->assertSame($id, Succursale::findOrFail($this->branch)->Idmanager);
        $staff = ['email'=>'staff@example.org', 'telephone'=>'798456123'] + $this->fields;
        $this->postJson('/api/admin/users/admin-succursale', $staff + $input)->assertConflict();
        $this->actingAs(User::findOrFail($id), 'sanctum');
        $this->postJson('/api/admin/users/admin-succursale', $staff + $input)->assertForbidden();
        $this->postJson('/api/admin/users/dispatcher', $staff)->assertCreated()->assertJsonPath('user.Idsuccursale', $this->branch);
        $this->putJson('/api/succursales/'.$this->branch, ['nom'=>'Autre'])->assertForbidden();
        $this->deleteJson('/api/succursales/'.$this->branch)->assertForbidden();
        $foreign = User::factory()->create(['role_enum'=>'dispatcher','Idagence'=>$this->agency,'est_actif'=>true]);
        $this->getJson('/api/admin/users/'.$foreign->id)->assertNotFound();
        $this->postJson('/api/admin/chauffeurs', ['email'=>'chauffeur@example.org','telephone'=>'111222333'] + $staff)
            ->assertCreated()->assertJsonPath('user.Idsuccursale', $this->branch);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['agency', 'other'] as $key) {
            $this->$key = Agence::create(['nom' => $key, 'slug' => $key, 'email' => "$key@example.org",
                'telephone' => '123456789', 'plan_enum' => 'business'])->getKey();
        }
        $this->branch = Succursale::create(['Idagence' => $this->agency, 'nom' => 'Beni',
            'ville' => 'Beni', 'adresse' => 'Centre', 'telephone' => '123456789'])->getKey();
        $this->root = User::factory()->create(['role_enum' => 'superAdmin', 'est_actif' => true]);
    }

    public function test_list_assign_deactivate_and_delete(): void
    {
        $this->actingAs($this->root, 'sanctum');
        $id = $this->postJson('/api/admin/users/dispatcher', $this->fields + ['Idagence' => $this->agency])
            ->assertCreated()->assertJsonMissingPath('user.password')->json('user.id');
        $uri = "/api/admin/users/$id";
        $this->putJson($uri, ['Idsuccursale' => $this->branch, 'role_enum' => 'adminSuccursale'])
            ->assertOk()->assertJsonPath('user.role_enum', 'adminSuccursale');
        $this->getJson($uri)->assertOk()->assertJsonPath('succursale.nom', 'Beni');
        $this->getJson("/api/admin/users?q=anne&role_enum=adminSuccursale&Idagence=$this->agency&Idsuccursale=$this->branch")
            ->assertJsonPath('total', 1);
        User::find($id)->createToken('test');
        $this->putJson("$uri/toggle-status", ['est_actif' => false])->assertJsonPath('user.est_actif', false);
        $this->assertSame(0, User::find($id)->tokens()->count());
        $this->getJson('/api/admin/users?est_actif=0')->assertJsonPath('total', 1);
        $this->putJson("$uri/toggle-status", ['est_actif' => true])->assertJsonPath('user.est_actif', true);
        $this->deleteJson($uri)->assertOk();
        $this->getJson($uri)->assertNotFound();
        $this->deleteJson('/api/admin/users/'.$this->root->id)->assertForbidden();
    }

    public function test_manager_scope_and_assignment(): void
    {
        $admin = User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $this->agency, 'est_actif' => true]);
        $peer = User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $this->agency]);
        $external = User::factory()->create(['role_enum' => 'dispatcher', 'Idagence' => $this->other]);
        $this->actingAs($admin, 'sanctum');
        $this->getJson('/api/admin/users')->assertJsonPath('total', 2);
        $this->getJson('/api/admin/users/'.$external->id)->assertNotFound();
        $this->putJson('/api/admin/users/'.$peer->id, ['name' => 'Test'])->assertForbidden();
        $this->postJson('/api/admin/users/admin-agence', $this->fields)->assertForbidden();
        $this->postJson('/api/admin/users/admin-succursale', $this->fields)->assertUnprocessable();
        $id = $this->postJson('/api/admin/users/admin-succursale', $this->fields + ['Idsuccursale' => $this->branch])
            ->assertCreated()->json('user.id');
        $this->getJson("/api/succursales/responsables?Idagence=$this->agency&Idsuccursale=$this->branch")->assertJsonPath('0.id', $id);
        $this->putJson("/api/admin/users/$id", ['role_enum' => 'adminAgence'])->assertForbidden();
        $this->putJson("/api/admin/users/$id", ['Idagence' => $this->other])->assertForbidden();
        $this->putJson("/api/succursales/$this->branch", ['Idmanager' => $id])->assertOk();
        $this->deleteJson("/api/admin/users/$id")->assertConflict();
        $this->putJson("/api/admin/users/$id/toggle-status")->assertConflict();
    }

    public function test_password_changes_revoke_other_sessions(): void
    {
        $this->root->createToken('earlier');
        $current = $this->root->createToken('phone')->plainTextToken;
        $this->withToken($current);
        $data = ['new_password' => 'updated-password', 'new_password_confirmation' => 'updated-password'];
        $this->putJson('/api/user/change-password', $data + ['current_password' => 'wrong'])->assertUnprocessable();
        $this->putJson('/api/user/change-password', $data + ['current_password' => 'password'])->assertOk();
        $this->assertTrue(Hash::check('updated-password', $this->root->fresh()->password));
        $this->assertSame(1, $this->root->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')->assertOk();
    }
}
