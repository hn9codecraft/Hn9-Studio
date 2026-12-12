<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra figures for the Usage call table. All nullable so older rows stay valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('story_ai_usage_events', function (Blueprint $table): void {
            $table->string('action')->nullable();
            $table->decimal('cached_units', 16, 4)->nullable();
            $table->decimal('reasoning_units', 16, 4)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('story_ai_usage_events', function (Blueprint $table): void {
            $table->dropColumn(['action', 'cached_units', 'reasoning_units', 'duration_ms']);
        });
    }
};
