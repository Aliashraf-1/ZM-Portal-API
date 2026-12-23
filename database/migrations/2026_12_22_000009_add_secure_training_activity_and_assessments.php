<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('training_resources', function (Blueprint $table): void {
            // Existing uploads stay on the public disk until an operator moves them. New uploads
            // are private and are served through a short-lived signed Laravel URL.
            $table->string('storage_disk', 16)->default('public')->after('file_path');
            $table->longText('transcript_text')->nullable()->after('duration_minutes');
        });

        // Preserve the current content while ensuring every PDF/video has an explicit minimum
        // learning duration. Admins can tune these values in the existing editor.
        DB::table('training_resources')
            ->whereIn('type', ['pdf', 'video'])
            ->whereNull('duration_minutes')
            ->update(['duration_minutes' => 1]);

        Schema::table('training_progress', function (Blueprint $table): void {
            $table->foreignId('resource_id')->nullable()->after('subsection_id')
                ->constrained('training_resources')->nullOnDelete();
        });

        Schema::table('quizzes', function (Blueprint $table): void {
            $table->json('published_snapshot')->nullable()->after('generated_at');
        });
        Schema::table('applications', function (Blueprint $table): void {
            $table->json('quiz_snapshot')->nullable()->after('test_answers');
        });

        Schema::table('training_tests', function (Blueprint $table): void {
            $table->boolean('is_published')->default(true)->after('pass_percentage');
            $table->unsignedSmallInteger('max_attempts')->nullable()->after('is_published');
            $table->boolean('show_answers_after_submit')->default(true)->after('max_attempts');
            $table->json('published_snapshot')->nullable()->after('show_answers_after_submit');
        });

        // Keep all tests that existed before this migration live, but freeze their current
        // content so later Admin edits can be staged without changing what learners see.
        foreach (DB::table('training_tests')->orderBy('id')->get() as $test) {
            $questions = DB::table('training_questions')
                ->where('training_test_id', $test->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(static function (object $question): array {
                    return [
                        'id' => (int) $question->id,
                        'question' => (string) $question->question,
                        'question_type' => (string) $question->question_type,
                        'options' => $question->options ? (json_decode((string) $question->options, true) ?: null) : null,
                        'correct_answer' => (string) $question->correct_answer,
                        'points' => (int) $question->points,
                        'sort_order' => (int) $question->sort_order,
                    ];
                })
                ->values()
                ->all();

            $snapshot = [
                'title' => (string) $test->title,
                'description' => $test->description,
                'pass_percentage' => (int) $test->pass_percentage,
                'max_attempts' => null,
                'show_answers_after_submit' => true,
                'questions' => $questions,
            ];

            DB::table('training_tests')->where('id', $test->id)->update([
                'published_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
        }

        // Preserve currently active application quizzes as-is, while allowing new AI questions
        // and edits to remain drafts until an Admin explicitly publishes them.
        foreach (DB::table('quizzes')->where('is_active', true)->orderBy('id')->get() as $quiz) {
            $questions = DB::table('quiz_questions')
                ->where('quiz_id', $quiz->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(static fn (object $question): array => [
                    'id' => (int) $question->id,
                    'question_text' => (string) $question->question_text,
                    'options' => json_decode((string) $question->options, true) ?: [],
                    'correct_option_index' => (int) $question->correct_option_index,
                    'explanation' => $question->explanation,
                    'sort_order' => (int) $question->sort_order,
                ])
                ->values()
                ->all();
            $snapshot = [
                'title' => (string) $quiz->title,
                'passing_percentage' => (int) $quiz->passing_percentage,
                'questions' => $questions,
            ];
            DB::table('quizzes')->where('id', $quiz->id)->update([
                'published_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
        }

        // Freeze the currently published quiz for pending applications already in flight.
        DB::table('applications')
            ->where('test_option', 'take')
            ->where('test_status', 'pending')
            ->whereNull('quiz_snapshot')
            ->orderBy('id')
            ->chunkById(100, function ($applications): void {
                foreach ($applications as $application) {
                    $published = DB::table('quizzes')
                        ->where('course_id', $application->course_id)
                        ->where('is_active', true)
                        ->value('published_snapshot');
                    $snapshot = $published ? json_decode((string) $published, true) : null;
                    if (is_array($snapshot) && !empty($snapshot['questions'])) {
                        DB::table('applications')->where('id', $application->id)->update([
                            'quiz_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        ]);
                    }
                }
            });

        Schema::create('training_test_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Keep results if an Admin later removes a test or course.
            $table->foreignId('training_test_id')->nullable()->constrained('training_tests')->nullOnDelete();
            $table->foreignId('course_id')->nullable()->constrained('training_courses')->nullOnDelete();
            $table->string('test_title');
            $table->unsignedSmallInteger('attempt_number');
            $table->string('status', 16)->default('in_progress');
            $table->unsignedTinyInteger('score')->nullable();
            $table->unsignedSmallInteger('points_earned')->nullable();
            $table->unsignedSmallInteger('points_total')->nullable();
            $table->boolean('passed')->nullable();
            $table->json('question_snapshot');
            $table->json('answers')->nullable();
            $table->json('result_snapshot')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'training_test_id', 'attempt_number'], 'training_test_attempt_user_test_no_unique');
            $table->index(['user_id', 'course_id', 'created_at'], 'training_test_attempt_user_course_created_idx');
            $table->index(['training_test_id', 'status', 'created_at'], 'training_test_attempt_test_status_created_idx');
        });

        Schema::create('training_activity_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->nullable()->constrained('training_courses')->nullOnDelete();
            $table->foreignId('resource_id')->nullable()->constrained('training_resources')->nullOnDelete();
            $table->foreignId('subsection_id')->nullable()->constrained('training_subsections')->nullOnDelete();
            $table->string('event_type', 32)->default('heartbeat');
            $table->unsignedSmallInteger('seconds_credited')->default(0);
            $table->unsignedSmallInteger('client_seconds')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at'], 'training_activity_user_created_idx');
            $table->index(['course_id', 'created_at'], 'training_activity_course_created_idx');
            $table->index(['resource_id', 'created_at'], 'training_activity_resource_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_activity_events');
        Schema::dropIfExists('training_test_attempts');

        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('quiz_snapshot');
        });
        Schema::table('quizzes', function (Blueprint $table): void {
            $table->dropColumn('published_snapshot');
        });
        Schema::table('training_tests', function (Blueprint $table): void {
            $table->dropColumn(['is_published', 'max_attempts', 'show_answers_after_submit', 'published_snapshot']);
        });
        Schema::table('training_progress', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('resource_id');
        });
        Schema::table('training_resources', function (Blueprint $table): void {
            $table->dropColumn(['storage_disk', 'transcript_text']);
        });
    }
};
