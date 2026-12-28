<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingRole;
use App\Models\TrainingSubsection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $slug = $this->uniqueSlug(strtolower(trim($data['name'])));

        $role = TrainingRole::create([
            'name' => $data['name'],
            'slug' => $slug,
            'description' => $data['description'] ?? null,
        ]);

        return response()->json(['role' => $this->serializeRole($role)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $role = TrainingRole::findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        if (isset($data['name'])) {
            $role->name = $data['name'];
            if ($role->slug !== $this->uniqueSlug(strtolower(trim($data['name'])), $role->id)) {
                $role->slug = $this->uniqueSlug(strtolower(trim($data['name'])), $role->id);
            }
        }
        if (array_key_exists('description', $data)) {
            $role->description = $data['description'];
        }
        $role->save();

        return response()->json(['role' => $this->serializeRole($role->refresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        $role = TrainingRole::findOrFail($id);
        // Clear any learner currently selected to this role so they fall back to no restriction.
        User::where('selected_role_id', $role->id)->update(['selected_role_id' => null]);
        $role->delete();

        return response()->json(['message' => 'Role deleted.']);
    }

    /**
     * Replace the set of sections a role may access. Sections with no role assignment are
     * visible to every role, so this is an explicit allow-list.
     */
    public function syncSections(Request $request, int $id): JsonResponse
    {
        $role = TrainingRole::findOrFail($id);
        $data = $request->validate([
            'section_ids' => ['required', 'array'],
            'section_ids.*' => ['integer'],
        ]);

        $validIds = TrainingSubsection::whereIn('id', $data['section_ids'])->pluck('id')->all();

        $role->sections()->sync($validIds);

        return response()->json(['role' => $this->serializeRole($role->refresh()->load('sections:id,slug,title'))]);
    }

    /**
     * Assign (replace) the set of roles a learner may pick from.
     */
    public function syncUserRoles(Request $request, int $userId): JsonResponse
    {
        $user = User::findOrFail($userId);
        $data = $request->validate([
            // `sometimes|array` (not `required`) so an admin can clear all roles by sending
            // an empty array — Laravel's `required` rule rejects empty arrays.
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer'],
        ]);

        $roleIds = $data['role_ids'] ?? [];
        $validIds = TrainingRole::whereIn('id', $roleIds)->pluck('id')->all();

        $user->roles()->sync($validIds);

        // Keep the selected role valid; if it is no longer assigned, reset it.
        if ($user->selected_role_id && ! in_array($user->selected_role_id, $validIds, true)) {
            $user->selected_role_id = null;
            $user->save();
        }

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

    private function uniqueSlug(string $base, ?int $ignoreId = null): string
    {
        $slug = $base;
        $i = 1;
        while (true) {
            $exists = TrainingRole::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
            if (! $exists) return $slug;
            $slug = $base.'-'.(++$i);
        }
    }
}
