<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roles for scoped training access (#3/#4).
 *
 * - training_roles         : named roles an admin creates (e.g. "Sales Officer", "Calling Agent").
 * - training_role_sections : which sections (subsections) each role can access. A section with NO
 *                            role assignment is visible to every role (keeps existing content working).
 * - training_role_user     : roles assigned to a learner. A learner may be granted several roles
 *                            and picks one after login.
 * - users.selected_role_id : the role the learner picked after login; access is filtered by it.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('training_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0)->index();
            $table->timestamps();
        });

        Schema::create('training_role_sections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')->constrained('training_roles')->cascadeOnDelete();
            $table->foreignId('subsection_id')->constrained('training_subsections')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['role_id', 'subsection_id']);
            $table->index(['subsection_id', 'role_id']);
        });

        Schema::create('training_role_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')->constrained('training_roles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['role_id', 'user_id']);
            $table->index(['user_id', 'role_id']);
        });

        if (! Schema::hasColumn('users', 'selected_role_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->foreignId('selected_role_id')->nullable()->after('role')
                    ->constrained('training_roles')->nullOnDelete();
            });
        }

        // Backfill: existing learners keep their current full access by default.
        \Illuminate\Support\Facades\DB::table('users')
            ->whereNull('selected_role_id')
            ->update(['selected_role_id' => null]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'selected_role_id')) {
                $table->dropConstrainedForeignId('selected_role_id');
            }
        });

        Schema::dropIfExists('training_role_user');
        Schema::dropIfExists('training_role_sections');
        Schema::dropIfExists('training_roles');
    }
};
