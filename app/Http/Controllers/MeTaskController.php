<?php

namespace App\Http\Controllers;

use App\Enums\TaskStatus;
use App\Exports\TasksExport;
use App\Exports\TaskTemplateExport;
use App\Http\Requests\BulkDeleteMeTasksRequest;
use App\Http\Requests\ExportMeTasksRequest;
use App\Http\Requests\ImportMeTasksRequest;
use App\Http\Requests\RestoreMeTaskRequest;
use App\Http\Requests\StoreMeTaskRequest;
use App\Http\Requests\UpdateMeTaskRequest;
use App\Http\Requests\UpdateMeTaskStatusRequest;
use App\Imports\TasksImport;
use App\Models\MeTask;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;

class MeTaskController extends Controller
{
    /**
     * Halaman daftar task. Query yang sama dipakai oleh export agar hasil
     * export konsisten dengan filter dan urutan yang sedang aktif.
     */
    public function index(Request $request): View
    {
        $status = $this->validateStatusFilter($request);
        $department = $this->validateDepartmentFilter($request);

        $base = fn () => $this->visibleTasks($request->user());
        $scoped = fn () => $base()->statusIs($status)->departmentIs($department);

        $overdueIds = $scoped()->awaitingScheduler()->pluck('id')->all();

        $metasks = $scoped()
            ->byWorkPriority()
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('metasks.index', [
            'metasks' => $metasks,
            'status' => $status,
            'department' => $department,
            'departments' => $this->availableDepartments(),
            'isAdmin' => $this->isAdmin(),
            // `lateCount` = sudah ditandai scheduler (global, bukan terfilter).
            // `pendingLateCount` = seluruh progress yang lewat deadline
            //   (isi kelompok 4, sumber hitungan mundur).
            // `schedulerDownCount` = yang lewat MELAMPIUI jendela penandaan
            //   dan masih progress - satu-satunya kondisi yang benar-benar
            //   berarti 'scheduler tidak jalan'. Kalau ini memakai
            //   `pendingLateCount`, setiap task yang baru lewat deadline akan
            //   memicu peringatan palsu.
            'lateCount' => $base()->statusLate()->count(),
            // Jumlah per status untuk baris filter. Gunakan $base() supaya
            // angka tidak berubah saat filter status aktif.
            'statusCounts' => $this->statusCounts($base()),
            'pendingLateCount' => $base()->awaitingScheduler()->count(),
            'schedulerDownCount' => $base()->overdueProgress()->count(),
            'archiveGraceDays' => $this->archiveGraceDays(),
            // Acuan waktu untuk counter, supaya benar sejak frame pertama.
            'serverNowIso' => now()->toIso8601String(),
            // Daftar id yang sedang menunggu penandaan. Disuntik ke store
            // saat render supaya ticker tahu task mana yang "pernah overdue"
            // - tanpa itu, task berdeadline depan ikut berubah jadi badge
            // Terlambat begitu polling pertama selesai.
            'overdueIds' => $overdueIds,
        ]);
    }

    /**
     * Halaman Sampah: task yang sudah soft-delete. Hanya admin.
     *
     * Memakai `trashed()` (onlyTrashed) karena `findVisibleTask()` tidak
     * pernah menemukan task terhapus - global scope SoftDeletes
     * mengecualikannya.
     */
    public function trashed(): View
    {
        abort_unless($this->isAdmin(), 403);

        $metasks = MeTask::query()
            ->trashed()
            ->with(['metask:id,name', 'deletedBy:id,name'])
            ->latest('deleted_at')
            ->paginate(25);

        return view('metasks.trash', [
            'metasks' => $metasks,
            'archiveGraceDays' => $this->archiveGraceDays(),
            // Tanpa polling di halaman ini: yang dibutuhkan hanya acuan
            // waktu server untuk menghitung "terlambat 2 hari 3 jam".
            'serverNowIso' => now()->toIso8601String(),
        ]);
    }

    /**
     * Form pemulihan task: ganti tanggal, lalu pulihkan.
     */
    public function restoreForm(string $task): View
    {
        abort_unless($this->isAdmin(), 403);

        $model = MeTask::query()->trashed()->findOrFail($task);

        return view('metasks.restore', [
            'task' => $model,
            // Tanggal usul sengaja di masa depan supaya form langsung valid.
            // Deadline lama tidak dipakai karena nilainya sudah lewat.
            'suggestedStart' => now(),
            'suggestedDeadline' => $model->deadline->gt(now())
                ? $model->deadline
                : now()->addDays($this->archiveGraceDays()),
        ]);
    }

    /**
     * Pulihkan task yang sudah soft-delete, dengan tanggal baru.
     */
    public function restore(RestoreMeTaskRequest $request, string $task): RedirectResponse
    {
        abort_unless($this->isAdmin(), 403);

        MeTask::query()
            ->trashed()
            ->findOrFail($task)
            ->restoreWithDates($request->taskDates());

        return redirect()
            ->route('admin.metasks.index')
            ->with('status', 'Tugas berhasil dipulihkan.');
    }

    public function create(): View
    {
        return view('metasks.create', [
            'metasks' => $this->assignableMetasks(),
            'task' => new MeTask,
        ]);
    }

    public function store(StoreMeTaskRequest $request): RedirectResponse
    {
        MeTask::create($request->taskAttributes());

        return redirect()
            ->route($this->routePrefix().'metasks.index')
            ->with('status', 'Tugas berhasil dibuat.');
    }

    public function edit(string $task): View
    {
        $task = $this->findVisibleTask($task);

        $this->authorizeEdit($task);

        return view('metasks.edit', [
            'task' => $task,
            'metasks' => $this->assignableMetasks(),
        ]);
    }

    public function update(UpdateMeTaskRequest $request, string $task): RedirectResponse
    {
        $task = $this->findVisibleTask($task);

        $this->authorizeEdit($task);

        $task->update($request->taskAttributes());

        // Deadline yang digeser ke masa depan membuat status `late` tidak
        // lagi benar. Dikoreksi di sini (bukan menunggu cron) supaya user
        // langsung melihat hasilnya; scheduler punya ruleset yang sama
        // sebagai pengaman untuk jalur lain.
        $task->reconcileDerivedStatus();

        return redirect()
            ->route($this->routePrefix().'metasks.index')
            ->with('status', 'Tugas berhasil diperbarui.');
    }

    /**
     * Menolak edit dari metask atas task yang sudah final.
     *
     * Disembunyikan juga di UI (tombol Edit tidak dirender), tapi disembunyikan
     * bukan pengaman - aturan ini yang benar-benar menolak. Pesannya diambil
     * dari model supaya sebab dan tampilan selalu sama.
     */
    protected function authorizeEdit(MeTask $task): void
    {
        // Non-null karena rute ini berada di balik middleware `auth`.
        /** @var User $user */
        $user = Auth::user();

        if ($task->isEditableBy($user)) {
            return;
        }

        abort(403, $task->editLockReason() ?? 'Tugas ini tidak dapat diubah.');
    }

    /**
     * Inline status update. Status `late` ditolak oleh form request.
     */
    public function status(UpdateMeTaskStatusRequest $request, string $task): RedirectResponse
    {
        $task = $this->findVisibleTask($task);

        $task->update(['status' => $request->validated('status')]);

        return back()->with('status', 'Tugas berhasil diperbarui.');
    }

    /**
     * Individual delete (soft delete) — hanya admin.
     */
    public function destroy(string $task): RedirectResponse
    {
        abort_unless($this->isAdmin(), 403);

        // `deleted_by` diisi manual delete; auto-arsip scheduler membiarkannya
        // null sehingga halaman Sampah bisa membedakan "oleh sistem".
        $model = $this->findVisibleTask($task);

        $model->forceFill(['deleted_by' => Auth::id()])->save();
        $model->delete();

        return redirect()
            ->route('admin.metasks.index')
            ->with('status', 'Tugas berhasil dihapus.');
    }

    /**
     * Bulk delete (soft delete) — hanya admin.
     */
    public function bulkDelete(BulkDeleteMeTasksRequest $request): RedirectResponse
    {
        abort_unless($this->isAdmin(), 403);

        $ids = array_values(array_unique($request->validated('ids')));

        $deleted = MeTask::visibleTo($request->user())
            ->whereKey($ids)
            ->get()
            ->each(function (MeTask $task) use ($request): void {
                $task->forceFill(['deleted_by' => $request->user()->getAuthIdentifier()])->save();
                $task->delete();
            })
            ->count();

        return redirect()
            ->route('admin.metasks.index')
            ->with('status', $deleted.' tugas berhasil dihapus.');
    }

    /**
     * Export memakai query yang sama dengan halaman list: scope ownership
     * + (id terpilih ATAU filter status aktif).
     *
     * - Bila ada baris dicentang, hanya baris itu yang diekspor.
     * - Bila tidak ada, seluruh hasil filter aktif yang diekspor.
     *
     * `ids` selalu diinterseksi dengan `visibleTo()`, sehingga metask yang
     * mengirim UUID milik metask lain hanya mendapatkan tasknya sendiri.
     */
    public function export(ExportMeTasksRequest $request)
    {
        $selectedIds = $request->selectedIds();
        $status = $this->validateStatusFilter($request);
        $department = $this->validateDepartmentFilter($request);

        $isSelected = $selectedIds !== [];

        $filename = 'medata-metasks'.($isSelected ? '-selected' : '').'-'.now()->format('Y-m-d-His').'.xlsx';

        return Excel::download(
            new TasksExport($this->exportQuery($request->user(), $selectedIds, $status, $department)),
            $filename
        );
    }

    /**
     * Membangun query export. Terpisah dari `export()` agar aturan
     * "selected menang" dapat diuji tanpa menghasilkan file.
     *
     * @param  array<int, string>  $selectedIds
     */
    public function exportQuery(?object $actor, array $selectedIds = [], ?string $status = null, ?string $department = null): Builder
    {
        $query = $this->visibleTasks($actor);

        // Selected menang: bila ada id dipilih, filter status diabaikan.
        $query = $selectedIds !== []
            ? $query->whereKey($selectedIds)
            : $query->statusIs($status)->departmentIs($department);

        // Urutan sama dengan halaman list agar isi file mencerminkan layar.
        return $query->byWorkPriority();
    }

    /**
     * Import Excel (partial success). Row invalid dilaporkan per nomor baris.
     *
     * Admin wajib mengisi email MeTask; metask selalu mengimpor untuk
     * akunnya sendiri. Aturan ini ditentukan dari aktor yang login, bukan
     * dari isi file.
     */
    public function import(ImportMeTasksRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $import = new TasksImport($actor);

        try {
            Excel::import($import, $request->file('file'));
        } catch (\Throwable $e) {
            report($e);

            return back()
                ->with('import_errors', [])
                ->with('import_failed', 'Impor gagal. Berkas harus berupa file Excel .xlsx yang valid.');
        }

        $imported = $import->imported();
        $errors = $import->errors();

        $payload = [
            'imported_count' => $imported,
            'import_errors' => $errors,
        ];

        /*
         * Umpan balik langsung. Banner "Hasil Impor" memuat rincian per baris,
         * sedangkan toast memastikan pengguna langsung tahu bahwa ada baris
         * yang gagal - termasuk saat sebagian baris lain berhasil.
         */
        if ($errors !== []) {
            $payload['import_failed'] = $imported > 0
                ? "Impor selesai. {$imported} tugas ditambahkan, ".count($errors).' baris gagal. Periksa rincian di Hasil Impor.'
                : 'Tidak ada baris yang berhasil diimpor. '.count($errors).' baris gagal. Periksa rincian di Hasil Impor.';
        } elseif ($imported > 0) {
            $payload['status'] = "Impor berhasil. {$imported} tugas baru ditambahkan.";
        }

        return back()->with($payload);
    }

    public function importTemplate(Request $request)
    {
        return Excel::download(
            new TaskTemplateExport(User::isAdminActor($request->user())),
            'medata-metask-import-template.xlsx'
        );
    }

    /**
     * Daftar metask yang dapat dipilih admin. Akun admin sengaja tidak
     * ditampilkan walaupun berada pada tabel yang sama.
     */
    protected function assignableMetasks(): ?Collection
    {
        if (! $this->isAdmin()) {
            return null;
        }

        return User::query()
            ->where('role', User::ROLE_METASK)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Base query untuk list & export. Admin melihat semua, metask
     * hanya task miliknya sendiri (server-side data isolation).
     */
    protected function visibleTasks(?object $actor): Builder
    {
        return MeTask::query()->visibleTo($actor);
    }

    /**
     * Resolusi task dengan authorization scope. Task milik orang lain
     * menghasilkan 403; task yang tidak ada atau sudah soft-deleted
     * menghasilkan 404.
     */
    protected function findVisibleTask(string $uuid): MeTask
    {
        $task = $this->visibleTasks(Auth::user())->whereKey($uuid)->first();

        if ($task !== null) {
            return $task;
        }

        // Soft-deleted task tidak tersedia pada active-task endpoint (404).
        // Task milik aktor lain yang masih aktif Forbidden (403).
        abort($this->isAdmin() ? 404 : 403);
    }

    protected function validateStatusFilter(Request $request): ?string
    {
        $status = $request->query('status');

        return in_array($status, TaskStatus::values(), true) ? $status : null;
    }

    /**
     * Filter departemen hanya untuk admin. Nilai asing dibuang supaya tidak
     * bisa dipakai untuk menyondak query.
     */
    protected function validateDepartmentFilter(Request $request): ?string
    {
        if (! $this->isAdmin()) {
            return null;
        }

        $department = trim((string) $request->query('department', ''));

        if ($department === '' || mb_strlen($department) > 100) {
            return null;
        }

        return in_array($department, $this->availableDepartments(), true) ? $department : null;
    }

    /**
     * Daftar departemen yang benar-benar ada, dipakai oleh dropdown filter.
     *
     * @return list<string>
     */
    protected function availableDepartments(): array
    {
        if (! $this->isAdmin()) {
            return [];
        }

        return User::query()
            ->whereNotNull('department')
            ->where('department', '!=', '')
            ->distinct()
            ->orderBy('department')
            ->pluck('department')
            ->all();
    }

    protected function isAdmin(): bool
    {
        /*
         * Lihat catatan yang sama di routes/web.php: facade `Auth`
         * mendeklarasikan `user()` sebagai `Authenticatable|null`, padahal
         * guard `web` memakai `App\Models\User`.
         */
        /** @var User|null $user */
        $user = Auth::user();

        return (bool) $user?->isAdmin();
    }

    /**
     * Jumlah task per status untuk baris filter.
     *
     * Semua status selalu dikembalikan (termasuk yang nol) supaya urutannya
     * stabil dan tidak bergantung pada data.
     *
     * @param  Builder<MeTask>  $query
     * @return array<string, int>
     */
    protected function statusCounts(Builder $query): array
    {
        $counts = (clone $query)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $result = [];

        foreach (TaskStatus::cases() as $case) {
            $result[$case->value] = (int) ($counts[$case->value] ?? 0);
        }

        return $result;
    }

    /**
     * Masa tenggang auto-arsip (hari), dari config.
     */
    protected function archiveGraceDays(): int
    {
        return max(0, (int) config('medata.late_archive_grace_days', 3));
    }

    /**
     * Prefix route name sesuai guard aktif.
     */
    protected function routePrefix(): string
    {
        return $this->isAdmin() ? 'admin.' : '';
    }
}
