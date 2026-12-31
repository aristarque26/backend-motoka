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

    public function test_old_parcel_balance_is_not_cash(): void
    {
        $id = $this->postJson('/api/colis',['Idsuccursale'=>$this->stops['Idsuccursale'],
            'Idsuccursale_destination'=>$this->stops['Idsuccursale_arrivee'],'nomExpediteur'=>'Paul',
            'TelephoneExpedit'=>'0991234567','nomDestinateur'=>'Marie','Poids'=>1,'prix'=>500])->assertCreated()->json('data.Idcolis');
        \App\Models\Colis::whereKey($id)->update(['payeur'=>null]);
        $input = ['centimes'=>20000,'justificatif'=>'Ancien registre 4','devise'=>'CDF'];
        $this->postJson("/api/colis/$id/reprise",['centimes'=>50001]+$input)->assertUnprocessable();
        $this->postJson("/api/colis/$id/reprise",$input)->assertNoContent();
        $this->postJson("/api/colis/$id/reprise",$input)->assertConflict();
        $this->getJson("/api/colis/$id/reglements")->assertJsonPath('paye_centimes',20000)
            ->assertJsonPath('reprise.agent_id',$this->admin->id)->assertJsonCount(0,'data');
        $this->assertDatabaseCount('reglements_colis',0);
        $this->deleteJson("/api/colis/$id")->assertConflict();
    }

    public function test_parcel_currency_and_closed_cash(): void
    {
        $from = $this->stops['Idsuccursale'];
        $input = ['Idsuccursale'=>$from,'Idsuccursale_destination'=>$this->stops['Idsuccursale_arrivee'],
            'nomExpediteur'=>'Paul','TelephoneExpedit'=>'0991234567','nomDestinateur'=>'Marie','Poids'=>1,
            'devise'=>'USD','prix'=>12.05,'payeur'=>'expediteur','encaissement'=>['centimes'=>1205,'mode'=>'especes']];
        $url = '/api/colis';
        $terms = '/api/agences/'.$this->admin->Idagence.'/conditions';
        $rules = $this->getJson($terms)->assertOk()->json('data');
        $this->postJson($terms,['poids_colis'=>1]+$rules)->assertOk();
        $this->postJson($url,['Poids'=>1.01]+$input)->assertUnprocessable()->assertJsonFragment(['message'=>'Poids maximal autorisé par colis : 1 kg.']);
        $this->postJson($url,['payeur'=>'destinataire']+$input)->assertUnprocessable();
        $this->postJson($url,['encaissement'=>['centimes'=>1204,'mode'=>'especes']]+$input)->assertUnprocessable();
        $day = now('Africa/Lubumbashi')->toDateString();
        $cash = '/api/finances/caisse';
        $params = ['devise'=>'USD','jour'=>$day,'Idsuccursale'=>$from];
        $this->postJson($cash,$params+['action'=>'ouvrir','centimes'=>0])->assertOk();
        $id = $this->postJson($url,$input)->assertCreated()->assertJsonPath('data.paye_centimes',1205)->json('data.Idcolis');
        $this->getJson("$cash?jour=$day&devise=USD")->assertJsonPath('data.total.theorique',1205);
        $this->getJson("$cash?jour=$day&devise=CDF")->assertJsonPath('data.total.theorique',0);
        $this->postJson($cash,$params+['action'=>'fermer','centimes'=>1205,'theorique'=>1205])->assertOk();
        $this->postJson($url,$input)->assertConflict();
        $this->assertDatabaseCount('colis',1);
        $this->postJson("$url/$id/reglements",['reference'=>'refund','centimes'=>5,'mode'=>'especes','devise'=>'USD',
            'nature'=>'remboursement','motif'=>'Erreur','paye_avant'=>1205])->assertConflict();
        $this->assertDatabaseCount('reglements_colis',1);
        unset($input['encaissement']);
        $this->postJson($url,['prix'=>0]+$input)->assertCreated();
        $this->assertDatabaseCount('reglements_colis',1);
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
        $input = ['payeur'=>'partage','encaissement'=>['centimes'=>20000,'mode'=>'especes'],'Idsuccursale_destination'=>$this->stops['Idsuccursale_arrivee'],'Idsuccursale' => $this->stops['Idsuccursale'], 'nomExpediteur' => 'Alice', 'TelephoneExpedit' => '123456', 'nomDestinateur' => 'Bob',
            'Poids' => 2.5, 'methode_calcul_prix' => 'poids', 'tarif_kg' => 200, 'reference' => 'parcel-a'];
        $this->postJson($base, ['Idsuccursale_destination'=>$input['Idsuccursale']]+$input)->assertUnprocessable();
        $first = $this->postJson($base, $input)->assertCreated()->assertJsonPath('data.prix', '500.00')
            ->assertJsonMissingPath('data.Otp_valide');
        $id = $first->json('data.Idcolis');
        $this->getJson('/api/finances/echeances?filtre=colis&devise=CDF&jour='.now('Africa/Lubumbashi')->toDateString())
            ->assertOk()->assertJsonPath('data.a_recevoir',30000)->assertJsonPath('data.retards',0);
        $track = fn () => $this->postJson('/api/public/verification',['reference'=>$first->json('data.CodeColis')])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertGuest('sanctum');
        $this->postJson('/api/public/verification',['reference'=>'123456'])->assertUnprocessable();
        $this->postJson('/api/public/verification',['reference'=>'MTK-0000000000000000'])->assertNotFound();
        $this->assertTrue($track()->headers->hasCacheControlDirective('no-store'));
        $track()->assertJsonPath('etat','enregistre')->assertExactJsonStructure([
            'type','etat','agence','depart','arrivee','guichet','adresse','recu_le','enregistre_le',
        ]);
        $this->actingAs($this->admin, 'sanctum');
        $uri = "$base/$id";
        $this->assertSame(20000,$first->json('data.paye_centimes'));
        $payments = "$uri/reglements";
        $movement = ['reference'=>'test-refund','mode'=>'especes','devise'=>'CDF','centimes'=>5000,'nature'=>'remboursement',
            'motif'=>'Correction du dépôt','paye_avant'=>20000];
        $latest=$this->getJson($payments)->assertOk()->json('data.0.id');
        $this->postJson($payments,['dernier_recu'=>0]+$movement)->assertConflict();
        \Illuminate\Support\Facades\DB::table('colis')->where('Idcolis',$id)->decrement('paye_centimes');
        $this->postJson($payments,['paye_avant'=>19999]+$movement)->assertConflict();
        \Illuminate\Support\Facades\DB::table('colis')->where('Idcolis',$id)->increment('paye_centimes');
        $movement['dernier_recu']=$latest;
        $this->postJson($payments,$movement)->assertOk()->assertJsonPath('data.solde_centimes',35000);
        $this->postJson($payments,$movement)->assertOk();
        $this->postJson($payments,['centimes'=>1000]+$movement)->assertConflict();
        $this->postJson($payments,['reference'=>'stale']+$movement)->assertConflict();
        $this->getJson($payments)->assertJsonCount(2,'data');
        $this->deleteJson($uri)->assertConflict();
        $cash = '/api/finances/caisse?devise=CDF&jour='.now('Africa/Lubumbashi')->toDateString();
        $this->getJson($cash)->assertJsonPath('data.total.colis',20000)->assertJsonPath('data.total.colis_rembourses',5000)
            ->assertJsonPath('data.total.theorique',15000);
        $track()->assertJsonPath('guichet','Idsuccursale_arrivee');
        $third = \App\Models\Succursale::create(['Idagence'=>$this->admin->Idagence,'nom'=>'Autre',
            'adresse'=>'Rue','ville'=>'Goma','telephone'=>'0991234567'])->getKey();
        $wrong = $this->postJson('/api/courses',['Idsuccursale_arrivee'=>$third]+$this->stops+$trip)
            ->assertCreated()->json('data.Idcource');
        $this->getJson("$uri/courses")->assertOk()->assertJsonPath('data.total',1)->assertJsonPath('data.data.0.Idcource',$course);
        $this->getJson("$base?pour_course=$wrong&libre=1")->assertJsonPath('data.total',0);
        $this->postJson("/api/courses/$wrong/colis",['colis_ids'=>[$id]])->assertUnprocessable();
        $this->postJson($base,['Idcource'=>$wrong,'reference'=>'wrong-course']+$input)->assertUnprocessable();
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
        $track()->assertJsonPath('etat','affecte');
        $this->putJson("/api/courses/$cancelled",['Idsuccursale_arrivee'=>$third])->assertConflict();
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
        $this->postJson($base, ['reference' => 'other', 'encaissement'=>['centimes'=>1000,'mode'=>'especes'], 'Idcource' => $course, 'Idpassager' => $passenger,
            'methode_calcul_prix' => 'manuel', 'prix' => 100] + $input)->assertCreated();
        $this->assertDatabaseCount('transactions_finances', 0);
        $this->putJson($url, ['statut_enum' => 'en_cours'])->assertOk();
        $this->getJson($url)->assertJsonMissingPath('data.colis.0.Otp_valide');
        $track()->assertJsonPath('etat','en_transit');
        $this->getJson('/api/colis?compact=1&page=1')->assertOk()->assertJsonPath('data.total',2)
            ->assertJsonPath('data.data.0.courses.0.nomCourse','Trajet')
            ->assertJsonPath('data.data.0.courses.0.destination.nom','Idsuccursale_arrivee')
            ->assertJsonMissingPath('data.data.0.client')->assertJsonMissingPath('data.data.0.passager.voyageurs')
            ->assertJsonMissingPath('data.data.0.courses.0.plan_sieges');
        $this->getJson($uri)->assertJsonPath('data.statut_enum', 'en_transit')->assertJsonMissingPath('data.Otp_valide');
        $this->putJson($uri, ['statut_enum' => 'recupere'])->assertConflict();
        $review = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.bilan_actuel.devises.CDF.attendu',160000)
            ->assertJsonPath('data.bilan_actuel.devises.CDF.paye',16000)
            ->assertJsonPath('data.bilan_actuel.devises.CDF.reste',144000)
            ->assertJsonPath('data.bilan_actuel.ecart_cdf',140000)->json('data.bilan_actuel.version');
        $this->putJson($url, ['statut_enum'=>'termine'])->assertConflict();
        $this->putJson($url, ['statut_enum'=>'termine','version_bilan'=>$review])->assertUnprocessable();
        $this->putJson($url, ['statut_enum'=>'termine','version_bilan'=>$review,'motif_ecart'=>'Forfait négocié'])->assertOk();
        $this->assertDatabaseHas('transactions_finances',['Idcource'=>$course,'ventilation'=>true,'mode_paiement_Enum'=>null]);
        $this->putJson($uri, ['statut_enum'=>'livre','otp_saisi'=>$first->json('otp')])->assertForbidden();
        $this->actingAs(User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->admin->Idagence,
            'Idsuccursale'=>$this->stops['Idsuccursale_arrivee'],'est_actif'=>true]), 'sanctum');
        $track()->assertJsonPath('etat','disponible')->assertJsonMissingPath('paye_centimes');
        $this->putJson($uri,['statut_enum'=>'livre','otp_saisi'=>$first->json('otp')])->assertConflict();
        $balance = ['nature'=>'paiement','paye_avant'=>15000,'centimes'=>35000,'reference'=>'solde','mode'=>'m_pesa','devise'=>'CDF'];
        $this->postJson($payments,['nature'=>'remboursement','centimes'=>100,'motif'=>'Erreur']+$balance)->assertUnprocessable();
        $this->postJson($payments,['centimes'=>35001]+$balance)->assertUnprocessable();
        $receipt = $this->postJson($payments,$balance)->assertOk()->assertJsonPath('data.solde_centimes',0)->json('data.id');
        $this->getJson("/api/documents/recu-colis/$receipt")->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->getJson($cash)->assertJsonPath('data.total.colis',35000)->assertJsonPath('data.total.theorique',0);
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
        $track()->assertJsonPath('etat','remise_validee');
        $this->putJson($uri, ['statut_enum' => 'recupere'])->assertOk();
        $this->getJson($url)->assertJsonPath('data.bilan_cloture.devises.CDF.paye',16000)
            ->assertJsonPath('data.bilan_actuel.devises.CDF.paye',51000)
            ->assertJsonPath('data.bilan_cloture.motif','Forfait négocié');
        $track()->assertJsonPath('etat','recupere');
        $this->postJson($payments,['reference'=>'after','paye_avant'=>50000]+$movement)->assertConflict();
        $this->actingAs($this->admin,'sanctum');
        $this->getJson($cash)->assertOk()->assertJsonPath('data.total.colis',56000)
            ->assertJsonPath('data.total.colis_rembourses',5000)->assertJsonPath('data.total.autres',0)
            ->assertJsonPath('data.total.theorique',16000);
        $post=['nature'=>'paiement','mode'=>'especes','centimes'=>100000,'reference'=>'late-ticket',
            'paye_avant'=>0,'dernier_recu'=>0];
        $this->postJson("/api/passagers/$passenger/reglements",$post)->assertCreated();
        $this->postJson("/api/passagers/$passenger/reglements",$post)->assertOk();
        $this->getJson($cash)->assertJsonPath('data.total.billets',100000)
            ->assertJsonPath('data.total.theorique',116000)->assertJsonPath('data.total.autres',0);
        $this->getJson($url)->assertJsonPath('data.bilan_actuel.devises.CDF.paye',151000)
            ->assertJsonPath('data.bilan_cloture.devises.CDF.paye',16000);
        $this->getJson('/api/finances/rapport')->assertJsonPath('data.CDF.recettes',3000);
        $this->getJson('/api/finances/rentabilite?devise=CDF')->assertJsonPath('data.total.recettes',300000);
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
        $this->getJson($url)->assertOk()->assertJsonPath('data.passagers',[]);
        $this->getJson('/api/courses')->assertJsonPath('data.data.0.passagers',[]);
        $this->actingAs($to,'sanctum');
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.passagers')
            ->assertJsonPath('data.bilan_actuel.course',$course);
        $this->getJson('/api/courses')->assertJsonPath('data.total',1)->assertJsonMissingPath('data.data.0.passagers');
        $this->getJson('/api/courses?compact=1&reservation=1')->assertJsonPath('data.total',0);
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
        $this->travel(3)->minutes();
        $signal = ['etape'=>'depart', 'reference_mobile'=>'mobile-test', 'signale_le'=>now()->utc()->subMinute()->format('Y-m-d\\TH:i:s.v\\Z')];
        $this->postJson("$url/signaler", ['signale_le'=>now()->utc()->addDay()->format('Y-m-d\\TH:i:s.v\\Z')] + $signal)->assertUnprocessable();
        $this->postJson("$url/signaler", $signal)->assertOk();
        $count = \Illuminate\Support\Facades\DB::table('inbox')->count();
        $this->postJson("$url/signaler", $signal)->assertOk();
        $this->assertDatabaseCount('inbox', $count);
        $this->postJson("$url/signaler", ['reference_mobile'=>'other'] + $signal)->assertConflict();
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
        $account = ['jour'=>$now->toDateString(),'devise'=>'CDF','Idsuccursale'=>$this->stops['Idsuccursale'],'Idchauffeur'=>$driver->Idchauffeur];
        $accountUrl = '/api/finances/caisse/chauffeurs?'.http_build_query($account);
        $this->getJson($accountUrl)->assertOk()->assertJsonPath('data.bilan.commission',20000)
            ->assertJsonPath('data.bilan.solde',0)->assertJsonPath('data.bilan.marge',180000);
        $input = ['Mois'=>$now->month,'Annee'=>$now->year,'Primes'=>50,'Deduction'=>20];
        $uri .= '/salaires';
        $salary = $this->postJson($uri, $input)->assertCreated()->assertJsonPath('data.Montant_total','1230.00')->json('data.IdSalaireChauffeur');
        $this->postJson($uri, $input)->assertConflict();
        $this->postJson($uri, $input + ['revision'=>1])->assertOk();
        $pay = "$uri/$salary/payer";
        $this->postJson($pay, ['revision'=>1,'mode_paiement'=>'especes'])->assertConflict();
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson($accountUrl)->assertForbidden();
        $this->getJson('/api/chauffeur/salaires')->assertJsonCount(0,'data');
        $payment = ['revision'=>2,'mode_paiement'=>'especes'];
        $this->postJson($pay, $payment)->assertForbidden();
        $this->actingAs($this->admin, 'sanctum');
        $this->postJson($pay, $payment)->assertOk();
        $this->postJson($pay, $payment)->assertConflict();
        $this->assertDatabaseHas('depenses', ['IdSalaireChauffeur'=>$salary,'Montant'=>1230,'devise'=>'CDF']);
        $this->getJson('/api/finances/rapport')->assertJsonPath('data.CDF.recettes',2000)
            ->assertJsonPath('data.CDF.depenses',1230)->assertJsonPath('data.CDF.solde',770);
        $this->getJson('/api/finances/rentabilite?devise=CDF')->assertJsonPath('data.total.resultat',77000);
        $this->actingAs($this->driver, 'sanctum');
        $this->getJson('/api/chauffeur/salaires')->assertJsonCount(1,'data');
    }

    public function test_driver_reviews(): void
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
        $url = '/api/admin/chauffeurs/'.$this->driver->id;
        $rate = "$url/courses/$course/evaluation";
        $this->postJson($rate,['note'=>5])->assertNotFound();
        $time = now()->subHour();
        $row = array_replace($row, ['statut_enum'=>'termine','departureTime'=>$time,
            'depart_signale_le'=>$time->copy()->addMinutes(15),'depart_confirme_le'=>$time->copy()->addMinutes(20),
            'arrivee_confirme_le'=>now()]);
        (clone $db)->where('Idcource',$course)->update($row);
        $second = (clone $db)->insertGetId(array_replace($row,['depart_signale_le'=>null]));
        (clone $db)->insert(array_replace($row,['departureTime'=>null]));
        $this->postJson($rate,['note'=>6])->assertUnprocessable();
        $this->postJson($rate,['note'=>5,'commentaire'=>'Excellent'])->assertCreated();
        $this->postJson($rate,['note'=>1])->assertConflict();
        $this->postJson("$url/courses/$second/evaluation",['note'=>4])->assertCreated();
        $this->getJson("$url/performance?filtre=notees")->assertOk()->assertJsonPath('stats.mesures',2)
            ->assertJsonPath('stats.ponctuels',1)->assertJsonPath('stats.moyenne',4.5)
            ->assertJsonPath('classement.0.notes',2)->assertJsonPath('semaines.3',3)
            ->assertJsonPath('historique.total',2)->assertJsonFragment(['commentaire'=>'Excellent']);
        $this->getJson("$url/performance?filtre=attente")->assertJsonPath('historique.total',1);
        $this->getJson($url)->assertJsonPath('chauffeur.NoteMoyenne','4.50');
        $this->actingAs($this->driver,'sanctum');
        $this->postJson($rate,['note'=>5])->assertForbidden();
        $this->getJson("$url/performance")->assertForbidden();
        $this->actingAs(User::factory()->create(['role_enum'=>'adminSuccursale','est_actif'=>true,
            'Idagence'=>$this->admin->Idagence,'Idsuccursale'=>$this->stops['Idsuccursale']]),'sanctum');
        $this->getJson("$url/performance")->assertNotFound();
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
        $snapshot=['paye_avant'=>0,'dernier_recu'=>0];
        $first=$this->postJson($path,$snapshot+$pay)->assertCreated()
            ->assertJsonPath('data.repartition.1.centimes',50025)->json('data.id');
        $this->postJson($path,$snapshot+$pay)->assertOk()->assertJsonPath('data.id',$first);
        $other=['reference'=>'second-agent','centimes'=>1000]+$pay;
        $this->postJson($path,$snapshot+$other)->assertConflict();
        $this->postJson($path,['paye_avant'=>150025,'dernier_recu'=>0]+$other)->assertConflict();
        $this->postJson($path,['paye_avant'=>0,'dernier_recu'=>$first]+$other)->assertConflict();
        $this->assertDatabaseCount('reglements_billets',1);
        $seat=\App\Models\Voyageur::findOrFail($people[0]['id']);
        \Illuminate\Support\Facades\DB::table('voyageurs')->where('id',$seat->id)->decrement('paye_centimes');
        $this->postJson($path,$other)->assertConflict();
        \Illuminate\Support\Facades\DB::table('voyageurs')->where('id',$seat->id)->increment('paye_centimes');
        $this->getJson('/api/finances/echeances?filtre=billet&devise=CDF&jour='.now('Africa/Lubumbashi')->toDateString())
            ->assertOk()->assertJsonPath('data.a_recevoir',149975)->assertJsonPath('data.lignes.data.0.montant',300000);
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
        // Same monetary balance, but a payment and a refund occurred since the first receipt.
        $this->postJson($path,['dernier_recu'=>$first,'paye_avant'=>150025]+$other)->assertConflict();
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

    public function test_seat_plan(): void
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
        $planUrl = '/api/vehicules/'.$trip['Idvehicule'].'/plan-sieges';
        $plan = ['disposition'=>'1+2','bloques'=>[2]];
        $this->putJson($planUrl,['bloques'=>[5]]+$plan)->assertUnprocessable();
        $this->putJson($planUrl,['bloques'=>[1,1]]+$plan)->assertUnprocessable();
        $this->putJson($planUrl,$plan)->assertOk()->assertJsonPath('data.plan_sieges.bloques',[2]);
        $this->getJson($url)->assertJsonPath('data.plan_sieges.disposition','1+2');
        $this->postJson($base,['sieges'=>[1,2,3]]+$input)->assertConflict();
        $this->postJson($base,$input)->assertCreated()->assertJsonPath('data.sieges',[1,3,4]);
        $this->putJson($planUrl,['bloques'=>[3]]+$plan)->assertConflict();
        $this->postJson($base,['reference'=>'other','nomPassager'=>'Test','nombre_sieges'=>1,
            'tarif_unitaire'=>1000,'Idcource'=>$course])->assertConflict();
        $this->putJson($planUrl,['bloques'=>[]]+$plan)->assertOk();
        $this->actingAs($this->driver,'sanctum');
        $this->putJson($planUrl,$plan)->assertForbidden();
    }

    public function test_booking_deadlines(): void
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
        $this->getJson('/api/courses?compact=1&reservation=1')->assertOk()->assertJsonFragment(['Idcource'=>$course,'places_libres'=>4]);
        $this->postJson($base,['duree_minutes'=>-2]+$input)->assertUnprocessable();
        $input['duree_minutes'] = 15;
        $id = $this->postJson($base,$input)->assertCreated()->json('data.Idpassager');
        $this->getJson('/api/courses?compact=1&reservation=1')->assertJsonFragment(['places_libres'=>1]);
        $this->travel(10)->minutes();
        $this->postJson($base,$input)->assertOk();
        $this->postJson($base,['duree_minutes'=>30]+$input)->assertConflict();
        $this->putJson("$base/$id",['nomPassager'=>'Test 2'])->assertOk();
        $this->travel(6)->minutes();
        $this->postJson("$base/$id/billet")->assertConflict();
        $this->assertNotNull(\App\Models\Passager::find($id)->expire_le);
        $issued = $this->postJson($base,['reference'=>'retry']+$input)->assertCreated()
            ->assertJsonPath('data.sieges',[1,2,3])->json('data.Idpassager');
        $this->postJson("$base/$issued/billet")->assertOk()->assertJsonPath('data.echeance_le',null);
        $single = ['nomPassager'=>'Solo','nombre_sieges'=>1,'tarif_unitaire'=>100,'Idcource'=>$course];
        $due = $this->postJson($base,['duree_minutes'=>15]+$single)->assertCreated()->json('data.Idpassager');
        $this->travel(16)->minutes();
        $this->artisan('reservations:expirer')->assertSuccessful();
        $this->artisan('reservations:expirer')->assertSuccessful();
        $this->assertNotNull(\App\Models\Passager::find($due)->expire_le);
        $this->assertNull(\App\Models\Passager::find($issued)->annule_le);
        $this->postJson($base,['duree_minutes'=>15]+$single)->assertCreated();
        $this->travel(16)->minutes();
        $this->postJson($base,$single)->assertCreated()->assertJsonPath('data.sieges',[4]);
    }

    public function test_custom_terms_for_traveller_booking(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $trip = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $this->driver->fresh()->chauffeur->Idchauffeur, 'Idvehicule' => $this->vehicle(),
            'PrixEstime' => 3000, 'LatitudeDepart' => 1, 'LongitudeDepart' => 2, 'LatitudeArrivee' => 3,
            'LongitudeArrive' => 4, 'Distance_Km' => 25];
        $db = \Illuminate\Support\Facades\DB::class;
        $db::table('succursales')->where('Idsuccursale',$this->stops['Idsuccursale'])->update(['ville'=>'Beni']);
        $db::table('succursales')->where('Idsuccursale',$this->stops['Idsuccursale_arrivee'])->update(['ville'=>'Goma']);
        $trip['Iditinerary'] = $this->postJson('/api/itineraries', ['nom'=>'Express','adresse_depart'=>'A',
            'adresse_arrivee'=>'B','prix_base_passager'=>12500,'Idsuccursale_depart'=>$this->stops['Idsuccursale'],
            'Idsuccursale_arrivee'=>$this->stops['Idsuccursale_arrivee']])->assertCreated()->json('data.Iditinerary');
        $day = now('Africa/Lubumbashi')->addDays(2)->startOfDay()->addMinutes(30);
        $trip['departureTime'] = $day->toISOString();
        $id = $this->postJson('/api/courses',$this->stops+$trip)->assertCreated()->json('data.Idcource');
        $this->putJson("/api/courses/$id",['publiee'=>true])->assertOk();
        $root = '/api/voyageur';
        $this->getJson("$root/profil")->assertForbidden();
        $adminToken = $this->admin->createToken('session')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $credentials = ['email'=>'client@example.org','password'=>'example1234'];
        $data = ['nom'=>'Test','telephone'=>'0991234567','password_confirmation'=>$credentials['password']];
        $one = $this->postJson("$root/inscription",$credentials+$data)->assertCreated()->json('token');
        $two = $this->postJson("$root/inscription",['email'=>'second@example.org']+$credentials+$data)->assertCreated()->json('token');
        $switch = function ($token) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token);
        };
        $switch($one);
        $this->getJson('/api/me')->assertForbidden();
        $this->getJson('/api/courses')->assertForbidden();
        $this->putJson("$root/profil",['nom'=>'Marie','telephone'=>'0991234568'])->assertJsonPath('nom','Marie');
        $favorite = "$root/favoris/".$this->admin->Idagence;
        $this->putJson($favorite,['favori'=>true])->assertNoContent();
        $this->putJson($favorite,['favori'=>true])->assertNoContent();
        $this->getJson("$root/favoris")->assertJsonPath('ids',[$this->admin->Idagence]);
        $this->getJson("$root/favoris?liste=1")->assertJsonPath('total',1);
        $this->getJson("$root/nouveautes")->assertJsonCount(0,'data');
        $this->travel(2)->seconds();
        $course=\App\Models\Course::findOrFail($id);
        $course->update(['publiee'=>false]);
        $course->update(['publiee'=>true]);
        $this->getJson("$root/nouveautes")->assertJsonPath('data.0.course',$id);
        $switch($two);
        $this->getJson("$root/favoris")->assertJsonPath('ids',[]);
        $switch($one);
        $this->putJson($favorite,['favori'=>false])->assertNoContent();
        $this->getJson("$root/favoris")->assertJsonPath('ids',[]);
        $this->getJson("$root/voyages/$id/sieges")->assertOk()->assertJsonPath('capacite',4);
        $base = "$root/reservations";
        $hold = ['voyage'=>$id,'reference'=>'mobile-123','sieges'=>[1,3],'noms'=>['Marie','Alice'],'tarif_cdf'=>12500];
        $switch($adminToken);
        $url = '/api/agences/'.$this->admin->Idagence.'/conditions';
        $rules = $this->getJson($url)->assertOk()->json('data');
        $new = ['reservation'=>45,'acompte'=>30,'embarquement'=>10,'annulation'=>60,
            'modification'=>120,'bagages'=>'Un sac','poids_colis'=>25]+$rules;
        $this->postJson($url,['acompte'=>0]+$new)->assertUnprocessable();
        $this->postJson($url,$new)->assertOk()->assertJsonPath('data.version',1);
        $this->postJson($url,$new)->assertConflict();
        $switch($one);
        $this->getJson("$root/voyages/$id/sieges")->assertJsonPath('conditions.acompte',30);
        $this->postJson($base,$hold)->assertConflict();
        $booking = $this->postJson($base,['version_conditions'=>1]+$hold)->assertCreated()->json('id');
        $row = \App\Models\Passager::findOrFail($booking);
        $this->assertEqualsWithDelta(45,now()->diffInMinutes($row->echeance_le),0.1);
        $switch($adminToken);
        $this->postJson($url,['version'=>1]+$rules)->assertOk();
        $pay = "/api/passagers/$booking/reglements";
        $cash = ['guichet'=>true,'nature'=>'paiement','mode'=>'especes','centimes'=>750000,'reference'=>'first'];
        $this->postJson($pay,['centimes'=>749999]+$cash)->assertUnprocessable();
        $this->postJson($pay,$cash)->assertCreated();
        $this->assertEquals(7500,$row->fresh()->tarif_paye);
        $switch($one);
        $this->getJson($base)->assertJsonPath('data.0.conditions.bagages','Un sac');
        $switch($adminToken);
        $this->travelTo($day->copy()->subMinutes(5)->utc());
        $this->postJson("/api/courses/$id/embarquement",['billet'=>$row->fresh()->voyageurs->first()->billet])->assertConflict();
        $refund = ['nature'=>'remboursement','motif'=>'Départ supprimé','mode'=>'especes','centimes'=>750000,'reference'=>'refund'];
        $this->postJson($pay,$refund)->assertConflict();
        $this->postJson($pay,['annulation_agence'=>true]+$refund)->assertCreated();
        $this->assertDatabaseHas('journal_financier',['motif'=>'Annulation par l’agence · Départ supprimé']);
        $this->putJson("/api/courses/$id",['statut_enum'=>'annulee'])->assertOk();
    }

    public function test_course_creation_replay_is_rejected(): void
    {
        [$id,,, $token,,, $switch, $db, $trip] = $this->bookingFixture();
        $switch($token);
        $payload = ['reference_creation'=>'retry-123'] + $this->stops + $trip;
        $this->postJson('/api/courses', $payload)->assertCreated()->assertJsonMissingPath('data.reference_creation');
        $this->postJson('/api/courses', $payload)->assertStatus(409);
        $this->postJson('/api/courses', ['nomCourse'=>'Changed'] + $payload)->assertStatus(409);
        $this->assertSame(1, $db::table('courses')->whereNotNull('reference_creation')->count());
    }

    public function test_mobile_list_volume(): void
    {
        [$id,,, $token,,, $switch, $db] = $this->bookingFixture();
        $switch($token);
        $parcelId = $this->postJson('/api/colis', [
            'payeur'=>'destinataire', 'Idsuccursale_destination'=>$this->stops['Idsuccursale_arrivee'],
            'Idsuccursale'=>$this->stops['Idsuccursale'], 'nomExpediteur'=>'Alice', 'TelephoneExpedit'=>'123456',
            'nomDestinateur'=>'Bob', 'Poids'=>2.5, 'methode_calcul_prix'=>'poids', 'tarif_kg'=>200, 'reference'=>'parcel-a',
        ])->assertCreated()->json('data.Idcolis');
        $trip = (array) $db::table('courses')->where('Idcource',$id)->first();
        $parcel = (array) $db::table('colis')->where('Idcolis',$parcelId)->first();
        foreach (array_chunk(range(1001,3000), 15) as $ids) {
            $rows = [];
            foreach ($ids as $i) {
                $rows['courses'][] = ['Idcource'=>$i] + $trip;
                $rows['passagers'][] = ['Idcource'=>$i,'Idagence'=>$trip['Idagence'],'nomPassager'=>'Test','tarif_paye'=>100,'tarif_unitaire'=>100];
                $rows['colis'][] = ['Idcolis'=>$i,'CodeColis'=>"TEST-$i",'reference'=>"parcel-$i"] + $parcel;
                $rows['courses_colis'][] = ['Idcolis'=>$i,'Idcource'=>$i,'date_transport'=>now()];
            }
            foreach ($rows as $table=>$batch) {
                $db::table($table)->insert($batch);
            }
        }
        foreach (['courses?reservation=1','courses?page=50','colis?page=50'] as $path) {
            $db::flushQueryLog();
            $db::enableQueryLog();
            try {
                $start = hrtime(true);
                $response = $this->getJson("/api/$path&compact=1")->assertOk()->assertJsonCount(20,'data.data');
                $elapsed = (hrtime(true)-$start)/1e6;
                $count = count($db::getQueryLog());
                if (getenv('MOTOKA_PROFILE')) {
                    fprintf(STDERR, "%s %.1f ms %d SQL %d bytes\n", $path, $elapsed, $count, strlen($response->getContent()));
                }
                $this->assertLessThan(20, $count);
            } finally {
                $db::disableQueryLog();
            }
        }
    }

    private function bookingFixture(): array
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $trip = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $this->driver->fresh()->chauffeur->Idchauffeur, 'Idvehicule' => $this->vehicle(),
            'PrixEstime' => 3000, 'LatitudeDepart' => 1, 'LongitudeDepart' => 2, 'LatitudeArrivee' => 3,
            'LongitudeArrive' => 4, 'Distance_Km' => 25];
        $db = \Illuminate\Support\Facades\DB::class;
        $db::table('succursales')->where('Idsuccursale',$this->stops['Idsuccursale'])->update(['ville'=>'Beni']);
        $db::table('succursales')->where('Idsuccursale',$this->stops['Idsuccursale_arrivee'])->update(['ville'=>'Goma']);
        $trip['Iditinerary'] = $this->postJson('/api/itineraries', ['nom'=>'Express','adresse_depart'=>'A',
            'adresse_arrivee'=>'B','prix_base_passager'=>12500,'Idsuccursale_depart'=>$this->stops['Idsuccursale'],
            'Idsuccursale_arrivee'=>$this->stops['Idsuccursale_arrivee']])->assertCreated()->json('data.Iditinerary');
        $day = now('Africa/Lubumbashi')->addDays(2)->startOfDay()->addMinutes(30);
        $trip['departureTime'] = $day->toISOString();
        $id = $this->postJson('/api/courses',$this->stops+$trip)->assertCreated()->json('data.Idcource');
        $this->putJson("/api/courses/$id",['publiee'=>true])->assertOk();
        $root = '/api/voyageur';
        $this->getJson("$root/profil")->assertForbidden();
        $adminToken = $this->admin->createToken('session')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $credentials = ['email'=>'client@example.org','password'=>'example1234'];
        $data = ['nom'=>'Test','telephone'=>'0991234567','password_confirmation'=>$credentials['password']];
        $one = $this->postJson("$root/inscription",$credentials+$data)->assertCreated()->json('token');
        $two = $this->postJson("$root/inscription",['email'=>'second@example.org']+$credentials+$data)->assertCreated()->json('token');
        $switch = function ($token) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token);
        };
        return [$id,$day,$root,$adminToken,$one,$two,$switch,$db,$trip,$credentials,$data];
    }

    public function test_arrival_branch_gets_totals_without_origin_booking_records(): void
    {
        [$id,$day,$root,$adminToken,$one,$two,$switch]=$this->bookingFixture();
        $switch($one);
        $booking=$this->postJson("$root/reservations",['voyage'=>$id,'reference'=>'branch-check-01',
            'sieges'=>[1],'noms'=>['Test voyageur confidentiel'],'tarif_cdf'=>12500])->assertCreated()->json('id');
        foreach (['Idsuccursale','Idsuccursale_arrivee'] as $key) {
            $user=User::factory()->create(['role_enum'=>'adminSuccursale','est_actif'=>true,
                'Idagence'=>$this->admin->Idagence,'Idsuccursale'=>$this->stops[$key]]);
            $switch($user->createToken('session')->plainTextToken);
            $detail=$this->getJson("/api/courses/$id")->assertOk();
            $list=$this->getJson('/api/courses')->assertOk();
            if ($key==='Idsuccursale') {
                $detail->assertJsonPath('data.passagers.0.Idpassager',$booking);
                $list->assertJsonPath('data.data.0.passagers.0.Idpassager',$booking);
                $this->getJson("/api/passagers/$booking")->assertOk();
            } else {
                $detail->assertJsonPath('data.bilan_actuel.en_attente',1)->assertJsonMissingPath('data.passagers');
                $list->assertJsonMissingPath('data.data.0.passagers');
                $this->getJson("/api/passagers/$booking")->assertNotFound();
            }
        }
    }

    public function test_traveller_rewards(): void
    {
        [$id,$day,$root,$adminToken,$one,$two,$switch,$db]=$this->bookingFixture();
        $agency=$this->admin->Idagence;
        $switch($adminToken);
        $settings="/api/agences/$agency/fidelite";
        $stats="$settings/statistiques";
        $this->getJson($stats)->assertOk()->assertJsonPath('membres',0)->assertJsonPath('taux_retour',null)
            ->assertJsonPath('points.disponibles',0)->assertJsonPath('remises_centimes',0);
        $this->getJson('/api/agences/'.($agency+1).'/fidelite/statistiques')->assertForbidden();
        $this->putJson($settings,['actif'=>true,'points'=>10,'mois'=>12,'version'=>0])->assertOk();
        foreach (['pourcentage'=>20,'montant'=>500,'gratuit'=>null] as $type=>$value) {
            $this->postJson("$settings/recompenses",['nom'=>$type,'type'=>$type,'valeur'=>$value,
                'points'=>10,'active'=>true])->assertCreated();
        }
        $switch($one);
        $owner=$this->getJson("$root/profil")->json('id');
        $db::table('credits_fidelite')->insert(['Idagence'=>$agency,'Idcource'=>$id,'traveller_id'=>$owner,
            'points'=>15,'credite_le'=>now()]);
        $base="$root/reservations";
        $hold=['voyage'=>$id,'reference'=>'reward-001','sieges'=>[1],'noms'=>['Marie'],'tarif_cdf'=>12500];
        $offers=$this->getJson("$root/voyages/$id/sieges")->assertOk()->json('offres');
        $this->assertEquals([1000000,1200000,0],array_column($offers,'net'));
        $pick=fn($i)=>array_intersect_key($offers[$i],array_flip(['id','version','net']));
        $this->postJson($base,['avantage'=>['net'=>1]+$pick(0)]+$hold)->assertConflict();
        $this->postJson($base,['avantage'=>$pick(0),'sieges'=>[1,2],'noms'=>['A','B']]+$hold)->assertConflict();
        $reservation=['avantage'=>$pick(0)]+$hold;
        $first=$this->postJson($base,$reservation)->assertCreated()->json('id');
        $this->postJson($base,$reservation)->assertOk();
        $this->getJson("$root/fidelite")->assertJsonPath('cartes.0.solde',5);
        $this->deleteJson("$base/$first")->assertNoContent();
        $this->getJson("$root/fidelite")->assertJsonPath('cartes.0.solde',15);
        $expired=$this->postJson($base,['reference'=>'expired-001']+$reservation)->assertCreated()->json('id');
        $db::table('passagers')->where('Idpassager',$expired)->update(['echeance_le'=>now()->subMinute()]);
        $this->getJson("$root/fidelite")->assertJsonPath('cartes.0.solde',15);
        $paid=$this->postJson($base,['reference'=>'reward-paid','avantage'=>$pick(1)]+$hold)->assertCreated()->json('id');
        $switch($adminToken);
        $cash=['guichet'=>true,'nature'=>'paiement','mode'=>'especes','centimes'=>1200000,'reference'=>'paid-reward'];
        $payment="/api/passagers/$paid/reglements";
        $this->postJson($payment,['total_attendu'=>1250000]+$cash)->assertConflict();
        $this->postJson($payment,['total_attendu'=>1200000]+$cash)->assertCreated();
        $finance='/api/finances/fidelite?devise=CDF';
        $this->getJson($finance)->assertOk()->assertJsonPath('bilan.brut',1250000)
            ->assertJsonPath('bilan.remises',50000)->assertJsonPath('bilan.net',1200000)
            ->assertJsonPath('bilan.encaisse_net',1200000)->assertJsonPath('bilan.anomalies',0)
            ->assertJsonPath('data.0.resultat',0);
        $this->getJson($finance.'&Idagence='.($agency+1))->assertForbidden();
        $this->getJson($finance.'&alertes=1')->assertJsonPath('total',0);
        $this->getJson($finance.'&au=2001-01-01')->assertJsonPath('total',0);
        $this->getJson($finance.'&du='.$day->toDateString().'&au='.$day->toDateString())->assertJsonPath('total',1);
        $this->postJson($payment,['nature'=>'remboursement','guichet'=>false,'motif'=>'Annulation','reference'=>'refund-reward']+$cash)->assertCreated();
        $this->deleteJson("/api/passagers/$paid")->assertSuccessful();
        $switch($one);
        $this->getJson("$root/fidelite")->assertJsonPath('cartes.0.solde',15);
        $pending=$this->postJson($base,['reference'=>'reward-002']+$hold)->assertCreated()->json('id');
        $path="$base/$pending/recompenses";
        $switch($two);
        $this->postJson($path,['avantage'=>$pick(2)])->assertNotFound();
        $switch($one);
        $this->getJson($path)->assertJsonCount(3,'offres');
        $this->postJson($path,['avantage'=>$pick(2)])->assertNoContent();
        $this->postJson($path,['avantage'=>$pick(2)])->assertNoContent();
        $this->getJson("$root/fidelite")->assertJsonPath('cartes.0.solde',5);
        $switch($adminToken);
        $this->getJson($stats)->assertOk()->assertJsonPath('points.reserves',10)
            ->assertJsonPath('points.disponibles',5)->assertJsonPath('billets',0);
        $this->postJson("/api/passagers/$pending/billet")->assertSuccessful();
        $this->getJson($finance)->assertOk()->assertJsonPath('bilan.brut',1250000)
            ->assertJsonPath('bilan.net',0)->assertJsonPath('bilan.valeur_offerts',1250000)
            ->assertJsonPath('bilan.remboursements',1200000)->assertJsonPath('bilan.points_restitues',30)
            ->assertJsonPath('bilan.anomalies',0);
        $db::table('utilisations_fidelite')->where('Idpassager',$pending)->update(['points'=>9]);
        $this->getJson($finance.'&alertes=1')->assertJsonPath('bilan.anomalies',1)->assertJsonPath('data.0.alertes.0.reservation',$pending);
        $db::table('utilisations_fidelite')->where('Idpassager',$pending)->update(['points'=>10]);
        $this->getJson($stats)->assertOk()->assertJsonPath('points.reserves',0)
            ->assertJsonPath('points.consommes',10)->assertJsonPath('points.distribues',15)
            ->assertJsonPath('billets',1)->assertJsonPath('remises_centimes',1250000)
            ->assertJsonPath('recompenses.0.nom','gratuit')->assertJsonPath('voyageurs.0.voyages',1)
            ->assertJsonMissingPath('voyageurs.0.email')->assertJsonPath('taux_retour',0);
        $db::table('credits_fidelite')->where('traveller_id',$owner)->update(['points'=>9]);
        $this->getJson($finance.'&alertes=1')->assertJsonPath('data.0.alertes.0.motifs.0','Crédit dépassé');
        $db::table('credits_fidelite')->where('traveller_id',$owner)->update(['points'=>15,'expire_le'=>now()->subDay()]);
        $this->getJson($finance)->assertJsonPath('bilan.points_perimes',30)->assertJsonPath('bilan.points_restitues',0);
        $this->getJson($stats)->assertJsonPath('points.expires',5)->assertJsonPath('points.disponibles',0);
        $db::table('credits_fidelite')->where('traveller_id',$owner)->update(['expire_le'=>null]);
        $switch($one);
        $this->getJson($base)->assertJsonPath('data.0.etat','confirmee')->assertJsonPath('data.0.avantage.net',0);
        $feed=$this->getJson("$root/fidelite/alertes")->assertOk()->json('data');
        $this->assertCount(3,array_filter($feed,fn($n)=>$n['type']==='restitution'));
        $this->assertCount(1,array_filter($feed,fn($n)=>$n['type']==='utilisation'));
        $this->postJson($base,['reference'=>'reward-003','sieges'=>[2],'avantage'=>$pick(1)]+$hold)->assertConflict();
        $this->getJson($stats)->assertForbidden();
        $this->getJson($finance)->assertForbidden();
        $this->getJson("$root/fidelite/alertes")->assertJsonCount(0,'rappels');
        $this->assertDatabaseCount('reglements_billets',2);
        $switch($two);
        $second=$this->getJson("$root/profil")->json('id');
        $extra=\App\Models\Course::findOrFail($id)->replicate();
        $extra->save();
        foreach ([[$owner,$extra->getKey()],[$second,$id]] as [$traveller,$course]) {
            $db::table('credits_fidelite')->insert(['Idagence'=>$agency,'Idcource'=>$course,
                'traveller_id'=>$traveller,'points'=>10,'credite_le'=>now()]);
        }
        $switch($adminToken);
        $this->getJson($stats)->assertJsonPath('membres',2)->assertJsonPath('membres_reguliers',1)
            ->assertJsonPath('taux_retour',50)->assertJsonPath('voyageurs.0.voyages',2)
            ->assertJsonPath('points.disponibles',25);
    }

    public function test_traveller_booking(): void
    {
        [$id,$day,$root,$adminToken,$one,$two,$switch,$db,$trip,$credentials,$data]=$this->bookingFixture();
        $switch($one);
        $this->getJson('/api/me')->assertForbidden();
        $this->getJson('/api/courses')->assertForbidden();
        $this->putJson("$root/profil",['nom'=>'Marie','telephone'=>'0991234568'])->assertJsonPath('nom','Marie');
        $this->getJson("$root/voyages/$id/sieges")->assertOk()->assertJsonPath('capacite',4);
        $base = "$root/reservations";
        $hold = ['voyage'=>$id,'reference'=>'mobile-123','sieges'=>[1,3],'noms'=>['Marie','Alice'],'tarif_cdf'=>12500];
        $this->postJson($base,['tarif_cdf'=>1]+$hold)->assertConflict();
        $this->postJson($base,['noms'=>['Marie']]+$hold)->assertUnprocessable();
        $booking = $this->postJson($base,$hold)->assertCreated()->json('id');
        $this->postJson($base,$hold)->assertOk()->assertJsonPath('id',$booking);
        $this->getJson($base)->assertJsonPath('data.0.etat','attente')->assertJsonPath('data.0.voyageurs.1.billet',null);
        $switch($two);
        $this->getJson($base)->assertJsonCount(0,'data');
        $this->deleteJson("$base/$booking")->assertNotFound();
        $this->getJson("$root/voyages/$id/sieges")->assertJsonPath('occupes',[1,3])->assertJsonMissing(['nom'=>'Marie']);
        $this->postJson($base,$hold)->assertConflict();
        $other = $this->postJson($base,['sieges'=>[2,4]]+$hold)->assertCreated()->json('id');
        $this->deleteJson("$base/$other")->assertNoContent();
        $this->getJson($base)->assertJsonPath('data.0.etat','annulee');
        $this->postJson($base,['reference'=>'another-01','sieges'=>[2,4]]+$hold)->assertCreated();
        $switch($adminToken);
        $this->assertDatabaseHas('inbox',['user_id'=>$this->admin->id,'titre'=>'Paiement attendu au guichet','resource_id'=>$id]);
        $this->assertTrue(\App\Models\Passager::find($booking)->echeance_le->equalTo($day->copy()->subHours(2)));
        $this->putJson("/api/courses/$id",['marge_guichet'=>360])->assertConflict();
        $this->postJson("/api/passagers/$booking/billet")->assertConflict();
        $pay = "/api/passagers/$booking/reglements";
        $cash = ['guichet'=>true,'nature'=>'paiement','mode'=>'especes','centimes'=>2500000,'reference'=>'cash-test'];
        $this->postJson($pay,['centimes'=>1]+$cash)->assertUnprocessable();
        $this->assertNull(\App\Models\Passager::find($booking)->billet);
        $this->postJson($pay,$cash)->assertCreated();
        $this->postJson($pay,$cash)->assertOk();
        $this->postJson($pay,['reference'=>'cash-2']+$cash)->assertConflict();
        $this->assertDatabaseCount('reglements_billets',1);
        $this->assertEquals(25000,\App\Models\Passager::find($booking)->tarif_paye);
        $switch($one);
        $this->deleteJson("$base/$booking")->assertConflict();
        $people = $this->getJson($base)->assertJsonPath('data.0.etat','confirmee')->json('data.0.voyageurs');
        $this->assertNotEmpty($people[0]['billet']);
        $this->assertNotSame($people[0]['billet'],$people[1]['billet']);
        $this->getJson("$base?wallet=1")->assertJsonPath('wallet.0.id',$booking)
            ->assertJsonPath('wallet.0.voyageurs.1.billet',$people[1]['billet']);
        $url = "$base/$booking/billets/".$people[1]['id'];
        $pdf = $this->getJson($url)->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertTrue($pdf->headers->hasCacheControlDirective('no-store'));
        $this->getJson("$base/$booking/billets/999999")->assertNotFound();
        $switch($two);
        $this->getJson($url)->assertNotFound();
        $this->getJson("$base?wallet=1")->assertJsonCount(0,'wallet')->assertJsonCount(1,'pending');
        $switch($one);
        $this->travel(31)->minutes();
        $switch($two);
        $this->getJson($base)->assertJsonPath('data.0.etat','attente');
        $this->travelTo($day->copy()->subHours(2)->utc());
        $this->getJson($base)->assertJsonPath('data.0.etat','expiree');
        $this->postJson($base,['reference'=>'late-attempt','sieges'=>[2,4]]+$hold)->assertConflict();
        $this->getJson("$root/voyages/$id/sieges")->assertJsonPath('occupes',[1,3]);
        $switch($one);
        $this->getJson($base)->assertJsonPath('data.0.etat','confirmee');
        $loyalty='/api/agences/'.$this->admin->Idagence.'/fidelite';
        $wallet="$root/fidelite";
        $this->getJson($wallet)->assertJsonPath('cartes',[]);
        $this->getJson($loyalty)->assertForbidden();
        $switch($adminToken);
        $this->getJson($loyalty)->assertJsonPath('actif',false);
        $plan=['actif'=>true,'points'=>15,'mois'=>1,'version'=>0];
        $this->putJson($loyalty,['points'=>0]+$plan)->assertUnprocessable();
        $this->putJson($loyalty,$plan)->assertJsonPath('version',1);
        $this->putJson($loyalty,$plan)->assertConflict();
        $catalog="$loyalty/recompenses";
        $offer=['nom'=>'Petit trajet','type'=>'pourcentage','valeur'=>15,'points'=>10,'active'=>true];
        $this->postJson($catalog,['valeur'=>100]+$offer)->assertUnprocessable();
        $this->postJson($catalog,['points'=>0]+$offer)->assertUnprocessable();
        $reward=$this->postJson($catalog,$offer)->assertCreated()->json('data.0.id');
        $this->putJson("$catalog/$reward",['version'=>1,'points'=>20]+$offer)->assertOk();
        $this->putJson("$catalog/$reward",['version'=>1]+$offer)->assertConflict();
        $this->postJson($catalog,['nom'=>'Beni','type'=>'montant','valeur'=>2000]+$offer)->assertCreated();
        $this->postJson($catalog,['type'=>'gratuit']+$offer)->assertUnprocessable();
        $this->postJson($catalog,['nom'=>'Trajet offert','type'=>'gratuit','active'=>false,'points'=>100])->assertCreated();
        $this->getJson($catalog)->assertJsonCount(3,'data');
        $this->getJson('/api/agences/'.($this->admin->Idagence+1).'/fidelite/recompenses')->assertForbidden();
        $switch($one);
        $endpoint="$root/historique/$id/avis";
        $this->postJson($endpoint,['note'=>5])->assertForbidden();
        $db::table('courses')->where('Idcource',$id)->update(['statut_enum'=>'termine']);
        $this->postJson($endpoint,['note'=>5])->assertForbidden();
        $closed=\App\Models\Course::findOrFail($id);
        \App\Services\Loyalty::credit($closed);
        $this->getJson($wallet)->assertJsonPath('cartes',[]);
        $db::table('voyageurs')->where('Idpassager',$booking)->update(['embarque_le'=>now()]);
        \App\Services\Loyalty::credit($closed);
        \App\Services\Loyalty::credit($closed);
        $this->getJson($wallet)->assertJsonPath('cartes.0.solde',15)->assertJsonPath('total',1);
        $alerts="$wallet/alertes";
        $feed=$this->getJson($alerts)->assertOk()->assertJsonCount(1,'rappels')->json('data');
        $this->assertEqualsCanonicalizing(['gain','disponible','proche'],array_column($feed,'type'));
        $this->patchJson($alerts,['lus'=>array_column($feed,'id')])->assertOk()->assertJsonPath('data.0.lu',true);
        $this->patchJson($alerts,['preferences'=>['autre'=>false]])->assertUnprocessable();
        $this->patchJson($alerts,['preferences'=>['gain'=>false,'expiration'=>false]])->assertOk()
            ->assertJsonCount(0,'rappels')->assertJsonCount(2,'data');
        $this->getJson($alerts)->assertJsonPath('preferences.gain',false);
        $this->patchJson($alerts,['preferences'=>['expiration'=>true]])->assertOk();
        $clock=now();
        $this->travel(26)->days(function() use ($alerts) {
            $reminder=$this->getJson($alerts)->assertOk()->assertJsonPath('data.0.type','expiration')
                ->assertJsonCount(1,'rappels')->json('rappels.0');
            $this->assertSame('09:00',\Illuminate\Support\Carbon::parse($reminder)->setTimezone('Africa/Lubumbashi')->format('H:i'));
        });
        $this->travelTo($clock);
        $switch($two);
        $this->getJson($alerts)->assertJsonPath('preferences.gain',true)->assertJsonCount(0,'data');
        $switch($one);
        $this->getJson($catalog)->assertForbidden();
        $this->getJson($wallet)->assertJsonCount(2,'recompenses')->assertJsonPath('recompenses.0.manquants',0)
            ->assertJsonPath('recompenses.1.manquants',5);
        $switch($adminToken);
        $this->putJson($loyalty,['version'=>1,'actif'=>false]+$plan)->assertOk();
        $switch($one);
        $this->getJson($wallet)->assertJsonCount(0,'recompenses')->assertJsonPath('cartes.0.solde',15);
        $this->travel(32)->days(function() use ($wallet) {
            $this->getJson($wallet)->assertJsonPath('cartes.0.solde',0)->assertJsonPath('data.0.expire',true);
        });
        $this->getJson("$root/historique")->assertJsonPath('total',1);
        $this->postJson($endpoint,['note'=>6])->assertUnprocessable();
        $this->postJson($endpoint,['note'=>4,'commentaire'=>'Très bien'])->assertNoContent();
        $this->postJson($endpoint,['note'=>5])->assertConflict();
        $switch($two);
        $this->getJson($wallet)->assertJsonPath('cartes',[]);
        $this->getJson("$root/historique")->assertJsonPath('total',0);
        $this->postJson($endpoint,['note'=>3])->assertForbidden();
        $switch($adminToken);
        $this->getJson('/api/agences/'.$this->admin->Idagence.'/avis')->assertJsonPath('moyenne',4)
            ->assertJsonMissingPath('data.0.traveller_id');
        $switch($one);
        $this->postJson("$root/deconnexion")->assertNoContent();
        $switch($one);
        $this->getJson("$root/profil")->assertUnauthorized();
        $this->postJson("$root/connexion",$credentials)->assertOk()->assertJsonPath('profil.nom','Marie');
    }

    public function test_traveller_password(): void
    {
        $root = '/api/voyageur';
        $login = ['email'=>'secret@example.org','password'=>'ancien123'];
        $first = $this->postJson("$root/inscription",$login+['nom'=>'Test','telephone'=>'0991234567',
            'password_confirmation'=>$login['password']])->assertCreated()->json('token');
        $other = $this->postJson("$root/connexion",$login)->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($first);
        $new = ['password'=>'nouveau123','password_confirmation'=>'nouveau123','current_password'=>$login['password']];
        $this->putJson("$root/mot-de-passe",['current_password'=>'erreur']+$new)->assertStatus(422);
        $this->putJson("$root/mot-de-passe",['password_confirmation'=>'erreur']+$new)->assertStatus(422);
        $this->putJson("$root/mot-de-passe",$new)->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->getJson("$root/profil")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson("$root/profil")->assertUnauthorized();
        $this->postJson("$root/connexion",$login)->assertStatus(422);
        $this->postJson("$root/connexion",['password'=>$new['password']]+$login)->assertOk();
    }

    public function test_public_departures(): void
    {
        $this->putJson('/api/admin/chauffeurs/'.$this->driver->id, $this->permit)->assertOk();
        $trip = ['nomCourse' => 'Trajet', 'AdresseDepart' => 'A', 'AdresseArrive' => 'B',
            'Idchauffeur' => $this->driver->fresh()->chauffeur->Idchauffeur, 'Idvehicule' => $this->vehicle(),
            'PrixEstime' => 3000, 'LatitudeDepart' => 1, 'LongitudeDepart' => 2, 'LatitudeArrivee' => 3,
            'LongitudeArrive' => 4, 'Distance_Km' => 25];
        $db = \Illuminate\Support\Facades\DB::class;
        $db::table('succursales')->where('Idsuccursale',$this->stops['Idsuccursale'])->update(['ville'=>'Beni']);
        $db::table('succursales')->where('Idsuccursale',$this->stops['Idsuccursale_arrivee'])->update(['ville'=>'Goma']);
        $trip['Iditinerary'] = $this->postJson('/api/itineraries', ['nom'=>'Express','adresse_depart'=>'A',
            'adresse_arrivee'=>'B','prix_base_passager'=>12500,'Idsuccursale_depart'=>$this->stops['Idsuccursale'],
            'Idsuccursale_arrivee'=>$this->stops['Idsuccursale_arrivee']])->assertCreated()->json('data.Iditinerary');
        $day = now('Africa/Lubumbashi')->addDays(2)->startOfDay()->addMinutes(30);
        $trip['departureTime'] = $day->toISOString();
        $id = $this->postJson('/api/courses',$this->stops+$trip)->assertCreated()->json('data.Idcource');
        $url = '/api/voyages?depart=beni&arrivee=Gom&tri=prix&date='.$day->toDateString();
        $this->getJson($url)->assertJsonPath('total',0);
        $this->putJson("/api/courses/$id",['publiee'=>true,'departureTime'=>now()->subDay()->toISOString()])->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role_enum'=>'dispatcher','est_actif'=>true,'Idagence'=>$this->admin->Idagence]),'sanctum');
        $this->putJson("/api/courses/$id",['publiee'=>true])->assertForbidden();
        $this->actingAs($this->admin,'sanctum');
        $this->putJson("/api/courses/$id",['publiee'=>true])->assertOk();
        $this->postJson('/api/passagers',['nomPassager'=>'Secret','Idcource'=>$id,'nombre_sieges'=>1,
            'tarif_unitaire'=>1000,'duree_minutes'=>15])->assertCreated();
        $this->putJson('/api/vehicules/'.$trip['Idvehicule'].'/plan-sieges',['disposition'=>'2+2','bloques'=>[4]])->assertOk();
        \Illuminate\Support\Facades\Storage::fake('local');
        $agency = $this->admin->Idagence;
        $identity = "/api/agences/$agency/identite";
        $version = $this->getJson($identity)->json('data.version');
        $version = $this->post($identity,['couleur_primaire'=>'#047857',
            'logo'=>\Illuminate\Http\UploadedFile::fake()->image('logo.png',80,70),
            'presentation_publique'=>'Ligne de Beni','version'=>$version])->assertOk()->json('data.version');
        $this->getJson("/api/annuaire/$agency")->assertJsonPath('data.logo',null);
        $this->postJson($identity,['couleur_primaire'=>'#047857','logo_public'=>true,'version'=>$version])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertStringStartsWith('data:image/png;base64,',$this->getJson("/api/annuaire/$agency")->json('data.logo'));
        $this->getJson('/api/annuaire?q=beni')->assertOk()->assertJsonPath('total',1)
            ->assertJsonPath('data.0.id',$agency)->assertJsonMissingPath('data.0.email');
        $this->getJson('/api/annuaire?q=Inconnue')->assertJsonPath('total',0);
        $this->getJson("/api/annuaire/$agency")->assertOk()->assertJsonPath('data.trajets.0.depart','Beni')
            ->assertJsonPath('data.trajets.0.arrivee','Goma')->assertJsonPath('data.presentation','Ligne de Beni')->assertJsonPath('data.couleur','#047857')
            ->assertJsonMissingPath('data.telephone')->assertJsonMissingPath('data.passagers');
        $this->getJson("/api/voyages?agence=$agency")->assertJsonPath('total',1);
        $this->getJson("/api/voyages?agence=999999")->assertJsonPath('total',0);
        $row = $this->getJson($url)->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.places_libres',2)
            ->assertJsonPath('data.0.depart','Beni')->assertJsonPath('data.0.arrivee','Goma')->json('data.0');
        $db::table('agences')->where('Idagence',$this->admin->Idagence)->update(['statut_enum'=>'suspendu']);
        $this->getJson($url)->assertJsonPath('total',0);
        $this->getJson("/api/annuaire/$agency")->assertNotFound();
        $this->getJson('/api/annuaire')->assertJsonPath('total',0);
        $db::table('agences')->where('Idagence',$this->admin->Idagence)->update(['statut_enum'=>'actif']);
        $this->assertEquals(12500,$row['tarif_cdf']);
        $this->assertEqualsCanonicalizing(['id','agence','depart','arrivee','depart_le','arrivee_le','tarif_cdf','places_libres','limite_guichet'],array_keys($row));
        $this->getJson('/api/voyages?date='.$day->copy()->subDay()->toDateString())->assertJsonPath('total',0);
        $this->getJson('/api/voyages?depart=%25')->assertJsonPath('total',0);
        $this->getJson('/api/voyages?date=2026-02-30')->assertUnprocessable();
        $this->travel(16)->minutes();
        $this->getJson($url)->assertJsonPath('data.0.places_libres',3);
        $db::table('courses')->where('Idcource',$id)->update(['depart_signale_le'=>now()]);
        $this->getJson($url)->assertJsonPath('total',0);
        $db::table('courses')->where('Idcource',$id)->update(['depart_signale_le'=>null,'departureTime'=>now()->subMinute()]);
        $this->getJson('/api/voyages')->assertJsonPath('total',0);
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
        $settings = '/api/agences/'.$this->admin->Idagence.'/documents';
        $limits = $this->getJson($settings)->assertOk()->json('data.limites');
        $texts = array_map(fn ($length)=>substr(str_repeat('Transport Goma Beni ',10),0,$length),$limits);
        $this->postJson($settings,['version'=>0,'textes'=>$texts])->assertOk();
        $pdf = $this->getJson("/api/documents/billet/$course?voyageur=$person")->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame(1,preg_match_all('~/Type\s*/Page\b~',$pdf->getContent()),'Billet avec QR et textes personnalisés');
        $this->getJson("/api/documents/billet/$course?voyageur=999999")->assertStatus(409);
        $this->getJson("/api/documents/manifeste/$course")->assertOk();
        $this->getJson("/api/documents/manifeste/$course?format=xlsx")->assertOk();
        $this->postJson("$base/$id/billet")->assertJsonPath('data.billet', $code);
        $this->postJson("$url/embarquement", ['billet'=>'inconnu'])->assertUnprocessable();
        $this->postJson("$base/$id/reglements", ['reference'=>'deposit','nature'=>'paiement',
            'mode'=>'especes','centimes'=>300000])->assertCreated();
        $this->postJson("$url/embarquement", ['billet'=>$code, 'solde_confirme'=>100000])->assertConflict();
        $verify = fn ($value) => $this->postJson('/api/public/verification',['reference'=>$value])->assertOk();
        $verify(strtolower($code))->assertJsonPath('etat','valide')
            ->assertExactJsonStructure(['type','etat','agence','depart','arrivee','depart_le','siege']);
        $people = $this->postJson("$url/embarquement", ['billet'=>$code])->assertOk()
            ->assertJsonPath('data.embarque_le', null)->assertJsonPath('voyageur.siege', 2)
            ->assertJsonPath('data.voyageurs.1.embarque_le', null)->json('data.voyageurs');
        $this->assertCount(3, array_unique(array_column($people, 'billet')));
        $verify($code)->assertJsonPath('etat','utilise');
        $verify($people[2]['billet'])->assertJsonPath('etat','valide');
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
        $version = $this->getJson($url)->assertJsonPath('data.bilan_actuel.ecart_cdf',0)->json('data.bilan_actuel.version');
        $this->putJson($url, ['statut_enum'=>'termine','version_bilan'=>$version])->assertOk();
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
        $this->getJson($report)->assertJsonPath('data.total.resultat',300000)
            ->assertJsonPath('data.mois.0.resultat',300000)->assertJsonCount(0,'data.alertes');
        foreach ([100,110,120,130,4000] as $i=>$value) {
            $this->postJson('/api/depenses',['Montant'=>$value,'reference_saisie'=>"analyse-$i"]+$expense)->assertCreated();
        }
        $this->getJson($report)->assertOk()->assertJsonPath('data.nombre_alertes',1)
            ->assertJsonPath('data.alertes.0.mediane',12000)->assertJsonPath('data.alertes.0.montant',400000)
            ->assertJsonPath('data.mois.0.mois',substr($day,0,7))->assertJsonPath('data.mois.0.resultat',-146000)
            ->assertJsonPath('data.courses.0.resultat',-146000);
        $this->getJson('/api/finances/rentabilite?devise=USD')->assertJsonCount(0,'data.mois')->assertJsonCount(0,'data.alertes');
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
        $desk = ['jour'=>now('Africa/Lubumbashi')->toDateString(),'devise'=>'CDF','Idsuccursale'=>$branch->getKey()];
        $account = $desk + ['Idchauffeur'=>$driver->Idchauffeur];
        $api = '/api/finances/caisse/chauffeurs';
        $read = $api.'?'.http_build_query($account);
        $this->getJson($read)->assertOk()->assertJsonPath('data.bilan.solde',265000)->assertJsonPath('data.bilan.marge',35000);
        $order = $account + ['motif'=>'Test chauffeur','operation'=>'versement','centimes'=>260000,'solde'=>265000,'reference'=>'driver-01'];
        $this->postJson($api,$order)->assertConflict();
        $this->postJson('/api/finances/caisse',$desk+['action'=>'ouvrir','centimes'=>300000])->assertOk();
        $this->postJson($api,['centimes'=>270000]+$order)->assertConflict();
        $this->postJson($api,$order)->assertCreated();
        $this->postJson($api,$order)->assertConflict();
        $this->postJson($api,['operation'=>'deja_percu','centimes'=>5000,'reference'=>'driver-02','solde'=>5000]+$order)->assertCreated();
        $this->postJson($api,['operation'=>'avance','centimes'=>2000,'reference'=>'driver-03','solde'=>0]+$order)->assertCreated();
        $this->postJson($api,['operation'=>'restitution','centimes'=>1000,'reference'=>'driver-04','solde'=>-2000]+$order)->assertCreated();
        $this->getJson($read)->assertJsonPath('data.bilan.solde',-1000)->assertJsonPath('data.historique.total',4);
        $this->getJson('/api/finances/caisse?'.http_build_query($desk))->assertJsonPath('data.total.theorique',39000);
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
