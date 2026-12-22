<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // This portal already has live course/progress/resource tables. Extend them in place:
        // training_courses = training_modules, training_subsections = training_sections,
        // training_resources = training_resources, and training_progress = training_progress.
        Schema::table('training_subsections', function (Blueprint $table): void {
            $table->string('section_type', 24)->default('paragraph')->after('content');
            $table->string('callout_tone', 16)->default('blue')->after('section_type');
        });

        Schema::table('training_resources', function (Blueprint $table): void {
            $table->string('source', 16)->default('url')->after('type');
            $table->unsignedSmallInteger('duration_minutes')->nullable()->after('mime_type');
        });
        DB::table('training_resources')->whereNotNull('file_path')->update(['source' => 'upload']);

        Schema::table('training_progress', function (Blueprint $table): void {
            $table->boolean('test_passed')->default(false)->after('completed_at');
            $table->unsignedTinyInteger('test_score')->nullable()->after('test_passed');
        });

        Schema::create('training_tests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained('training_courses')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('pass_percentage')->default(70);
            $table->timestamps();
        });

        Schema::create('training_questions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('training_test_id')->constrained('training_tests')->cascadeOnDelete();
            $table->text('question');
            $table->string('question_type', 32)->default('multiple_choice');
            $table->json('options')->nullable();
            $table->longText('correct_answer');
            $table->unsignedSmallInteger('points')->default(1);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['training_test_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_questions');
        Schema::dropIfExists('training_tests');

        Schema::table('training_progress', function (Blueprint $table): void {
            $table->dropColumn(['test_passed', 'test_score']);
        });
        Schema::table('training_resources', function (Blueprint $table): void {
            $table->dropColumn(['source', 'duration_minutes']);
        });
        Schema::table('training_subsections', function (Blueprint $table): void {
            $table->dropColumn(['section_type', 'callout_tone']);
        });
    }
};
