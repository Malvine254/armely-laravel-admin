<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $adminEmail = trim((string) env('ADMIN_EMAIL', ''));
        $password = (string) env('ADMIN_INITIAL_PASSWORD', '');

        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL) || strlen($password) < 16) {
            throw new \RuntimeException('Set ADMIN_EMAIL and an ADMIN_INITIAL_PASSWORD of at least 16 characters before provisioning an administrator.');
        }

        Admin::firstOrCreate(
            ['email' => $adminEmail],
            [
                'name' => 'Super Administrator',
                'password' => Hash::make($password),
                'role' => 'Super Admin',
                'status' => 'active',
                'joined_date' => now(),
            ]
        );
    }
}
