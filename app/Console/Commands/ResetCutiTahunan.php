<?php

namespace App\Console\Commands;

use App\Services\CutiAnnualResetService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ResetCutiTahunan extends Command
{
    protected $signature = 'cuti:reset-tahunan {--year= : Tahun target reset kuota Cuti Tahunan}';

    protected $description = 'Reset kuota Cuti Tahunan seluruh karyawan aktif menjadi 12 hari setiap awal tahun (1 Januari)';

    public function handle(CutiAnnualResetService $service): int
    {
        $year = (int) ($this->option('year') ?: Carbon::now('Asia/Jakarta')->year);
        $result = $service->resetForYear($year, 'Otomatis (Scheduler 1 Januari)');

        $this->info("Reset kuota Cuti Tahunan {$result['year']} selesai: {$result['processed']} karyawan aktif diperbarui.");

        return self::SUCCESS;
    }
}
