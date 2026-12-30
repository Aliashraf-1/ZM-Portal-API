<?php

namespace Tests\Feature;

use App\Models\TrainingRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthSessionRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_normalizes_email_and_does_not_accept_a_client_admin_role(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'New learner', 'email' => 'New.Learner@Example.Test',
            'password' => 'test-password', 'password_confirmation' => 'test-password', 'role' => 'admin',
        ])->assertCreated()->assertJsonPath('user.email', 'new.learner@example.test')
            ->assertJsonPath('user.role', 'user')->assertJsonMissingPath('user.password')->assertJsonMissingPath('token');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_case_variant_duplicate_registration_is_validation_error_and_preserves_the_existing_account(): void
    {
        $user = $this->learner();
        $before = $user->fresh()->getRawOriginal();
        $this->postJson('/api/auth/register', [
            'name' => 'Duplicate name', 'email' => 'LEARNER@EXAMPLE.TEST',
            'password' => 'test-password', 'password_confirmation' => 'test-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($before, $user->fresh()->getRawOriginal());
    }

    public function test_login_me_and_logout_revoke_only_the_current_bearer_session(): void
    {
        $user = $this->learner();
        $otherSession = $user->createToken('other-device');
        $login = $this->postJson('/api/auth/login', [
            'email' => 'LEARNER@EXAMPLE.TEST', 'password' => 'test-password',
        ])->assertOk()->assertJsonPath('user.role', 'user')->assertJsonMissingPath('user.password');
        $token = $login->json('token');
        $this->assertIsString($token);
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->getJson('/api/auth/me', $headers)->assertOk()->assertJsonPath('user.id', $user->id);
        $this->postJson('/api/auth/logout', [], $headers)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/me', $headers)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$otherSession->plainTextToken])->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_invalid_credentials_do_not_issue_a_token_or_disclose_a_password(): void
    {
        $this->learner();
        foreach (['learner@example.test', 'missing@example.test'] as $email) {
            $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'incorrect-password'])
                ->assertUnprocessable()->assertJsonValidationErrors('email')->assertJsonMissingPath('token');
        }
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_omitted_or_invalid_role_selection_preserves_the_current_choice_and_explicit_null_clears_it(): void
    {
        $user = $this->learner();
        $role = TrainingRole::create(['name' => 'Sales', 'slug' => 'sales']);
        $user->roles()->attach($role);
        $user->forceFill(['selected_role_id' => $role->id])->save();
        Sanctum::actingAs($user);
        $this->postJson('/api/auth/select-role', [])->assertUnprocessable()->assertJsonValidationErrors('role_id');
        $this->postJson('/api/auth/select-role', ['role_id' => 0])->assertUnprocessable()->assertJsonValidationErrors('role_id');
        $this->assertSame($role->id, $user->fresh()->selected_role_id);
        $otherRole = TrainingRole::create(['name' => 'Unassigned', 'slug' => 'unassigned']);
        $this->postJson('/api/auth/select-role', ['role_id' => $otherRole->id])->assertForbidden();
        $this->assertSame($role->id, $user->fresh()->selected_role_id);
        $this->postJson('/api/auth/select-role', ['role_id' => null])->assertOk()->assertJsonPath('user.selectedRoleId', null);
    }

    private function learner(): User
    {
        return User::create([
            'name' => 'Learner', 'email' => 'learner@example.test', 'password' => 'test-password', 'role' => 'user',
        ]);
    }
}
