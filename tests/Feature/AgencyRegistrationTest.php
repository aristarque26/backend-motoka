<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AbonnementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AgencyRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Exercise the same serialization boundary as the local SQLite server.
        \Illuminate\Support\Facades\Cache::setDefaultDriver('database');
    }

    private array $data = [
        'agence_nom'=>'Voyages Test', 'agence_email'=>'contact@example.org', 'agence_telephone'=>'0123456789',
        'admin_name'=>'Test', 'admin_email'=>'admin@example.org', 'admin_telephone'=>'0123456789',
        'admin_password'=>'test-password', 'role_enum'=>'superAdmin', 'plan_enum'=>'enterprise',
    ];

    private function requestCode(): string
    {
        $this->seed(AbonnementSeeder::class);
        $code = '';
        Mail::shouldReceive('raw')->once()->andReturnUsing(function ($text) use (&$code) {
            preg_match('/[0-9]{6}/', $text, $matches);
            $code = $matches[0];
        });
        $this->postJson('/api/register-agence/code', ['admin_email'=>'Admin@example.org'])
            ->assertOk()->assertJsonPath('plan.nomAgence','Starter')->assertJsonMissingPath('code');
        return $code;
    }

    public function test_registration_is_atomic_and_returns_an_authenticated_admin(): void
    {
        $code = $this->requestCode();
        $this->postJson('/api/register-agence/code', ['admin_email'=>'admin@example.org'])->assertStatus(429);
        $this->postJson('/api/register-agence', $this->data)->assertUnprocessable();
        $this->postJson('/api/register-agence', ['code'=>'000000'] + $this->data)->assertUnprocessable();
        $this->assertDatabaseCount('agences', 0);
        $this->assertDatabaseCount('users', 0);
        $result = $this->postJson('/api/register-agence', ['code'=>$code] + $this->data)
            ->assertCreated()->assertJsonPath('admin.role_enum','adminAgence')->assertJsonPath('agence.plan_enum','starter')
            ->assertJsonMissingPath('admin.password');
        $this->assertSame($result->json('agence.Idagence'), $result->json('admin.Idagence'));
        $this->assertNotNull(User::firstOrFail()->email_verified_at);
        $this->postJson('/api/register-agence', ['code'=>$code] + $this->data)->assertJsonValidationErrors('code');
        $this->withToken($result->json('token'))->getJson('/api/me')->assertOk()->assertJsonPath('role_enum','adminAgence');
    }

    public function test_old_cached_dates_require_a_new_code_instead_of_a_server_error(): void
    {
        $key = 'agency-signup:'.hash('sha256', $this->data['admin_email']);
        \Illuminate\Support\Facades\Cache::put($key, ['expires'=>now()->addMinutes(10)], 600);
        $this->postJson('/api/register-agence', ['code'=>'123456'] + $this->data)
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('agences', 0);
    }

    public function test_expired_code_cannot_create_an_agency(): void
    {
        $code = $this->requestCode();
        $this->travel(9)->minutes();
        $this->postJson('/api/register-agence', ['code'=>'000000'] + $this->data)->assertUnprocessable();
        $this->travel(2)->minutes();
        $this->postJson('/api/register-agence', ['code'=>$code] + $this->data)->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('agences', 0);
    }

    public function test_too_many_attempts_invalidate_the_code(): void
    {
        $code = $this->requestCode();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/register-agence', ['code'=>'000000'] + $this->data)->assertUnprocessable();
        }
        $this->postJson('/api/register-agence', ['code'=>$code] + $this->data)->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('agences', 0);
    }
}
