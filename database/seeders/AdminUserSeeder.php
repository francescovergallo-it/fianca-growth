<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'francescovergallo@pan4a.it'],
            [
                'name' => 'Francesco Vergallo',
                'password' => Hash::make(env('PAN4A_ADMIN_PASSWORD', 'Pan4aAdmin!2026')),
                'role' => 'admin',
                'client_id' => null,
            ]
        );
    }
}
