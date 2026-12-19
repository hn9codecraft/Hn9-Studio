<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProviderCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class XaiConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'xai-live-key-9876';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'hn9.runtime_credentials.enabled' => true,
            'ai.providers.xai.api_key' => null,
            'ai.providers.xai.base_url' => 'https://api.x.ai/v1',
        ]);
    }

    public function test_admin_probe_is_get_models_and_a_member_cannot_test(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['role' => 'member']);
        app(ProviderCredentialService::class)->setKey('xai', self::KEY, [], $admin);

        $this->actingAs($member, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertForbidden();
        Http::assertNothingSent();

        Http::fake([
            'https://api.x.ai/v1/models' => Http::sequence()
                ->push(['data' => []], 200)
                ->push([], 401)
                ->push([], 429),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'connected');
        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.x.ai/v1/models'
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY));

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'invalid_key');
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'rate_limited');
    }

    public function test_a_missing_key_makes_no_request(): void
    {
        $admin = User::factory()->admin()->create();
        Http::fake();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'invalid_key');
        Http::assertNothingSent();
    }

    public function test_bad_request_and_unprocessable_reject_the_key_while_server_errors_stay_unreachable(): void
    {
        $admin = User::factory()->admin()->create();
        app(ProviderCredentialService::class)->setKey('xai', self::KEY, [], $admin);
        Http::fake([
            'https://api.x.ai/v1/models' => Http::sequence()
                ->push(['error' => 'bad key'], 400)
                ->push(['error' => 'bad key'], 422)
                ->push(['error' => 'down'], 500),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'invalid_key')
            ->assertJsonPath('data.message', 'The key was rejected.');
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'invalid_key');
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'unreachable');
        Http::assertSentCount(3);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'unreachable');
    }

    public function test_a_saved_key_that_does_not_start_with_xai_keeps_the_probe_and_shows_the_hint(): void
    {
        $admin = User::factory()->admin()->create();
        $bad = 'grok_saved_key_1234';
        app(ProviderCredentialService::class)->setKey('xai', $bad, [], $admin);
        Http::fake([
            'https://api.x.ai/v1/models' => Http::sequence()
                ->push(['error' => 'bad key'], 400)
                ->push(['error' => 'down'], 500),
        ]);

        $rejected = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'invalid_key')
            ->assertJsonPath('data.message', 'The key was rejected.')
            ->assertJsonPath('data.hint', 'xAI API keys start with xai-');
        $this->assertStringNotContainsString($bad, $rejected->getContent());

        $down = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/provider-credentials/xai/test')
            ->assertOk()
            ->assertJsonPath('data.result', 'unreachable')
            ->assertJsonPath('data.message', 'This does not look like an xAI key.')
            ->assertJsonPath('data.hint', 'xAI API keys start with xai-');
        $this->assertStringNotContainsString($bad, $down->getContent());
        Http::assertSentCount(2);
    }
}
