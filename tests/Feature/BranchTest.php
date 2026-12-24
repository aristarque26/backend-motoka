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

    public function test_sales_rules_are_central_and_protect_cutoffs(): void
    {
        $url = "/api/agences/$this->agency/conditions";
        $defaults = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame(100,$defaults['acompte']);
        $this->postJson("/api/agences/$this->other/conditions",$defaults)->assertForbidden();
        $this->postJson($url,['reservation'=>0]+$defaults)->assertUnprocessable();
        $this->postJson($url,['embarquement'=>-1]+$defaults)->assertUnprocessable();
        $branch = Succursale::create($this->fields+['Idagence'=>$this->agency])->getKey();
        $this->actingAs(User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->agency,
            'Idsuccursale'=>$branch,'est_actif'=>true]),'sanctum');
        $this->postJson($url,$defaults)->assertForbidden();
        $trip = new \App\Models\Course();
        $trip->departureTime = now()->addMinutes(90);
        $trip->marge_guichet = 30;
        $rules = ['embarquement'=>45,'reservation'=>120]+$defaults;
        $this->assertEqualsWithDelta(45,now()->diffInMinutes(\App\Services\SalesRules::deadline($trip,$rules)),0.1);
        \App\Services\SalesRules::check($trip,null,'modification');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        \App\Services\SalesRules::check($trip,['modification'=>120],'modification');
    }

    public function test_commercial_document_preview_is_private_and_does_not_publish(): void
    {
        $url = "/api/agences/$this->agency/documents";
        $this->getJson("/api/agences/$this->other/documents")->assertForbidden();
        $initial = $this->getJson($url)->assertOk()->assertJsonPath('data.version',0)->json('data');
        $text = array_map(fn ($length)=>substr(str_repeat('Beni Goma Butembo ',10),0,$length),$initial['limites']);
        $payload = ['version'=>0,'textes'=>$text];
        foreach (['billet','recu','recu-colis','colis'] as $type) {
            $pdf = $this->postJson("$url/apercu",['type'=>$type]+$payload)->assertOk()
                ->assertHeader('Content-Type','application/pdf')->getContent();
            $this->assertStringStartsWith('%PDF-',$pdf);
            $this->assertSame(1,preg_match_all('~/Type\s*/Page\b~',$pdf),$type);
        }
        $this->getJson($url)->assertJsonPath('data.version',0);
        $this->postJson("$url/apercu",['type'=>'finances']+$payload)->assertUnprocessable();
        $this->postJson($url,['textes'=>['merci'=>str_repeat('x',55)]+$text]+$payload)->assertUnprocessable();
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('data.version',1);
        $this->postJson($url,$payload)->assertConflict();
        $this->assertSame(trim($text['billet']),Agence::find($this->agency)->documents_commerciaux['textes']['billet']);
        $this->postJson($url,['version'=>1,'textes'=>$initial['textes']])->assertOk()->assertJsonPath('data.textes.billet','');
        $this->actingAs(User::factory()->create(['role_enum'=>'chauffeur','Idagence'=>$this->agency,'est_actif'=>true]),'sanctum');
        $this->getJson($url)->assertForbidden();
        $this->postJson($url,$payload)->assertForbidden();
        $this->postJson("$url/apercu",['type'=>'billet']+$payload)->assertForbidden();
    }

    public function test_identity_is_scoped_versioned_and_shared_with_documents(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $url = "/api/agences/$this->agency/identite";
        $foreign = "/api/agences/$this->other/identite";
        $this->getJson($foreign)->assertForbidden();
        $this->postJson($foreign,[])->assertForbidden();
        $initial = $this->getJson($url)->assertOk()->assertJsonPath('data.logo',null)->json('data.version');
        $input = ['version'=>$initial,'couleur_primaire'=>'#047857'];
        $this->postJson($url,['couleur_primaire'=>'blue']+$input)->assertUnprocessable();
        $version = $this->post($url,['logo'=>\Illuminate\Http\UploadedFile::fake()->image('logo.png',80,60)]+$input)
            ->assertOk()->assertJsonPath('data.couleur_primaire','#047857')->json('data.version');
        $this->assertStringStartsWith('data:image/png;base64,',$this->getJson($url)->json('data.logo'));
        $this->postJson($url,$input)->assertConflict();
        $this->postJson($url,['version'=>$version,'retirer_logo'=>true]+$input)->assertOk()->assertJsonPath('data.logo',null);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing("document-logos/$this->agency.png");
        $this->actingAs(User::factory()->create(['role_enum'=>'chauffeur','Idagence'=>$this->agency,'est_actif'=>true]),'sanctum');
        $this->getJson($url)->assertOk()->assertJsonPath('data.couleur_primaire','#047857');
        $this->postJson($url,$input)->assertForbidden();
        $this->getJson($foreign)->assertForbidden();
    }

    public function test_expense_control_and_audit(): void
    {
        $hq = auth()->user();
        $branch = Succursale::create($this->fields+['Idagence'=>$this->agency])->getKey();
        $local = User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->agency,
            'Idsuccursale'=>$branch,'est_actif'=>true]);
        $url = '/api/finances/controle';
        $limit = ['devise'=>'CDF','agent'=>$local->id,'centimes'=>10000,'avant'=>null,'motif'=>'Test de limite'];
        $this->postJson("$url/plafonds",$limit)->assertOk();
        $this->postJson("$url/plafonds",$limit)->assertConflict();
        $this->getJson("$url?devise=CDF&vue=plafonds")->assertJsonPath('data.lignes.data.0.centimes',10000);
        $this->actingAs($local,'sanctum');
        $this->postJson("$url/plafonds",$limit)->assertForbidden();
        $payload = ['devise'=>'CDF','Libelle'=>'Plein','typeDepense_ENUM'=>'carburant','Montant'=>110,
            'Date_Depense'=>now('Africa/Lubumbashi')->toDateString(),'mode_paiement_Enum'=>'especes','reference_saisie'=>'pending-01'];
        $id = $this->postJson('/api/depenses',$payload)->assertStatus(202)->json('data.demande');
        $this->postJson('/api/depenses',$payload)->assertStatus(202)->assertJsonPath('data.demande',$id);
        $this->getJson("$url?devise=CDF&vue=attente")->assertJsonPath('data.lignes.total',1);
        $this->assertDatabaseCount('depenses',0);
        $this->assertDatabaseHas('inbox',['user_id'=>$hq->id,'type'=>'controle','resource_id'=>$id]);
        $this->getJson('/api/finances/budgets?Idsuccursale='.$branch.'&devise=CDF&mois='.substr($payload['Date_Depense'],0,7))
            ->assertJsonPath('data.total.depense',0);
        $decision = ['devise'=>'CDF','decision'=>'approuve','motif'=>'Justificatif reçu'];
        $this->postJson("$url/$id",$decision)->assertForbidden();
        $this->actingAs($hq,'sanctum');
        $this->postJson("$url/$id",['motif'=>'']+$decision)->assertUnprocessable();
        $this->postJson("$url/$id",$decision)->assertOk();
        $this->postJson("$url/$id",$decision)->assertConflict();
        $this->assertDatabaseHas('inbox',['user_id'=>$local->id,'type'=>'controle','resource_id'=>$id]);
        $this->getJson('/api/finances/budgets?Idsuccursale='.$branch.'&devise=CDF&mois='.substr($payload['Date_Depense'],0,7))
            ->assertJsonPath('data.total.depense',11000);
        $this->actingAs($local,'sanctum');
        $this->postJson('/api/depenses',$payload)->assertOk();
        $this->assertDatabaseCount('depenses',1);
        $second = $this->postJson('/api/depenses',['reference_saisie'=>'pending-02']+$payload)->assertStatus(202)->json('data.demande');
        foreach ([3,4] as $i) $this->postJson('/api/depenses',['Montant'=>100,'reference_saisie'=>"ok-$i"]+$payload)->assertCreated();
        $this->getJson("$url?devise=CDF&vue=alertes")->assertJsonPath('data.lignes.total',1);
        $this->actingAs($hq,'sanctum');
        $this->postJson("$url/$second",['decision'=>'refuse']+$decision)->assertOk();
        $this->assertDatabaseCount('depenses',3);
        $this->getJson("$url?devise=CDF&vue=journal")->assertJsonPath('data.lignes.data.0.action','Dépense refusée');
        $this->getJson("$url?devise=USD&vue=journal")->assertJsonPath('data.lignes.total',0);
    }

    public function test_supplier_partial_payments_and_late_alerts(): void
    {
        $branch = Succursale::create($this->fields+['Idagence'=>$this->agency])->getKey();
        $today = now('Africa/Lubumbashi');
        $base = ['Idsuccursale'=>$branch,'devise'=>'CDF','jour'=>$today->toDateString()];
        $url = '/api/finances/echeances';
        $read = $url.'?'.http_build_query($base);
        $input = $base+['fournisseur'=>'Station','facture'=>'FA-05','categorie'=>'carburant',
            'centimes'=>10000,'echeance'=>$today->copy()->subDay()->toDateString()];
        $id = $this->postJson($url,$input)->assertCreated()->json('data.id');
        $this->postJson($url,$input)->assertConflict();
        $this->getJson($read)->assertOk()->assertJsonPath('data.a_payer',10000)->assertJsonPath('data.retards',1);
        $this->artisan('finances:retards');
        $this->artisan('finances:retards');
        $this->assertSame(1,\Illuminate\Support\Facades\DB::table('inbox')->where('type','echeance')->count());
        $payment = $base+['reste'=>10000,'centimes'=>3500,'reference'=>'pay-test-01'];
        $pay = "$url/$id/payer";
        $this->postJson($pay,$payment)->assertConflict();
        $this->postJson('/api/finances/caisse',$base+['action'=>'ouvrir','centimes'=>20000])->assertOk();
        $expense = $this->postJson($pay,$payment)->assertCreated()->assertJsonPath('data.reste',6500)->json('data.IdDepense');
        $this->postJson($pay,$payment)->assertConflict();
        $this->getJson($read)->assertJsonPath('data.a_payer',6500);
        $this->postJson($pay,['reste'=>6500,'centimes'=>6501,'reference'=>'pay-test-02']+$payment)->assertConflict();
        $this->postJson($pay,['reste'=>6500,'centimes'=>6500,'reference'=>'pay-test-02']+$payment)->assertCreated();
        $this->getJson($read.'&filtre=solde')->assertJsonPath('data.a_payer',0)->assertJsonPath('data.lignes.total',1);
        $this->getJson('/api/finances/caisse?'.http_build_query($base))->assertJsonPath('data.total.theorique',10000);
        $this->postJson("/api/depenses/$expense/annuler",['motif_annulation'=>'Erreur'])->assertOk();
        $this->getJson($read)->assertJsonPath('data.a_payer',3500);
    }

    public function test_budget_scope_thresholds_and_reversals(): void
    {
        $this->travelTo(now()->setDate(2026,12,10)->setTime(10,0));
        $agency = auth()->id();
        $branch = Succursale::create($this->fields+['Idagence'=>$this->agency])->getKey();
        $other = Succursale::create(['nom'=>'Autre','Idagence'=>$this->agency]+$this->fields)->getKey();
        $admin = fn ($id)=>User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->agency,
            'Idsuccursale'=>$id,'est_actif'=>true]);
        $local = $admin($branch);
        $outsider = $admin($other);
        $url = '/api/finances/budgets';
        $scope = ['Idsuccursale'=>$branch,'mois'=>'2026-12','devise'=>'CDF'];
        $postes = array_fill_keys(array_keys(\App\Services\MonthlyBudget::LABELS),0);
        $input = $scope + ['revision'=>0,'postes'=>['carburant'=>10000]+$postes];
        $this->postJson($url,['postes'=>$postes]+$input)->assertUnprocessable();
        $this->postJson($url,['mois'=>'2026-11']+$input)->assertConflict();
        $id = $this->postJson($url,$input)->assertOk()->assertJsonPath('data.revision',1)->json('data.id');
        $this->postJson($url,$input)->assertConflict();
        $read = "$url?id=$id";
        $expense = ['Libelle'=>'Plein','typeDepense_ENUM'=>'carburant','devise'=>'CDF','Idsuccursale'=>$branch,
            'Date_Depense'=>'2026-12-10','mode_paiement_Enum'=>'especes'];
        $add = fn ($n,$ref)=>$this->postJson('/api/depenses',['Montant'=>$n,'reference_saisie'=>$ref]+$expense)
            ->assertCreated()->json('data.IdDepense');
        $count = fn ($uid)=>\Illuminate\Support\Facades\DB::table('inbox')->where('type','budget')->where('user_id',$uid)->count();
        $add(79,'budget-001');
        $this->assertSame(0,$count($agency));
        $add(1,'budget-002');
        $this->getJson($read)->assertOk()->assertJsonPath('data.total.seuil',80)->assertJsonPath('data.total.projection',24800);
        $add(1,'budget-003');
        $this->assertSame(1,$count($agency));
        $last = $add(20,'budget-004');
        $this->assertSame(2,$count($agency));
        $this->assertSame(2,$count($local->id));
        $this->assertSame(0,$count($outsider->id));
        $this->getJson($read)->assertJsonPath('data.total.reste',-100)->assertJsonPath('data.postes.carburant.seuil',100);
        $this->postJson("/api/depenses/$last/annuler",['motif_annulation'=>'Erreur'])->assertOk();
        $this->getJson($read)->assertJsonPath('data.total.seuil',80);
        $add(19,'budget-005');
        $this->assertSame(3,$count($agency));
        $this->getJson($url.'?'.http_build_query(['devise'=>'USD']+$scope))->assertJsonPath('data.total.depense',0);
        $this->postJson($url,['postes'=>['carburant'=>20000]+$postes,'revision'=>1]+$input)
            ->assertOk()->assertJsonPath('data.total.seuil',0)->assertJsonPath('data.revision',2);
        $this->actingAs($local,'sanctum');
        $this->getJson($read)->assertOk()->assertJsonPath('data.succursale','Centre');
        $this->postJson($url,['revision'=>2,'postes'=>['carburant'=>10000,'maintenance'=>10000]+$postes]+$input)
            ->assertOk()->assertJsonPath('data.total.seuil',0)->assertJsonPath('data.postes.carburant.seuil',100);
        $this->assertSame(4,$count($agency));
        $this->actingAs($outsider,'sanctum');
        $this->getJson($read)->assertForbidden();
        $this->postJson($url,$input)->assertForbidden();
    }

    public function test_cash_transfer_requires_two_agents_and_never_increases_revenue(): void
    {
        $central = auth()->user();
        $from = Succursale::create($this->fields+['Idagence'=>$this->agency])->getKey();
        $to = Succursale::create(['nom'=>'Est','Idagence'=>$this->agency]+$this->fields)->getKey();
        $foreign = Succursale::create($this->fields+['Idagence'=>$this->other])->getKey();
        $agent = fn ($id) => User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->agency,'Idsuccursale'=>$id,'est_actif'=>true]);
        $sender = $agent($from);
        $receiver = $agent($to);
        $url = '/api/finances/caisse';
        $tr = "$url/transferts";
        $date = now('Africa/Lubumbashi')->toDateString();
        $base = ['jour'=>$date,'devise'=>'CDF'];
        $cash = "$url?jour=$date&devise=CDF";
        $payload = $base+['action'=>'envoyer','reference'=>'transfer-01','motif'=>'Besoin de monnaie','destination'=>$to,'centimes'=>3000];
        $confirm = $base+['action'=>'confirmer','centimes'=>3000];
        $this->actingAs($sender,'sanctum');
        $this->postJson($tr,$payload)->assertConflict();
        $this->postJson($url,$base+['action'=>'ouvrir','centimes'=>10000])->assertOk();
        $this->postJson($tr,['destination'=>$from]+$payload)->assertUnprocessable();
        $this->postJson($tr,['destination'=>$foreign]+$payload)->assertUnprocessable();
        $this->postJson($tr,['centimes'=>10001]+$payload)->assertConflict();
        $id = $this->postJson($tr,$payload)->assertCreated()->json('data.id');
        $this->postJson($tr,$payload)->assertOk()->assertJsonPath('data.id',$id);
        $this->postJson($tr,['centimes'=>1000]+$payload)->assertConflict();
        $this->getJson($cash)->assertJsonPath('data.total.theorique',7000)->assertJsonPath('data.total.envoyes',3000);
        $this->postJson("$tr/$id",$confirm)->assertForbidden();
        $this->postJson($url,$base+['action'=>'fermer','theorique'=>7000,'centimes'=>7000])->assertOk();
        $this->actingAs($receiver,'sanctum');
        $this->postJson("$tr/$id",$confirm)->assertConflict();
        $this->postJson($url,$base+['action'=>'ouvrir','centimes'=>0])->assertOk();
        $this->postJson("$tr/$id",['centimes'=>2999]+$confirm)->assertConflict();
        $this->postJson("$tr/$id",$confirm)->assertOk()->assertJsonPath('data.etat','recu');
        $this->postJson("$tr/$id",$confirm)->assertOk();
        $this->getJson($cash)->assertJsonPath('data.total.theorique',3000)->assertJsonPath('data.total.recus',3000);
        $this->actingAs($central,'sanctum');
        $this->getJson($cash)->assertJsonPath('data.total.theorique',10000)->assertJsonPath('data.total.autres',0);
        $this->assertDatabaseCount('transactions_finances',0);
        $this->assertDatabaseCount('depenses',0);
        $demand = ['action'=>'demander','Idsuccursale'=>$to,'centimes'=>2000,'motif'=>'Reversement du jour','reference'=>'central-01']+$base;
        $n = $this->postJson($tr,$demand)->assertCreated()->json('data.id');
        $this->getJson("$tr?jour=$date&devise=CDF")->assertJsonPath('a_reverser',2000);
        $this->actingAs($receiver,'sanctum');
        $this->postJson("$tr/$n",['action'=>'envoyer','centimes'=>2000]+$base)->assertOk();
        $this->postJson("$tr/$n",['centimes'=>2000]+$confirm)->assertForbidden();
        $this->actingAs($central,'sanctum');
        $this->postJson("$tr/$n",['action'=>'refuser','centimes'=>2000,'motif'=>'Montant incorrect']+$base)->assertOk();
        $this->getJson("$tr?jour=$date&devise=CDF")->assertJsonPath('en_transit',2000);
        $this->actingAs($receiver,'sanctum');
        $this->getJson($cash)->assertJsonPath('data.total.theorique',1000);
        $this->postJson("$tr/$n",['action'=>'retour','centimes'=>2000]+$base)->assertOk();
        $this->getJson($cash)->assertJsonPath('data.total.theorique',3000)->assertJsonPath('data.total.retours',2000);
        $n = $this->postJson($tr,['reference'=>'central-02','destination'=>null]+$payload)->assertCreated()->json('data.id');
        $this->actingAs($central,'sanctum');
        $this->postJson("$tr/$n",$confirm)->assertOk();
        $this->getJson("$tr?jour=$date&devise=CDF")->assertJsonPath('recu_siege',3000)->assertJsonPath('en_transit',0);
        $this->getJson("$tr?jour=$date&devise=USD")->assertJsonPath('recu_siege',0);
    }

    public function test_transfer_next_day_and_branch_privacy(): void
    {
        $central = auth()->user();
        $new = fn ($name)=>Succursale::create(['nom'=>$name,'Idagence'=>$this->agency]+$this->fields)->getKey();
        $from = $new('Beni');
        $to = $new('Goma');
        $other = $new('Butembo');
        $agent = fn ($id)=>User::factory()->create(['role_enum'=>'adminSuccursale','Idagence'=>$this->agency,'Idsuccursale'=>$id,'est_actif'=>true]);
        $sender = $agent($from);
        $receiver = $agent($to);
        $observer = $agent($other);
        $day = now('Africa/Lubumbashi')->toDateString();
        $params = ['jour'=>$day,'devise'=>'USD'];
        $url = '/api/finances/caisse';
        $tr = "$url/transferts";
        $new = ['action'=>'demander','centimes'=>500,'motif'=>'Remise au siège','reference'=>'order-123','Idsuccursale'=>$from]+$params;
        $id = $this->postJson($tr,$new)->assertCreated()->json('data.id');
        $this->postJson("$tr/$id",['action'=>'annuler','centimes'=>500,'motif'=>'Erreur de saisie']+$params)->assertOk();
        $this->actingAs($sender,'sanctum');
        $this->postJson("$tr/$id",['action'=>'envoyer','centimes'=>500]+$params)->assertConflict();
        $this->postJson($url,['action'=>'ouvrir','centimes'=>800]+$params)->assertOk();
        $id = $this->postJson($tr,['action'=>'envoyer','destination'=>$to,'reference'=>'transfer-123']+$new)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('inbox',['type'=>'transfert','resource_id'=>$id,'user_id'=>$receiver->id]);
        $this->assertDatabaseMissing('inbox',['type'=>'transfert','resource_id'=>$id,'user_id'=>$observer->id]);
        $this->actingAs($observer,'sanctum');
        $this->getJson("$tr?jour=$day&devise=USD")->assertJsonCount(0,'data.data')->assertJsonPath('en_transit',0);
        $this->postJson("$tr/$id",['action'=>'confirmer','centimes'=>500]+$params)->assertForbidden();
        $this->travel(1)->days();
        $tomorrow = now('Africa/Lubumbashi')->toDateString();
        $this->actingAs($receiver,'sanctum');
        $this->postJson("$tr/$id",['action'=>'confirmer','centimes'=>500]+$params)->assertConflict();
        $params['jour']=$tomorrow;
        $this->postJson($url,['action'=>'ouvrir','centimes'=>0]+$params)->assertOk();
        $this->postJson("$tr/$id",['action'=>'confirmer','centimes'=>500]+$params)->assertOk();
        $this->getJson("$url?jour=$day&devise=USD")->assertJsonPath('data.total.recus',0);
        $this->getJson("$url?jour=$tomorrow&devise=USD")->assertJsonPath('data.total.recus',500);
        $this->actingAs($central,'sanctum');
        $this->getJson("$url?jour=$day&devise=USD")->assertJsonPath('data.total.theorique',300);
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
