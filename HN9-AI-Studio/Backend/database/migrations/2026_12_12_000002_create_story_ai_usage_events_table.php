<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per provider call from M22 onward. Older video spend is still read
 * from story_usage_ledger_entries. Text, image, and voice history starts here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('story_ai_usage_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->foreignId('story_workspace_id')->nullable()->constrained('story_workspaces')->nullOnDelete();
            $table->string('step');
            $table->string('provider_slug');
            $table->string('model')->nullable();
            $table->string('unit_type');
            $table->decimal('input_units', 16, 4)->default(0);
            $table->decimal('output_units', 16, 4)->default(0);
            $table->decimal('units', 16, 4)->default(0);
            $table->string('status');
            $table->decimal('estimated_usd', 12, 6)->nullable();
            $table->decimal('reported_usd', 12, 6)->nullable();
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['occurred_at', 'step', 'provider_slug'], 'story_ai_usage_events_occurred_idx');
            $table->index('project_id', 'story_ai_usage_events_project_idx');
            $table->unique(['source_type', 'source_id'], 'story_ai_usage_events_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('story_ai_usage_events');
    }
};
