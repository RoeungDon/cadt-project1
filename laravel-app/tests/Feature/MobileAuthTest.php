<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileAuthTest extends TestCase
{
    use RefreshDatabase;

    protected bool $actAsOwner = false;

    private function staff(string $role = 'staff', string $phone = '012345678'): User
    {
        return User::factory()->create(['phone' => $phone, 'password' => 'secret123', 'role' => $role]);
    }

    private function login(string $phone = '012 345 678', string $password = 'secret123')
    {
        return $this->postJson('/api/mobile/login', ['phone' => $phone, 'password' => $password, 'device_name' => 'iPhone 15']);
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function turnOnTwoFactor(User $user): string
    {
        Sanctum::actingAs($user);
        $secret = str_replace(' ', '', $this->postJson('/api/me/two-factor', ['password' => 'secret123'])->json('data.secret'));
        $this->postJson('/api/me/two-factor/confirm', ['code' => Totp::code($secret, intdiv(time(), 30))])->assertOk();
        $user->forceFill(['two_factor_last_step' => null])->save();
        $this->app['auth']->forgetGuards();

        return $secret;
    }

    public function test_staff_gets_a_30_day_token_that_works_like_the_web_login(): void
    {
        $this->staff();

        $this->login('012 345 678', 'wrong')->assertStatus(422)->assertJsonValidationErrors('phone');

        $res = $this->login()->assertOk()
            ->assertJsonPath('data.user.role', 'staff')
            ->assertJsonMissingPath('two_factor');
        $token = $res->json('data.token');
        $this->assertNotEmpty($token);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, strtotime($res->json('data.expires_at')), 5);

        $this->bearer($token)->getJson('/api/me')->assertOk()->assertJsonPath('data.role', 'staff');
        $this->bearer($token)->getJson('/api/rooms')->assertOk();
        // Role rules still apply: staff cannot open owner pages
        $this->bearer($token)->getJson('/api/users')->assertForbidden();
    }

    public function test_tenants_and_disabled_logins_cannot_use_the_app(): void
    {
        $this->staff('tenant', '011111111');
        $this->login('011111111')->assertStatus(422);

        User::factory()->create(['phone' => '022222222', 'password' => 'secret123', 'role' => 'staff', 'is_active' => false]);
        $this->login('022222222')->assertStatus(422);
    }

    public function test_logout_ends_only_this_phone(): void
    {
        $this->staff();
        $first = $this->login()->json('data.token');
        $second = $this->login()->json('data.token');

        $this->bearer($first)->postJson('/api/mobile/logout')->assertOk();
        $this->bearer($first)->getJson('/api/me')->assertUnauthorized();
        $this->bearer($second)->getJson('/api/me')->assertOk();
    }

    public function test_the_token_expires_after_30_days(): void
    {
        $this->staff();
        $token = $this->login()->json('data.token');

        $this->travel(29)->days();
        $this->bearer($token)->getJson('/api/me')->assertOk();

        $this->travel(2)->days();
        $this->bearer($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_two_step_login_uses_a_one_time_challenge(): void
    {
        $user = $this->staff('owner');
        $secret = $this->turnOnTwoFactor($user);

        $res = $this->login()->assertOk()->assertJsonPath('two_factor', true)->assertJsonMissingPath('data.token');
        $challenge = $res->json('challenge');

        $this->postJson('/api/mobile/login/two-factor', ['challenge' => 'made-up', 'code' => '123456'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/mobile/login/two-factor', ['challenge' => $challenge, 'code' => '000000'])
            ->assertStatus(422);

        $token = $this->postJson('/api/mobile/login/two-factor', ['challenge' => $challenge, 'code' => Totp::code($secret, intdiv(time(), 30))])
            ->assertOk()->assertJsonPath('data.user.role', 'owner')->json('data.token');
        $this->bearer($token)->getJson('/api/me')->assertOk();

        // The same challenge cannot give a second token
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->postJson('/api/mobile/login/two-factor', ['challenge' => $challenge, 'code' => Totp::code($secret, intdiv(time(), 30) + 1)])
            ->assertStatus(422);
    }

    public function test_five_wrong_codes_end_the_challenge(): void
    {
        // The per-minute limit is checked elsewhere; here only the code count matters
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = $this->staff('owner');
        $secret = $this->turnOnTwoFactor($user);
        $challenge = $this->login()->json('challenge');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/mobile/login/two-factor', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        }

        $this->postJson('/api/mobile/login/two-factor', ['challenge' => $challenge, 'code' => Totp::code($secret, intdiv(time(), 30))])
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Please log in again with your phone number and password.');
    }

    public function test_the_login_is_limited_to_five_tries_a_minute(): void
    {
        $this->staff();
        for ($i = 0; $i < 5; $i++) {
            $this->login('012 345 678', 'wrong')->assertStatus(422);
        }
        $this->login()->assertStatus(429);
    }

    public function test_password_change_and_disabling_log_the_phone_out(): void
    {
        $owner = $this->staff('owner', '099999999');
        $user = $this->staff();
        $token = $this->login()->json('data.token');

        Sanctum::actingAs($owner);
        $this->postJson("/api/users/{$user->id}/password", ['password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertOk();
        $this->bearer($token)->getJson('/api/me')->assertUnauthorized();

        $token = $this->login('012 345 678', 'newpass123')->json('data.token');
        Sanctum::actingAs($owner);
        $this->postJson("/api/users/{$user->id}/disable")->assertOk();
        $this->bearer($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_the_owner_sees_and_ends_app_logins(): void
    {
        $owner = $this->staff('owner', '099999999');
        $this->staff();
        $token = $this->login()->json('data.token');

        Sanctum::actingAs($owner);
        $list = $this->getJson('/api/mobile-devices')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_name', 'iPhone 15')
            ->assertJsonPath('data.0.role', 'staff')
            ->assertJsonMissingPath('data.0.token');
        $this->assertArrayNotHasKey('token', $list->json('data.0'));

        $this->deleteJson('/api/mobile-devices/'.$list->json('data.0.id'))->assertOk();
        $this->bearer($token)->getJson('/api/me')->assertUnauthorized();

        // Staff cannot see the list
        $other = $this->login()->json('data.token');
        $this->bearer($other)->getJson('/api/mobile-devices')->assertForbidden();
    }

    private function tenantCard(string $phone = '012 777 888'): array
    {
        $room = Room::create(['room_number' => 'A101', 'floor' => 1, 'rent_price' => 120, 'status' => 'occupied']);
        $tenant = Tenant::create([
            'full_name' => 'Test Tenant', 'phone' => $phone, 'room_id' => $room->id, 'status' => 'active',
            'move_in_date' => '2026-07-01', 'start_electric_meter' => 0, 'start_water_meter' => 0,
        ]);

        return [$tenant, app(UserService::class)->issueTenantCard($tenant)['token']];
    }

    private function tenantLogin(string $token, string $phone = '012777888')
    {
        return $this->postJson('/api/mobile/tenant-login', ['token' => $token, 'phone' => $phone, 'device_name' => 'Android']);
    }

    public function test_a_tenant_logs_in_with_the_card_and_sees_only_the_portal(): void
    {
        [, $card] = $this->tenantCard();

        $res = $this->tenantLogin($card)->assertOk()->assertJsonPath('data.user.role', 'tenant');
        $this->assertEqualsWithDelta(now()->addDays(90)->timestamp, strtotime($res->json('data.expires_at')), 5);
        $token = $res->json('data.token');

        $this->bearer($token)->getJson('/api/portal/home')->assertOk()->assertJsonPath('data.room_number', 'A101');
        $this->bearer($token)->getJson('/api/portal/invoices')->assertOk();
        // The staff API stays closed
        $this->bearer($token)->getJson('/api/rooms')->assertForbidden();
    }

    public function test_a_wrong_phone_counts_and_a_bad_card_is_refused(): void
    {
        [, $card] = $this->tenantCard();

        $this->tenantLogin($card, '099 000 000')->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'The phone number is wrong. 4 tries left.');
        $this->tenantLogin('not-a-card')->assertStatus(422)->assertJsonValidationErrors('token');
    }

    public function test_a_new_card_logs_the_old_phone_out(): void
    {
        [$tenant, $card] = $this->tenantCard();
        $token = $this->tenantLogin($card)->json('data.token');

        $newCard = app(UserService::class)->issueTenantCard($tenant)['token'];
        $this->bearer($token)->getJson('/api/portal/home')->assertUnauthorized();
        $this->tenantLogin($card)->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->postJson('/api/mobile/tenant-login', ['token' => $newCard, 'phone' => '012777888', 'device_name' => 'Android'])->assertOk();
    }

    public function test_a_tenant_cannot_use_the_staff_login(): void
    {
        [$tenant] = $this->tenantCard();
        User::where('tenant_id', $tenant->id)->update(['password' => bcrypt('secret123')]);

        $this->login('012 777 888')->assertStatus(422);
    }
}
