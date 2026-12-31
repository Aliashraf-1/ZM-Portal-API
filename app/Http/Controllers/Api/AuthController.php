<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingRole;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        // Validate the exact email value that will be stored. Otherwise a case
        // variant can pass uniqueness validation and fail with a database error.
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower($request->input('email'))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => Hash::make($data['password']),
            'role' => 'user',
        ]);

        app(\App\Services\PortalNotificationService::class)->record($user,'registration','registration:'.$user->id,'New user registered',$user->name.' registered for the learning portal.');
        return response()->json(['user' => $this->safeUser($user)], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', strtolower($credentials['email']))->first();
        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['The supplied credentials are incorrect.']]);
        }

        // Git-only hosting may not execute Composer or a migration hook. Prepare
        // just the new table after a successful administrator login; never block login.
        if ($user->role === 'admin' && !app()->environment('testing')) {
            app(\App\Services\VideoProgressSchema::class)->tryPrepare();
        }

        $issued = $user->createToken($request->userAgent() ?: 'zameen-dost-web');
        app(\App\Services\PortalNotificationService::class)->record($user,'login','login:'.$issued->accessToken->getKey(),'Successful sign-in',$user->name.' signed in to the learning portal.');
        return response()->json(['token' => $issued->plainTextToken, 'user' => $this->safeUser($user)]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->safeUser($request->user())]);
    }

    /**
     * Learner picks the role they are acting as. Their module/section access is then filtered
     * by this role. Admins are unaffected (they always see everything).
     */
    public function selectRole(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'role_id' => ['present', 'nullable', 'integer', 'min:1'],
        ]);

        if (!empty($data['role_id'])) {
            try {
                // The role must be assigned to this user (admins may pick any role).
                $role = TrainingRole::findOrFail($data['role_id']);
                if ($user->role !== 'admin' && ! $user->roles()->whereKey($role->id)->exists()) {
                    return response()->json(['message' => 'That role has not been assigned to you.'], 403);
                }
                $user->selected_role_id = $role->id;
            } catch (\Throwable $e) {
                // Roles tables not available yet — return a clean error instead of a 500.
                return response()->json([
                    'message' => 'Role selection is not available right now. The roles tables may not be set up yet.',
                ], 422);
            }
            $user->save();
        } else {
            $user->selected_role_id = null;
            $user->save();
        }

        return response()->json(['user' => $this->safeUser($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();
        return response()->json(['message' => 'Signed out.']);
    }

    private function safeUser(User $user): array
    {
        // Admins have no role restriction; everyone else exposes their assigned roles + the
        // currently selected one so the UI can offer a role picker after login.
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'selectedRoleId' => $user->selected_role_id,
            'roles' => $user->safeRoles(),
            'created_at' => $user->created_at,
        ];
    }
}
