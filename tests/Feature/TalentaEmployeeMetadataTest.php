<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use App\Services\TalentaEmployeeMetadata;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TalentaEmployeeMetadataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', 'Asia/Jakarta'));
        config(['database.connections.simpeg' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('simpeg');
        DB::connection('simpeg')->statement('create table tb_jabatan (id_peg text, status_jab text, tmt_jabatan text, jabatan text, kode_jabatan text, unit_kerja text)');
        DB::connection('simpeg')->statement('create table tb_master_jabatan (kode_jabatan text, nama_jabatan text, nama_unit_kerja text, level text, lingkup text)');
    }

    protected function tearDown(): void
    {
        DB::purge('simpeg');
        parent::tearDown();
    }

    private function employee(array $position = []): User
    {
        $office = Office::where('office_code', '000000')->firstOrFail();
        $employee = User::factory()->create(['office_id' => $office->id, 'department' => 'Staf Analis Kredit dan Appraisal']);
        DB::connection('simpeg')->table('tb_jabatan')->insert(array_merge([
            'id_peg' => $employee->employee_id, 'status_jab' => 'Aktif', 'tmt_jabatan' => '2026-12-01',
            'jabatan' => 'Staf Analis Kredit dan Appraisal', 'kode_jabatan' => '7', 'unit_kerja' => '000000',
        ], $position));

        return $employee;
    }

    private function master(array $values = []): void
    {
        DB::connection('simpeg')->table('tb_master_jabatan')->insert(array_merge([
            'kode_jabatan' => '7', 'nama_jabatan' => 'Staf Analis Kredit dan Appraisal',
            'nama_unit_kerja' => 'Divisi Kredit', 'level' => 'Staf', 'lingkup' => 'KP',
        ], $values));
    }

    private function metadata(User $employee): array
    {
        return app(TalentaEmployeeMetadata::class)->read(collect([$employee]))[$employee->employee_id] ?? [];
    }

    public function test_legacy_office_code_and_whitespace_resolve_to_the_real_division_read_only(): void
    {
        $employee = $this->employee(['unit_kerja' => '000', 'jabatan' => ' Staf  Analis Kredit dan Appraisal ']);
        $this->master();
        $metadata = $this->metadata($employee);
        $this->assertSame('Divisi Kredit', $metadata['unit']);
        $this->assertSame('Staf', $metadata['level']);
        $this->assertSame('000', DB::connection('simpeg')->table('tb_jabatan')->value('unit_kerja'));
        $this->assertSame($employee->office_id, $employee->fresh()->office_id);
    }

    public function test_matching_job_code_disambiguates_duplicate_names_in_the_same_scope(): void
    {
        $employee = $this->employee(['kode_jabatan' => '007']);
        $this->master();
        $this->master(['kode_jabatan' => '8', 'nama_unit_kerja' => 'Divisi Lain']);
        $this->assertSame('Divisi Kredit', $this->metadata($employee)['unit']);
    }

    public function test_stale_job_code_does_not_select_a_different_role_or_scope(): void
    {
        $employee = $this->employee(['kode_jabatan' => '99']);
        $this->master();
        $this->master(['kode_jabatan' => '99', 'nama_jabatan' => 'Kepala Divisi', 'nama_unit_kerja' => 'Divisi Salah']);
        $this->master(['kode_jabatan' => '100', 'lingkup' => 'KC', 'nama_unit_kerja' => 'Kantor Cabang']);
        $this->assertSame('Divisi Kredit', $this->metadata($employee)['unit']);
    }

    public function test_ambiguous_divisions_remain_unknown_instead_of_using_office_type(): void
    {
        $employee = $this->employee(['kode_jabatan' => '99']);
        $this->master();
        $this->master(['kode_jabatan' => '8', 'nama_unit_kerja' => 'Divisi Lain']);
        $metadata = $this->metadata($employee);
        $this->assertArrayNotHasKey('unit', $metadata);
        $this->assertSame('Staf', $metadata['level']);
        $this->assertSame($employee->department, $metadata['job']);
    }

    public function test_position_from_another_office_is_not_used(): void
    {
        $employee = $this->employee(['unit_kerja' => '002000']);
        $this->master();
        $this->assertSame([], $this->metadata($employee));
        $date = Carbon::parse('2026-12-18', 'Asia/Jakarta');
        $filters = ['from' => $date, 'to' => $date, 'status' => ''];
        $report = app(\App\Services\TalentaAttendanceReport::class)->build(
            app(\App\Services\AdminReportService::class)->attendanceReportRows($date, $date), $filters,
        );
        $this->assertSame('—', $report['employees']->first()['unit']);
        $book = app(\App\Services\TalentaAttendanceExport::class)->build($report, $filters);
        try {
            $this->assertSame('—', $book->getActiveSheet()->getCell('D6')->getValue());
            $this->assertNotSame('—', $book->getActiveSheet()->getCell('E6')->getValue());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_confirmed_unit_fallback_is_scoped_and_yields_to_a_matching_master(): void
    {
        $employee = $this->employee(['kode_jabatan' => '92']);
        DB::connection('simpeg')->table('tb_jabatan')->where('id_peg', $employee->employee_id)->update(['id_peg' => '111-013']);
        $employee->update(['employee_id' => '111-013']);
        $this->master(['kode_jabatan' => '92', 'lingkup' => 'KC', 'nama_unit_kerja' => 'Kantor Cabang']);
        $this->assertSame('Divisi Pemasaran', $this->metadata($employee)['unit']);
        $this->assertSame('Staf', $this->metadata($employee)['level']);
        $other = $this->employee(['kode_jabatan' => '92']);
        $this->assertArrayNotHasKey('unit', $this->metadata($other));
        $this->assertArrayNotHasKey('level', $this->metadata($other));
        $this->master(['nama_unit_kerja' => 'Divisi Pemasaran Terbaru']);
        $this->assertSame('Divisi Pemasaran Terbaru', $this->metadata($employee)['unit']);
        $this->assertSame('Staf', $this->metadata($employee)['level']);
        DB::connection('simpeg')->table('tb_jabatan')->where('id_peg', '111-013')->update(['jabatan' => 'Jabatan Baru']);
        $this->assertArrayNotHasKey('unit', $this->metadata($employee));
        $this->assertArrayNotHasKey('level', $this->metadata($employee));
    }

    public function test_future_position_does_not_replace_the_effective_position(): void
    {
        $employee = $this->employee();
        $this->master();
        DB::connection('simpeg')->table('tb_jabatan')->insert([
            'id_peg' => $employee->employee_id, 'status_jab' => 'Aktif', 'tmt_jabatan' => '2026-12-25',
            'jabatan' => 'Kepala Divisi', 'kode_jabatan' => '99', 'unit_kerja' => '000000',
        ]);
        $metadata = $this->metadata($employee);
        $this->assertSame('Divisi Kredit', $metadata['unit']);
        $this->assertSame('Staf Analis Kredit dan Appraisal', $metadata['job']);
    }
}
