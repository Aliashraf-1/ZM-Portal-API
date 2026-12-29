<?php

namespace Tests\Feature;

use App\Models\TrainingCourse;
use App\Models\TrainingRole;
use App\Models\TrainingSubsection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoleRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        $user = User::create([
            'name' => 'Test administrator',
            'email' => 'admin@example.test',
            'password' => 'local-test-password',
            'role' => 'admin',
        ]);
        Sanctum::actingAs($user);
        return $user;
    }

    private function section(): TrainingSubsection
    {
        $course = TrainingCourse::create(['slug' => 'role-test', 'title' => 'Role test']);
        return TrainingSubsection::create(['course_id' => $course->id, 'slug' => 'introduction', 'title' => 'Introduction']);
    }

    public function test_admin_can_create_and_rename_roles_with_unique_slugs_and_empty_sections(): void
    {
        $this->administrator();
        $first = $this->postJson('/api/admin/roles', ['name' => '  Sales Officer  ', 'description' => 'Sales training'])
            ->assertCreated()
            ->assertJsonPath('role.name', 'Sales Officer')
            ->assertJsonPath('role.slug', 'sales-officer')
            ->assertJsonPath('role.sections', []);
        $second = $this->postJson('/api/admin/roles', ['name' => 'Sales Officer'])
            ->assertCreated()
            ->assertJsonPath('role.slug', 'sales-officer-2');
        $this->assertNotSame($first->json('role.id'), $second->json('role.id'));
        $this->putJson('/api/admin/roles/'.$second->json('role.id'), ['name' => 'Calling Agent'])
            ->assertOk()
            ->assertJsonPath('role.name', 'Calling Agent')
            ->assertJsonPath('role.slug', 'calling-agent');
        $this->assertDatabaseCount('training_roles', 2);
    }

    public function test_blank_role_name_is_rejected_without_creating_a_record(): void
    {
        $this->administrator();
        $this->postJson('/api/admin/roles', ['name' => '  '])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('training_roles', 0);
    }

    public function test_explicit_empty_section_ids_clear_all_assignments(): void
    {
        $this->administrator();
        $section = $this->section();
        $role = TrainingRole::create(['name' => 'Sales Officer', 'slug' => 'sales-officer']);
        $role->sections()->attach($section);

        $this->postJson("/api/admin/roles/{$role->id}/sections", ['section_ids' => []])
            ->assertOk()
            ->assertJsonPath('role.sections', []);
        $this->assertDatabaseMissing('training_role_sections', ['role_id' => $role->id]);
    }

    public function test_missing_or_invalid_section_ids_do_not_silently_remove_assignments(): void
    {
        $this->administrator();
        $section = $this->section();
        $role = TrainingRole::create(['name' => 'Sales Officer', 'slug' => 'sales-officer']);
        $role->sections()->attach($section);

        $this->postJson("/api/admin/roles/{$role->id}/sections", [])->assertUnprocessable()->assertJsonValidationErrors('section_ids');
        $this->postJson("/api/admin/roles/{$role->id}/sections", ['section_ids' => [999999]])
            ->assertUnprocessable()->assertJsonValidationErrors('section_ids.0');
        $this->assertDatabaseHas('training_role_sections', ['role_id' => $role->id, 'subsection_id' => $section->id]);
    }

    public function test_role_assignments_require_explicit_input_and_can_be_cleared(): void
    {
        $this->administrator();
        $role = TrainingRole::create(['name' => 'Sales Officer', 'slug' => 'sales-officer']);
        $learner = User::create([
            'name' => 'Learner', 'email' => 'learner@example.test', 'password' => 'local-test-password',
            'role' => 'user', 'selected_role_id' => $role->id,
        ]);
        $learner->roles()->attach($role);

        $this->postJson("/api/admin/users/{$learner->id}/roles", [])->assertUnprocessable();
        $this->assertDatabaseHas('training_role_user', ['user_id' => $learner->id, 'role_id' => $role->id]);
        // IDs sent as strings must retain a valid selected role.
        $this->postJson("/api/admin/users/{$learner->id}/roles", ['role_ids' => [(string) $role->id]])
            ->assertOk();
        $this->assertEquals($role->id, $learner->fresh()->selected_role_id);
        $this->postJson("/api/admin/users/{$learner->id}/roles", ['role_ids' => []])
            ->assertOk()
            ->assertJsonPath('user.selectedRoleId', null)
            ->assertJsonPath('user.roles', []);
        $this->assertDatabaseMissing('training_role_user', ['user_id' => $learner->id]);
    }

    public function test_incomplete_role_migration_returns_a_specific_error_without_partial_creation(): void
    {
        $this->administrator();
        // TestCase enforces an isolated in-memory SQLite database before any test runs.
        Schema::drop('training_role_sections');
        $this->postJson('/api/admin/roles', ['name' => 'Sales Officer'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ROLE_SCHEMA_NOT_READY');
        $this->assertDatabaseCount('training_roles', 0);
        $this->getJson('/api/admin/roles')->assertStatus(503);
    }

    public function test_a_serialization_failure_rolls_back_the_role_instead_of_reporting_failed_creation_after_saving(): void
    {
        $this->administrator();
        // Simulate a broken related table beyond the migration-readiness check.
        Schema::table('training_subsections', function ($table): void { $table->dropColumn('title'); });
        $this->postJson('/api/admin/roles', ['name' => 'Sales Officer'])->assertStatus(500);
        $this->assertDatabaseCount('training_roles', 0);
    }

    public function test_learners_cannot_create_roles(): void
    {
        $learner = User::create([
            'name' => 'Learner', 'email' => 'learner@example.test', 'password' => 'local-test-password', 'role' => 'user',
        ]);
        Sanctum::actingAs($learner);
        $this->postJson('/api/admin/roles', ['name' => 'Unpermitted role'])->assertForbidden();
        $this->assertDatabaseCount('training_roles', 0);
    }
}
