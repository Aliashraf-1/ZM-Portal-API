<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DefaultAdminSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => env('ADMIN_EMAIL', 'raosaif1@gmail.com')],
            [
                'name' => env('ADMIN_NAME', 'Zameen Dost Admin'),
                'password' => Hash::make(env('ADMIN_PASSWORD', 'Zm@2812')),
                'role' => 'admin',
            ],
        );
    }
}
