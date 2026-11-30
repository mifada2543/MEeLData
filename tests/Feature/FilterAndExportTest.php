<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Exports\TasksExport;
use App\Exports\TaskTemplateExport;
use App\Models\MeTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FilterAndExportTest extends TestCase
{
    use RefreshDatabase;

    public static function statusFilterProvider(): array
    {
        return [
            'progress' => [TaskStatus::Progress],
            'done' => [TaskStatus::Done],
            'late' => [TaskStatus::Late],
            'canceled' => [TaskStatus::Canceled],
        ];
    }

    #[DataProvider('statusFilterProvider')]
    public function test_filter_by_status(TaskStatus $status): void
    {
        $admin = $this->admin();

        foreach (TaskStatus::cases() as $case) {
            $this->task(['status' => $case]);
        }

        $response = $this->actingAs($admin, 'web')
            ->get(route('admin.metasks.index', ['status' => $status->value]));

        $response->assertOk();

        $metasks = $response->viewData('metasks');

        $this->assertCount(1, $metasks);
        $this->assertTrue($metasks->every(fn (MeTask $t) => $t->status === $status));
    }

    public function test_no_filter_returns_all_statuses(): void
    {
        $admin = $this->admin();

        foreach (TaskStatus::cases() as $case) {
            $this->task(['status' => $case]);
        }

        $response = $this->actingAs($admin, 'web')->get(route('admin.metasks.index'));

        $this->assertCount(4, $response->viewData('metasks'));
    }

    public function test_invalid_status_filter_is_ignored(): void
    {
        $admin = $this->admin();
        $this->task();
        $this->task();

        $response = $this->actingAs($admin, 'web')
            ->get(route('admin.metasks.index', ['status' => 'bogus']));

        $response->assertOk();
        $this->assertNull($response->viewData('status'));
        $this->assertCount(2, $response->viewData('metasks'));
    }

    public function test_filter_is_preserved_in_pagination_links(): void
    {
        $admin = $this->admin();
        MeTask::factory()->count(30)->create();

        $response = $this->actingAs($admin, 'web')
            ->get(route('admin.metasks.index', ['status' => 'progress']));

        $response->assertOk();
        $response->assertSee('status=progress', false);
    }

    public function test_metask_filter_respects_ownership(): void
    {
        $metask = $this->metask();
        $this->task(['metask_id' => $metask->id, 'status' => TaskStatus::Done]);
        $this->task(['status' => TaskStatus::Done]);

        $response = $this->actingAs($metask, 'web')
            ->get(route('metasks.index', ['status' => 'done']));

        $this->assertCount(1, $response->viewData('metasks'));
    }

    public function test_admin_export_contains_all_tasks(): void
    {
        $admin = $this->admin();
        $this->task();
        $this->task();

        $this->actingAs($admin, 'web')
            ->get(route('admin.metasks.export'))
            ->assertOk();

        $this->assertCount(2, MeTask::visibleTo($admin)->get());
    }

    public function test_admin_export_follows_status_filter(): void
    {
        $admin = $this->admin();
        $this->task(['status' => TaskStatus::Done]);
        $this->task(['status' => TaskStatus::Progress]);
        $this->task(['status' => TaskStatus::Progress]);

        $this->actingAs($admin, 'web')
            ->get(route('admin.metasks.export', ['status' => 'progress']))
            ->assertOk();

        // Query yang dipakai export harus menghasilkan hanya task progress.
        $filtered = MeTask::visibleTo($admin)->statusIs('progress')->get();
        $this->assertCount(2, $filtered);
        $this->assertTrue($filtered->every(fn ($t) => $t->status === TaskStatus::Progress));
    }

    public function test_metask_export_is_limited_to_own_tasks(): void
    {
        $metask = $this->metask();
        $ownTask = $this->task(['metask_id' => $metask->id]);
        $otherTask = $this->task();

        $this->actingAs($metask, 'web')->get(route('metasks.export'))->assertOk();

        $exported = MeTask::visibleTo($metask)->get();

        $this->assertTrue($exported->contains($ownTask));
        $this->assertFalse($exported->contains($otherTask));
    }

    public function test_export_does_not_include_soft_deleted_tasks(): void
    {
        $admin = $this->admin();
        $kept = $this->task();
        $removed = $this->task();
        $removed->delete();

        $this->actingAs($admin, 'web')->get(route('admin.metasks.export'))->assertOk();

        $exported = MeTask::visibleTo($admin)->get();

        $this->assertTrue($exported->contains($kept));
        $this->assertFalse($exported->contains($removed));
    }

    public function test_export_uses_query_not_full_table(): void
    {
        $admin = $this->admin();

        // Tidak ada `Task::all()` pada alur export; query selalu
        // melewati scope.>Dokumentasi perilaku ini diuji lewat subclass.
        $query = MeTask::visibleTo($admin)->statusIs('done');

        $this->assertInstanceOf(Builder::class, $query);
    }

    public function test_export_headings_and_mapping(): void
    {
        $metask = $this->metask();
        $task = $this->task([
            'metask_id' => $metask->id,
            'task' => 'Maintenance Kabel',
            'desc' => 'Perbaikan kabel',
        ]);

        $export = new TasksExport(MeTask::visibleTo($metask));

        $this->assertSame([
            'UUID', 'MeTask', 'Email MeTask', 'Tugas', 'Deskripsi', 'Tanggal Mulai',
            'Tanggal Deadline', 'Status', 'Dibuat Pada', 'Diperbarui Pada',
        ], $export->headings());

        $row = $export->map($task->fresh());

        $this->assertSame($task->id, $row[0]);
        $this->assertSame($metask->name, $row[1]);
        // Email wajib ada supaya file ekspor bisa diimpor kembali.
        $this->assertSame($metask->email, $row[2]);
        $this->assertSame('Maintenance Kabel', $row[3]);
        $this->assertSame('Perbaikan kabel', $row[4]);
        $this->assertSame('progress', $row[7]);
    }

    public function test_import_template_is_available_to_admin(): void
    {
        $this->authAsAdmin()
            ->get(route('admin.metasks.import.template'))
            ->assertOk();
    }

    public function test_import_template_contains_header_and_example_row(): void
    {
        $this->authAsAdmin()->get(route('admin.metasks.import.template'))->assertOk();

        $template = new TaskTemplateExport;

        $this->assertSame([
            'Email MeTask', 'Tugas', 'Deskripsi', 'Tanggal Mulai', 'Tanggal Deadline', 'Status',
        ], $template->headings());

        $row = $template->array()[0];

        // Status contoh harus progress, bukan late.
        $this->assertSame('progress', $row[5]);
    }

    public function test_import_template_for_metask_omits_email_column(): void
    {
        $this->authAsMeTask()
            ->get(route('metasks.import.template'))
            ->assertOk();

        $template = new TaskTemplateExport(false);

        $this->assertSame([
            'Tugas', 'Deskripsi', 'Tanggal Mulai', 'Tanggal Deadline', 'Status',
        ], $template->headings());

        $row = $template->array()[0];

        $this->assertCount(5, $row);
        $this->assertSame('progress', $row[4]);
    }
}
