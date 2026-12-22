<?php

namespace Tests\Feature;

use App\Models\Agence;
use App\Models\User;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class DriverTest extends TestCase
{
    use RefreshDatabase;

    private array $stops;
    private User $admin;
    private User $driver;
    private array $permit = ['numeroPermis' => 'ABC123', 'DateValidite' => '2099-12-31'];

    protected function setUp(): void
    {
        parent::setUp();
        $agency = Agence::create(['nom' => 'Agence', 'slug' => 'a', 'email' => 'a@example.org',
            'telephone' => '123456789', 'plan_enum' => 'business']);
        $this->admin = User::factory()->create(['role_enum' => 'adminAgence', 'est_actif' => true, 'Idagence' => $agency->getKey()]);
        $this->actingAs($this->admin, 'sanctum');
        $id = $this->postJson('/api/admin/chauffeurs', ['name' => 'Test', 'email' => 'driver@example.org',
            'telephone' => '987654321', 'password' => 'test123', 'password_confirmation' => 'test123'])
            ->assertCreated()->assertJsonMissingPath('temp_password')->json('user.id');
        $this->driver = User::findOrFail($id);
        foreach (['Idsuccursale', 'Idsuccursale_arrivee'] as $key) {
            $this->stops[$key] = \App\Models\Succursale::create(['Idagence' => $agency->getKey(), 'nom' => $key,
                'adresse' => 'Rue', 'ville' => 'Ville', 'telephone' => '123456789'])->getKey();
        }
    }

    public function test_admin_profile_and_history(): void
    {
        $base = '/api/admin/chauffeurs';
        $uri = "$base/".$this->driver->id;
        $this->getJson("$base?statut=incomplet")->assertJsonPath('data.total', 1);
        $this->putJson($uri, ['statut_Enum' => 'dispo'])->assertUnprocessable();
        $this->putJson($uri, $this->permit)->assertOk()->assertJsonPath('user.chauffeur.statut_Enum', 'dispo');
        $this->putJson($uri, $this->permit + ['commission' => 15])->assertOk();
        $this->getJson("$base?statut=dispo&q=ABC")->assertJsonPath('data.total', 1);
        $this->putJson($uri, ['statut_Enum' => 'conge'])->assertOk();
        $this->getJson("$base?statut=dispo")->assertJsonPath('data.total', 0);
        $this->getJson("$uri/salaires")->assertJsonPath('data', []);
        $this->getJson("$uri/courses")->assertJsonPath('data', []);
        $this->deleteJson($uri)->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $this->driver->id]);
    }

    public function test_self_service_and_access(): void
    {
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson('/api/chauffeur/profile')->assertJsonPath('chauffeur', null);
        $this->postJson('/api/chauffeur/complete-profile', ['numeroPermis' => 'ABC123', 'DateValidite' => '2000-01-01'])->assertUnprocessable();
        $this->postJson('/api/chauffeur/complete-profile', $this->permit + ['commission' => 99])->assertCreated();
        $this->putJson('/api/chauffeur/profile', ['telephone' => '777777777'])->assertOk();
        $this->assertSame('777777777', $this->driver->fresh()->telephone);
        $this->assertEquals(0, $this->driver->fresh()->chauffeur->commission);
        $this->getJson('/api/admin/chauffeurs/'.$this->driver->id.'/salaires')->assertForbidden();
        $other = Agence::create(['nom' => 'Autre', 'slug' => 'b', 'email' => 'b@example.org', 'telephone' => '123456789']);
        $this->actingAs(User::factory()->create(['role_enum' => 'adminAgence', 'est_actif' => true, 'Idagence' => $other->getKey()]), 'sanctum');
        $this->getJson('/api/admin/chauffeurs/'.$this->driver->id)->assertNotFound();
    }

    public function test_dispatch_options_are_limited(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $this->actingAs(User::factory()->create(['role_enum' => 'dispatcher', 'est_actif' => true,
            'Idagence' => $this->admin->Idagence]), 'sanctum');
        $uri = '/api/chauffeurs/disponibles';
        $this->getJson($uri)->assertOk()->assertJsonPath('data.0.Idchauffeur', $this->driver->chauffeur->Idchauffeur)
            ->assertJsonMissingPath('data.0.salaireBase')->assertJsonMissingPath('data.0.numeroPermis');
        $this->driver->chauffeur->update(['DateValidite' => today()->subDay()]);
        $this->getJson($uri)->assertJsonPath('total', 0);
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson($uri)->assertForbidden();
        $this->putJson('/api/courses/1', ['Idchauffeur' => 1])->assertForbidden();
    }

    private function vehicle(): int
    {
        return $this->postJson('/api/vehicules', ['immatriculation' => 'abc123', 'TypeVehicule' => 'taxi',
            'marque' => 'Test', 'Capacite' => 4, 'CapacitePassagers' => 4, 'kilometrage' => 10,
            'Date_Expir_Assurance' => '2099-01-01', 'visiteTech' => '2099-01-01'])
            ->assertCreated()->assertJsonPath('data.immatriculation', 'ABC123')->json('data.id');
    }

    public function test_maintenance_expense_retries_and_reminders(): void
    {
        $id = $this->vehicle();
        $uri = '/api/vehicules/'.$id;
        $input = ['reference' => 'test1', 'Date_maintenance' => today()->toDateString(),
            'Type_Enum' => 'vidange', 'CoutMaintenance' => '150.25', 'Kilometrage' => 20, 'prochain_km' => 1020];
        $this->postJson("$uri/maintenances", array_replace($input, ['Kilometrage' => 9]))->assertUnprocessable();
        $saved = $this->postJson("$uri/maintenances", $input)->assertCreated()->json('data.IdMaintenance');
        $this->postJson("$uri/maintenances", $input)->assertOk();
        $this->postJson("$uri/maintenances", array_replace($input, ['CoutMaintenance' => 500]))->assertConflict();
        $this->assertDatabaseCount('depenses', 1);
        $this->getJson('/api/finances/rapport')->assertJsonPath('data.CDF.solde', -150.25);
        $this->getJson('/api/dashboard/statistiques')->assertOk()->assertJsonPath('data.vehicules.0.id', $id)
            ->assertJsonPath('data.vehicules.0.solde', -150.25);
        $this->postJson('/api/depenses/1/annuler', ['motif_annulation' => 'Test'])->assertConflict();
        $this->assertDatabaseHas('depenses', ['IdMaintenance' => $saved, 'Idagence' => $this->admin->Idagence, 'Montant' => 150.25]);
        $this->getJson("$uri/maintenances")->assertJsonPath('data.0.depense.typeDepense_ENUM', 'maintenance');
        $this->getJson("$uri/alertes")->assertJsonCount(0, 'data');
        $this->putJson("$uri/kilometrage", ['kilometrage' => 520])->assertOk();
        $this->getJson("$uri/alertes")->assertJsonPath('data.0.seuil_valeur', 1020);
        $this->postJson("$uri/maintenances", array_replace($input, ['reference' => 'test2',
            'Kilometrage' => 520, 'prochain_km' => 2500, 'CoutMaintenance' => 0]))->assertCreated();
        $this->getJson("$uri/alertes")->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('depenses', 1);
        $this->actingAs(User::factory()->create(['role_enum' => 'dispatcher', 'est_actif' => true,
            'Idagence' => $this->admin->Idagence]), 'sanctum');
        $this->postJson("$uri/maintenances", $input)->assertForbidden();
    }

    public function test_document_notifications_are_deduplicated(): void
    {
        $id = $this->vehicle();
        \App\Models\Vehicule::whereKey($id)->update([
            'visiteTech'=>today()->addDays(30), 'Date_Expir_Assurance'=>today()->subDay(),
        ]);
        $this->getJson("/api/vehicules/$id/alertes")->assertJsonCount(2, 'data');
        $this->artisan('vehicules:alertes')->assertSuccessful();
        $this->artisan('vehicules:alertes')->assertSuccessful();
        $this->getJson('/api/notifications?type=vehicule')->assertJsonPath('total', 2);
    }

    public function test_fleet(): void
    {
        $id = $this->vehicle();
        $uri = '/api/vehicules/'.$id;
        $this->getJson('/api/vehicules?q=ABC')->assertJsonPath('meta.total', 1);
        $this->getJson("$uri/maintenances")->assertJsonPath('data', []);
        $this->getJson("$uri/alertes")->assertJsonPath('data', []);
        $this->putJson($uri, ['kilometrage' => 9])->assertUnprocessable();
        $this->putJson("$uri/kilometrage", ['kilometrage' => 11])->assertJsonPath('data.kilometrage', 11);
        $this->putJson($uri, ['statut_enum' => 'en_mission'])->assertConflict();
        $this->putJson($uri, ['statut_enum' => 'maintenance'])->assertOk();
        $this->getJson('/api/vehicules/disponibles')->assertJsonCount(0, 'data');
        $this->putJson("$uri/remettre-service")->assertOk();
        $this->getJson('/api/vehicules/disponibles')->assertJsonCount(1, 'data');
        $this->deleteJson($uri)->assertOk();
    }

    public function test_vehicle_scope_and_documents(): void
    {
        $id = $this->vehicle();
        $uri = '/api/vehicules/'.$id;
        $other = Agence::create(['nom' => 'Autre', 'slug' => 'other', 'email' => 'other@example.org', 'telephone' => '123456789']);
        $this->actingAs(User::factory()->create(['role_enum' => 'adminAgence', 'est_actif' => true, 'Idagence' => $other->getKey()]), 'sanctum');
        $this->getJson("$uri/alertes")->assertForbidden();
        $this->putJson($uri, ['kilometrage' => 99])->assertForbidden();
        $this->getJson('/api/vehicules/disponibles')->assertJsonCount(0, 'data');
        $this->actingAs(User::factory()->create(['role_enum' => 'superAdmin', 'est_actif' => true]), 'sanctum');
        $this->getJson('/api/vehicules/disponibles?Idagence='.$this->admin->Idagence)->assertJsonCount(1, 'data');
        $this->getJson('/api/vehicules/disponibles?Idagence='.$other->getKey())->assertJsonCount(0, 'data');
        $this->putJson($uri, ['annee' => '2020-01-01', 'TypeVehicule' => 'minibus'])->assertOk()->assertJsonPath('data.annee', '2020');
        $this->actingAs(User::factory()->create(['role_enum' => 'dispatcher', 'est_actif' => true, 'Idagence' => $this->admin->Idagence]), 'sanctum');
        $this->getJson($uri)->assertOk();
        $this->putJson($uri, ['kilometrage' => 99])->assertForbidden();
        \App\Models\Vehicule::findOrFail($id)->update(['visiteTech' => today()->subDay()]);
        $this->getJson('/api/vehicules/disponibles')->assertJsonCount(0, 'data');
    }

    public function test_parcel_pricing_transport_and_delivery(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $vehicle = $this->vehicle();
        $this->putJson("/api/vehicules/$vehicle", ['CapacitePoids' => 5])->assertOk();
        $trip = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $this->driver->fresh()->chauffeur->Idchauffeur, 'Idvehicule' => $vehicle,
            'PrixEstime' => 3000, 'LatitudeDepart' => 1, 'LongitudeDepart' => 2, 'LatitudeArrivee' => 3,
            'LongitudeArrive' => 4, 'Distance_Km' => 25, 'type_course' => 'mixte'];
        $course = $this->postJson('/api/courses', $this->stops + $trip)->assertCreated()->json('data.Idcource');
        $url = "/api/courses/$course";
        $base = '/api/colis';
        $input = ['Idsuccursale' => $this->stops['Idsuccursale'], 'nomExpediteur' => 'Alice', 'TelephoneExpedit' => '123456', 'nomDestinateur' => 'Bob',
            'Poids' => 2.5, 'methode_calcul_prix' => 'poids', 'tarif_kg' => 200, 'reference' => 'parcel-a'];
        $first = $this->postJson($base, $input)->assertCreated()->assertJsonPath('data.prix', '500.00')
            ->assertJsonMissingPath('data.Otp_valide');
        $id = $first->json('data.Idcolis');
        $uri = "$base/$id";
        $this->postJson($base, $input)->assertConflict();
        $this->getJson("$base?libre=1")->assertJsonPath('data.total', 1);
        $other = Agence::create(['nom' => 'B', 'slug' => 'b', 'email' => 'b@example.org', 'telephone' => '123456789']);
        $this->actingAs(User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $other->getKey(), 'est_actif' => true]), 'sanctum');
        $this->getJson($uri)->assertNotFound();
        $this->postJson("$uri/code")->assertNotFound();
        $this->getJson($base)->assertJsonPath('data.total', 0);
        $this->getJson("$base?pour_course=$course")->assertForbidden();
        $this->actingAs($this->admin, 'sanctum');
        $cancelled = $this->postJson('/api/courses', $this->stops + ['type_course' => 'colis'] + $trip)->assertCreated()->json('data.Idcource');
        $this->getJson("/api/documents/colis/$id")->assertOk();
        $this->postJson("/api/courses/$cancelled/colis", ['colis_ids' => [$id]])->assertOk();
        $this->putJson("/api/courses/$cancelled", ['appliquer_fret' => true, 'PrixReel' => 400])->assertConflict();
        $this->putJson("/api/courses/$cancelled", ['appliquer_fret' => true, 'PrixReel' => 500])->assertOk()
            ->assertJsonPath('data.PrixReel', '500.00');
        $this->postJson("$url/colis", ['colis_ids' => [$id]])->assertConflict();
        $this->putJson("/api/courses/$cancelled", ['statut_enum' => 'en_cours'])->assertOk();
        $this->deleteJson("/api/courses/$cancelled")->assertOk();
        $this->getJson("$base?libre=1")->assertJsonPath('data.total', 1);
        $this->postJson("$url/colis", ['colis_ids' => [$id]])->assertOk();
        $this->deleteJson($uri)->assertConflict();
        $this->postJson($base, ['reference' => 'heavy', 'Idcource' => $course, 'Poids' => 3] + $input)->assertUnprocessable();
        $this->assertDatabaseCount('colis', 1);
        $passenger = $this->postJson('/api/passagers', ['Idcource' => $course, 'nomPassager' => 'Test',
            'nombre_sieges' => 1, 'tarif_unitaire' => 1000])->assertCreated()->json('data.Idpassager');
        $this->postJson("/api/passagers/$passenger/billet")->assertOk();
        $this->postJson($base, ['reference' => 'other', 'Idcource' => $course, 'Idpassager' => $passenger,
            'methode_calcul_prix' => 'manuel', 'prix' => 100] + $input)->assertCreated();
        $this->assertDatabaseCount('transactions_finances', 0);
        $this->putJson($url, ['statut_enum' => 'en_cours'])->assertOk();
        $this->getJson($url)->assertJsonMissingPath('data.colis.0.Otp_valide');
        $this->getJson($uri)->assertJsonPath('data.statut_enum', 'en_transit')->assertJsonMissingPath('data.Otp_valide');
        $this->putJson($uri, ['statut_enum' => 'recupere'])->assertConflict();
        $this->putJson($url, ['statut_enum' => 'termine'])->assertOk();
        $this->putJson($uri, ['statut_enum'=>'livre','otp_saisi'=>$first->json('otp')])->assertForbidden();
        $this->actingAs(User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->admin->Idagence,
            'Idsuccursale'=>$this->stops['Idsuccursale_arrivee'],'est_actif'=>true]), 'sanctum');
        $this->getJson('/api/colis?statut=recu')->assertJsonPath('data.total', 2);
        $this->getJson('/api/colis?statut=enregistre')->assertJsonPath('data.total', 0);
        $this->getJson('/api/colis?statut=en_transit')->assertJsonPath('data.total', 0);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->putJson($uri, ['statut_enum' => 'livre', 'otp_saisi' => '000000'])->assertUnprocessable();
        }
        $this->putJson($uri, ['statut_enum' => 'livre', 'otp_saisi' => $first->json('otp')])->assertUnprocessable();
        $first = $this->postJson("$uri/code")->assertOk();
        $this->putJson($uri, ['statut_enum' => 'livre', 'otp_saisi' => $first->json('otp')])->assertOk();
        $this->putJson($uri, ['statut_enum' => 'livre', 'otp_saisi' => $first->json('otp')])->assertConflict();
        $this->putJson($uri, ['statut_enum' => 'recupere'])->assertOk();
        $this->assertDatabaseCount('transactions_finances', 1);
    }

    public function test_driver_and_two_branch_confirmations(): void
    {
        $id = $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit + ['commission'=>10])
            ->assertOk()->json('user.chauffeur.Idchauffeur');
        $trip = ['nomCourse'=>'Trajet','AdresseDepart'=>'A','AdresseArrive'=>'B','Idchauffeur'=>$id,
            'PrixEstime'=>2000,'LatitudeDepart'=>1,'LongitudeDepart'=>2,'LatitudeArrivee'=>3,'LongitudeArrive'=>4,'Distance_Km'=>25];
        $this->postJson('/api/courses', $trip)->assertUnprocessable();
        $this->postJson('/api/courses/clients', ['nomClient'=>'Marie', 'telephoneClient'=>'12345'])->assertOk();
        [$from, $to] = array_map(fn ($branch) => User::factory()->create(['role_enum'=>'adminSuccursale',
            'Idagence'=>$this->admin->Idagence,'Idsuccursale'=>$branch,'est_actif'=>true]), array_values($this->stops));
        $this->actingAs($from, 'sanctum');
        $mid = \App\Models\Succursale::create(['Idagence'=>$this->admin->Idagence,'nom'=>'Centre',
            'adresse'=>'Rue', 'ville'=>'Ville', 'telephone'=>'123456789'])->getKey();
        $trip['Iditinerary'] = $this->postJson('/api/itineraries', ['nom'=>'Express', 'adresse_depart'=>'A',
            'adresse_arrivee'=>'B', 'Idsuccursale_arrivee'=>$to->Idsuccursale, 'etapes'=>[$mid]])
            ->assertCreated()->json('data.Iditinerary');
        $course = $this->postJson('/api/courses', $trip + ['Idsuccursale_arrivee'=>$to->Idsuccursale])
            ->assertCreated()->assertJsonPath('data.Idsuccursale', $from->Idsuccursale)->json('data.Idcource');
        $url = "/api/courses/$course";
        $other = User::factory()->create(['role_enum'=>'chauffeur', 'Idagence'=>$this->admin->Idagence, 'est_actif'=>true]);
        $this->actingAs($other, 'sanctum');
        $this->getJson('/api/courses')->assertJsonPath('data.total', 0);
        $this->getJson($url)->assertForbidden();
        $this->postJson("$url/signaler", ['etape'=>'depart'])->assertNotFound();
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson('/api/courses')->assertJsonPath('data.total', 1);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.transactions');
        $this->putJson($url, ['statut_enum'=>'en_cours'])->assertForbidden();
        $this->postJson("$url/signaler", ['etape'=>'arrivee'])->assertConflict();
        $this->postJson("$url/signaler", ['etape'=>'depart'])->assertOk();
        $this->postJson("$url/signaler", ['etape'=>'depart'])->assertConflict();
        $this->actingAs($to, 'sanctum');
        $this->getJson($url)->assertOk()->assertJsonPath('data.statut_enum', 'en_attente');
        $this->putJson($url, ['statut_enum'=>'en_cours'])->assertForbidden();
        $this->actingAs($from, 'sanctum');
        $this->putJson($url, ['statut_enum'=>'en_cours'])->assertOk();
        $this->actingAs($this->driver, 'sanctum');
        $gps = "$url/positions";
        $point = ['latitude'=>-11.6, 'longitude'=>27.5, 'precision_m'=>12];
        $this->postJson($gps, ['latitude'=>91] + $point)->assertUnprocessable();
        $this->postJson($gps, $point)->assertNoContent();
        $this->postJson($gps, $point)->assertStatus(429);
        $this->getJson('/api/flotte')->assertForbidden();
        foreach (range(1, 10) as $minutes) {
            \Illuminate\Support\Facades\DB::table('trip_positions')->insert($point + [
                'Idcource'=>$course, 'created_at'=>now()->subMinutes($minutes),
            ]);
        }
        $this->actingAs($to, 'sanctum');
        $this->getJson('/api/flotte')->assertOk()->assertJsonPath('data.0.alertes.0', 'Arrêt prolongé');
        $this->travel(3)->minutes();
        $this->getJson('/api/flotte')->assertJsonPath('data.0.alertes.0', 'Signal interrompu');
        $this->travelBack();
        $this->getJson($gps)->assertOk()->assertJsonPath('data.0.latitude', -11.6);
        $this->postJson($gps, $point)->assertForbidden();
        $this->actingAs($other, 'sanctum');
        $this->getJson($gps)->assertForbidden();
        $this->actingAs($this->driver, 'sanctum');
        $pass = ['etape'=>'passage', 'Idsuccursale'=>$mid];
        $this->postJson("$url/signaler", ['Idsuccursale'=>$to->Idsuccursale] + $pass)->assertConflict();
        $this->postJson("$url/signaler", $pass)->assertOk()->assertJsonPath('data.passages.0.Idsuccursale', $mid);
        $this->postJson("$url/signaler", $pass)->assertConflict();
        $this->postJson("$url/signaler", ['etape'=>'arrivee'])->assertOk();
        $this->actingAs($from, 'sanctum');
        $this->getJson('/api/flotte')->assertJsonCount(0, 'data');
        $this->getJson($gps)->assertJsonPath('actif', false);
        $this->actingAs($this->driver, 'sanctum');
        $this->postJson($gps, $point)->assertConflict();
        $this->actingAs($from, 'sanctum');
        $this->getJson($url)->assertJsonPath('data.passages.0.Idsuccursale', $mid);
        $this->putJson('/api/itineraries/'.$trip['Iditinerary'], ['etapes'=>[]])->assertConflict();
        $this->actingAs($from, 'sanctum');
        $this->putJson($url, ['statut_enum'=>'termine'])->assertForbidden();
        $this->actingAs($to, 'sanctum');
        $this->putJson($url, ['statut_enum'=>'termine'])->assertOk()->assertJsonPath('data.arrivee_confirme_par', $to->id);
        $this->assertDatabaseHas('chauffeurs', ['Idchauffeur'=>$id,'NbreCourse'=>1,'revenu'=>200]);
        $this->getJson('/api/dashboard/statistiques')->assertJsonPath('data.courses_terminees', 0);
        $this->actingAs($this->admin, 'sanctum');
        $this->getJson('/api/dashboard/statistiques')->assertOk()->assertJsonPath('data.courses_terminees', 1)
            ->assertJsonPath('data.chauffeurs.0.km', 25)->assertJsonPath('data.actuel.recettes', 2000);
        $this->getJson($url)->assertOk()->assertJsonPath('data.depart_confirme_par', $from->id)
            ->assertJsonPath('data.arrivee_confirme_par', $to->id)
            ->assertJsonPath('data.depart_signale_le', fn ($value) => is_string($value))
            ->assertJsonPath('data.arrivee_signale_le', fn ($value) => is_string($value));
        $this->getJson('/api/admin/chauffeurs/'.$this->driver->id)->assertOk()
            ->assertJsonPath('chauffeur.NbreCourse', 1)->assertJsonPath('chauffeur.revenu', '200.00');
        $this->actingAs($from, 'sanctum');
        $second = $this->postJson('/api/courses', $trip + ['Idsuccursale_arrivee'=>$to->Idsuccursale])
            ->assertCreated()->json('data.Idcource');
        $this->putJson("/api/courses/$second", ['statut_enum'=>'en_cours'])->assertOk()
            ->assertJsonPath('data.depart_confirme_par', $from->id);
        $this->actingAs($to, 'sanctum');
        $this->putJson("/api/courses/$second", ['statut_enum'=>'termine'])->assertOk()
            ->assertJsonPath('data.arrivee_confirme_par', $to->id);
    }

    public function test_monthly_payroll(): void
    {
        $uri = '/api/admin/chauffeurs/'.$this->driver->id;
        $this->putJson($uri, $this->permit + ['salaireBase'=>1000,'commission'=>10])->assertOk();
        $driver = $this->driver->fresh()->chauffeur;
        $trip = ['nomCourse'=>'Trajet','AdresseDepart'=>'A','AdresseArrive'=>'B','Idchauffeur'=>$driver->Idchauffeur,
            'PrixEstime'=>2000,'LatitudeDepart'=>1,'LongitudeDepart'=>2,'LatitudeArrivee'=>3,'LongitudeArrive'=>4,
            'Distance_Km'=>25,'statut_enum'=>'en_cours'];
        $id = $this->postJson('/api/courses', $this->stops + $trip)->assertCreated()->json('data.Idcource');
        $this->putJson("/api/courses/$id", ['statut_enum'=>'termine'])->assertOk();
        $driver->update(['commission'=>20]);
        $now = now('Africa/Lubumbashi');
        $input = ['Mois'=>$now->month,'Annee'=>$now->year,'Primes'=>50,'Deduction'=>20];
        $uri .= '/salaires';
        $salary = $this->postJson($uri, $input)->assertCreated()->assertJsonPath('data.Montant_total','1230.00')->json('data.IdSalaireChauffeur');
        $this->postJson($uri, $input)->assertConflict();
        $this->postJson($uri, $input + ['revision'=>1])->assertOk();
        $pay = "$uri/$salary/payer";
        $this->postJson($pay, ['revision'=>1,'mode_paiement'=>'especes'])->assertConflict();
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson('/api/chauffeur/salaires')->assertJsonCount(0,'data');
        $payment = ['revision'=>2,'mode_paiement'=>'especes'];
        $this->postJson($pay, $payment)->assertForbidden();
        $this->actingAs($this->admin, 'sanctum');
        $this->postJson($pay, $payment)->assertOk();
        $this->postJson($pay, $payment)->assertConflict();
        $this->assertDatabaseHas('depenses', ['IdSalaireChauffeur'=>$salary,'Montant'=>1230,'devise'=>'CDF']);
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson('/api/chauffeur/salaires')->assertJsonCount(1,'data');
    }

    public function test_paginated_histories(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $trip = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $this->driver->fresh()->chauffeur->Idchauffeur, 'Idvehicule' => $this->vehicle(),
            'PrixEstime' => 3000, 'LatitudeDepart' => 1, 'LongitudeDepart' => 2, 'LatitudeArrivee' => 3,
            'LongitudeArrive' => 4, 'Distance_Km' => 25];
        $course = $this->postJson('/api/courses', $this->stops + $trip)->assertCreated()->json('data.Idcource');
        $db = \Illuminate\Support\Facades\DB::table('courses');
        $row = (array) (clone $db)->where('Idcource', $course)->first();
        unset($row['Idcource']);
        for ($i = 1; $i < 1000; $i++) {
            $row['nomCourse'] = 'Trajet '.$i;
            $db->insert($row);
        }
        $base = '/api/succursales/'.$this->stops['Idsuccursale'];
        $other = '/api/succursales/'.$this->stops['Idsuccursale_arrivee'];
        $this->getJson("$base?rubrique=apercu")->assertOk()->assertJsonPath('departs.en_attente', 1000)->assertJsonMissingPath('courses');
        $this->getJson("$base?rubrique=courses&taille=5")->assertOk()->assertJsonCount(5,'data')->assertJsonPath('total',1000);
        $this->getJson("$base?rubrique=courses&taille=20&page=50")->assertJsonCount(20,'data')->assertJsonPath('data.19.Idcource',$course);
        $this->getJson("$base?rubrique=courses&taille=1000")->assertUnprocessable();
        $this->getJson("$base?rubrique=courses&q=Trajet%20999&statut=en_attente&debut=2000-01-01&fin=2099-01-01")->assertJsonPath('total',1);
        $this->getJson("$base?rubrique=courses&sens=arrivee")->assertJsonPath('total',0);
        $this->getJson("$other?rubrique=courses&sens=arrivee")->assertJsonPath('total',1000);
        foreach (['colis','personnel','vehicules','recettes','depenses'] as $section) {
            $this->getJson("$base?rubrique=$section&taille=5")->assertOk()->assertJsonStructure(['total','data']);
        }
        $driver = '/api/admin/chauffeurs/'.$this->driver->id;
        $this->getJson("$driver/courses?taille=5")->assertJsonPath('total',1000);
        $this->getJson("$driver/salaires?taille=5&periode=2026-01")->assertOk()->assertJsonPath('total',0);
        $vehicle = '/api/vehicules/'.$trip['Idvehicule'];
        $this->getJson("$vehicle?rubrique=courses&taille=5")->assertJsonPath('total',1000);
        $this->getJson("$vehicle/maintenances?taille=5")->assertOk()->assertJsonStructure(['total','cout_total']);
        $agency = '/api/agences/'.$this->admin->Idagence;
        $this->getJson("$agency/abonnement?rubrique=historique&taille=5")->assertOk()->assertJsonStructure(['total','data']);
        $this->actingAs(User::factory()->create(['role_enum'=>'adminSuccursale','est_actif'=>true,
            'Idagence'=>$this->admin->Idagence,'Idsuccursale'=>$this->stops['Idsuccursale']]), 'sanctum');
        $this->getJson("$other?rubrique=courses")->assertNotFound();
        $this->getJson("$base?rubrique=apercu")->assertOk();
        $this->getJson("$agency/abonnement?rubrique=historique")->assertForbidden();
        $this->getJson("$agency?rubrique=courses")->assertForbidden();
        $this->actingAs(User::factory()->create(['role_enum'=>'superAdmin','est_actif'=>true]), 'sanctum');
        $this->getJson("$agency?rubrique=courses&taille=5")->assertJsonPath('total',1000);
        $this->getJson("$agency?rubrique=administrateurs&taille=5")->assertOk()->assertJsonStructure(['total','data']);
    }

    public function test_ticket_payment_allocations_refunds_and_retries(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $trip = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $this->driver->fresh()->chauffeur->Idchauffeur, 'Idvehicule' => $this->vehicle(),
            'PrixEstime' => 3000, 'LatitudeDepart' => 1, 'LongitudeDepart' => 2, 'LatitudeArrivee' => 3,
            'LongitudeArrive' => 4, 'Distance_Km' => 25];
        $course = $this->postJson('/api/courses', $this->stops + $trip)->assertCreated()->json('data.Idcource');
        $url = "/api/courses/$course";
        $base = '/api/passagers';
        $input = ['nomPassager' => 'Test', 'accompagnants'=>['Sarah','Michel'], 'nombre_sieges' => 3, 'tarif_unitaire' => 1000,
            'Idcource' => $course, 'reference' => 'group-1'];
        $id = $this->postJson($base, $input)->assertCreated()->assertJsonPath('data.Idagence', $this->admin->Idagence)->json('data.Idpassager');
        $path = "$base/$id/reglements";
        $pay = ['reference'=>'a', 'centimes'=>150025, 'mode'=>'m_pesa', 'nature'=>'paiement'];
        $this->postJson($path, $pay)->assertConflict();
        $people = $this->postJson("$base/$id/billet")->assertOk()->json('data.voyageurs');
        $this->postJson($path, $pay)->assertCreated()->assertJsonPath('data.repartition.1.centimes', 50025);
        $receipt = $this->postJson($path, $pay)->assertOk()->json('data.id');
        $this->getJson("/api/documents/recu/$receipt")->assertOk();
        $this->postJson($path, ['centimes'=>1] + $pay)->assertConflict();
        $this->postJson($path, ['reference'=>'b'] + $pay)->assertConflict();
        $this->deleteJson("$base/$id")->assertConflict();
        $this->putJson($url, ['statut_enum'=>'annulee'])->assertConflict();
        $this->deleteJson($url)->assertConflict();
        $this->getJson("$base/$id")->assertJsonPath('data.tarif_paye', '1500.25')
            ->assertJsonPath('data.voyageurs.2.paye_centimes', 0);
        $one = ['reference'=>'c','voyageur_id'=>$people[2]['id'],'centimes'=>10000] + $pay;
        $this->postJson($path, $one)->assertCreated()->assertJsonPath('data.repartition.0.solde_centimes', 90000);
        $refund = ['reference'=>'d','nature'=>'remboursement','motif'=>'Erreur'] + $one;
        $this->postJson($path, ['centimes'=>10001] + $refund)->assertConflict();
        $this->postJson($path, $refund)->assertCreated();
        $this->postJson($path, ['reference'=>'e','nature'=>'remboursement','motif'=>'Annulation'] + $pay)->assertCreated();
        $this->getJson($path)->assertJsonCount(4, 'data');
        $params = ['jour'=>now('Africa/Lubumbashi')->toDateString(), 'devise'=>'CDF', 'Idsuccursale'=>$this->stops['Idsuccursale']];
        $cash = '/api/finances/caisse';
        $this->postJson($cash, $params + ['action'=>'ouvrir','centimes'=>0])->assertOk();
        $this->getJson($cash.'?'.http_build_query($params))->assertOk()
            ->assertJsonPath('data.total.billets',160025)->assertJsonPath('data.total.rembourses',160025)
            ->assertJsonPath('data.succursales.0.modes.m_pesa',0)->assertJsonPath('data.total.theorique',0)
            ->assertJsonPath('data.succursales.0.agents.0.entrees',160025)
            ->assertJsonPath('data.succursales.0.agents.0.sorties',160025);
        $this->postJson($cash, $params + ['action'=>'fermer','centimes'=>0,'theorique'=>0])->assertOk();
        $this->postJson($path, ['reference'=>'late'] + $pay)->assertConflict();
        $this->getJson("$base/$id")->assertJsonPath('data.tarif_paye','0.00');
        $this->getJson($cash.'?'.http_build_query($params))->assertJsonPath('data.total.billets',160025);
        $this->deleteJson("$base/$id")->assertOk();
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson("/api/documents/recu/$receipt")->assertForbidden();
        $this->getJson($path)->assertForbidden();
        $this->postJson($path, $pay)->assertForbidden();
    }

    public function test_ticket_capacity_scope_and_settlement(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $trip = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $this->driver->fresh()->chauffeur->Idchauffeur, 'Idvehicule' => $this->vehicle(),
            'PrixEstime' => 3000, 'LatitudeDepart' => 1, 'LongitudeDepart' => 2, 'LatitudeArrivee' => 3,
            'LongitudeArrive' => 4, 'Distance_Km' => 25];
        $course = $this->postJson('/api/courses', $this->stops + $trip)->assertCreated()->json('data.Idcource');
        $url = "/api/courses/$course";
        $base = '/api/passagers';
        $input = ['nomPassager' => 'Test', 'accompagnants'=>['Sarah','Michel'], 'nombre_sieges' => 3, 'tarif_unitaire' => 1000,
            'Idcource' => $course, 'reference' => 'group-1'];
        $id = $this->postJson($base, $input)->assertCreated()->assertJsonPath('data.Idagence', $this->admin->Idagence)->json('data.Idpassager');
        $this->postJson($base, $input)->assertOk()->assertJsonPath('data.Idpassager', $id);
        $this->getJson($url)->assertJsonPath('data.capacite_sieges', 4)->assertJsonCount(1, 'data.passagers');
        $this->getJson($url)->assertJsonPath('data.passagers.0.sieges', [1,2,3]);
        $this->postJson($base, ['reference'=>'other','nombre_sieges'=>1,'sieges'=>[2]] + $input)->assertConflict();
        $this->putJson("$base/$id", ['sieges'=>[1,1,2]])->assertUnprocessable();
        $this->putJson("$base/$id", ['sieges'=>[2,3,4]])->assertJsonPath('data.sieges', [2,3,4]);
        $this->putJson($url, ['departureTime'=>'2026-12-22T12:00:00Z','arrivalTime'=>'2026-12-22T11:00:00Z'])->assertUnprocessable();
        $this->putJson($url, ['departureTime'=>'2026-12-22T12:00:00Z','arrivalTime'=>'2026-12-23T01:00:00Z'])->assertOk();
        $this->putJson($url, ['arrivalTime'=>'2026-12-22T10:00:00Z'])->assertUnprocessable();
        $this->postJson($base, ['reference' => 'group-2'] + $input)->assertConflict();
        $this->putJson("$base/$id", ['nombre_sieges' => 5])->assertConflict();
        $this->putJson("$base/$id", ['nomPassager' => 'Alice', 'Idcource' => 999])->assertJsonPath('data.Idcource', $course);
        $this->putJson($url, ['statut_enum' => 'en_cours'])->assertConflict();
        $this->putJson($url, ['Idvehicule' => null])->assertConflict();
        $this->putJson($url, ['type_course' => 'colis'])->assertConflict();
        $this->actingAs(User::factory()->create(['role_enum' => 'superAdmin', 'est_actif' => true]), 'sanctum');
        $extra = $this->postJson($base, ['reference' => 'extra', 'nombre_sieges' => 1, 'accompagnants'=>[]] + $input)
            ->assertCreated()->assertJsonPath('data.Idagence', $this->admin->Idagence)->json('data.Idpassager');
        $this->postJson("$base/$extra/billet")->assertOk();
        $this->deleteJson("$base/$extra")->assertOk();
        $this->postJson("$base/$extra/billet")->assertConflict();
        $other = Agence::create(['nom' => 'B', 'slug' => 'b', 'email' => 'b@example.org', 'telephone' => '123456789']);
        $this->actingAs(User::factory()->create(['role_enum' => 'dispatcher', 'Idagence' => $other->getKey(), 'est_actif' => true]), 'sanctum');
        $this->getJson("$base/$id")->assertNotFound();
        $this->postJson($base, $input)->assertNotFound();
        $this->postJson("$base/$id/billet")->assertNotFound();
        $this->deleteJson("$base/$id")->assertNotFound();
        $this->actingAs($this->admin, 'sanctum');
        $code = $this->postJson("$base/$id/billet")->assertOk()->json('data.billet');
        $this->assertStringStartsWith('MTK-', $code);
        $person = $this->getJson("$base/$id")->json('data.voyageurs.1.id');
        $pdf = $this->getJson("/api/documents/billet/$course?voyageur=$person")->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->getJson("/api/documents/billet/$course?voyageur=999999")->assertStatus(409);
        $this->getJson("/api/documents/manifeste/$course")->assertOk();
        $this->getJson("/api/documents/manifeste/$course?format=xlsx")->assertOk();
        $this->postJson("$base/$id/billet")->assertJsonPath('data.billet', $code);
        $this->postJson("$url/embarquement", ['billet'=>'inconnu'])->assertUnprocessable();
        $this->postJson("$base/$id/reglements", ['reference'=>'deposit','nature'=>'paiement',
            'mode'=>'especes','centimes'=>300000])->assertCreated();
        $this->postJson("$url/embarquement", ['billet'=>$code, 'solde_confirme'=>100000])->assertConflict();
        $people = $this->postJson("$url/embarquement", ['billet'=>$code])->assertOk()
            ->assertJsonPath('data.embarque_le', null)->assertJsonPath('voyageur.siege', 2)
            ->assertJsonPath('data.voyageurs.1.embarque_le', null)->json('data.voyageurs');
        $this->assertCount(3, array_unique(array_column($people, 'billet')));
        $this->postJson("$url/embarquement", ['billet'=>$people[2]['billet']])->assertOk()
            ->assertJsonPath('voyageur.nom','Michel')->assertJsonPath('data.voyageurs.1.embarque_le', null);
        $this->postJson("$url/embarquement", ['billet'=>$code])->assertConflict();
        $this->deleteJson("$base/$id")->assertConflict();
        $this->postJson("$url/embarquement", ['billet'=>$people[1]['billet']])->assertOk()
            ->assertJsonPath('voyageur.nom', 'Sarah')->assertJsonPath('data.embarque_le', fn ($v) => is_string($v));
        $this->putJson("$base/$id", ['nombre_sieges' => 2])->assertConflict();
        $this->assertDatabaseCount('transactions_finances', 0);
        $this->putJson($url, ['appliquer_billets' => true, 'PrixReel' => 2000])->assertConflict();
        $this->putJson($url, ['appliquer_billets' => true, 'PrixReel' => 3000])->assertOk();
        $this->putJson($url, ['statut_enum' => 'en_cours'])->assertOk();
        $this->deleteJson("$base/$id")->assertConflict();
        $this->putJson($url, ['statut_enum' => 'termine'])->assertOk();
        $vehicleUrl = '/api/vehicules/'.$trip['Idvehicule'];
        $this->assertDatabaseHas('vehicules', ['Idvehicule'=>$trip['Idvehicule'], 'km_estimes'=>25, 'kilometrage'=>10]);
        $this->putJson("$vehicleUrl/kilometrage", ['kilometrage'=>30])->assertOk();
        $this->assertDatabaseHas('vehicules', ['Idvehicule'=>$trip['Idvehicule'], 'km_estimes'=>0, 'kilometrage'=>30]);
        $this->assertDatabaseCount('transactions_finances', 1);
        $day = now('Africa/Lubumbashi')->toDateString();
        $this->getJson("/api/finances/caisse?jour=$day&devise=CDF")->assertOk()
            ->assertJsonPath('data.total.billets',300000)->assertJsonPath('data.total.autres',0)
            ->assertJsonPath('data.total.theorique',300000)->assertJsonPath('data.total.creances',0)
            ->assertJsonPath('data.total.attendu',300000);
        $expense = ['Libelle'=>'Plein','typeDepense_ENUM'=>'carburant','Montant'=>'200.25',
            'devise'=>'CDF','Date_Depense'=>$day,'mode_paiement_Enum'=>'especes',
            'reference_saisie'=>'plein-1','Idcource'=>$course,'litres'=>'12.50'];
        $this->getJson('/api/finances/affectations')->assertOk()->assertJsonPath('data.courses.0.Idcource',$course);
        $this->postJson('/api/depenses', ['Idvehicule'=>9999]+$expense)->assertUnprocessable();
        $this->postJson('/api/depenses', ['typeDepense_ENUM'=>'autre']+$expense)->assertUnprocessable();
        $fuel = $this->postJson('/api/depenses',$expense)->assertCreated()
            ->assertJsonPath('data.Idvehicule',$trip['Idvehicule'])->json('data.IdDepense');
        $this->postJson('/api/depenses',$expense)->assertOk();
        $report = '/api/finances/rentabilite?devise=CDF';
        $this->getJson($report)->assertOk()->assertJsonPath('data.total.resultat',279975)
            ->assertJsonPath('data.courses.0.resultat',279975)->assertJsonPath('data.vehicules.0.volume',1250)
            ->assertJsonPath('data.vehicules.0.carburant',20025)->assertJsonPath('data.succursales.0.depenses',20025);
        $this->getJson('/api/dashboard/statistiques')->assertJsonPath('data.vehicules.0.depenses',200.25);
        $this->postJson("/api/depenses/$fuel/annuler",['motif_annulation'=>'Erreur'])->assertOk();
        $this->getJson($report)->assertJsonPath('data.total.resultat',300000);
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson($report)->assertForbidden();
        $this->postJson('/api/depenses',['Idcource'=>999999,'reference_saisie'=>'other']+$expense)->assertNotFound();
    }

    public function test_course_client_tariff_and_closure(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $driver = $this->driver->fresh()->chauffeur;
        $vehicle = $this->vehicle();
        $data = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $driver->Idchauffeur, 'Idvehicule' => $vehicle, 'PrixEstime' => 2000,
            'LatitudeDepart' => -11.66452, 'LongitudeDepart' => 27.48, 'LatitudeArrivee' => -11.64,
            'LongitudeArrive' => 27.47, 'Distance_Km' => 5.7, 'nomClient' => 'Client test',
            'telephoneClient' => '12345678', 'passengers' => 3, 'departureTime' => '2026-12-16T10:00:00Z'];
        $this->postJson('/api/courses', $this->stops + ['LatitudeDepart' => 91] + $data)->assertUnprocessable();
        $this->postJson('/api/courses', $this->stops + ['passengers' => 5] + $data)->assertUnprocessable();
        $branch = \App\Models\Succursale::findOrFail($this->stops['Idsuccursale']);
        $line = $this->postJson('/api/itineraries', ['nom' => 'Ligne', 'adresse_depart' => 'A', 'adresse_arrivee' => 'B',
            'Idsuccursale_depart' => $branch->getKey()])->assertCreated()->json('data.Iditinerary');
        $data['Iditinerary'] = $line;
        $created = $this->postJson('/api/courses', $this->stops + $data)->assertCreated()->assertJsonPath('data.montant_agence', '2000.00');
        $created->assertJsonPath('data.Idsuccursale', $branch->getKey());
        $this->deleteJson("/api/itineraries/$line")->assertConflict();
        $this->putJson("/api/itineraries/$line", ['Idsuccursale_depart' => null])->assertConflict();
        $this->putJson("/api/itineraries/$line", ['prix_estime' => 4000])->assertOk();
        $url = '/api/courses/'.$created->json('data.Idcource');
        $this->getJson('/api/courses/clients')->assertJsonPath('data.0.nomClient', 'Client test');
        $this->getJson($url)->assertOk()->assertJsonPath('data.client.nomClient', 'Client test')
            ->assertJsonPath('data.LatitudeDepart', '-11.66452000')->assertJsonCount(0, 'data.transactions');
        $this->getJson('/api/courses?statut=en_attente')->assertJsonPath('data.total', 1);
        $this->putJson($url, ['statut_enum' => 'termine'])->assertConflict();
        $this->putJson($url, ['statut_enum' => 'annulee'])->assertOk();
        $this->putJson($url, ['statut_enum' => 'en_cours'])->assertConflict();
        $this->assertDatabaseCount('transactions_finances', 0);

        $driver->update(['type_contrat' => 'adherent', 'commission' => 10]);
        \App\Models\Vehicule::findOrFail($vehicle)->update(['proprietaire_type' => 'chauffeur',
            'Idchauffeur' => $driver->Idchauffeur, 'commission_fixe_course' => 50]);
        $second = $this->postJson('/api/courses', $this->stops + $data)->assertCreated()->assertJsonPath('data.frais_fret', '250.00');
        $url = '/api/courses/'.$second->json('data.Idcource');
        $this->putJson($url, ['PrixReel' => 40])->assertUnprocessable();
        $this->putJson($url, ['PrixReel' => 3000, 'montant_agence' => 1])->assertOk()
            ->assertJsonPath('data.montant_agence', '350.00')->assertJsonPath('data.montant_chauffeur', '2650.00');
        $this->putJson($url, ['statut_enum' => 'en_cours'])->assertOk();
        $this->putJson($url, ['statut_enum' => 'termine', 'part_confirmee' => 100])->assertConflict();
        $this->getJson($url)->assertJsonPath('data.statut_enum', 'en_cours');
        $this->putJson($url, ['statut_enum' => 'termine', 'mode_paiement' => 'm_pesa', 'part_confirmee' => 350])->assertOk();
        $this->putJson($url, ['statut_enum' => 'termine'])->assertConflict();
        $this->deleteJson($url)->assertConflict();
        $this->getJson('/api/finances/rapport')->assertJsonPath('data.CDF.commissions', 350)
            ->assertJsonPath('data.CDF.recettes', 350)->assertJsonPath('data.CDF.solde', 350);
        $this->getJson($url)->assertJsonCount(1, 'data.transactions')->assertJsonPath('data.transactions.0.montant', '350.00')
            ->assertJsonPath('data.transactions.0.mode_paiement_Enum', 'm_pesa');
    }

    public function test_course_assignment(): void
    {
        $uri = '/api/admin/chauffeurs/'.$this->driver->id;
        $id = $this->putJson($uri, $this->permit)->assertOk()->json('user.chauffeur.Idchauffeur');
        $vehicle = $this->vehicle();
        $data = ['Idvehicule' => $vehicle, 'nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B', 'Idchauffeur' => $id,
            'PrixEstime' => 500, 'PrixReel' => 500, 'LatitudeDepart' => 1, 'LongitudeDepart' => 1,
            'LatitudeArrivee' => 2, 'LongitudeArrive' => 2, 'Distance_Km' => 2, 'statut_enum' => 'en_cours'];
        $course = $this->postJson('/api/courses', $this->stops + $data)->assertCreated()->json('data.Idcource');
        $this->getJson("/api/vehicules/$vehicle")->assertJsonPath('data.statut', 'en_mission');
        $this->putJson("/api/vehicules/$vehicle/liberer")->assertConflict();
        $this->postJson('/api/courses', $this->stops + $data)->assertUnprocessable();
        $this->getJson("$uri/courses")->assertJsonCount(1, 'data');
        $this->getJson($uri)->assertJsonPath('chauffeur.statut_Enum', 'en_course');
        $this->putJson("/api/courses/$course", ['statut_enum' => 'termine'])->assertOk();
        $this->getJson("/api/vehicules/$vehicle")->assertJsonPath('data.statut', 'disponible');
        $this->deleteJson("/api/vehicules/$vehicle")->assertConflict();
        $this->getJson($uri)->assertJsonPath('chauffeur.statut_Enum', 'dispo');
        $this->deleteJson($uri)->assertConflict();
    }
}
