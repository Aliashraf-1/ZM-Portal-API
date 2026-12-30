<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PortalHealthCheck
{
    public const RELEASE = '2026-12-30-ai-assessment-engine';

    /** Read-only readiness checks. No migrations, seeding, repairs, or remote AI calls. */
    public function inspect(): array
    {
        $checks = [
            'php' => PHP_VERSION_ID >= 80200,
            'application_key' => (bool) config('app.key'),
            'pdf_parser' => class_exists(\Smalot\PdfParser\Parser::class),
            'database' => false,
            'schema' => false,
            'storage' => is_dir(storage_path('app/public')) && is_writable(storage_path('app/public')),
        ];
        $missing = [];
        try {
            DB::select('SELECT 1');
            $checks['database'] = true;
            $required = [
                'users' => ['selected_role_id'],
                'personal_access_tokens' => ['tokenable_id'],
                'training_courses' => ['is_active'],
                'training_subsections' => ['course_id'],
                'training_resources' => ['required_minutes', 'file_path'],
                'training_progress' => ['scope_key', 'resource_id', 'test_passed'],
                'training_tests' => ['placement_type', 'resource_id', 'is_published', 'max_attempts', 'show_answers_after_submit', 'answer_lock_mode'],
                'training_questions' => ['question_type', 'correct_answer'],
                'training_test_attempts' => ['attempt_number', 'answers', 'question_snapshot', 'result_snapshot'],
                'training_activity_events' => ['seconds_credited'],
                'training_video_progress' => ['user_id', 'resource_id', 'watched_ranges', 'position_ms'],
                'training_roles' => ['slug'],
                'training_role_sections' => ['role_id', 'subsection_id'],
                'training_role_user' => ['role_id', 'user_id'],
            ];
            foreach ($required as $table => $columns) {
                if (!Schema::hasTable($table)) {
                    $missing[] = $table;
                    continue;
                }
                $existing = Schema::getColumnListing($table);
                foreach ($columns as $column) {
                    if (!in_array($column, $existing, true)) $missing[] = $table.'.'.$column;
                }
            }
            $checks['schema'] = $missing === [];
        } catch (\Throwable) {
            // Connection exceptions can include credentials/SQL; never return them.
        }

        $aiStorageReady = false;
        try { $aiStorageReady = Schema::hasTable(AiAssessmentSchema::TABLE) && Schema::hasColumns(AiAssessmentSchema::TABLE, ['id','user_id','course_id','test_id','status','settings','sources','plan','state','created_at','updated_at']); } catch (\Throwable) { /* Read-only optional capability check. */ }
        return [
            'ready' => !in_array(false, $checks, true),
            'release' => self::RELEASE,
            'checks' => $checks,
            'missing_schema' => $missing,
            'ai_configured' => (bool) config('services.openai.key'),
            'ai_storage_ready' => $aiStorageReady,
        ];
    }
}
