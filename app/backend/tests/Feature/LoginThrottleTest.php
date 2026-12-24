<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\LoginThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** パスワードでのログインの失敗の回数の制限 */
class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        $tenant = Tenant::firstOrCreate(['name' => 'テスト家']);

        return User::create(['name' => 'テスト', 'email' => $email, 'password' => 'pw-12345', 'tenant_id' => $tenant->id]);
    }

    private function login(string $email, string $password, string $ip = '203.0.113.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', ['email' => $email, 'password' => $password]);
    }

    public function test_stops_only_the_source_that_keeps_failing(): void
    {
        $this->user('me@family.test');
        $this->user('you@family.test');
        for ($i = 0; $i < LoginThrottle::PER_SOURCE; $i++) {
            $this->login('me@family.test', 'wrong')->assertUnprocessable();
        }

        $res = $this->login('me@family.test', 'pw-12345')->assertStatus(429);
        $this->assertGreaterThan(0, (int) $res->headers->get('Retry-After'));
        $this->assertStringContainsString('分ほど待ってから', $res->json('message'));
        // ほかの接続元と、ほかのアカウントは止めない
        $this->login('me@family.test', 'pw-12345', '203.0.113.2')->assertOk();
        $this->login('you@family.test', 'pw-12345')->assertOk();

        // 時間がたてば、またログインできる
        $this->travel(LoginThrottle::WINDOW_SECONDS + 1)->seconds();
        $this->login('me@family.test', 'pw-12345')->assertOk();
    }

    public function test_stops_the_account_when_failures_come_from_many_sources(): void
    {
        $this->user('me@family.test');
        $this->user('you@family.test');
        for ($i = 0; $i < LoginThrottle::PER_ACCOUNT; $i++) {
            $this->login('me@family.test', 'wrong', '198.51.100.'.$i)->assertUnprocessable();
        }

        $this->login('me@family.test', 'pw-12345', '203.0.113.9')->assertStatus(429);
        $this->login('you@family.test', 'pw-12345', '203.0.113.9')->assertOk();
    }

    public function test_counts_unknown_accounts_in_the_same_way(): void
    {
        for ($i = 0; $i < LoginThrottle::PER_SOURCE; $i++) {
            $this->login($i % 2 ? 'nobody@family.test' : 'NOBODY@family.test', 'wrong')->assertUnprocessable();
        }
        $this->login('nobody@family.test', 'wrong')->assertStatus(429);
    }

    public function test_success_resets_the_source(): void
    {
        $this->user('me@family.test');
        for ($round = 0; $round < 2; $round++) {
            for ($i = 0; $i < LoginThrottle::PER_SOURCE - 1; $i++) {
                $this->login('me@family.test', 'wrong')->assertUnprocessable();
            }
            $this->login('me@family.test', 'pw-12345')->assertOk();
        }
    }
}
