<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Models\MeTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_admin_dashboard_shows_stats_for_all_tasks(): void
    {
        $admin = $this->admin();

        MeTask::factory()->count(2)->create(['status' => TaskStatus::Progress]);
        MeTask::factory()->create(['status' => TaskStatus::Done]);
        MeTask::factory()->create(['status' => TaskStatus::Late]);
        MeTask::factory()->create(['status' => TaskStatus::Canceled]);

        $response = $this->actingAs($admin, 'web')->get(route('admin.dashboard'));

        $response->assertOk();

        $stats = $response->viewData('stats');

        $this->assertSame(5, $stats['total']);
        $this->assertSame(2, $stats['progress']);
        $this->assertSame(1, $stats['done']);
        $this->assertSame(1, $stats['late']);
    }

    public function test_metask_dashboard_only_counts_own_tasks(): void
    {
        $metask = $this->metask();

        MeTask::factory()->count(3)->create(['metask_id' => $metask->id]);
        MeTask::factory()->count(5)->create();

        $response = $this->actingAs($metask, 'web')->get(route('dashboard'));

        $response->assertOk();
        $this->assertSame(3, $response->viewData('stats')['total']);
    }

    public function test_dashboard_lists_are_limited_to_five_items(): void
    {
        $admin = $this->admin();

        MeTask::factory()->count(8)->create();

        $response = $this->actingAs($admin, 'web')->get(route('admin.dashboard'));

        $response->assertOk();
        $this->assertCount(5, $response->viewData('recentTasks'));
    }

    public function test_recent_tasks_are_ordered_newest_first(): void
    {
        Carbon::setTestNow(now()->addDays(9)->format('Y-m-d H:i:s'));
        $admin = $this->admin();

        $oldest = MeTask::factory()->create([
            'task' => 'Oldest',
            'created_at' => now()->subDays(5),
        ]);
        $newest = MeTask::factory()->create([
            'task' => 'Newest',
            'created_at' => now(),
        ]);

        $recent = $this->actingAs($admin, 'web')
            ->get(route('admin.dashboard'))
            ->viewData('recentTasks');

        $this->assertSame($newest->id, $recent->first()->id);
        $this->assertSame($oldest->id, $recent->last()->id);
    }

    public function test_approaching_deadline_window_is_three_days(): void
    {
        Carbon::setTestNow(now()->addDays(9)->format('Y-m-d H:i:s'));
        $admin = $this->admin();

        $within = MeTask::factory()->create([
            'task' => 'Due tomorrow',
            'status' => TaskStatus::Progress,
            'deadline' => now()->addDay()->format('Y-m-d H:i:s'), // +1 hari
        ]);

        $boundary = MeTask::factory()->create([
            'task' => 'Due in three days',
            'status' => TaskStatus::Progress,
            'deadline' => now()->addDays(3)->format('Y-m-d H:i:s'), // +3 hari
        ]);

        $outside = MeTask::factory()->create([
            'task' => 'Due next month',
            'status' => TaskStatus::Progress,
            'deadline' => now()->addDays(10)->format('Y-m-d H:i:s'), // +10 hari
        ]);

        $approaching = $this->actingAs($admin, 'web')
            ->get(route('admin.dashboard'))
            ->viewData('approachingTasks');

        $ids = $approaching->pluck('id');

        $this->assertTrue($ids->contains($within->id));
        $this->assertTrue($ids->contains($boundary->id));
        $this->assertFalse($ids->contains($outside->id));
    }

    public function test_late_tasks_are_not_in_approaching_deadline_list(): void
    {
        Carbon::setTestNow(now()->addDays(9)->format('Y-m-d H:i:s'));
        $admin = $this->admin();

        $lateTask = MeTask::factory()->create([
            'status' => TaskStatus::Late,
            'deadline' => now()->subDay()->format('Y-m-d H:i:s'),
        ]);

        $response = $this->actingAs($admin, 'web')->get(route('admin.dashboard'));

        $approachingIds = $response->viewData('approachingTasks')->pluck('id');
        $lateIds = $response->viewData('lateTasks')->pluck('id');

        $this->assertFalse($approachingIds->contains($lateTask->id));
        $this->assertTrue($lateIds->contains($lateTask->id));
    }

    public function test_metask_dashboard_never_shows_other_metasks_tasks(): void
    {
        $metask = $this->metask();
        $otherTask = MeTask::factory()->create([
            'task' => 'Other metask secret task',
            'status' => TaskStatus::Late,
        ]);

        $response = $this->actingAs($metask, 'web')->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('Other metask secret task');
        $this->assertCount(0, $response->viewData('lateTasks'));
    }

    public function test_guest_cannot_access_dashboard(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    }
}
