<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Editable price rows. Defaults match config/story_cost.php on 2026-12-12.
 * A non-empty STORY_COST_* environment value still wins at read time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_model_prices', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_slug');
            $table->string('model');
            $table->string('unit_type');
            $table->decimal('input_usd_per_1m', 12, 6)->nullable();
            $table->decimal('output_usd_per_1m', 12, 6)->nullable();
            $table->decimal('usd_per_unit', 12, 6)->nullable();
            $table->string('source')->default('default');
            $table->timestamps();

            $table->unique(['provider_slug', 'model', 'unit_type'], 'ai_model_prices_unique');
        });

        $now = now();
        $rows = [
            ['runway', 'gen4.5', 'seconds', null, null, 0.12],
            ['runway', 'aleph2', 'seconds', null, null, 0.28],
            ['xai', 'grok-imagine-video-1.5-lite', 'seconds', null, null, 0.02],
            ['xai', 'grok-imagine-video-1.5', 'seconds', null, null, 0.08],
            ['elevenlabs', 'eleven_multilingual_v2', 'characters', null, null, 0.08],
            ['elevenlabs', 'eleven_v3', 'characters', null, null, 0.08],
            ['xai', 'tts', 'characters', null, null, 0.015],
            ['xai', 'grok-imagine-image', 'images', null, null, 0.02],
            ['xai', 'grok-imagine-image-2.0', 'images', null, null, 0.04],
            ['xai', 'grok-4.3', 'tokens', 1.25, 2.50, null],
        ];

        DB::table('ai_model_prices')->insertOrIgnore(array_map(
            static fn (array $row): array => [
                'provider_slug' => $row[0],
                'model' => $row[1],
                'unit_type' => $row[2],
                'input_usd_per_1m' => $row[3],
                'output_usd_per_1m' => $row[4],
                'usd_per_unit' => $row[5],
                'source' => 'default',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $rows,
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_model_prices');
    }
};
