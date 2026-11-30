<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeTaskDepartmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_registrasi_menyimpan_departemen(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Anggota Baru',
            'email' => 'anggota@medata.test',
            'department' => 'Keuangan',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('users', [
            'email' => 'anggota@medata.test',
            'department' => 'Keuangan',
            'role' => User::ROLE_METASK,
        ]);
    }

    public function test_admin_melihat_departemen_di_daftar(): void
    {
        $metask = $this->metask(['name' => 'Andi IT', 'department' => 'IT']);
        $this->task(['metask_id' => $metask->id, 'task' => 'Tugas IT'] + $this->validDates());

        $this->authAsAdmin()
            ->get(route('admin.metasks.index'))
            ->assertOk()
            ->assertSee('Andi IT')
            ->assertSee('IT');
    }

    public function test_admin_dapat_memfilter_departemen(): void
    {
        $it = $this->metask(['department' => 'IT']);
        $hr = $this->metask(['department' => 'HR']);
        $this->task(['metask_id' => $it->id, 'task' => 'Tugas IT'] + $this->validDates());
        $this->task(['metask_id' => $hr->id, 'task' => 'Tugas HR'] + $this->validDates());

        $this->authAsAdmin()
            ->get(route('admin.metasks.index', ['department' => 'IT']))
            ->assertOk()
            ->assertSee('Tugas IT')
            ->assertDontSee('Tugas HR');
    }

    public function test_departemen_yang_tidak_ada_diabaikan(): void
    {
        $it = $this->metask(['department' => 'IT']);
        $hr = $this->metask(['department' => 'HR']);
        $this->task(['metask_id' => $it->id, 'task' => 'Tugas IT'] + $this->validDates());
        $this->task(['metask_id' => $hr->id, 'task' => 'Tugas HR'] + $this->validDates());

        $this->authAsAdmin()
            ->get(route('admin.metasks.index', ['department' => 'Departemen Asing']))
            ->assertOk()
            ->assertSee('Tugas IT')
            ->assertSee('Tugas HR');
    }

    public function test_metask_tidak_bisa_memakai_filter_departemen(): void
    {
        $metask = $this->metask(['department' => 'IT']);
        $this->task(['metask_id' => $metask->id, 'task' => 'Tugas Saya'] + $this->validDates());

        $lain = $this->metask(['department' => 'HR']);
        $this->task(['metask_id' => $lain->id, 'task' => 'Tugas Orang Lain'] + $this->validDates());

        $this->authAsMeTask($metask)
            ->get(route('metasks.index', ['department' => 'HR']))
            ->assertOk()
            ->assertSee('Tugas Saya')
            ->assertDontSee('Tugas Orang Lain');
    }
}
