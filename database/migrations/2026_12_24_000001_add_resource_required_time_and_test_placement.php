<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 1) Every training resource (video, pdf, image) gets an admin-set required learning
        //    time. A learner must spend at least this many minutes on a resource before the
        //    next resource in the sequence unlocks. This is the per-data "required time" that
        //    the Admin configures in the module editor.
        // Guarded so a re-run after a partial failure does not hit "duplicate column".
        if (! Schema::hasColumn('training_resources', 'required_minutes')) {
            Schema::table('training_resources', function (Blueprint $table): void {
                $table->unsignedSmallInteger('required_minutes')->nullable()->after('duration_minutes')
                    ->comment('Admin-set minimum learning time required before the next resource unlocks');
            });
        }

        // Backfill existing video/pdf resources so the new rule has a sensible default.
        DB::table('training_resources')
            ->whereIn('type', ['video', 'pdf', 'image'])
            ->whereNull('required_minutes')
            ->update(['required_minutes' => 1]);

        // 2) Tests become fully placeable. A course can now have MULTIPLE tests:
        //    - placement_type = 'module'  : shown at the end of this module (default).
        //    - placement_type = 'final'    : shown after all modules are complete.
        //    - placement_type = 'resource' : shown inline after a specific video/pdf (resource_id).
        //    The previous unique(course_id) constraint prevented more than one test per module,
        //    so it is dropped and replaced with a composite index.
        // MySQL needs an index on course_id to back the foreign key before the unique
        // index can be dropped (error 1553). Add a plain index first.
        Schema::table('training_tests', function (Blueprint $table): void {
            $table->index('course_id', 'training_tests_course_id_idx');
        });

        Schema::table('training_tests', function (Blueprint $table): void {
            $table->dropUnique('training_tests_course_id_unique');
            $table->string('placement_type', 16)->default('module')->after('course_id')
                ->comment('module | final | resource');
            $table->foreignId('resource_id')->nullable()->after('placement_type')
                ->constrained('training_resources')->nullOnDelete();
            $table->unsignedInteger('sort_order')->default(0)->after('resource_id');
            $table->index(['course_id', 'placement_type'], 'training_tests_course_placement_idx');
            $table->index(['placement_type', 'resource_id'], 'training_tests_placement_resource_idx');
        });

        // Existing tests were module-level; mark them explicitly so behaviour is unchanged.
        DB::table('training_tests')->whereNull('placement_type')->update(['placement_type' => 'module']);
    }

    public function down(): void
    {
        Schema::table('training_tests', function (Blueprint $table): void {
            $table->dropIndex('training_tests_course_placement_idx');
            $table->dropIndex('training_tests_placement_resource_idx');
            $table->dropForeignId('resource_id');
            $table->dropColumn(['placement_type', 'sort_order']);
            $table->unique('course_id');
        });

        Schema::table('training_resources', function (Blueprint $table): void {
            $table->dropColumn('required_minutes');
        });
    }
};
