<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Project;
use App\Models\StoryAiUsageEvent;
use App\Models\User;
use App\Story\Contracts\StoryWorkspaceServiceInterface;
use App\Story\Models\StoryBible;
use App\Story\Models\StoryCharacter;
use App\Story\Models\StoryCharacterReference;
use App\Story\Models\StoryStyleBible;
use App\Story\Models\StoryStyleReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ConfiguresXai;
use Tests\TestCase;

final class XaiImageGenerationTest extends TestCase
{
    use ConfiguresXai;
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const STYLE = '2D cartoon caricature, bold black outlines, bright flat colors, political satire, funny';

    public function test_a_character_picture_maps_fields_and_downloads_the_temporary_url(): void
    {
        Storage::fake('images');
        $png = base64_decode(self::PNG, true);
        $this->assertIsString($png);
        $this->enableXai(['ai.story_image_provider' => 'xai']);
        Http::fake([
            'https://api.x.ai/v1/images/generations' => Http::response([
                'data' => [['url' => 'https://cdn.x.ai.test/character.png']],
            ]),
            'https://cdn.x.ai.test/character.png' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $character = StoryCharacter::factory()->create([
            'story_workspace_id' => app(StoryWorkspaceServiceInterface::class)->workspaceForProject($project)->id,
            'name' => 'Aarav',
            'appearance' => 'round face',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/story/projects/{$project->uuid}/characters/{$character->uuid}/references/generate", [
                'size' => '1792x1024',
                'quality' => 'hd',
            ])
            ->assertCreated()
            ->assertJsonPath('data.provider', 'xai');

        $reference = StoryCharacterReference::query()->where('uuid', $response->json('data.id'))->firstOrFail();
        Storage::disk('images')->assertExists($reference->path);
        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), '/images/generations')) {
                return false;
            }
            $body = $request->data();

            return ($body['model'] ?? null) === 'grok-imagine-image'
                && ($body['aspect_ratio'] ?? null) === '16:9'
                && ($body['response_format'] ?? null) === 'url'
                && ! array_key_exists('size', $body)
                && ! array_key_exists('style', $body)
                && ! array_key_exists('quality', $body);
        });
        Http::assertSent(fn ($request): bool => $request->url() === 'https://cdn.x.ai.test/character.png');
        $usage = StoryAiUsageEvent::query()->where('step', 'character_image')->first();
        $this->assertNotNull($usage);
        $this->assertSame('xai', $usage->provider_slug);
        $this->assertSame('grok-imagine-image', $usage->model);
        $this->assertEqualsWithDelta(0.02, (float) $usage->estimated_usd, 0.000001);
    }

    public function test_a_character_and_style_picture_prompt_leads_with_the_project_style(): void
    {
        Storage::fake('images');
        $png = base64_decode(self::PNG, true);
        $this->assertIsString($png);
        $this->enableXai(['ai.story_image_provider' => 'xai']);
        Http::fake([
            'https://api.x.ai/v1/images/generations' => Http::response([
                'data' => [['url' => 'https://cdn.x.ai.test/picture.png']],
            ]),
            'https://cdn.x.ai.test/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $workspace = app(StoryWorkspaceServiceInterface::class)->workspaceForProject($project);
        StoryBible::factory()->create([
            'story_workspace_id' => $workspace->id,
            'video_style' => self::STYLE,
        ]);
        StoryStyleBible::factory()->create([
            'story_workspace_id' => $workspace->id,
            'visual_style' => self::STYLE,
            'mood' => 'Punchy',
            'lighting' => 'Bright and direct',
            'color_direction' => 'Bold and saturated',
        ]);
        $character = StoryCharacter::factory()->create([
            'story_workspace_id' => $workspace->id,
            'name' => 'Neta Ji',
            'short_description' => 'A loud local politician',
            'appearance' => 'bald head',
            'clothing' => 'white kurta',
            'personality' => 'boastful and comic',
            'special_details' => 'always holds a microphone',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/story/projects/{$project->uuid}/characters/{$character->uuid}/references/generate")
            ->assertCreated();

        $characterPrompt = '';
        Http::assertSent(function ($request) use (&$characterPrompt): bool {
            if (! str_contains($request->url(), '/images/generations')) {
                return false;
            }
            $characterPrompt = (string) ($request->data()['prompt'] ?? '');

            return str_contains($characterPrompt, 'Neta Ji');
        });
        $this->assertCharacterPrompt($characterPrompt);
        $stored = StoryCharacterReference::query()->where('story_character_id', $character->id)->value('prompt');
        $this->assertSame($characterPrompt, $stored);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/story/projects/{$project->uuid}/style/references/generate")
            ->assertCreated();

        $stylePrompt = (string) StoryStyleReference::query()->latest('id')->value('prompt');
        $this->assertStringContainsString('Visual style: '.self::STYLE, $stylePrompt);
        $this->assertStringContainsString('Mood: Punchy', $stylePrompt);
        $this->assertStringContainsString('Lighting: Bright and direct', $stylePrompt);
        $this->assertStringContainsString('Colours: Bold and saturated', $stylePrompt);
        $this->assertLessThan(strpos($stylePrompt, 'Mood: Punchy'), strpos($stylePrompt, 'Visual style:'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/images/generations')
            && str_contains((string) ($request->data()['prompt'] ?? ''), 'Mood: Punchy'));
    }

    private function assertCharacterPrompt(string $prompt): void
    {
        $this->assertStringContainsString('Visual style: '.self::STYLE, $prompt);
        $this->assertStringContainsString('Mood: Punchy', $prompt);
        $this->assertStringContainsString('Lighting: Bright and direct', $prompt);
        $this->assertStringContainsString('Colours: Bold and saturated', $prompt);
        $this->assertStringContainsString('Character name: Neta Ji', $prompt);
        $this->assertStringContainsString('Who they are: A loud local politician', $prompt);
        $this->assertStringContainsString('What they look like: bald head', $prompt);
        $this->assertStringContainsString('Clothing: white kurta', $prompt);
        $this->assertStringContainsString('Personality: boastful and comic', $prompt);
        $this->assertStringContainsString('Anything that must always appear: always holds a microphone', $prompt);
        $this->assertStringNotContainsString('neutral studio', $prompt);
        $this->assertLessThan(
            strpos($prompt, 'What they look like: bald head'),
            strpos($prompt, 'Visual style:'),
        );
    }
}
