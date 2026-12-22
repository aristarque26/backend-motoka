<?php

namespace Tests\Feature;

use App\Models\Agence;
use App\Models\Succursale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchTest extends TestCase
{
    use RefreshDatabase;

    private int $agency;
    private int $other;
    private array $fields = ['nom' => 'Centre', 'ville' => 'Lubumbashi', 'adresse' => 'Rue du centre', 'telephone' => '123456789'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['agency', 'other'] as $name) {
            $this->$name = Agence::create(['nom' => $name, 'slug' => $name, 'email' => "$name@example.org",
                'telephone' => '123456789', 'plan_enum' => 'business'])->getKey();
        }
        $this->actingAs(User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $this->agency, 'est_actif' => true]), 'sanctum');
    }

    public function test_cash_day_is_scoped_and_requires_count_and_explanation(): void
    {
        $branch = Succursale::create($this->fields + ['Idagence'=>$this->agency])->getKey();
        $other = Succursale::create(['nom'=>'Est','Idagence'=>$this->agency] + $this->fields)->getKey();
        $day = now('Africa/Lubumbashi')->toDateString();
        $url = '/api/finances/caisse';
        $params = ['jour'=>$day,'Idsuccursale'=>$branch,'devise'=>'CDF'];
        $open = $params + ['action'=>'ouvrir','centimes'=>10000];
        $this->postJson($url,$open)->assertOk();
        $this->postJson($url,$open)->assertConflict();
        $entry = ['montant'=>'10.50','devise'=>'CDF','Idsuccursale'=>$branch,'mode_paiement_Enum'=>'especes',
            'Idagence'=>$this->agency,'Date_Paiement'=>now(),'Type_Transaction_Enum'=>'autre'];
        \App\Models\TransactionFinance::create($entry);
        \App\Models\TransactionFinance::create(['mode_paiement_Enum'=>'m_pesa']+$entry);
        \App\Models\TransactionFinance::create(['Idsuccursale'=>$other]+$entry);
        $this->getJson("$url?jour=$day&devise=CDF")->assertOk()->assertJsonPath('data.total.autres',3150)
            ->assertJsonPath('data.total.theorique',12100);
        $close = $params + ['action'=>'fermer','centimes'=>11000,'theorique'=>11050];
        $this->postJson($url,['theorique'=>0]+$close)->assertConflict();
        $this->postJson($url,$close)->assertUnprocessable();
        $doc = "/api/documents/caisse?jour=$day&devise=CDF&Idsuccursale=$branch";
        $this->getJson($doc)->assertStatus(409);
        $this->postJson($url,$close+['motif'=>'Monnaie manquante'])->assertOk();
        $history = "$url/historique?jour=$day&devise=CDF&Idsuccursale=$branch";
        $this->getJson($history)->assertOk()->assertJsonPath('data.data.0.ecart', -50)
            ->assertJsonPath('data.data.0.compte', 11000)->assertJsonMissingPath('data.data.0.bilan');
        $this->getJson("$url/historique?jour=$day&devise=USD")->assertJsonCount(0, 'data.data');
        $this->getJson("$url/historique?jour=$day&devise=CDF&Idsuccursale=$other")->assertJsonCount(0, 'data.data');
        $this->getJson($doc)->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'cash');
        try {
            file_put_contents($file, $this->getJson($doc.'&format=xlsx')->assertOk()->getContent());
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();
            $this->assertEquals(110.5, $sheet->getCell('B13')->getValue());
            $this->assertEquals(-0.5, $sheet->getCell('B15')->getValue());
        } finally {
            unlink($file);
        }
        $this->postJson($url,$close)->assertConflict();
        $this->actingAs(User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->agency,
            'Idsuccursale'=>$branch,'est_actif'=>true]), 'sanctum');
        $this->getJson("$url?jour=$day&devise=CDF")->assertJsonCount(1,'data.succursales')
            ->assertJsonPath('data.succursales.0.session.ecart',-50);
        $this->getJson("$url?jour=$day&devise=CDF&Idsuccursale=$other")->assertForbidden();
        $this->getJson("$url/historique?jour=$day&devise=CDF&Idsuccursale=$other")->assertForbidden();
        $this->getJson("$url/historique?jour=$day&devise=CDF")->assertJsonCount(1, 'data.data');
        $this->postJson('/api/transactions-finances',['Date_Paiement'=>$day,'description'=>'Test',
            'reference_saisie'=>'closed']+$entry)->assertConflict();
        $this->postJson($url,['devise'=>'USD']+$open)->assertOk();
    }

    public function test_report_includes_all_pages_and_agencies(): void
    {
        foreach (range(1, 21) as $index) {
            \App\Models\TransactionFinance::create(['Idagence' => $index === 21 ? $this->other : $this->agency,
                'montant' => 0.11, 'devise' => 'CDF', 'mode_paiement_Enum' => 'especes',
                'Type_Transaction_Enum' => 'autre', 'Date_Paiement' => '2026-01-01 22:15:00']);
        }
        $this->getJson('/api/finances/rapport')->assertJsonPath('data.CDF.recettes', 2.2)
            ->assertJsonCount(1, 'data.CDF.agences');
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->postJson('/api/documents/logo/'.$this->other)->assertForbidden();
        $this->post('/api/documents/logo/'.$this->agency, ['logo'=>\Illuminate\Http\UploadedFile::fake()->image('logo.png',100,90)])->assertNoContent();
        $this->getJson('/api/documents/finances?date=2026-01-02')->assertOk();
        $this->getJson('/api/documents/finances?date=2026-01-02&format=xlsx')->assertOk();
        $this->actingAs(User::factory()->create(['role_enum' => 'superAdmin', 'est_actif' => true]), 'sanctum');
        $this->getJson('/api/finances/rapport?date=2026-01-02')->assertJsonPath('data.CDF.recettes', 2.31)
            ->assertJsonPath('data.CDF.categories.recettes.autre', 2.31)->assertJsonCount(2, 'data.CDF.agences');
        $this->getJson('/api/transactions-finances?page=2')->assertJsonCount(1, 'data.data');
        $this->getJson('/api/finances/rapport?Idagence='.$this->other)->assertJsonPath('data.CDF.solde', 0.11);
    }

    public function test_dashboard_scope_local_days_currencies_and_cancellations(): void
    {
        $branch = Succursale::create($this->fields + ['Idagence'=>$this->agency])->getKey();
        foreach ([
            ['2026-01-01 21:59:59', 10, 'CDF', $branch, null],
            ['2026-01-01 22:00:00', 50.25, 'CDF', $branch, null],
            ['2026-01-08 21:59:59', 30, 'CDF', $branch, null],
            ['2026-01-08 22:00:00', 200, 'CDF', $branch, null],
            ['2026-01-05 12:00:00', 60, 'CDF', null, null],
            ['2026-01-05 12:00:00', 25, 'USD', $branch, null],
            ['2026-01-05 12:00:00', 400, 'CDF', $branch, now()],
        ] as [$date,$amount,$devise,$office,$cancel]) {
            $row = \App\Models\TransactionFinance::create(['Idagence'=>$this->agency, 'Idsuccursale'=>$office,
                'montant'=>$amount,'devise'=>$devise,'mode_paiement_Enum'=>'especes','Type_Transaction_Enum'=>'autre','Date_Paiement'=>$date]);
            if ($cancel) {
                $row->annule_le = $cancel;
                $row->save();
            }
        }
        $url = '/api/dashboard/statistiques?jours=7&au=2026-01-08';
        $this->getJson($url)->assertOk()->assertJsonPath('data.actuel.solde', 140.25)
            ->assertJsonPath('data.precedent.recettes', 10)->assertJsonCount(7, 'data.serie')
            ->assertJsonPath('data.serie.0.recettes', 50.25)->assertJsonPath('data.serie.6.recettes', 30)
            ->assertJsonCount(2,'data.succursales');
        $this->getJson($url.'&devise=USD')->assertJsonPath('data.actuel.solde',25);
        $this->getJson($url.'&Idagence='.$this->other)->assertForbidden();
        $this->actingAs(User::factory()->create(['role_enum'=>'adminSuccursale','est_actif'=>true,
            'Idagence'=>$this->agency,'Idsuccursale'=>$branch]),'sanctum');
        $this->getJson($url)->assertJsonPath('data.actuel.solde', 80.25)->assertJsonCount(1,'data.succursales');
        $this->getJson($url.'&Idsuccursale=999')->assertForbidden();
        $this->getJson('/api/dashboard/statistiques?jours=365')->assertUnprocessable();
        foreach (['dispatcher','chauffeur'] as $role) {
            $this->actingAs(User::factory()->create(['role_enum'=>$role,'est_actif'=>true,'Idagence'=>$this->agency]),'sanctum');
            $this->getJson($url)->assertForbidden();
        }
    }

    public function test_notification_privacy_and_read_boundaries(): void
    {
        $admin = auth('sanctum')->user();
        $driver = User::factory()->create(['role_enum'=>'chauffeur','Idagence'=>$this->agency,'est_actif'=>true]);
        $root = User::factory()->create(['role_enum'=>'superAdmin','est_actif'=>true]);
        $this->actingAs($driver, 'sanctum');
        $data = ['sujet'=>'Colis','message'=>'Message privé','priorite_ENUM'=>'haute','categorie'=>'Colis'];
        $ticket = $this->postJson('/api/support', $data)->assertCreated()->json('data.IdTicketSupp');
        $url = '/api/notifications';
        $this->getJson("$url/compteur")->assertJsonPath('non_lues', 0);
        $this->actingAs($root, 'sanctum');
        $this->getJson($url)->assertJsonPath('total', 0);
        $this->actingAs($admin, 'sanctum');
        $this->getJson("$url?type=support&non_lues=1")->assertJsonPath('total', 1);
        $this->getJson("$url?type=course")->assertJsonPath('total', 0);
        $this->getJson("$url?type=inconnu")->assertUnprocessable();
        $this->getJson('/api/support?priorite=haute&statut=ouvert')->assertJsonPath('total', 1);
        $this->getJson('/api/support?priorite=basse')->assertJsonPath('total', 0);
        $this->getJson('/api/support?priorite=inconnue')->assertUnprocessable();
        $first = $this->getJson($url)->assertJsonPath('data.0.resource_id', $ticket)
            ->assertJsonPath('data.0.isRead', false)->assertDontSee('Message privé')->json('data.0.IdNotification');
        $this->actingAs($driver, 'sanctum');
        $this->postJson("$url/marquer-lue/$first")->assertNotFound();
        $this->postJson("/api/support/$ticket/messages", ['message'=>'Suite'])->assertNoContent();
        $this->actingAs($admin, 'sanctum');
        $this->getJson("$url/compteur")->assertJsonPath('non_lues', 2);
        $this->postJson("$url/tout-lire", ['jusqua'=>$first])->assertNoContent();
        $next = $this->getJson("$url?non_lues=1")->assertJsonPath('total', 1)->json('data.0.IdNotification');
        $this->postJson("$url/marquer-lue/$next")->assertNoContent();
        $this->postJson("$url/marquer-lue/$next")->assertNoContent();
        $this->getJson("$url/compteur")->assertJsonPath('non_lues', 0);
        $this->postJson('/api/support', ['niveau'=>'motoka'] + $data)->assertCreated();
        $this->actingAs($root, 'sanctum');
        $this->getJson($url)->assertJsonPath('total', 1)->assertJsonPath('data.0.type','support');
        $this->actingAs($driver, 'sanctum');
        $this->getJson($url)->assertJsonPath('total', 0);
    }

    public function test_internal_and_platform_support_are_separate(): void
    {
        $admin = auth('sanctum')->user();
        $branch = Succursale::create($this->fields + ['Idagence'=>$this->agency])->getKey();
        $local = ['Idagence'=>$this->agency,'Idsuccursale'=>$branch,'est_actif'=>true];
        $driver = User::factory()->create(['role_enum'=>'chauffeur'] + $local);
        $manager = User::factory()->create(['role_enum'=>'adminSuccursale'] + $local);
        $root = User::factory()->create(['role_enum'=>'superAdmin','est_actif'=>true]);
        $other = User::factory()->create(['role_enum'=>'adminAgence','est_actif'=>true,'Idagence'=>$this->other]);
        $input = ['sujet'=>'Erreur', 'categorie'=>'Application', 'priorite_ENUM'=>'haute', 'message'=>'Privé'];
        $base = '/api/support';
        $this->actingAs($driver, 'sanctum');
        $id = $this->postJson($base, $input)->assertCreated()->json('data.IdTicketSupp');
        $tech = ['niveau'=>'motoka','source_id'=>$id,'message'=>'Résumé'] + $input;
        $this->postJson($base, $tech)->assertForbidden();
        $this->actingAs($manager, 'sanctum');
        $tid = $this->postJson($base, $tech)->assertCreated()->json('data.IdTicketSupp');
        $this->postJson($base, $tech)->assertConflict();
        $this->getJson("$base/$id")->assertJsonPath('data.technique.IdTicketSupp', $tid);
        $this->actingAs($admin, 'sanctum');
        $this->getJson("$base?niveau=motoka")->assertJsonPath('total', 1);
        $this->postJson("$base/$tid/messages", ['message'=>'Complément'])->assertNoContent();
        $this->patchJson("$base/$tid", ['statut_ENUM'=>'en_cours'])->assertForbidden();
        foreach ([$driver,$other] as $actor) {
            $this->actingAs($actor, 'sanctum');
            $this->getJson("$base/$tid")->assertNotFound();
            $this->getJson("$base?niveau=motoka")->assertJsonPath('total', 0);
        }
        $this->actingAs($root, 'sanctum');
        $this->getJson("$base/$id")->assertNotFound();
        $this->getJson($base)->assertJsonPath('total', 1);
        $this->getJson("$base/$tid")->assertJsonPath('data.message','Résumé')->assertJsonMissingPath('data.source_id')
            ->assertJsonCount(1,'data.messages')->assertJsonPath('data.peut_gerer',true);
        $this->patchJson("$base/$tid", ['responsable_id'=>$admin->id])->assertNotFound();
        $this->patchJson("$base/$tid", ['responsable_id'=>$root->id,'statut_ENUM'=>'en_cours'])->assertNoContent();
        $this->patchJson("$base/$tid", ['statut_ENUM'=>'resolu','resolution'=>'Corrigé'])->assertNoContent();
        $this->patchJson("$base/$tid", ['statut_ENUM'=>'ferme'])->assertNoContent();
        $this->actingAs($manager, 'sanctum');
        $this->getJson("$base/$id")->assertJsonPath('data.statut_ENUM','ouvert')->assertJsonPath('data.technique.statut_ENUM','ferme');
    }

    public function test_support_visibility_assignment_and_resolution(): void
    {
        $agencyAdmin = auth('sanctum')->user();
        $branch = Succursale::create($this->fields + ['Idagence'=>$this->agency])->getKey();
        $local = ['Idagence'=>$this->agency, 'Idsuccursale'=>$branch, 'est_actif'=>true];
        $driver = User::factory()->create(['role_enum'=>'chauffeur'] + $local);
        $colleague = User::factory()->create(['role_enum'=>'chauffeur'] + $local);
        $manager = User::factory()->create(['role_enum'=>'adminSuccursale'] + $local);
        $outside = User::factory()->create(['role_enum'=>'adminAgence', 'Idagence'=>$this->other, 'est_actif'=>true]);
        $this->actingAs($driver, 'sanctum');
        $ticket = $this->postJson('/api/support', [
            'sujet'=>'Retrait', 'message'=>str_repeat('Colis ', 20), 'categorie'=>'Colis', 'priorite_ENUM'=>'haute',
            'Idsuccursale'=>null, 'Idagence'=>$this->other, 'responsable_id'=>$outside->id, 'statut_ENUM'=>'ferme',
        ])->assertCreated()->assertJsonPath('data.statut_ENUM', 'ouvert')
            ->assertJsonPath('data.Idsuccursale', $branch)->json('data.IdTicketSupp');
        $url = "/api/support/$ticket";
        foreach ([$colleague, $outside] as $actor) {
            $this->actingAs($actor, 'sanctum');
            $this->getJson('/api/support?q=Retrait')->assertJsonPath('total', 0);
            $this->getJson($url)->assertNotFound();
            $this->postJson("$url/messages", ['message'=>'Bonjour'])->assertNotFound();
        }
        $this->actingAs($manager, 'sanctum');
        $this->patchJson($url, ['responsable_id'=>$outside->id])->assertNotFound();
        $this->patchJson($url, ['statut_ENUM'=>'ferme'])->assertConflict();
        $this->patchJson($url, ['responsable_id'=>$manager->id, 'statut_ENUM'=>'en_cours'])->assertNoContent();
        $this->patchJson($url, ['statut_ENUM'=>'resolu'])->assertUnprocessable();
        $this->actingAs($agencyAdmin, 'sanctum');
        $this->patchJson($url, ['statut_ENUM'=>'resolu', 'resolution'=>'Livraison confirmée'])->assertNoContent();
        $this->patchJson($url, ['statut_ENUM'=>'ferme'])->assertNoContent();
        $this->getJson($url)->assertJsonCount(4, 'data.messages')->assertJsonPath('data.responsable.id', $manager->id);
        $this->actingAs($driver, 'sanctum');
        $this->postJson("$url/messages", ['message'=>'Test'])->assertConflict();
    }

    public function test_driver_expense_does_not_grant_ledger_access(): void
    {
        $branch = Succursale::create($this->fields + ['Idagence'=>$this->agency])->getKey();
        $driver = User::factory()->create(['role_enum'=>'chauffeur','Idagence'=>$this->agency,'Idsuccursale'=>$branch,'est_actif'=>true]);
        $this->actingAs($driver, 'sanctum');
        $data = ['Libelle'=>'Péage', 'Montant'=>500, 'devise'=>'CDF', 'Date_Depense'=>'2026-01-01',
            'mode_paiement_Enum'=>'especes', 'reference_saisie'=>'peage-1', 'typeDepense_ENUM'=>'autre'];
        $this->postJson('/api/depenses', $data)->assertCreated();
        $this->assertDatabaseHas('depenses', ['saisi_par'=>$driver->id, 'Idsuccursale'=>$branch, 'Montant'=>500]);
        $this->postJson('/api/depenses', ['typeDepense_ENUM'=>'salaire'] + $data)->assertForbidden();
        $this->getJson('/api/depenses')->assertForbidden();
        $this->getJson('/api/finances/rapport')->assertForbidden();
        $this->postJson('/api/transactions-finances', $data)->assertForbidden();
    }

    public function test_finance_ledger(): void
    {
        $income = '/api/transactions-finances';
        $expenses = '/api/depenses';
        $report = '/api/finances/rapport';
        $branch = Succursale::create($this->fields + ['Idagence' => $this->agency])->getKey();
        $other = Succursale::create(['Idagence' => $this->other, 'nom' => 'Nord'] + $this->fields)->getKey();
        $base = ['devise' => 'CDF', 'mode_paiement_Enum' => 'especes', 'Idsuccursale' => $branch];
        $entry = $base + ['montant' => 200.35, 'Type_Transaction_Enum' => 'autre', 'Date_Paiement' => '2026-01-10',
            'reference_saisie' => 'income1', 'description' => 'Guichet'];
        $expense = $base + ['Montant' => 20.10, 'Libelle' => 'Frais', 'Date_Depense' => '2026-01-10',
            'reference_saisie' => 'expense1', 'typeDepense_ENUM' => 'taxe'];
        $this->postJson($income, ['Idsuccursale' => $other] + $entry)->assertUnprocessable();
        $this->postJson($income, ['Idagence' => $this->other] + $entry)->assertForbidden();
        $this->postJson($expenses, ['Montant' => -1] + $expense)->assertUnprocessable();
        $id = $this->postJson($income, $entry)->assertCreated()->json('data.IdTransactionFinance');
        $this->postJson($income, $entry)->assertOk();
        $this->postJson($income, ['montant' => 999] + $entry)->assertConflict();
        $eid = $this->postJson($expenses, $expense)->assertCreated()->json('data.IdDepense');
        $this->getJson("$expenses/$eid")->assertJsonPath('data.Libelle', 'Frais');
        $this->getJson("$expenses?page=1&q=Frais")->assertJsonPath('data.total', 1);
        $this->getJson("$income?page=1&q=Guichet")->assertJsonPath('data.total', 1);
        $this->getJson("$income?page=1&q=Guichet&Idagence=".$this->other)->assertJsonPath('data.total', 0);
        $this->getJson("$income?page=1&q=absent")->assertJsonPath('data.total', 0);
        $this->getJson("$income?page=1")->assertJsonPath('data.total', 1);
        $this->postJson($income, ['reference_saisie' => 'income2', 'devise' => 'USD', 'Idsuccursale' => null] + $entry)->assertCreated();
        $this->getJson("$report?du=2026-01-10&au=2026-01-10")->assertJsonPath('data.CDF.solde', 180.25)
            ->assertJsonPath('data.USD.solde', 200.35)->assertJsonPath('data.CDF.categories.depenses.taxe', 20.1);
        $this->getJson("$report?du=2026-01-11")->assertJsonMissingPath('data.CDF');
        $this->getJson("$report?au=2026-01-01&du=2026-01-10")->assertUnprocessable();
        $this->postJson("$expenses/$eid/annuler", ['motif_annulation' => 'Erreur'])->assertOk();
        $this->getJson($report)->assertJsonPath('data.CDF.solde', 200.35);
        $this->actingAs(User::factory()->create(['role_enum' => 'adminSuccursale', 'Idagence' => $this->agency,
            'Idsuccursale' => $branch, 'est_actif' => true]), 'sanctum');
        $this->getJson($report)->assertJsonMissingPath('data.USD')->assertJsonPath('data.CDF.solde', 200.35);
        $this->getJson("$report?Idsuccursale=$other")->assertJsonMissingPath('data.CDF');
        $this->postJson($expenses, ['reference_saisie' => 'local'] + $expense)->assertCreated();
        $this->postJson($expenses, ['Idsuccursale' => $other] + $expense)->assertForbidden();
        $this->actingAs(User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $this->other, 'est_actif' => true]), 'sanctum');
        $this->getJson("$income/$id")->assertNotFound();
        $this->postJson("$income/$id/annuler", ['motif_annulation' => 'Erreur'])->assertNotFound();
    }

    public function test_itineraries_scope_and_validation(): void
    {
        $from = Succursale::create($this->fields + ['Idagence' => $this->agency])->getKey();
        $to = Succursale::create(['Idagence' => $this->agency, 'nom' => 'Sud'] + $this->fields)->getKey();
        $external = Succursale::create(['Idagence' => $this->other, 'nom' => 'Nord'] + $this->fields)->getKey();
        $fields = ['nom' => 'Express', 'adresse_depart' => 'Gare', 'adresse_arrivee' => 'Marché',
            'Idsuccursale_depart' => $from, 'Idsuccursale_arrivee' => $to, 'latitude_depart' => -11.6502,
            'longitude_depart' => 27.47, 'distance_km_estimee' => 10.5, 'prix_estime' => 5000, 'prix_base_passager' => 500];
        $base = '/api/itineraries';
        $this->postJson($base, ['Idsuccursale_arrivee' => $external] + $fields)->assertUnprocessable();
        $this->postJson($base, ['Idagence' => $this->other] + $fields)->assertUnprocessable();
        $this->postJson($base, ['latitude_depart' => -100] + $fields)->assertUnprocessable();
        $id = $this->postJson($base, $fields)->assertCreated()->assertJsonPath('data.branch_arrivee.nom', 'Sud')
            ->assertJsonPath('data.prix_base_passager', '500.00')->json('data.Iditinerary');
        $uri = "$base/$id";
        $mid = Succursale::create(['Idagence' => $this->agency, 'nom' => 'Centre'] + $this->fields)->getKey();
        foreach ([[$external], [$from], [$to], [$mid, $mid]] as $invalid) {
            $this->putJson($uri, ['etapes' => $invalid])->assertUnprocessable();
        }
        $this->putJson($uri, ['etapes' => [$mid]])->assertOk()->assertJsonPath('data.etapes.0.nom', 'Centre');
        $this->putJson($uri, ['Idsuccursale_arrivee' => $mid])->assertUnprocessable();
        $this->getJson("$base?page=1&q=Gare")->assertJsonPath('data.total', 1);
        $this->getJson("$base?page=1&Idsuccursale=$to")->assertJsonPath('data.total', 0);
        $this->putJson($uri, ['latitude_arrivee' => 2])->assertUnprocessable();
        $this->putJson($uri, ['prix_estime' => -1])->assertUnprocessable();
        $this->putJson($uri, ['Idagence' => $this->other])->assertUnprocessable();
        $this->putJson($uri, ['prix_base_passager' => 600])->assertJsonPath('data.prix_base_passager', '600.00');
        $this->actingAs(User::factory()->create(['role_enum' => 'dispatcher', 'Idagence' => $this->agency,
            'Idsuccursale' => $to, 'est_actif' => true]), 'sanctum');
        $this->getJson($uri)->assertNotFound();
        $this->getJson($base)->assertJsonCount(0, 'data');
        $this->postJson($base, $fields)->assertForbidden();
        $this->deleteJson($uri)->assertForbidden();
        $this->actingAs(User::factory()->create(['role_enum' => 'adminAgence', 'Idagence' => $this->other,
            'est_actif' => true]), 'sanctum');
        $this->putJson($uri, ['nom' => 'Test'])->assertNotFound();
        $this->actingAs(User::factory()->create(['role_enum' => 'superAdmin', 'est_actif' => true]), 'sanctum');
        $this->getJson($uri)->assertOk();
        $this->deleteJson($uri)->assertOk();
        $this->getJson($uri)->assertNotFound();
    }

    public function test_branch_lifecycle_and_search(): void
    {
        $this->postJson('/api/succursales', ['nom' => 'test'])->assertJsonValidationErrors('ville');
        $id = $this->postJson('/api/succursales', $this->fields)->assertCreated()->assertJsonPath('Idagence', $this->agency)->json('Idsuccursale');
        $this->getJson('/api/succursales?q=Lubumbashi')->assertOk()->assertJsonPath('total', 1);
        $this->putJson("/api/succursales/$id", ['ville' => 'Kolwezi'])->assertOk();
        $this->getJson("/api/succursales/$id")->assertOk()->assertJsonPath('ville', 'Kolwezi')->assertJsonPath('courses_count', 0);
        $this->deleteJson("/api/succursales/$id")->assertNoContent();
        $this->getJson("/api/succursales/$id")->assertNotFound();
    }

    public function test_manager_and_branch_scope(): void
    {
        $manager = User::factory()->create(['role_enum' => 'adminSuccursale', 'Idagence' => $this->agency, 'est_actif' => true]);
        $this->getJson('/api/succursales/responsables?Idagence='.$this->agency)->assertOk()->assertJsonPath('0.id', $manager->id);
        $id = $this->postJson('/api/succursales', $this->fields + ['Idmanager' => $manager->id])->assertCreated()->json('Idsuccursale');
        $this->assertSame($id, $manager->refresh()->Idsuccursale);
        $this->getJson("/api/admin/users/{$manager->id}")->assertOk()
            ->assertJsonPath('succursale.Idmanager', $manager->id);
        $other = Succursale::create($this->fields + ['Idagence' => $this->agency])->getKey();
        $this->putJson("/api/succursales/$other", ['Idmanager' => $manager->id])->assertUnprocessable();
        $this->deleteJson("/api/succursales/$id")->assertConflict();
        $this->putJson("/api/succursales/$id", ['Idmanager' => null])->assertOk()->assertJsonPath('Idmanager', null);
        $this->assertSame($id, $manager->refresh()->Idsuccursale);
        $this->putJson("/api/succursales/$id", ['Idmanager' => $manager->id])->assertOk();
        $this->actingAs($manager, 'sanctum');
        $this->getJson('/api/succursales')->assertJsonPath('total', 1);
        $this->getJson("/api/succursales/$id")->assertOk()->assertJsonPath('manager.id', $manager->id);
        $this->getJson("/api/succursales/$other")->assertNotFound();
        $this->putJson("/api/succursales/$id", ['nom' => 'x'])->assertForbidden();
        $this->deleteJson("/api/succursales/$id")->assertForbidden();
    }

    public function test_cross_agency_and_ineligible_accounts(): void
    {
        $id = Succursale::create($this->fields + ['Idagence' => $this->other])->getKey();
        $this->getJson('/api/succursales')->assertJsonPath('total', 0);
        $this->getJson("/api/succursales/$id")->assertNotFound();
        $this->postJson('/api/succursales', $this->fields + ['Idagence' => $this->other])->assertForbidden();
        $this->getJson('/api/succursales/responsables?Idagence='.$this->other)->assertForbidden();
        foreach ([[$this->other, 'adminSuccursale', true], [$this->agency, 'chauffeur', true], [$this->agency, 'adminSuccursale', false]] as [$agency, $role, $active]) {
            $user = User::factory()->create(['role_enum' => $role, 'Idagence' => $agency, 'est_actif' => $active]);
            $this->postJson('/api/succursales', $this->fields + ['Idmanager' => $user->id])->assertUnprocessable();
        }
        $this->assertDatabaseCount('succursales', 1);
    }
}
