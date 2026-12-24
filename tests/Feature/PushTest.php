<?php

namespace Tests\Feature;

use App\Models\Agence;
use App\Models\User;
use App\Services\Inbox;
use App\Services\PushDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB, Http};
use Tests\TestCase;

class PushTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private const URL = '/api/notifications/push';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $agency = Agence::create(['nom'=>'Agence','slug'=>'a','email'=>'a@example.org',
            'telephone'=>'123456789','plan_enum'=>'business','statut_enum'=>'actif']);
        $this->admin = User::factory()->create(['role_enum'=>'adminAgence','est_actif'=>true,'Idagence'=>$agency->getKey()]);
        $this->loginDevice();
    }

    private function loginDevice(): void
    {
        Auth::forgetGuards();
        $this->withToken($this->admin->createToken('mobile')->plainTextToken);
    }

    private function registerDevice(int $n): void
    {
        $this->putJson(self::URL.'/appareil',['platform'=>'android','token'=>"ExpoPushToken[testdevice$n]"])
            ->assertOk()->assertJson(['registered'=>true,'devices'=>$n]);
    }

    private function alert(string $type = 'course'): int
    {
        return DB::table('inbox')->insertGetId(['user_id'=>$this->admin->id,'Idagence'=>$this->admin->Idagence,
            'role_enum'=>'adminAgence','type'=>$type,'resource_id'=>1,'titre'=>'Confidentiel','message'=>'Privé','created_at'=>now()]);
    }

    public function test_filtered_read_preserves_other_alerts(): void
    {
        $id = $this->alert();
        $other = $this->alert('support');
        $new = $this->alert();
        DB::table('inbox')->whereIn('IdNotification',[$id,$new])->update(['message'=>'Budget 10%']);
        $this->getJson('/api/notifications?q=%25')->assertOk()->assertJsonPath('total',2);
        $this->getJson('/api/notifications?q=Budget&type=support')->assertJsonPath('total',0);
        $url = '/api/notifications/lire-selection';
        $this->postJson($url,['jusqua'=>$new])->assertStatus(422);
        $this->postJson($url,['jusqua'=>$other,'q'=>'Budget'])->assertNoContent();
        $this->assertDatabaseMissing('inbox',['IdNotification'=>$id,'lu_le'=>null]);
        $this->assertSame(2,DB::table('inbox')->whereNull('lu_le')->count());
        $this->postJson($url,['jusqua'=>$new,'type'=>'support'])->assertNoContent();
        $this->assertDatabaseHas('inbox',['IdNotification'=>$new,'lu_le'=>null]);
    }

    public function test_devices_and_receipts(): void
    {
        Http::fake(['*/send'=>Http::response(['data'=>[['status'=>'ok','id'=>'t1'],['status'=>'ok','id'=>'t2']]]),
            '*/getReceipts'=>Http::response(['data'=>['t1'=>['status'=>'ok'],
                't2'=>['status'=>'error','details'=>['error'=>'DeviceNotRegistered']]]])]);
        $this->alert();
        $this->registerDevice(1);
        $this->loginDevice();
        $this->registerDevice(2);
        $id = $this->alert();
        $this->registerDevice(2);
        $this->getJson("/api/notifications/$id")->assertOk();
        $service = app(PushDelivery::class);
        $service->run();
        $service->run();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => count($r->data()) === 2 && $r->data()[0]['data'] === ['notificationId'=>$id]
            && !str_contains($r->body(),'Confidentiel'));
        $this->travel(16)->minutes();
        $service->run();
        $this->assertDatabaseHas('push_deliveries',['state'=>'confirmed']);
        $this->assertDatabaseCount('push_devices',1);
        $this->admin->tokens()->delete();
        $this->assertDatabaseCount('push_devices',0);
    }

    public function test_settings_and_scope(): void
    {
        Http::fake();
        $this->putJson(self::URL.'/appareil',['platform'=>'android','token'=>'invalid'])->assertStatus(422);
        $this->registerDevice(1);
        $this->putJson(self::URL,['disabled'=>['invalid']])->assertStatus(422);
        $this->putJson(self::URL,['disabled'=>['course']])->assertOk();
        $id = $this->alert();
        $this->getJson("/api/notifications/$id")->assertOk();
        $other = $this->alert('support');
        DB::table('inbox')->where('IdNotification',$other)->update(['role_enum'=>'chauffeur']);
        $this->getJson("/api/notifications/$other")->assertNotFound();
        app(PushDelivery::class)->run();
        Http::assertNothingSent();
        $this->deleteJson(self::URL.'/appareil')->assertJson(['registered'=>false]);
    }

    public function test_subscription_and_retry(): void
    {
        Http::fakeSequence()->push([],429)->push(['data'=>[['status'=>'ok','id'=>'ticket']]]);
        $this->registerDevice(1);
        DB::table('agences')->where('Idagence',$this->admin->Idagence)->update(['ExpirationDate'=>today()->addDays(5)]);
        Inbox::subscriptions();
        Inbox::subscriptions();
        $this->assertDatabaseCount('inbox',1);
        $service = app(PushDelivery::class);
        $service->run();
        $service->run();
        Http::assertSentCount(1);
        $this->travel(3)->minutes();
        $service->run();
        $this->assertDatabaseHas('push_deliveries',['attempts'=>2,'state'=>'accepted']);
    }
}
