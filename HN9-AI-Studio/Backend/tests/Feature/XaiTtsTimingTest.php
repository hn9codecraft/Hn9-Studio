<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AiWorkStepSetting;
use App\Models\Project;
use App\Models\StoryAiUsageEvent;
use App\Models\User;
use App\Story\Models\StoryReel;
use App\Story\Models\StoryScene;
use App\Story\Models\StoryWorkspace;
use App\Support\WorkStepResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ConfiguresElevenLabsSound;
use Tests\Support\ConfiguresXai;
use Tests\TestCase;

final class XaiTtsTimingTest extends TestCase
{
    use ConfiguresElevenLabsSound;
    use ConfiguresXai;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('voice');
        Http::preventStrayRequests();
    }

    public function test_english_and_hindi_store_character_timings(): void
    {
        $this->enableXai([
            'story_voice.providers.en' => 'xai',
            'story_voice.providers.hi' => 'xai',
        ]);
        Http::fake([
            'https://api.x.ai/v1/tts' => Http::response([
                'audio' => base64_encode('audio-bytes'),
                'content_type' => 'audio/mpeg',
                'duration' => 1.2,
                'audio_timestamps' => [
                    'graph_chars' => ['H', 'i'],
                    'graph_times' => [[0.0, 0.1], [0.1, 0.2]],
                ],
            ]),
        ]);
        [$user, $project, $scene] = $this->scene();

        $this->actingAs($user, 'sanctum')
            ->postJson($this->url($project, $scene), $this->body('en'))
            ->assertCreated();
        $this->actingAs($user, 'sanctum')
            ->postJson($this->url($project, $scene), $this->body('hi', 'voice-key-hi'))
            ->assertCreated();

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.x.ai/v1/tts'
            && ($request->data()['language'] ?? null) === 'en'
            && ($request->data()['voice_id'] ?? null) === 'eve'
            && ($request->data()['with_timestamps'] ?? null) === true);
        $spoken = 'A calm narrator introduces the scene.';
        $voice = StoryAiUsageEvent::query()->where('step', 'voice_en')->first();
        $this->assertNotNull($voice);
        $this->assertSame('xai', $voice->provider_slug);
        $this->assertGreaterThan(0, (float) $voice->estimated_usd);
        $this->assertEqualsWithDelta(round((mb_strlen($spoken) / 1000) * 0.015, 4), (float) $voice->estimated_usd, 0.0001);
        Http::assertSent(fn ($request): bool => ($request->data()['language'] ?? null) === 'hi');

        $alignment = null;
        foreach (Storage::disk('voice')->allFiles() as $path) {
            if (str_starts_with($path, 'alignments/')) {
                $alignment = json_decode((string) Storage::disk('voice')->get($path), true);
                break;
            }
        }
        $this->assertIsArray($alignment);
        $this->assertSame(['H', 'i'], $alignment['characters']);
        $this->assertEquals([0.0, 0.1], $alignment['character_start_times_seconds']);
        $this->assertEquals([0.1, 0.2], $alignment['character_end_times_seconds']);
    }

    public function test_gujarati_stays_on_elevenlabs_when_the_flag_is_off(): void
    {
        $this->enableElevenLabsSound();
        $this->enableXai([
            'story_voice.providers.gu' => 'xai',
            'story_voice.xai_gujarati_experimental' => false,
            'ai.providers.xai.gujarati_experimental' => false,
        ]);
        Http::fake([
            'https://api.elevenlabs.io/*' => Http::response('voice-bytes', 200, ['Content-Type' => 'audio/mpeg']),
            'https://api.x.ai/*' => Http::response(['audio' => base64_encode('nope')], 200),
        ]);
        [$user, $project, $scene] = $this->scene();

        $this->actingAs($user, 'sanctum')
            ->postJson($this->url($project, $scene), $this->body('gu'))
            ->assertCreated();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.elevenlabs.io'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'api.x.ai'));
    }

    public function test_a_voice_box_set_to_xai_sends_the_story_to_xai(): void
    {
        $this->enableElevenLabsSound();
        $this->enableXai([
            'story_voice.providers.en' => 'elevenlabs',
            'story_voice.providers.hi' => 'elevenlabs',
            'story_voice.providers.gu' => 'elevenlabs',
            'story_voice.xai_gujarati_experimental' => false,
            'ai.providers.xai.gujarati_experimental' => false,
        ]);
        foreach (['voice_en', 'voice_hi'] as $step) {
            AiWorkStepSetting::query()->create([
                'step' => $step,
                'provider_slug' => 'xai',
                'experimental' => false,
            ]);
        }
        AiWorkStepSetting::query()->create([
            'step' => 'voice_gu',
            'provider_slug' => 'xai',
            'experimental' => true,
        ]);
        app(WorkStepResolver::class)->forget();
        Http::fake([
            'https://api.x.ai/v1/tts' => Http::response([
                'audio' => base64_encode('audio-bytes'),
                'content_type' => 'audio/mpeg',
            ]),
            'https://api.elevenlabs.io/*' => Http::response('voice-bytes', 200, ['Content-Type' => 'audio/mpeg']),
        ]);
        [$user, $project, $scene] = $this->scene();

        $this->actingAs($user, 'sanctum')
            ->postJson($this->url($project, $scene), $this->body('en'))
            ->assertCreated();
        $this->actingAs($user, 'sanctum')
            ->postJson($this->url($project, $scene), $this->body('hi', 'voice-key-hi'))
            ->assertCreated();
        $this->actingAs($user, 'sanctum')
            ->postJson($this->url($project, $scene), $this->body('gu', 'voice-key-gu'))
            ->assertCreated();

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.x.ai/v1/tts'
            && ($request->data()['language'] ?? null) === 'en');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.x.ai/v1/tts'
            && ($request->data()['language'] ?? null) === 'hi');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.x.ai/v1/tts'
            && ($request->data()['language'] ?? null) === 'gu');
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'elevenlabs'));
    }

    /**
     * @return array{0: User, 1: Project, 2: StoryScene}
     */
    private function scene(): array
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $workspace = StoryWorkspace::factory()->create(['project_id' => $project->id]);
        $reel = StoryReel::factory()->create(['story_workspace_id' => $workspace->id]);
        $scene = StoryScene::factory()->create([
            'story_reel_id' => $reel->id,
            'sequence' => 1,
            'duration_seconds' => 8,
        ]);

        return [$user, $project, $scene];
    }

    private function url(Project $project, StoryScene $scene): string
    {
        return '/api/v1/story/projects/'.$project->uuid.'/reels/'.$scene->reel->uuid.'/scenes/'.$scene->uuid.'/audio';
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $language, string $key = 'voice-key'): array
    {
        return [
            'prompt' => 'A calm narrator introduces the scene.',
            'role' => 'narration',
            'idempotency_key' => $key,
            'language' => $language,
        ];
    }
}
