<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CodeMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_never_sends_codes_to_a_log_or_array(): void
    {
        Mail::shouldReceive('raw')->never();
        $this->app['env'] = 'production';
        try {
            foreach (['log', 'array', 'failover'] as $driver) {
                config(['mail.default'=>$driver]);
                $this->postJson('/api/register-agence/code', ['admin_email'=>'agent@example.org'])->assertStatus(503);
                $this->postJson('/api/mot-de-passe/code', [
                    'email'=>'agent@example.org','espace'=>'professionnel',
                ])->assertStatus(503);
            }
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_failed_delivery_invalidates_code_without_disclosing_account(): void
    {
        $email = 'staff@example.org';
        User::factory()->create(['role_enum'=>'superAdmin','email'=>$email]);
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $input = ['email'=>$email,'espace'=>'professionnel'];
        $unknown = $this->postJson('/api/mot-de-passe/code', ['email'=>'unknown@example.org']+$input)->assertStatus(202);
        $this->postJson('/api/mot-de-passe/code', $input)->assertStatus(202)->assertExactJson($unknown->json());
        $this->assertNull(Cache::get('recovery:professionnel:'.hash('sha256',$email)));
        $this->postJson('/api/mot-de-passe/code', $input)->assertStatus(429);
    }

    public function test_failed_registration_delivery_allows_an_immediate_retry(): void
    {
        $this->seed(\Database\Seeders\AbonnementSeeder::class);
        $email = 'owner@example.org';
        $key = 'agency-signup:'.hash('sha256', $email);
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $this->postJson('/api/register-agence/code', ['admin_email'=>$email])
            ->assertStatus(503)->assertExactJson(['message'=>'Impossible d’envoyer le code.']);
        $this->assertNull(Cache::get($key));
        $this->assertNull(Cache::get($key.':cooldown'));
    }

    public function test_check_is_local_by_default_and_rejects_incomplete_configuration(): void
    {
        Mail::shouldReceive('raw')->never();
        config(['mail.default'=>'smtp','mail.from.address'=>'sender@example.org',
            'mail.mailers.smtp'=>['host'=>'smtp.example.org','port'=>587,'scheme'=>'smtp',
                'require_tls'=>true,'timeout'=>15,'username'=>'test','password'=>'dummy']]);
        $this->artisan('motoka:mail-check')->assertExitCode(0);
        config(['mail.mailers.smtp.password'=>null]);
        $this->artisan('motoka:mail-check')->assertExitCode(1);
        config(['mail.mailers.smtp.username'=>null,'mail.mailers.smtp.require_tls'=>false]);
        $this->artisan('motoka:mail-check')->assertExitCode(1);
    }
}
