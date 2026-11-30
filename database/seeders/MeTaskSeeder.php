<?php

namespace Database\Seeders;

use App\Enums\TaskStatus;
use App\Models\MeTask;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Data demo: beberapa pengguna MeTask + task miliknya. Aman dijalankan
 * berulang kali karena memakai updateOrCreate berdasarkan email yang tetap.
 */
class MeTaskSeeder extends Seeder
{
    /**
     * @var list<array{email: string, name: string, department: string}>
     */
    protected array $metasks = [
        ['email' => 'andi@medata.test', 'name' => 'Andi Pratama', 'department' => 'IT'],
        ['email' => 'budi@medata.test', 'name' => 'Budi Santoso', 'department' => 'HR'],
        ['email' => 'siti@medata.test', 'name' => 'Siti Aminah', 'department' => 'Operasional'],
        ['email' => 'daffa@medata.test', 'name' => 'Muhammad Daffa', 'department' => 'IT'],
    ];

    public function run(): void
    {
        foreach ($this->metasks as $metask) {
            $user = User::updateOrCreate(
                ['email' => $metask['email']],
                [
                    'name' => $metask['name'],
                    'password' => 'password',
                    'role' => User::ROLE_METASK,
                    'department' => $metask['department'],
                ],
            );

            // `role` dan `department` sengaja tidak masuk $fillable User agar
            // tidak bisa diubah lewat registrasi publik. Seeder boleh memaksa.
            $user->forceFill([
                'role' => User::ROLE_METASK,
                'department' => $metask['department'],
            ])->save();

            $this->seedTasks($user);
        }
    }

    protected function seedTasks(User $user): void
    {
        // Progress dengan deadline normal, masih berjalan.
        MeTask::updateOrCreate(
            ['metask_id' => $user->id, 'task' => 'Maintenance Kabel Jaringan Lantai 2'],
            [
                'desc' => 'Perbaikan kabel jaringan dan pengujian konektivitas setiap port.',
                'start_date' => now()->subDays(2),
                'deadline' => now()->addDays(2),
                'status' => TaskStatus::Progress,
            ],
        );

        // Selesai.
        MeTask::updateOrCreate(
            ['metask_id' => $user->id, 'task' => 'Setup Server Monitoring'],
            [
                'desc' => 'Instalasi dan konfigurasi monitoring untuk server produksi.',
                'start_date' => now()->subDays(7),
                'deadline' => now()->subDays(4),
                'status' => TaskStatus::Done,
            ],
        );

        // Deadline sudah lewat dan masih progress -> akan menjadi late oleh scheduler.
        MeTask::updateOrCreate(
            ['metask_id' => $user->id, 'task' => 'Dokumentasi Topologi Jaringan'],
            [
                'desc' => 'Dokumentasi topologi jaringan inti dan pengujian failover.',
                'start_date' => now()->subDays(12),
                'deadline' => now()->subDays(2),
                'status' => TaskStatus::Progress,
            ],
        );
    }
}
