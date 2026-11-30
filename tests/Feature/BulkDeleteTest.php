<?php

namespace Tests\Feature;

use App\Models\MeTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_bulk_delete_selected_tasks(): void
    {
        $admin = $this->admin();
        $metasks = MeTask::factory()->count(3)->create();

        $response = $this->actingAs($admin, 'web')
            ->post(route('admin.metasks.bulk-delete'), [
                'ids' => $metasks->pluck('id')->all(),
            ]);

        $response->assertRedirect(route('admin.metasks.index'));

        // Soft delete: row tetap ada, deleted_at terisi.
        foreach ($metasks as $task) {
            $this->assertSoftDeleted('metasks', ['id' => $task->id]);
        }

        $this->assertSame(0, MeTask::count());
    }

    public function test_bulk_delete_only_deletes_selected_tasks(): void
    {
        $admin = $this->admin();
        $selected = MeTask::factory()->count(2)->create();
        $kept = MeTask::factory()->count(2)->create();

        $this->actingAs($admin, 'web')->post(route('admin.metasks.bulk-delete'), [
            'ids' => $selected->pluck('id')->all(),
        ]);

        $this->assertSame(2, MeTask::count());

        foreach ($kept as $task) {
            $this->assertDatabaseHas('metasks', [
                'id' => $task->id,
                'deleted_at' => null,
            ]);
        }
    }

    public function test_bulk_delete_requires_at_least_one_id(): void
    {
        $response = $this->authAsAdmin()
            ->from(route('admin.metasks.index'))
            ->post(route('admin.metasks.bulk-delete'), ['ids' => []]);

        $response->assertSessionHasErrors('ids');
    }

    public function test_bulk_delete_requires_ids_field(): void
    {
        $response = $this->authAsAdmin()
            ->from(route('admin.metasks.index'))
            ->post(route('admin.metasks.bulk-delete'), []);

        $response->assertSessionHasErrors('ids');
    }

    public function test_bulk_delete_rejects_invalid_uuid(): void
    {
        $response = $this->authAsAdmin()
            ->from(route('admin.metasks.index'))
            ->post(route('admin.metasks.bulk-delete'), ['ids' => ['not-a-uuid']]);

        $response->assertSessionHasErrors('ids.0');
    }

    public function test_bulk_delete_ignores_already_deleted_tasks(): void
    {
        $admin = $this->admin();
        $alreadyDeleted = MeTask::factory()->create();
        $alreadyDeleted->delete();

        $active = MeTask::factory()->create();

        $this->actingAs($admin, 'web')->post(route('admin.metasks.bulk-delete'), [
            'ids' => [$alreadyDeleted->id, $active->id],
        ]);

        $this->assertSame(0, MeTask::count());
        $this->assertSame(2, MeTask::withTrashed()->count());
    }

    public function test_bulk_delete_reports_deleted_count(): void
    {
        $admin = $this->admin();
        $metasks = MeTask::factory()->count(2)->create();

        $this->actingAs($admin, 'web')
            ->post(route('admin.metasks.bulk-delete'), ['ids' => $metasks->pluck('id')->all()])
            ->assertSessionHas('status', '2 tugas berhasil dihapus.');
    }

    public function test_bulk_delete_is_scoped_by_admin_visibility(): void
    {
        $admin = $this->admin();
        $metasks = MeTask::factory()->count(2)->create();

        // Admin melihat seluruh task, sehingga semua id di bawah ini valid.
        $this->actingAs($admin, 'web')->post(route('admin.metasks.bulk-delete'), [
            'ids' => $metasks->pluck('id')->all(),
        ]);

        $this->assertSame(0, MeTask::count());
    }

    /**
     * Duplikat ID di parameter `ids[]` harus dibuang (deduplikasi).
     * Bug lama: UI checkbox ganda mengirim UUID yang sama dua kali.
     * Server-side deduplikasi memastikan flash message menunjukkan
     * jumlah task yang benar-benar dihapus (tanpa duplikat).
     */
    public function test_bulk_delete_deduplicates_duplicate_ids(): void
    {
        $admin = $this->admin();
        $task = MeTask::factory()->create();

        // Kirim ID yang sama 3 kali
        $response = $this->actingAs($admin, 'web')->post(route('admin.metasks.bulk-delete'), [
            'ids' => [$task->id, $task->id, $task->id],
        ]);

        $response->assertSessionHas('status', '1 tugas berhasil dihapus.');
        $this->assertSame(1, MeTask::withTrashed()->count());
    }
}
