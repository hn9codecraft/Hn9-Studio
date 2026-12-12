<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which platform a kind of work should use. The API key stays in provider_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_work_step_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('step')->unique();
            $table->string('provider_slug');
            $table->string('model')->nullable();
            $table->string('voice_id')->nullable();
            $table->boolean('experimental')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_work_step_settings');
    }
};
