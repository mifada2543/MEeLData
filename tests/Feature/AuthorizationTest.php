<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Models\MeTask;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * `User::isAdminActor()` dippingakai di mana-mana kita hanya memegang
     * `?Authenticatable` dan perlu memanggil `isAdmin()`.
     *
     * Kasus terakhir - actor yang BUKAN `App\Models\User` - sengaja
     * diuji karena helper ini memeriksa dengan `instanceof`. Kalau suatu
     * saat guard diganti ke model lain, helper harus mengembalikan `false`
     * (gagal tertutup), bukan memanggil method yang tidak ada.
     */
    public function test_is_admin_actor_recognises_only_app_users(): void
    {
        $this->assertTrue(User::isAdminActor($this->admin()));
        $this->assertFalse(User::isAdminActor($this->metask()));
        $this->assertFalse(User::isAdminActor(null));

        $foreign = new class implements Authenticatable
        {
            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return 1;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): string
            {
                return '';
            }

            public function getRememberToken(): ?string
            {
                return null;
            }

            public function setRememberToken($value): void {}

            public function getRememberTokenName(): string
            {
                return '';
            }
        };

        $this->assertFalse(User::isAdminActor($foreign),
            'Actor dari model lain harus dianggap bukan admin (gagal tertutup).');
    }

    /**
     * Scope `visibleTo()` harus gagal tertutup untuk actor asing.
     *
     * Inilah gunanya pemeriksaan `instanceof`: kalau suatu saat guard
     * memakai model lain, actor itu tidak otomatis dianggap admin - yang
     * berarti dia tidak melihat seluruh tabel.
     */
    public function test_visible_to_scope_fails_closed_for_unknown_actor(): void
    {
        $this->task();
        $this->task();

        $foreign = new class implements Authenticatable
        {
            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return 999;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): string
            {
                return '';
            }

            public function getRememberToken(): ?string
            {
                return null;
            }

            public function setRememberToken($value): void {}

            public function getRememberTokenName(): string
            {
                return '';
            }
        };

        $visible = MeTask::visibleTo($foreign)->pluck('id');

        $this->assertCount(0, $visible,
            'Actor yang bukan App\Models\User tidak boleh melihat task apa pun.');
    }

    public function test_metask_cannot_read_other_metask_task(): void
    {
        $other = $this->metask();
        $task = $this->task(['metask_id' => $other->id]);

        $this->authAsMeTask()
            ->get(route('metasks.edit', $task))
            ->assertForbidden();
    }

    public function test_metask_cannot_update_other_metask_task(): void
    {
        $other = $this->metask();
        $task = $this->task(['metask_id' => $other->id, 'task' => 'Owned by other']);

        $response = $this->authAsMeTask()->put(route('metasks.update', $task), [
            'task' => 'Hijacked',
            'desc' => 'desc',
            'start_date' => now()->addDays(0)->format('Y-m-d H:i:s'),
            'deadline' => now()->addDays(4)->format('Y-m-d H:i:s'),
        ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('metasks', [
            'id' => $task->id,
            'task' => 'Owned by other',
        ]);
    }

    public function test_metask_cannot_update_status_of_other_metask_task(): void
    {
        $other = $this->metask();
        $task = $this->task(['metask_id' => $other->id, 'status' => TaskStatus::Progress]);

        $this->authAsMeTask()
            ->patch(route('metasks.status', $task), ['status' => 'done'])
            ->assertForbidden();

        $this->assertDatabaseHas('metasks', [
            'id' => $task->id,
            'status' => TaskStatus::Progress->value,
        ]);
    }

    public function test_metask_cannot_manipulate_metask_id_on_create(): void
    {
        $attacker = $this->metask();
        $victim = $this->metask();

        $this->actingAs($attacker, 'web')->post(route('metasks.store'), [
            // Nilai ini harus diabaikan; ownership mengikuti attacker.
            'metask_id' => $victim->id,
            'task' => 'Task for other metask',
            'desc' => 'desc',
            'start_date' => now()->addDays(0)->format('Y-m-d H:i:s'),
            'deadline' => now()->addDays(4)->format('Y-m-d H:i:s'),
        ]);

        $this->assertDatabaseHas('metasks', [
            'task' => 'Task for other metask',
            'metask_id' => $attacker->id,
        ]);
        $this->assertDatabaseMissing('metasks', [
            'task' => 'Task for other metask',
            'metask_id' => $victim->id,
        ]);
    }

    public function test_metask_cannot_change_ownership_of_own_task(): void
    {
        $attacker = $this->metask();
        $victim = $this->metask();
        $task = $this->task(['metask_id' => $attacker->id]);

        $this->actingAs($attacker, 'web')->put(route('metasks.update', $task), [
            'metask_id' => $victim->id,
            'task' => 'Moved task',
            'desc' => 'desc',
            'start_date' => now()->addDays(0)->format('Y-m-d H:i:s'),
            'deadline' => now()->addDays(4)->format('Y-m-d H:i:s'),
        ]);

        $this->assertDatabaseHas('metasks', [
            'id' => $task->id,
            'metask_id' => $attacker->id,
        ]);
    }

    public function test_metask_has_no_delete_route(): void
    {
        $metask = $this->metask();
        $task = $this->task(['metask_id' => $metask->id]);

        // Tidak ada route DELETE pada area metask sama sekali. Method yang
        // tidak terdaftar menghasilkan 405, bukan 404, karena URI-nya ada
        // sebagai route GET/PUT/PATCH.
        $this->authAsMeTask()
            ->delete(route('metasks.update', $task))
            ->assertStatus(405);

        $this->assertDatabaseHas('metasks', ['id' => $task->id, 'deleted_at' => null]);
    }

    public function test_metask_cannot_bulk_delete(): void
    {
        $metask = $this->metask();
        $metasks = MeTask::factory()->count(3)->create(['metask_id' => $metask->id]);

        $this->authAsMeTask()
            ->post(route('admin.metasks.bulk-delete'), ['ids' => $metasks->pluck('id')->all()])
            ->assertForbidden();

        $this->assertSame(3, MeTask::count());
    }

    public function test_metask_cannot_access_admin_routes(): void
    {
        $this->authAsMeTask()
            ->get(route('admin.metasks.index'))
            ->assertForbidden();

        $this->authAsMeTask()
            ->get(route('admin.dashboard'))
            ->assertForbidden();
    }

    public function test_metask_cannot_use_admin_import_routes(): void
    {
        $this->authAsMeTask()
            ->post(route('admin.metasks.import'))
            ->assertForbidden();

        $this->authAsMeTask()
            ->get(route('admin.metasks.import.template'))
            ->assertForbidden();
    }

    public function test_metask_can_use_own_import_routes(): void
    {
        $metask = $this->metask();

        $this->authAsMeTask($metask)
            ->get(route('metasks.import.template'))
            ->assertOk();

        $this->authAsMeTask($metask)
            ->post(route('metasks.import'))
            ->assertSessionHasErrors('file');
    }

    public function test_guest_is_redirected_to_login_pages(): void
    {
        $this->get(route('metasks.index'))->assertRedirect(route('login'));
        $this->get(route('admin.metasks.index'))->assertRedirect(route('login'));
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_admin_can_access_any_task(): void
    {
        $task = $this->task();

        $this->authAsAdmin()->get(route('admin.metasks.edit', $task))->assertOk();
        $this->authAsAdmin()->get(route('admin.metasks.index'))->assertOk();
    }

    public function test_soft_deleted_task_returns_404_for_admin(): void
    {
        $task = $this->task();
        $task->delete();

        $this->authAsAdmin()
            ->get(route('admin.metasks.edit', $task))
            ->assertNotFound();
    }

    public function test_soft_deleted_task_returns_403_for_other_metask(): void
    {
        $metask = $this->metask();
        $task = $this->task(['metask_id' => $metask->id]);
        $task->delete();

        // Task milik orang lain yang sudah dihapus: 403 (ditemukan, bukan milik kita).
        $this->actingAs($this->metask(), 'web')
            ->get(route('metasks.edit', $task))
            ->assertForbidden();
    }

    public function test_non_existent_task_returns_404(): void
    {
        $this->authAsAdmin()
            ->get(route('admin.metasks.edit', '01b0a9c0-0000-4000-8000-000000000000'))
            ->assertNotFound();
    }

    public function test_visible_to_scope_limits_data_at_query_level(): void
    {
        $metask = $this->metask();
        $ownTask = $this->task(['metask_id' => $metask->id]);
        $otherTask = $this->task();

        $this->actingAs($metask, 'web');
        auth()->shouldUse('web');

        $visible = MeTask::visibleTo(Auth::user())->pluck('id');

        $this->assertTrue($visible->contains($ownTask->id));
        $this->assertFalse($visible->contains($otherTask->id));
    }

    public function test_admin_visible_to_scope_returns_all_tasks(): void
    {
        $admin = $this->admin();
        $this->task();
        $this->task();

        $this->assertCount(2, MeTask::visibleTo($admin)->get());
    }

    public function test_gate_admin_only_true_for_admin(): void
    {
        $this->assertTrue($this->admin()->can('admin'));
        $this->assertFalse(User::factory()->create()->can('admin'));
    }
}
