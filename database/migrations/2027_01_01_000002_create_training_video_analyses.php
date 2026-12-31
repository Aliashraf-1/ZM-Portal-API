<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('training_video_analyses')) return;
        Schema::create('training_video_analyses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('resource_id')->constrained('training_resources')->cascadeOnDelete();
            $table->string('fingerprint',64);
            $table->string('status',24)->default('ready');
            $table->string('stage',24)->default('inspect');
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->unsignedInteger('offset_seconds')->default(0);
            $table->unsignedInteger('calls')->default(0);
            $table->string('language',100)->nullable();
            $table->string('method',32)->nullable();
            $table->longText('transcript')->nullable();
            $table->longText('visual_notes')->nullable();
            $table->json('analysis')->nullable();
            $table->string('lease',36)->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->string('message',500)->nullable();
            $table->timestamps();
            $table->unique(['resource_id','fingerprint']);
        });
    }
    public function down(): void
    {
        throw new RuntimeException('Video analysis history must survive code rollback.');
    }
};
