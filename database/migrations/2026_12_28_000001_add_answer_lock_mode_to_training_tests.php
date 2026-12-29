<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Answer-selection behaviour for tests (#5).
 *
 * Adds answer_lock_mode to training_tests so an admin can choose whether a
 * learner's selected answer becomes permanently locked (one-time selection) or
 * can be changed until submission (changeable selection). Purely additive —
 * existing tests default to 'changeable' so current behaviour is preserved.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('training_tests', 'answer_lock_mode')) {
            Schema::table('training_tests', function (Blueprint $table): void {
                $table->string('answer_lock_mode', 16)->default('changeable')->after('show_answers_after_submit');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('training_tests', 'answer_lock_mode')) {
            Schema::table('training_tests', function (Blueprint $table): void {
                $table->dropColumn('answer_lock_mode');
            });
        }
    }
};
