<?php

namespace Tests\Feature;

use App\Models\Traveller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const SEND = '/api/mot-de-passe/code';
    private const RESET = '/api/mot-de-passe/reinitialiser';
    private array $input = ['email'=>'shared@example.org','espace'=>'professionnel'];
    private array $password = ['password'=>'nouveau123','password_confirmation'=>'nouveau123'];

    public function test_recovery_is_scoped_and_single_use(): void
    {
        \Illuminate\Support\Facades\Cache::setDefaultDriver('database');
        $user = User::factory()->create(['email'=>$this->input['email'],'role_enum'=>'superAdmin']);
        $traveller = Traveller::create(['email'=>$user->email,'nom'=>'Test','telephone'=>'0991234567','password'=>Hash::make('secret123')]);
        $user->createToken('staff');
        $traveller->createToken('voyageur');
        $codes = [];
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function ($body) use (&$codes) {
            preg_match('/\d{6}/',$body,$match);
            $codes[] = $match[0];
        });
        $guest = ['espace'=>'voyageur']+$this->input;
        $unknown = $this->postJson(self::SEND,['email'=>'none@example.org']+$this->input)->assertStatus(202);
        $this->postJson(self::SEND,$this->input)->assertExactJson($unknown->json())->assertStatus(202);
        $this->postJson(self::SEND,$this->input)->assertStatus(429);
        $payload = ['code'=>$codes[0]]+$this->password;
        $this->postJson(self::RESET,$guest+$payload)->assertStatus(422);
        $this->postJson(self::RESET,$this->input+$payload)->assertNoContent();
        $this->postJson(self::RESET,$this->input+$payload)->assertStatus(422);
        $this->assertTrue(Hash::check('nouveau123',$user->fresh()->password));
        $this->assertSame(0,$user->tokens()->count());
        $this->assertSame(1,$traveller->tokens()->count());
        $this->assertTrue(Hash::check('secret123',$traveller->fresh()->password));
        $this->postJson(self::SEND,$guest)->assertStatus(202);
        $this->postJson(self::RESET,['code'=>$codes[1]]+$guest+$this->password)->assertNoContent();
        $this->assertSame(0,$traveller->tokens()->count());
        $this->assertTrue(Hash::check('nouveau123',$traveller->fresh()->password));
    }

    public function test_expiry_and_attempt_limit(): void
    {
        $this->withoutDefer();
        User::factory()->create(['email'=>$this->input['email'],'role_enum'=>'superAdmin']);
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function ($body) use (&$code) {
            preg_match('/\d{6}/',$body,$match);
            $code = $match[0];
        });
        $this->postJson(self::SEND,$this->input)->assertStatus(202);
        for ($i=0;$i<5;$i++) {
            $this->postJson(self::RESET,['code'=>'000000']+$this->input+$this->password)->assertStatus(422);
        }
        $this->postJson(self::RESET,['code'=>$code]+$this->input+$this->password)->assertStatus(422);
        $this->travel(2)->minutes();
        $this->postJson(self::SEND,$this->input)->assertStatus(202);
        $this->travel(11)->minutes();
        $this->postJson(self::RESET,['code'=>$code]+$this->input+$this->password)->assertStatus(422);
    }
}
