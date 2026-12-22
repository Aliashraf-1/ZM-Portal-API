<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DefaultAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = strtolower((string) config('portal.admin_email', 'raosaif1@gmail.com'));
        $user = User::firstOrNew(['email' => $email]);
        $password = config('portal.admin_password');

        if (!$user->exists) {
            $user->name = config('portal.admin_name', 'Zameen Dost Admin');
            // A configured secret is required for a predictable fresh-install login. Never ship
            // a public default password; use a random value if setup has not supplied one yet.
            $user->password = $password ? bcrypt($password) : bcrypt(Str::random(64));
        } elseif ($password) {
            // Preserve the existing administrator's password unless an operator explicitly sets
            // ADMIN_PASSWORD in the environment and runs the seeder again.
            $user->password = bcrypt($password);
        }

        $user->role = 'admin';
        $user->save();
    }
}
