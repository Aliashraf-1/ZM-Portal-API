<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingRole;
use App\Models\TrainingSubsection;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Admin management of training roles (#3/#4):
 * - create / update / delete named roles
 * - assign which sections (subsections) a role may access
 * - assign roles to a learner, and set a learner's currently selected role
 */
class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        if ($unavailable = $this->schemaUnavailable()) return $unavailable;

        $roles = TrainingRole::query()
            ->with('sections:id,slug,title')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'roles' => $roles->map(fn (TrainingRole $role): array => $this->serializeRole($role)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($unavailable = $this->schemaUnavailable()) return $unavailable;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->retrySlugConflict(function () use ($data): JsonResponse {
            // Serialize inside the transaction too. A failed relation query must not leave
            // behind a created role while the client receives an error and retries it.
            $role = DB::transaction(function () use ($data): array {
                $role = TrainingRole::create([
                    'name' => trim($data['name']),
                    'slug' => $this->uniqueSlug($data['name']),
                    'description' => $data['description'] ?? null,
                ]);

                return $this->serializeRole($role->load('sections:id,slug,title'));
            });

            return response()->json(['role' => $role], 201);
        });
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($unavailable = $this->schemaUnavailable()) return $unavailable;

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->retrySlugConflict(function () use ($data, $id): JsonResponse {
            $role = DB::transaction(function () use ($data, $id): array {
                $role = TrainingRole::findOrFail($id);
                if (isset($data['name'])) {
                    $role->name = trim($data['name']);
                    $role->slug = $this->uniqueSlug($data['name'], $role->id);
                }
                if (array_key_exists('description', $data)) {
                    $role->description = $data['description'];
                }
                $role->save();

                return $this->serializeRole($role->load('sections:id,slug,title'));
            });

            return response()->json(['role' => $role]);
        });
    }

    public function destroy(int $id): JsonResponse
    {
        if ($unavailable = $this->schemaUnavailable()) return $unavailable;

        $role = TrainingRole::findOrFail($id);
        DB::transaction(function () use ($role): void {
            User::where('selected_role_id', $role->id)->update(['selected_role_id' => null]);
            $role->delete();
        });

        return response()->json(['message' => 'Role deleted.']);
    }

    /**
     * Replace the set of sections a role may access. Sections with no role assignment are
     * visible to every role, so this is an explicit allow-list.
     */
    public function syncSections(Request $request, int $id): JsonResponse
    {
        if ($unavailable = $this->schemaUnavailable()) return $unavailable;

        $role = TrainingRole::findOrFail($id);
        $data = $request->validate([
            // An explicit [] clears assignments; a missing field must not clear them.
            'section_ids' => ['present', 'array'],
            'section_ids.*' => ['integer', 'distinct', 'exists:training_subsections,id'],
        ]);

        $result = DB::transaction(function () use ($role, $data): array {
            $role->sections()->sync($data['section_ids']);
            return $this->serializeRole($role->load('sections:id,slug,title'));
        });

        return response()->json(['role' => $result]);
    }

    /**
     * Assign (replace) the set of roles a learner may pick from.
     */
    public function syncUserRoles(Request $request, int $userId): JsonResponse
    {
        if ($unavailable = $this->schemaUnavailable()) return $unavailable;

        $user = User::findOrFail($userId);
        $data = $request->validate([
            'role_ids' => ['present', 'array'],
            'role_ids.*' => ['integer', 'distinct', 'exists:training_roles,id'],
        ]);

        $validIds = array_map('intval', $data['role_ids']);
        DB::transaction(function () use ($user, $validIds): void {
            $user->roles()->sync($validIds);
            // Keep the selected role valid even when the DB driver returns an ID as a string.
            if ($user->selected_role_id && ! in_array((int) $user->selected_role_id, $validIds, true)) {
                $user->selected_role_id = null;
                $user->save();
            }
        });

        return response()->json(['user' => [
            'id' => $user->id,
            'name' => $user->name,
            'selectedRoleId' => $user->selected_role_id,
            'roles' => $user->roles()->get()->map(fn (TrainingRole $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'slug' => $role->slug,
            ])->values(),
        ]]);
    }

    private function serializeRole(TrainingRole $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'sortOrder' => (int) $role->sort_order,
            'sections' => $role->sections->map(fn (TrainingSubsection $section): array => [
                'id' => $section->id,
                'slug' => $section->slug,
                'title' => $section->title,
            ])->values(),
        ];
    }

    private function schemaUnavailable(): ?JsonResponse
    {
        foreach (['training_roles', 'training_role_sections', 'training_role_user'] as $table) {
            if (! Schema::hasTable($table)) {
                return $this->schemaUnavailableResponse();
            }
        }
        if (! Schema::hasColumn('users', 'selected_role_id')) {
            return $this->schemaUnavailableResponse();
        }

        return null;
    }

    private function schemaUnavailableResponse(): JsonResponse
    {
        return response()->json([
            'code' => 'ROLE_SCHEMA_NOT_READY',
            'message' => 'Training role setup is incomplete. Apply the pending database migrations on the API server, then retry.',
        ], 503);
    }

    private function retrySlugConflict(callable $operation): JsonResponse
    {
        // Two simultaneous requests can choose the same unused slug. The unique index
        // remains the authority; retry the whole transaction after such a conflict.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return $operation();
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 2) {
                    report($exception);
                    return response()->json(['message' => 'Another role was saved at the same time. Please retry.'], 409);
                }
            }
        }

        // The loop always returns or throws.
        throw new \LogicException('Role save did not complete.');
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug(trim($name)) ?: 'role', 180, '');
        $slug = $base;
        $i = 1;
        while (true) {
            $exists = TrainingRole::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
            if (! $exists) return $slug;
            $slug = $base.'-'.(++$i);
        }
    }
}
