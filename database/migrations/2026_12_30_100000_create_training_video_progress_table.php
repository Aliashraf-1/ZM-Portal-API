<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // No backfill: earlier video time has no recorded media intervals.
        Schema::create('training_video_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resource_id')->constrained('training_resources')->cascadeOnDelete();
            $table->json('watched_ranges');
            $table->unsignedInteger('position_ms')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'resource_id']);
        });
    }

    public function down(): void
    {
        // Code-only rollback preserves newly earned interval data. A destructive
        // schema rollback must be a separate operator-approved recovery decision.
        throw new \RuntimeException('Do not drop saved video progress during a code rollback.');
    }
};
