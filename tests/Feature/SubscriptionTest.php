<?php

namespace Tests\Feature;

use App\Models\Agence;
use App\Models\Abonnement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agency;
    private Abonnement $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plan = Abonnement::where('slug', 'starter')->firstOrFail();
        $this->agency = Agence::create(['nom' => 'Test', 'slug' => 'test', 'email' => 'test@example.org',
            'telephone' => '123456789', 'plan_enum' => 'starter', 'IdAbonnement' => $this->plan->getKey()]);
        $this->actingAs(User::factory()->create(['role_enum' => 'superAdmin', 'est_actif' => true]), 'sanctum');
    }

    public function test_renewal_dates_and_history(): void
    {
        $this->travelTo(now()->setDate(2028, 1, 10));
        $this->agency->update(['ExpirationDate' => '2028-01-31']);
        $uri = '/api/agences/'.$this->agency->getKey();
        $data = ['periode' => 'mensuel', 'expiration' => '2028-01-31', 'plan' => 'starter', 'tarif' => 49000];
        $this->postJson("$uri/renouveler", $data)->assertOk()->assertJsonPath('expiration', '2028-02-29');
        $this->postJson("$uri/renouveler", $data)->assertConflict();
        $this->travelTo(now()->setDate(2028, 4, 3));
        $this->getJson("$uri/abonnement")->assertJsonPath('expire', true);
        $this->postJson("$uri/renouveler", ['periode' => 'annuel', 'expiration' => '2028-02-29',
            'plan' => 'starter', 'tarif' => 500000])->assertOk()->assertJsonPath('expiration', '2029-04-03');
        $this->getJson("$uri/abonnement")->assertJsonPath('expire', false)->assertJsonCount(2, 'historique');
    }

    public function test_limits_and_downgrade(): void
    {
        $id = $this->agency->getKey();
        $uri = '/api/abonnements/'.$this->plan->getKey();
        $this->getJson('/api/abonnements')->assertJsonCount(3);
        $this->putJson($uri, ['prix_annuel' => -1])->assertUnprocessable();
        $this->putJson($uri, ['max_vehicules' => 0, 'max_succursales' => 0, 'max_utilisateurs' => 1,
            'slug' => 'enterprise', 'prix_mensuel' => '150.50'])->assertOk()
            ->assertJsonPath('data.slug', 'starter')->assertJsonPath('data.prix_mensuel', '150.50');
        User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $id]);
        foreach (['vehicules', 'succursales', 'admin/chauffeurs', 'admin/users/admin-agence',
            'admin/users/dispatcher', 'admin/users/admin-succursale'] as $route) {
            $this->postJson("/api/$route", ['Idagence' => $id])->assertForbidden();
        }
        $this->putJson("/api/agences/$id/update-plan", ['plan_enum' => 'business'])->assertOk();
        User::factory()->create(['role_enum' => 'dispatcher', 'Idagence' => $id]);
        $this->putJson("/api/agences/$id", ['plan_enum' => 'starter'])->assertUnprocessable();
        $this->getJson("/api/agences/$id/abonnement")->assertJsonPath('usage.utilisateurs', 2)
            ->assertJsonPath('plan.slug', 'business')->assertJsonPath('historique.0.action', 'formule');
    }

    public function test_agency_manager_is_read_only(): void
    {
        $id = $this->agency->getKey();
        $this->actingAs(User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $id, 'est_actif' => true]), 'sanctum');
        $this->getJson("/api/agences/$id/abonnement")->assertOk();
        $this->getJson('/api/agences/999/abonnement')->assertForbidden();
        $this->postJson("/api/agences/$id/renouveler")->assertForbidden();
        $this->putJson('/api/abonnements/'.$this->plan->getKey(), ['max_utilisateurs' => 500])->assertForbidden();
    }
}
