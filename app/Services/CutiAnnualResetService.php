<?php

namespace App\Services;

use App\Models\Cuti;
use App\Models\CutiPolicy;
use App\Models\Karyawan;
use App\Models\SystemSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CutiAnnualResetService
{
    /**
     * Reset kuota Cuti Tahunan untuk seluruh karyawan aktif pada tahun target.
     * - Tidak menyentuh jenis cuti lain (Melahirkan, Umroh/Haji, Menikah, Keguguran, Meninggal).
     * - Tidak menghapus riwayat pengajuan cuti tahun sebelumnya.
     * - Memperhitungkan jika sudah ada pengajuan Cuti Tahunan (pending/approved) di tahun target.
     */
    public function resetForYear(int $year, string $triggeredBy = 'scheduler'): array
    {
        $karyawans = Karyawan::where('is_resigned', false)->orderBy('nama_lengkap')->get();
        $processed = 0;

        DB::transaction(function () use ($karyawans, $year, &$processed) {
            foreach ($karyawans as $karyawan) {
                $usedInYear = (int) Cuti::pengajuan()
                    ->where('karyawan_id', $karyawan->id)
                    ->where('jenis_cuti', 'Cuti Tahunan')
                    ->whereIn('status', ['pending', 'approved'])
                    ->whereYear('tanggal_mulai', $year)
                    ->get()
                    ->sum('durasi');

                $jatah = CutiPolicy::kuotaFor($karyawan, $year, 'Cuti Tahunan');
                $sisa = max(0, $jatah - $usedInYear);

                $kuota = Cuti::findKuota($karyawan->id, 'Cuti Tahunan');
                if ($kuota) {
                    $kuota->update([
                        'jatah_cuti' => $jatah,
                        'cuti_digunakan' => $usedInYear,
                        'sisa_cuti' => $sisa,
                        'status' => 'approved',
                    ]);
                } else {
                    Cuti::create([
                        'karyawan_id' => $karyawan->id,
                        'jenis_cuti' => 'Cuti Tahunan',
                        'jatah_cuti' => $jatah,
                        'sisa_cuti' => $sisa,
                        'cuti_digunakan' => $usedInYear,
                        'status' => 'approved',
                        'tanggal_pengajuan' => Carbon::now('Asia/Jakarta'),
                    ]);
                }

                $processed++;
            }
        });

        $now = Carbon::now('Asia/Jakarta');

        SystemSetting::updateOrCreate(
            ['key' => 'cuti_tahunan_last_reset_year'],
            ['value' => (string) $year, 'group' => 'cuti', 'description' => 'Tahun terakhir reset kuota Cuti Tahunan']
        );
        SystemSetting::updateOrCreate(
            ['key' => 'cuti_tahunan_last_reset_at'],
            ['value' => $now->format('Y-m-d H:i:s'), 'group' => 'cuti', 'description' => 'Waktu terakhir reset kuota Cuti Tahunan']
        );
        SystemSetting::updateOrCreate(
            ['key' => 'cuti_tahunan_last_reset_by'],
            ['value' => $triggeredBy, 'group' => 'cuti', 'description' => 'Pemicu terakhir reset kuota Cuti Tahunan']
        );
        SystemSetting::updateOrCreate(
            ['key' => 'cuti_tahunan_last_reset_count'],
            ['value' => (string) $processed, 'group' => 'cuti', 'description' => 'Jumlah karyawan pada reset kuota Cuti Tahunan terakhir']
        );

        return [
            'year' => $year,
            'processed' => $processed,
            'reset_at' => $now->format('d/m/Y H:i:s'),
            'triggered_by' => $triggeredBy,
        ];
    }

    public function getLastResetInfo(): array
    {
        return [
            'year' => SystemSetting::where('key', 'cuti_tahunan_last_reset_year')->value('value'),
            'at' => SystemSetting::where('key', 'cuti_tahunan_last_reset_at')->value('value'),
            'by' => SystemSetting::where('key', 'cuti_tahunan_last_reset_by')->value('value'),
            'count' => SystemSetting::where('key', 'cuti_tahunan_last_reset_count')->value('value'),
        ];
    }
}
