<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Akun admin dibuat hanya melalui seeder ini (tidak ada registrasi admin).
 * Aman dijalankan berulang kali karena memakai updateOrCreate.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => env('ADMIN_EMAIL', 'admin@medata.test')],
            [
                'name' => env('ADMIN_NAME', 'Program Admin'),
                'password' => env('ADMIN_PASSWORD', 'admin123'),
                'role' => User::ROLE_ADMIN,
            ],
        );

        // `role` tidak masuk $fillable User supaya registrasi publik tidak
        // bisa menjadikan akun admin. Seeder ini memang sengaja memaksanya.
        $admin->forceFill(['role' => User::ROLE_ADMIN])->save();
    }
}
