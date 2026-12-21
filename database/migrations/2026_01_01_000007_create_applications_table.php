<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('training_courses')->restrictOnDelete();
            $table->string('name');
            $table->string('email')->index();
            $table->string('phone', 40);
            $table->text('message')->nullable();
            $table->string('test_option', 16)->default('take'); // take or skip
            $table->string('test_status', 16)->default('pending'); // pending, completed, skipped
            $table->unsignedTinyInteger('test_score')->nullable();
            $table->unsignedSmallInteger('test_total')->nullable();
            $table->json('test_answers')->nullable();
            $table->unsignedBigInteger('total_training_seconds')->default(0);
            $table->timestamp('submitted_at')->nullable()->index();
            $table->timestamp('test_completed_at')->nullable();
            $table->timestamps();
            $table->index(['course_id', 'test_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applications');
    }
};
