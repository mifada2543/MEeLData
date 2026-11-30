<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Models\MeTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function validPayload(array $overrides = []): array
    {
        return array_merge([
            'metask_id' => null,
            'task' => 'Maintenance Kabel',
            'desc' => 'Perbaikan kabel jaringan.',
            'start_date' => now()->addDays(0)->format('Y-m-d H:i:s'),
            'deadline' => now()->addDays(4)->format('Y-m-d H:i:s'),
            'status' => 'progress',
        ], $overrides);
    }

    public function test_admin_can_create_task_for_metask(): void
    {
        $admin = $this->admin();
        $metask = $this->metask();

        $response = $this->actingAs($admin, 'web')
            ->post(route('admin.metasks.store'), $this->validPayload([
                'metask_id' => $metask->id,
            ]));

        $response->assertRedirect(route('admin.metasks.index'));
        $this->assertDatabaseHas('metasks', [
            'metask_id' => $metask->id,
            'task' => 'Maintenance Kabel',
            'status' => 'progress',
        ]);
    }

    public function test_task_id_is_generated_as_uuid(): void
    {
        $admin = $this->admin();
        $metask = $this->metask();

        $this->actingAs($admin, 'web')->post(route('admin.metasks.store'), $this->validPayload([
            'metask_id' => $metask->id,
        ]));

        $task = MeTask::firstOrFail();

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $task->id,
        );
    }

    public function test_create_requires_metask_for_admin(): void
    {
        $response = $this->authAsAdmin()
            ->from(route('admin.metasks.create'))
            ->post(route('admin.metasks.store'), $this->validPayload(['metask_id' => null]));

        $response->assertSessionHasErrors('metask_id');
    }

    public function test_admin_account_cannot_be_assigned_as_metask(): void
    {
        // Akun admin berada di tabel yang sama dengan metask, jadi harus
        // ditolak oleh validasi server (bukan hanya disembunyikan di UI).
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'web')
            ->from(route('admin.metasks.create'))
            ->post(route('admin.metasks.store'), $this->validPayload([
                'metask_id' => $admin->id,
            ]));

        $response->assertSessionHasErrors('metask_id');
        $this->assertDatabaseMissing('metasks', ['metask_id' => $admin->id]);
    }

    public function test_create_validates_required_fields(): void
    {
        $response = $this->authAsAdmin()
            ->from(route('admin.metasks.create'))
            ->post(route('admin.metasks.store'), $this->validPayload([
                'metask_id' => $this->metask()->id,
                'task' => '',
                'start_date' => null,
                'deadline' => null,
            ]));

        $response->assertSessionHasErrors(['task', 'start_date', 'deadline']);
    }

    public function test_deadline_cannot_be_before_start_date(): void
    {
        $response = $this->authAsAdmin()
            ->from(route('admin.metasks.create'))
            ->post(route('admin.metasks.store'), $this->validPayload([
                'metask_id' => $this->metask()->id,
                'start_date' => now()->addDays(9)->format('Y-m-d H:i:s'),
                'deadline' => now()->addDays(0)->format('Y-m-d H:i:s'),
            ]));

        $response->assertSessionHasErrors('deadline');
    }

    public function test_description_may_be_empty(): void
    {
        $metask = $this->metask();

        $this->authAsAdmin()->post(route('admin.metasks.store'), $this->validPayload([
            'metask_id' => $metask->id,
            'desc' => null,
        ]));

        $this->assertDatabaseHas('metasks', ['task' => 'Maintenance Kabel', 'desc' => null]);
    }

    public function test_status_defaults_to_progress_when_omitted(): void
    {
        $metask = $this->metask();

        $this->authAsAdmin()->post(route('admin.metasks.store'), $this->validPayload([
            'metask_id' => $metask->id,
            'status' => null,
        ]));

        $this->assertDatabaseHas('metasks', ['status' => TaskStatus::Progress->value]);
    }

    public function test_admin_can_view_all_tasks(): void
    {
        $this->task();
        $this->task();

        $response = $this->authAsAdmin()->get(route('admin.metasks.index'));

        $response->assertOk();
        $this->assertCount(2, $response->viewData('metasks'));
    }

    public function test_admin_can_update_task(): void
    {
        $task = $this->task(['task' => 'Old Task']);

        $response = $this->authAsAdmin()->put(route('admin.metasks.update', $task), [
            'task' => 'Updated Task',
            'desc' => 'Updated description.',
            'start_date' => now()->addDays(1)->format('Y-m-d H:i:s'),
            'deadline' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);

        $response->assertRedirect(route('admin.metasks.index'));
        $this->assertDatabaseHas('metasks', [
            'id' => $task->id,
            'task' => 'Updated Task',
        ]);
    }

    public function test_admin_can_delete_task_using_soft_delete(): void
    {
        $task = $this->task();

        $response = $this->authAsAdmin()->delete(route('admin.metasks.destroy', $task));

        $response->assertRedirect(route('admin.metasks.index'));
        $this->assertSoftDeleted('metasks', ['id' => $task->id]);

        // Row tetap ada di database, hanya disembunyikan dari query normal.
        $this->assertDatabaseHas('metasks', ['id' => $task->id]);
    }

    public function test_deleted_task_is_not_visible_in_list(): void
    {
        $task = $this->task();
        $this->task();

        $task->delete();

        $response = $this->authAsAdmin()->get(route('admin.metasks.index'));

        $this->assertCount(1, $response->viewData('metasks'));
    }

    public function test_metask_can_create_task_for_self(): void
    {
        $metask = $this->metask();

        $response = $this->actingAs($metask, 'web')
            ->post(route('metasks.store'), $this->validPayload());

        $response->assertRedirect(route('metasks.index'));
        $this->assertDatabaseHas('metasks', [
            'metask_id' => $metask->id,
            'task' => 'Maintenance Kabel',
        ]);
    }

    public function test_metask_can_update_own_task_metadata(): void
    {
        $metask = $this->metask();
        $task = $this->task(['metask_id' => $metask->id, 'task' => 'Old Task']);

        $response = $this->actingAs($metask, 'web')->put(route('metasks.update', $task), [
            'task' => 'Updated by metask',
            'desc' => 'Updated.',
            'start_date' => now()->addDays(1)->format('Y-m-d H:i:s'),
            'deadline' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ]);

        $response->assertRedirect(route('metasks.index'));
        $this->assertDatabaseHas('metasks', [
            'id' => $task->id,
            'task' => 'Updated by metask',
        ]);
    }

    public function test_metask_list_only_contains_own_tasks(): void
    {
        $metask = $this->metask();
        $this->task(['metask_id' => $metask->id]);
        $this->task();
        $this->task();

        $response = $this->actingAs($metask, 'web')->get(route('metasks.index'));

        $response->assertOk();
        $this->assertCount(1, $response->viewData('metasks'));
        $this->assertSame($metask->id, $response->viewData('metasks')->first()->metask_id);
    }

    public function test_task_pagination_defaults_to_25_per_page(): void
    {
        $metask = $this->metask();
        MeTask::factory()->count(30)->create(['metask_id' => $metask->id]);

        $response = $this->actingAs($metask, 'web')->get(route('metasks.index'));

        $metasks = $response->viewData('metasks');

        $this->assertSame(25, $metasks->perPage());
        $this->assertSame(30, $metasks->total());
        $this->assertCount(25, $metasks->items());
    }

    public function test_edit_page_is_reachable_for_own_task(): void
    {
        $metask = $this->metask();
        $task = $this->task(['metask_id' => $metask->id]);

        $this->actingAs($metask, 'web')
            ->get(route('metasks.edit', $task))
            ->assertOk();
    }
}
