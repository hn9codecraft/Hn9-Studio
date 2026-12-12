<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AiModelPrice;
use App\Models\AiWorkStepSetting;
use App\Models\ProviderSetting;
use App\Models\StoryAiUsageEvent;
use App\Models\User;
use App\Services\StoryAiUsageRecorder;
use App\Story\Contracts\StoryProductionPlanServiceInterface;
use App\Story\Models\StoryVideoGenerationJob;
use App\Story\Support\StoryPlanDurationCalculator;
use App\Story\Support\StoryRoleProvider;
use App\Story\Support\StoryVoiceProviderSelector;
use App\Story\Video\StoryVideoProviderOrchestrator;
use App\Support\ProviderKeyDetector;
use App\Support\WorkStepResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\BuildsProductionPlanFixtures;
use Tests\TestCase;

final class WorkStepUsageTest extends TestCase
{
    use BuildsProductionPlanFixtures;
    use RefreshDatabase;

    private const XAI = 'xai-test-key-1234';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'hn9.runtime_credentials.enabled' => true,
            'ai.providers.xai.api_key' => null,
            'ai.providers.xai.enabled' => false,
            'ai.providers.openai.api_key' => null,
            'ai.providers.openai.enabled' => false,
            'ai.providers.claude.api_key' => null,
            'ai.providers.claude.enabled' => false,
            'ai.story_text_provider' => '',
            'ai.story_image_provider' => '',
        ]);
    }

    public function test_detector_maps_confirmed_prefixes_and_leaves_the_rest_unknown(): void
    {
        $detector = new ProviderKeyDetector;
        $this->assertSame(['provider' => 'claude', 'ambiguous' => false], $detector->detect('sk-ant-test-key-1234'));
        $this->assertSame(['provider' => 'openrouter', 'ambiguous' => false], $detector->detect('sk-or-v1-test-key-1234'));
        $this->assertSame(['provider' => 'openai', 'ambiguous' => false], $detector->detect('sk-proj-test-key-1234'));
        $this->assertSame(['provider' => 'xai', 'ambiguous' => false], $detector->detect(self::XAI));
        $this->assertSame(['provider' => 'gemini', 'ambiguous' => false], $detector->detect('AIza-test-key-1234'));
        $this->assertSame(['provider' => 'openai', 'ambiguous' => true], $detector->detect('sk-plain-test-key-1234'));
        $this->assertNull($detector->detect('rw-live-test-key-1234'));
        $this->assertNull($detector->detect('not-a-known-prefix-1234'));
        $this->assertSame('This does not look like an xAI key.', $detector->formatMessage('xai', 'grok_saved_key_1234'));
        $this->assertSame('xAI API keys start with xai-', $detector->keyHint('xai', 'grok_saved_key_1234'));
        $this->assertNull($detector->formatMessage('xai', self::XAI));
        $this->assertNull($detector->formatMessage('elevenlabs', 'rw-live-test-key-1234'));
        $this->assertNull($detector->keyHint('runway', 'rw-live-test-key-1234'));
    }

    public function test_saving_an_xai_text_key_stores_it_once_tests_and_masks_it(): void
    {
        Http::fake([
            'https://api.x.ai/v1/models' => Http::response(['data' => [['id' => 'grok-4.3']]], 200),
        ]);
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'api_key' => self::XAI,
        ])->assertOk();

        $response->assertJsonPath('data.provider_slug', 'xai')
            ->assertJsonPath('data.source', 'stored')
            ->assertJsonPath('data.masked', '••••1234')
            ->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.saved.status', 'connected')
            ->assertJsonPath('data.model', 'grok-4.3')
            ->assertJsonPath('data.model_auto', true);
        $this->assertStringNotContainsString(self::XAI, $response->getContent());
        $raw = DB::table('provider_settings')->value('value');
        $this->assertNotSame(self::XAI, $raw);
        $this->assertSame(self::XAI, ProviderSetting::query()->first()->value);
        $this->assertSame(1, ProviderSetting::query()->where('key', 'api_key')->count());
        $this->assertNotNull(AiWorkStepSetting::query()->where('step', 'text')->where('provider_slug', 'xai')->first());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.x.ai/v1/models');
    }

    public function test_the_same_xai_key_is_reused_by_later_boxes_without_a_new_secret(): void
    {
        Http::fake([
            'https://api.x.ai/v1/models' => Http::response(['data' => [['id' => 'grok-4.3']]], 200),
        ]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'api_key' => self::XAI,
        ])->assertOk();

        foreach (['character_image', 'video', 'voice_en'] as $step) {
            $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/'.$step, [
                'provider' => 'xai',
            ])->assertOk()
                ->assertJsonPath('data.masked', '••••1234')
                ->assertJsonPath('data.provider_slug', 'xai');
        }

        $this->assertSame(1, ProviderSetting::query()->where('key', 'api_key')->count());
        $boxes = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/ai-work-steps')->assertOk()->json('data');
        $text = collect($boxes)->firstWhere('step', 'text');
        $this->assertEqualsCanonicalizing(['character_image', 'video', 'voice_en'], $text['used_by_steps']);
    }

    public function test_a_claude_key_cannot_be_saved_on_an_image_box(): void
    {
        Http::fake();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/character_image', [
            'api_key' => 'sk-ant-test-key-1234',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Claude cannot make images. Pick OpenAI, Gemini or xAI.');

        $this->assertSame(0, ProviderSetting::query()->count());
        $this->assertSame(0, AiWorkStepSetting::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_confident_prefix_disagrees_with_the_dropdown_and_an_unknown_key_needs_one(): void
    {
        Http::fake([
            'https://api.dev.runwayml.com/v1/organization' => Http::response(['id' => 'org'], 200),
        ]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'provider' => 'openai',
            'api_key' => 'sk-ant-test-key-1234',
        ])->assertStatus(422)->assertJsonPath('message', 'This key looks like a Claude key.');

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/video', [
            'api_key' => 'rw-live-test-key-1234',
        ])->assertStatus(422)->assertJsonPath('message', 'Pick the platform for this key.');

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/video', [
            'provider' => 'runway',
            'api_key' => 'rw-live-test-key-1234',
        ])->assertOk()->assertJsonPath('data.provider_slug', 'runway')->assertJsonPath('data.saved.status', 'connected');

        $this->assertSame(0, AiWorkStepSetting::query()->where('step', 'text')->count());
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.dev.runwayml.com/v1/organization');
    }

    public function test_auto_test_maps_auth_network_rate_limit_and_unverifiable_providers(): void
    {
        $admin = User::factory()->admin()->create();

        Http::fake(['https://api.x.ai/v1/models' => Http::response([], 401)]);
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'api_key' => self::XAI,
        ])->assertOk()->assertJsonPath('data.saved.status', 'invalid_key');

        Http::fake(fn () => throw new ConnectionException('down'));
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'provider' => 'xai',
        ])->assertOk()->assertJsonPath('data.saved.status', 'unreachable');

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['https://api.x.ai/*' => Http::response(['error' => 'slow'], 429)]);
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'provider' => 'xai',
        ])->assertOk()->assertJsonPath('data.saved.status', 'rate_limited');

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/video', [
            'provider' => 'luma',
            'api_key' => 'luma-test-key-1234',
        ])->assertOk()->assertJsonPath('data.saved.status', 'not_verifiable');
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/video', [
            'provider' => 'seedance',
            'api_key' => 'seedance-test-key-1234',
        ])->assertOk()->assertJsonPath('data.saved.status', 'not_verifiable');
        Http::assertNothingSent();
    }

    public function test_delete_removes_only_the_box_until_the_last_user_of_a_key(): void
    {
        Http::fake([
            'https://api.x.ai/v1/models' => Http::response(['data' => []], 200),
        ]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', ['api_key' => self::XAI])->assertOk();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/video', ['provider' => 'xai'])->assertOk();

        $this->actingAs($admin, 'sanctum')->deleteJson('/api/v1/ai-work-steps/text')->assertOk()
            ->assertJsonPath('data.assignment', 'auto')
            ->assertJsonPath('data.provider_slug', 'xai');
        $this->assertNull(AiWorkStepSetting::query()->where('step', 'text')->first());
        $this->assertSame(1, ProviderSetting::query()->where('key', 'api_key')->count());

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', ['provider' => 'xai'])->assertOk();
        $this->actingAs($admin, 'sanctum')->deleteJson('/api/v1/ai-work-steps/text?remove_key=1')
            ->assertStatus(409);
        $this->assertNotNull(AiWorkStepSetting::query()->where('step', 'text')->first());
        $this->assertSame(1, ProviderSetting::query()->where('key', 'api_key')->count());

        $this->actingAs($admin, 'sanctum')->deleteJson('/api/v1/ai-work-steps/video')->assertOk();
        $this->actingAs($admin, 'sanctum')->deleteJson('/api/v1/ai-work-steps/text', ['remove_key' => true])->assertOk()
            ->assertJsonPath('data.key_removed', true);
        $this->assertSame(0, ProviderSetting::query()->where('key', 'api_key')->count());
    }

    public function test_an_env_key_wins_and_is_not_deleted(): void
    {
        config(['ai.providers.xai.api_key' => 'env-placeholder']);
        app()->forgetInstance(\App\Support\RuntimeProviderCredentials::class);
        Http::fake([
            'https://api.x.ai/v1/models' => Http::response(['data' => []], 200),
        ]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'api_key' => self::XAI,
        ])->assertOk()
            ->assertJsonPath('data.source', 'env')
            ->assertJsonPath('data.env_override', true)
            ->assertJsonPath('data.masked', '••••lder');

        $this->assertSame('env-placeholder', config('ai.providers.xai.api_key'));
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer env-placeholder'));

        $this->actingAs($admin, 'sanctum')->deleteJson('/api/v1/ai-work-steps/text', ['remove_key' => true])
            ->assertOk()
            ->assertJsonPath('data.key_removed', false);
        $this->assertSame('env-placeholder', config('ai.providers.xai.api_key'));
        $this->assertSame(1, ProviderSetting::query()->where('key', 'api_key')->count());
    }

    public function test_resolver_precedence_and_gujarati_experimental_pick(): void
    {
        Http::fake();
        AiWorkStepSetting::query()->create([
            'step' => 'text',
            'provider_slug' => 'xai',
            'experimental' => false,
        ]);
        AiWorkStepSetting::query()->create([
            'step' => 'character_image',
            'provider_slug' => 'xai',
            'experimental' => false,
        ]);
        AiWorkStepSetting::query()->create([
            'step' => 'style_image',
            'provider_slug' => 'gemini',
            'experimental' => false,
        ]);
        AiWorkStepSetting::query()->create([
            'step' => 'video',
            'provider_slug' => 'xai',
            'experimental' => false,
        ]);
        AiWorkStepSetting::query()->create([
            'step' => 'voice_en',
            'provider_slug' => 'xai',
            'experimental' => false,
        ]);
        AiWorkStepSetting::query()->create([
            'step' => 'voice_hi',
            'provider_slug' => 'elevenlabs',
            'experimental' => false,
        ]);
        config([
            'ai.story_text_provider' => 'openai',
            'ai.story_image_provider' => 'openai',
            'story_voice.providers.en' => 'elevenlabs',
            'story_voice.providers.hi' => 'xai',
        ]);
        app(WorkStepResolver::class)->forget();

        $this->assertSame('claude', StoryRoleProvider::text('claude'));
        $this->assertSame('xai', StoryRoleProvider::text(null));
        $this->assertSame('xai', StoryRoleProvider::image(null));
        $this->assertSame('gemini', StoryRoleProvider::image(null, 'style_image'));
        $selector = app(StoryVoiceProviderSelector::class);
        $this->assertSame('xai', $selector->providerFor('en'));
        $this->assertSame('elevenlabs', $selector->providerFor('hi'));

        $order = (new ReflectionMethod(StoryVideoProviderOrchestrator::class, 'preferredOrder'))
            ->invoke(app(StoryVideoProviderOrchestrator::class));
        $this->assertSame('video.xai', $order[0]);

        AiWorkStepSetting::query()->where('step', 'text')->delete();
        app(WorkStepResolver::class)->forget();
        $this->assertSame('openai', StoryRoleProvider::text(null));
        AiWorkStepSetting::query()->delete();
        config(['ai.story_text_provider' => '']);
        app(WorkStepResolver::class)->forget();
        $this->assertNull(StoryRoleProvider::text(null));

        AiWorkStepSetting::query()->create(['step' => 'voice_gu', 'provider_slug' => 'elevenlabs', 'experimental' => false]);
        app(WorkStepResolver::class)->forget();
        $this->assertSame('elevenlabs', $selector->providerFor('gu'));

        AiWorkStepSetting::query()->where('step', 'voice_gu')->update(['provider_slug' => 'xai', 'experimental' => false]);
        app(WorkStepResolver::class)->forget();
        $this->assertSame('elevenlabs', $selector->providerFor('gu'));
        Http::assertNothingSent();

        AiWorkStepSetting::query()->where('step', 'voice_gu')->update(['experimental' => true]);
        app(WorkStepResolver::class)->forget();
        $this->assertSame('xai', $selector->providerFor('gu'));

        AiWorkStepSetting::query()->where('step', 'voice_gu')->delete();
        config([
            'story_voice.providers.gu' => 'xai',
            'story_voice.xai_gujarati_experimental' => true,
        ]);
        app(WorkStepResolver::class)->forget();
        $this->assertSame('xai', $selector->providerFor('gu'));
    }

    public function test_a_saved_text_box_sends_the_next_plan_to_xai_without_a_restart(): void
    {
        Http::fake([
            'https://api.x.ai/v1/models' => Http::response(['data' => [['id' => 'grok-4.3']]], 200),
            'https://api.x.ai/v1/responses' => Http::response([
                'model' => 'grok-4.3',
                'output_text' => $this->planJson(),
                'usage' => ['input_tokens' => 11, 'output_tokens' => 22],
            ], 200),
        ]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'api_key' => self::XAI,
        ])->assertOk();

        $project = \App\Models\Project::factory()->for($admin)->create();
        $planId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/story/projects/'.$project->uuid.'/plans', [
                'idea' => 'A short cave story.',
                'requested_duration_seconds' => 30,
            ])->assertCreated()->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/story/projects/'.$project->uuid.'/plans/'.$planId.'/generate')
            ->assertOk()
            ->assertJsonPath('data.current_version.provider', 'xai');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.x.ai/v1/responses');
        $event = StoryAiUsageEvent::query()->where('step', 'text')->first();
        $this->assertNotNull($event);
        $this->assertSame('xai', $event->provider_slug);
        $this->assertSame('tokens', $event->unit_type);
        $this->assertSame('11.0000', (string) $event->input_units);
    }

    public function test_a_box_does_not_skip_the_budget_guard_or_a_stale_preview(): void
    {
        Http::fake();
        [$f, $plan, $unit] = $this->unitOf(10);
        AiWorkStepSetting::query()->create([
            'step' => 'video',
            'provider_slug' => 'runway',
            'experimental' => false,
        ]);
        app(WorkStepResolver::class)->forget();
        $f['workspace']->forceFill(['budget_amount' => 0, 'budget_currency' => 'INR'])->save();

        $this->actingAs($f['user'], 'sanctum')
            ->postJson($this->unitUrl($f, $plan, $unit).'/generate', ['capability' => 'text_to_video'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'story_budget_exceeded');
        $this->assertSame(0, StoryVideoGenerationJob::query()->count());

        $scene = $unit->planScene->scene;
        $url = '/api/v1/story/projects/'.$f['project']->uuid.'/reels/'.$f['reel']->uuid.'/scenes/'.$scene->uuid;
        $this->actingAs($f['user'], 'sanctum')
            ->postJson($url.'/regenerate', [
                'mode' => 'text',
                'prompt' => 'A paper boat at dusk',
                'preview_hash' => str_repeat('ab', 32),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'story_prompt_preview_stale');
        Http::assertNothingSent();
    }

    public function test_estimates_follow_the_provider_that_will_run_and_edited_prices_lose_to_env(): void
    {
        $f = $this->productionFixture([8]);
        config([
            'ai.providers.xai.enabled' => true,
            'ai.providers.xai.api_key' => self::XAI,
            'ai.providers.xai.image_models' => ['grok-imagine-image'],
            'ai.providers.xai.image_default_model' => 'grok-imagine-image',
            'ai.story_text_provider' => '',
            'ai.story_image_provider' => '',
            'ai.providers.openai.enabled' => false,
            'ai.providers.gemini.enabled' => false,
            'ai.providers.claude.enabled' => false,
            'ai.providers.openrouter.enabled' => false,
        ]);

        $plan = $this->actingAs($f['user'], 'sanctum')->postJson($this->estimateUrl($f), [
            'kind' => 'plan_generate',
            'text' => 'abcd',
        ])->assertOk()->json('data');
        $this->assertSame('xai', $plan['provider_key']);
        $this->assertNotNull($plan['amount_usd']);

        $image = $this->actingAs($f['user'], 'sanctum')->postJson($this->estimateUrl($f), [
            'kind' => 'reference_image',
            'count' => 1,
        ])->assertOk()->json('data');
        $this->assertSame('xai', $image['provider_key']);
        $this->assertEqualsWithDelta(0.02, $image['amount_usd'], 0.0001);

        AiModelPrice::query()->where('provider_slug', 'xai')->where('model', 'grok-imagine-image')->update([
            'usd_per_unit' => 0.05,
            'source' => 'edited',
        ]);
        $edited = $this->actingAs($f['user'], 'sanctum')->postJson($this->estimateUrl($f), [
            'kind' => 'reference_image',
            'count' => 1,
        ])->assertOk()->json('data.amount_usd');
        $this->assertEqualsWithDelta(0.05, $edited, 0.0001);

        $_ENV['STORY_COST_XAI_IMAGE_PER_IMAGE'] = '0.09';
        $_SERVER['STORY_COST_XAI_IMAGE_PER_IMAGE'] = '0.09';
        putenv('STORY_COST_XAI_IMAGE_PER_IMAGE=0.09');
        config(['story_cost.image.xai.grok-imagine-image' => 0.09]);
        $locked = $this->actingAs($f['user'], 'sanctum')->postJson($this->estimateUrl($f), [
            'kind' => 'reference_image',
            'count' => 1,
        ])->assertOk()->json('data.amount_usd');
        $this->assertEqualsWithDelta(0.09, $locked, 0.0001);
        putenv('STORY_COST_XAI_IMAGE_PER_IMAGE');
        unset($_ENV['STORY_COST_XAI_IMAGE_PER_IMAGE'], $_SERVER['STORY_COST_XAI_IMAGE_PER_IMAGE']);
    }

    public function test_usage_records_steps_and_a_recorder_failure_does_not_escape(): void
    {
        $user = User::factory()->create();
        $project = \App\Models\Project::factory()->for($user)->create();
        $job = StoryVideoGenerationJob::factory()->create([
            'capability' => 'audio',
            'provider_key' => 'audio.xai',
            'status' => 'queued',
            'request_payload' => [
                'prompt' => 'Hello',
                'metadata' => ['voice_language' => 'hi'],
            ],
            'provider_metadata' => ['cost_estimate' => ['amount_usd' => 0.01, 'available' => true]],
        ]);
        app(StoryAiUsageRecorder::class)->record([
            'project_id' => $project->id,
            'step' => 'character_image',
            'provider_slug' => 'xai',
            'model' => 'grok-imagine-image',
            'unit_type' => 'images',
            'units' => 1,
            'status' => 'ok',
            'estimated_usd' => 0.02,
            'source_type' => 'story_character_reference',
            'source_id' => '1',
        ]);
        app(StoryAiUsageRecorder::class)->fromVideoJob($job);
        app(StoryAiUsageRecorder::class)->record([
            'step' => 'text',
            'provider_slug' => 'xai',
            'unit_type' => 'tokens',
            'status' => 'ok',
            'occurred_at' => 'not-a-date',
        ]);

        $this->assertSame('character_image', StoryAiUsageEvent::query()->where('step', 'character_image')->value('step'));
        $audio = StoryAiUsageEvent::query()->where('source_type', 'story_video_job')->first();
        $this->assertNotNull($audio);
        $this->assertSame('voice_hi', $audio->step);
        $this->assertSame('queued', $audio->status);
        $this->assertSame('5.0000', (string) $audio->units);
    }

    public function test_usage_endpoint_filters_ist_days_and_keeps_reserved_separate(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $project = \App\Models\Project::factory()->for($admin)->create();
        StoryAiUsageEvent::query()->create([
            'project_id' => $project->id,
            'step' => 'text',
            'provider_slug' => 'xai',
            'model' => 'grok-4.3',
            'unit_type' => 'tokens',
            'input_units' => 10,
            'output_units' => 4,
            'units' => 14,
            'status' => 'ok',
            'estimated_usd' => 1.5,
            'source_type' => 'story_plan',
            'source_id' => 'day-hit',
            'occurred_at' => Carbon::parse('2026-12-12 00:30:00', 'Asia/Kolkata'),
        ]);
        StoryAiUsageEvent::query()->create([
            'project_id' => $project->id,
            'step' => 'video',
            'provider_slug' => 'runway',
            'unit_type' => 'seconds',
            'units' => 10,
            'status' => 'queued',
            'estimated_usd' => 1.2,
            'source_type' => 'story_video_job',
            'source_id' => 'queued-1',
            'occurred_at' => Carbon::parse('2026-12-12 10:00:00', 'Asia/Kolkata'),
        ]);
        StoryAiUsageEvent::query()->create([
            'step' => 'text',
            'provider_slug' => 'openai',
            'unit_type' => 'tokens',
            'units' => 1,
            'status' => 'ok',
            'source_type' => 'story_plan',
            'source_id' => 'unpriced',
            'occurred_at' => Carbon::parse('2026-12-12 11:00:00', 'Asia/Kolkata'),
        ]);
        StoryAiUsageEvent::query()->create([
            'step' => 'video',
            'provider_slug' => 'xai',
            'unit_type' => 'seconds',
            'units' => 8,
            'status' => 'sent',
            'estimated_usd' => 9,
            'source_type' => 'story_video_job',
            'source_id' => 'other-day',
            'occurred_at' => Carbon::parse('2026-12-11 23:00:00', 'Asia/Kolkata'),
        ]);

        $this->getJson('/api/v1/ai-usage')->assertUnauthorized();
        $this->actingAs($member, 'sanctum')->getJson('/api/v1/ai-usage')->assertForbidden();

        $report = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/ai-usage?from=2026-12-12&to=2026-12-12&step=text')
            ->assertOk()
            ->json('data');
        $this->assertSame(2, $report['summary']['calls']);
        $this->assertEqualsWithDelta(1.5, $report['summary']['spent_usd'], 0.0001);
        $this->assertSame(0.0, (float) $report['summary']['reserved_usd']);
        $this->assertSame(1, $report['summary']['not_priced_calls']);
        $this->assertSame('Reserved (queued, not sent)', $report['summary']['reserved_label']);

        $all = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/ai-usage?from=2026-12-12&to=2026-12-12&provider=runway')
            ->assertOk()->json('data');
        $this->assertSame(1, $all['summary']['calls']);
        $this->assertEqualsWithDelta(1.2, $all['summary']['reserved_usd'], 0.0001);
        $this->assertEqualsWithDelta(0, $all['summary']['spent_usd'], 0.0001);

        $projectReport = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/ai-usage?from=2026-12-12&to=2026-12-12&project='.$project->uuid.'&per_page=10')
            ->assertOk()->json('data');
        $this->assertSame(1, $projectReport['projects']['total']);
        $this->assertSame(1, $projectReport['projects']['page']);
        $this->assertCount(2, $projectReport['projects']['items'][0]['calls']);
        $this->assertSame($project->name, $projectReport['projects']['items'][0]['project']['name']);
    }

    public function test_prices_can_be_edited_removed_and_the_fx_rate_saved_unless_env_locks_them(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-usage/prices', [
            'usd_inr_rate' => 95.5,
            'prices' => [[
                'provider_slug' => 'xai',
                'model' => 'grok-imagine-image',
                'unit_type' => 'images',
                'usd_per_unit' => 0.07,
            ]],
        ])->assertOk();

        $row = AiModelPrice::query()->where('model', 'grok-imagine-image')->first();
        $this->assertSame('edited', $row->source);
        $this->assertEqualsWithDelta(0.07, (float) $row->usd_per_unit, 0.000001);
        $this->assertEqualsWithDelta(95.5, app(\App\Story\Services\StoryPriceBook::class)->usdInr(), 0.001);

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-usage/prices', [
            'prices' => [[
                'provider_slug' => 'xai',
                'model' => 'grok-imagine-image',
                'unit_type' => 'images',
                'usd_per_unit' => -1,
            ]],
        ])->assertStatus(422);

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-usage/prices', [
            'removed' => [[
                'provider_slug' => 'xai',
                'model' => 'grok-4.3',
                'unit_type' => 'tokens',
            ]],
        ])->assertOk();
        $this->assertNull(AiModelPrice::query()->where('model', 'grok-4.3')->first());

        $_ENV['STORY_COST_XAI_IMAGE_PER_IMAGE'] = '0.02';
        $_SERVER['STORY_COST_XAI_IMAGE_PER_IMAGE'] = '0.02';
        putenv('STORY_COST_XAI_IMAGE_PER_IMAGE=0.02');
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-usage/prices', [
            'prices' => [[
                'provider_slug' => 'xai',
                'model' => 'grok-imagine-image',
                'unit_type' => 'images',
                'usd_per_unit' => 0.11,
            ]],
        ])->assertStatus(422);
        putenv('STORY_COST_XAI_IMAGE_PER_IMAGE');
        unset($_ENV['STORY_COST_XAI_IMAGE_PER_IMAGE'], $_SERVER['STORY_COST_XAI_IMAGE_PER_IMAGE']);
    }

    public function test_new_migrations_go_down_and_back_up_on_sqlite(): void
    {
        foreach ([
            '2026_12_12_000004_create_app_settings_table.php',
            '2026_12_12_000003_create_ai_model_prices_table.php',
            '2026_12_12_000002_create_story_ai_usage_events_table.php',
            '2026_12_12_000001_create_ai_work_step_settings_table.php',
        ] as $file) {
            $migration = require database_path('migrations/'.$file);
            $migration->down();
        }
        $this->assertFalse(Schema::hasTable('ai_work_step_settings'));
        $this->assertFalse(Schema::hasTable('story_ai_usage_events'));
        $this->assertFalse(Schema::hasTable('ai_model_prices'));
        $this->assertFalse(Schema::hasTable('app_settings'));

        foreach ([
            '2026_12_12_000001_create_ai_work_step_settings_table.php',
            '2026_12_12_000002_create_story_ai_usage_events_table.php',
            '2026_12_12_000003_create_ai_model_prices_table.php',
            '2026_12_12_000004_create_app_settings_table.php',
        ] as $file) {
            $migration = require database_path('migrations/'.$file);
            $migration->up();
        }
        $this->assertTrue(Schema::hasTable('ai_work_step_settings'));
        $this->assertTrue(Route::has('api.v1.ai-work-steps.index'));
        $this->assertTrue(Route::has('api.v1.ai-usage.prices.update'));
    }

    public function test_a_step_with_no_row_shows_the_provider_already_in_use(): void
    {
        Http::fake();
        $admin = User::factory()->admin()->create();
        app(\App\Services\ProviderCredentialService::class)->setKey('xai', self::XAI, [], $admin);
        $provider = \App\Models\AiProvider::query()->where('slug', 'xai')->first();
        $provider->forceFill([
            'metadata' => ['last_test_result' => 'connected', 'last_tested_at' => now()->toIso8601String()],
        ])->save();
        $this->assertSame(0, AiWorkStepSetting::query()->count());

        $boxes = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/ai-work-steps')->assertOk()->json('data'));
        foreach (['text', 'character_image', 'style_image', 'video'] as $step) {
            $box = $boxes->firstWhere('step', $step);
            $this->assertSame('xai', $box['provider_slug'], $step);
            $this->assertSame('auto', $box['assignment'], $step);
            $this->assertSame('stored', $box['source'], $step);
            $this->assertSame('••••1234', $box['masked'], $step);
            $this->assertSame('connected', $box['status'], $step);
            $this->assertNotSame('', (string) $box['model'], $step);
        }
        $voice = $boxes->firstWhere('step', 'voice_en');
        $this->assertSame('elevenlabs', $voice['provider_slug']);
        $this->assertSame('auto', $voice['assignment']);
        $this->assertSame('none', $voice['status']);
        $this->assertSame(0, AiWorkStepSetting::query()->count());
    }

    public function test_guest_and_member_cannot_manage_work_steps(): void
    {
        $this->getJson('/api/v1/ai-work-steps')->assertUnauthorized();
        $member = User::factory()->create();
        $this->actingAs($member, 'sanctum')->putJson('/api/v1/ai-work-steps/text', [
            'api_key' => self::XAI,
        ])->assertForbidden();
    }

    /**
     * @return array{0: array<string, mixed>, 1: \App\Story\Models\StoryProductionPlan, 2: \App\Story\Models\StoryProductionUnit}
     */
    public function test_a_saved_xai_key_with_the_wrong_prefix_is_not_could_not_reach(): void
    {
        Http::fake([
            'https://api.x.ai/*' => Http::response(['error' => 'bad'], 400),
        ]);
        $admin = User::factory()->admin()->create();
        $bad = 'grok_saved_key_1234';
        app(\App\Services\ProviderCredentialService::class)->setKey('xai', $bad, [], $admin);
        $provider = \App\Models\AiProvider::query()->where('slug', 'xai')->first();
        $provider->forceFill([
            'metadata' => ['last_test_result' => 'unreachable', 'last_tested_at' => now()->toIso8601String()],
        ])->save();
        AiWorkStepSetting::query()->create([
            'step' => 'voice_en',
            'provider_slug' => 'xai',
            'experimental' => false,
        ]);

        $boxes = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/ai-work-steps')->assertOk()->json('data'));
        $english = $boxes->firstWhere('step', 'voice_en');
        $this->assertSame('unreachable', $english['status']);
        $this->assertSame('This does not look like an xAI key.', $english['format_message']);
        $this->assertSame('xAI API keys start with xai-', $english['key_hint']);
        $this->assertSame('grok-tts', $english['model']);
        $this->assertTrue($english['model_auto']);
        $this->assertFalse($english['model_required']);
        $this->assertStringNotContainsString($bad, json_encode($english));
        Http::assertNothingSent();

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/voice_hi', [
            'provider' => 'xai',
            'api_key' => $bad,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'This does not look like an xAI key.')
            ->assertJsonPath('context.hint', 'xAI API keys start with xai-');
        $this->assertSame(0, AiWorkStepSetting::query()->where('step', 'voice_hi')->count());
        Http::assertNothingSent();

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/ai-work-steps/voice_gu', [
            'provider' => 'xai',
            'experimental' => true,
        ])->assertOk()
            ->assertJsonPath('data.saved.status', 'invalid_key')
            ->assertJsonPath('data.saved.message', 'The key was rejected.')
            ->assertJsonPath('data.format_message', 'This does not look like an xAI key.')
            ->assertJsonPath('data.key_hint', 'xAI API keys start with xai-')
            ->assertJsonPath('data.model', 'grok-tts')
            ->assertJsonPath('data.experimental', true)
            ->assertJsonPath('data.status', 'invalid_key');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.x.ai/v1/models');
    }

    public function test_a_zero_cost_grok_plan_row_is_priced_from_the_actual_tokens(): void
    {
        config([
            'story_cost.xai_text.input_per_1m' => 1.25,
            'story_cost.xai_text.output_per_1m' => 2.50,
        ]);
        $admin = User::factory()->admin()->create();
        $project = \App\Models\Project::factory()->for($admin)->create();
        $expected = round(round((3652 / 1_000_000) * 1.25, 6) + round((1539 / 1_000_000) * 2.50, 6), 6);
        StoryAiUsageEvent::query()->create([
            'project_id' => $project->id,
            'step' => 'text',
            'action' => 'generate',
            'provider_slug' => 'xai',
            'model' => 'grok-4.3',
            'unit_type' => 'tokens',
            'input_units' => 3652,
            'output_units' => 1539,
            'units' => 5191,
            'status' => 'ok',
            'estimated_usd' => 0,
            'source_type' => 'story_plan',
            'source_id' => 'plan-zero',
            'occurred_at' => Carbon::now('Asia/Kolkata'),
        ]);

        $day = Carbon::now('Asia/Kolkata')->toDateString();
        $report = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/ai-usage?from='.$day.'&to='.$day.'&step=text')
            ->assertOk()
            ->json('data');
        $this->assertEqualsWithDelta($expected, $report['summary']['spent_usd'], 0.0000001);
        $call = $report['projects']['items'][0]['calls'][0];
        $this->assertSame('grok-4.3', $call['model']);
        $this->assertSame(3652, (int) $call['input_tokens']);
        $this->assertSame(1539, (int) $call['output_tokens']);
        $this->assertEqualsWithDelta($expected, $call['total_cost_usd'], 0.0000001);
        $this->assertSame('0.000000', StoryAiUsageEvent::query()->where('source_id', 'plan-zero')->value('estimated_usd'));

        app(StoryAiUsageRecorder::class)->record([
            'project_id' => $project->id,
            'step' => 'text',
            'provider_slug' => 'xai',
            'model' => 'grok-4.3',
            'unit_type' => 'tokens',
            'input_units' => 3652,
            'output_units' => 1539,
            'units' => 5191,
            'status' => 'ok',
            'estimated_usd' => 0,
            'source_type' => 'story_plan',
            'source_id' => 'plan-logged',
        ]);
        $this->assertEqualsWithDelta(
            $expected,
            (float) StoryAiUsageEvent::query()->where('source_id', 'plan-logged')->value('estimated_usd'),
            0.0000001,
        );
    }

    private function unitOf(int $seconds): array
    {
        $f = $this->productionFixture([$seconds]);
        $plan = app(StoryProductionPlanServiceInterface::class)->createForVersion(
            $f['project'],
            $f['plan']->uuid,
            $f['version']->uuid,
            $f['user'],
        )['plan'];
        $plan->load('scenes.units.planScene.scene');
        $unit = $plan->scenes->sortBy('sequence')->first()->units->sortBy('sequence')->first();

        return [$f, $plan, $unit];
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function estimateUrl(array $f): string
    {
        return '/api/v1/story/projects/'.$f['project']->uuid.'/cost/estimate';
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function unitUrl(array $f, mixed $plan, mixed $unit): string
    {
        return '/api/v1/story/projects/'.$f['project']->uuid.'/production-plans/'.$plan->uuid.'/units/'.$unit->uuid;
    }

    private function planJson(): string
    {
        $calc = (new StoryPlanDurationCalculator)->calculate(30);
        $scenes = [];
        foreach ($calc['segments'] as $segment) {
            $scenes[] = [
                'sequence' => $segment['sequence'],
                'start_second' => $segment['start_second'],
                'end_second' => $segment['end_second'],
                'duration_seconds' => $segment['duration_seconds'],
                'title' => 'Scene '.$segment['sequence'],
                'story' => 'Story beat '.$segment['sequence'],
                'characters' => ['Aarav'],
                'location' => 'Cave',
                'dialogue' => ['Aarav: Ready.'],
                'narration' => 'He steps in.',
                'visual_prompt' => 'Cave mouth',
                'motion_prompt' => 'Push in',
                'audio_direction' => 'Wind',
                'continuity' => [
                    'previous_scene' => '',
                    'next_scene' => '',
                    'character_state' => 'curious',
                    'environment_state' => 'dim',
                ],
            ];
        }

        return json_encode([
            'title' => 'Cave',
            'logline' => 'Aarav enters.',
            'master_story' => 'Aarav enters the cave.',
            'total_duration_seconds' => 30,
            'scene_duration_target_seconds' => 30,
            'remainder_strategy' => $calc['remainder_strategy'],
            'scenes' => $scenes,
        ], JSON_THROW_ON_ERROR);
    }
}
