<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class MeDataRebrandTest extends TestCase
{
    use RefreshDatabase;

    protected string $tmpPath;

    protected function tearDown(): void
    {
        if (isset($this->tmpPath) && is_file($this->tmpPath)) {
            @unlink($this->tmpPath);
        }

        parent::tearDown();
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    protected function makeXlsx(array $rows): UploadedFile
    {
        $this->tmpPath = tempnam(sys_get_temp_dir(), 'rebrand-').'.xlsx';

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $row) {
            $sheet->fromArray($row, null, 'A'.($rowIndex + 1));
        }

        (new Xlsx($spreadsheet))->save($this->tmpPath);

        return new UploadedFile($this->tmpPath, 'metasks.xlsx', null, null, true);
    }

    public function test_route_lama_dialihkan_ke_metasks(): void
    {
        $this->get('/tasks?status=late')
            ->assertStatus(301)
            ->assertRedirect('/metasks?status=late');
    }

    public function test_header_email_lama_masih_diterima(): void
    {
        $metask = $this->metask(['email' => 'andi@medata.test']);

        $file = $this->makeXlsx([
            ['trainee_email', 'task', 'description', 'start_date', 'deadline', 'status'],
            [
                'andi@medata.test',
                'Tugas Dari File Lama',
                'Diimpor memakai header lama.',
                now()->addDay()->format('Y-m-d H:i:s'),
                now()->addDays(4)->format('Y-m-d H:i:s'),
                'progress',
            ],
        ]);

        $this->authAsAdmin()
            ->post(route('admin.metasks.import'), ['file' => $file])
            ->assertSessionHas('imported_count', 1);

        $this->assertDatabaseHas('metasks', ['task' => 'Tugas Dari File Lama']);
    }

    public function test_nama_file_ekspor_memakai_medata(): void
    {
        $response = $this->authAsAdmin()->get(route('admin.metasks.export'));

        $response->assertOk();
        $this->assertStringContainsString(
            'medata-metasks-',
            (string) $response->headers->get('content-disposition')
        );
    }
}
