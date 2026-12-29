<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Cuti;
use App\Models\Karyawan;
use App\Services\CutiAnnualResetService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class CutiResetController extends Controller
{
    public function __construct(private CutiAnnualResetService $resetService)
    {
    }

    public function index(Request $request)
    {
        $now = Carbon::now('Asia/Jakarta');
        $defaultYear = $now->month === 12 && $now->day >= 26 ? $now->year + 1 : $now->year;
        $selectedYear = (int) $request->input('year', $defaultYear);

        $karyawans = Karyawan::where('is_resigned', false)
            ->orderBy('nama_lengkap')
            ->get();

        $kuotaMap = Cuti::kuota()
            ->where('jenis_cuti', 'Cuti Tahunan')
            ->get()
            ->keyBy('karyawan_id');

        $rows = $karyawans->map(function ($k) use ($kuotaMap) {
            $kuota = $kuotaMap->get($k->id);
            return [
                'id' => $k->id,
                'kode_pegawai' => $k->kode_pegawai ?? '-',
                'nama_lengkap' => $k->nama_lengkap,
                'divisi' => $k->divisi ?? '-',
                'jatah_cuti' => $kuota ? (int) $kuota->jatah_cuti : null,
                'cuti_digunakan' => $kuota ? (int) $kuota->cuti_digunakan : null,
                'sisa_cuti' => $kuota ? (int) $kuota->sisa_cuti : null,
                'updated_at' => $kuota && $kuota->updated_at ? $kuota->updated_at->format('d/m/Y H:i') : '-',
            ];
        });

        $stats = [
            'total_karyawan' => $rows->count(),
            'sudah_12_penuh' => $rows->filter(fn ($r) => $r['jatah_cuti'] === 12 && $r['sisa_cuti'] === 12)->count(),
            'sudah_terpakai' => $rows->filter(fn ($r) => ($r['cuti_digunakan'] ?? 0) > 0)->count(),
            'belum_ada_kuota' => $rows->filter(fn ($r) => $r['jatah_cuti'] === null)->count(),
        ];

        $lastReset = $this->resetService->getLastResetInfo();

        return view('superadmin.secret-cuti-reset', compact('rows', 'stats', 'lastReset', 'selectedYear', 'now'));
    }

    public function run(Request $request)
    {
        $request->validate([
            'year' => 'required|integer|min:2025|max:2100',
        ]);

        $year = (int) $request->input('year');
        $result = $this->resetService->resetForYear($year, 'Manual (Root Super Admin)');

        return redirect()
            ->route('superadmin.secret.cuti-reset', ['year' => $year])
            ->with('success', "Kuota Cuti Tahunan {$result['year']} berhasil direset menjadi 12 hari untuk {$result['processed']} karyawan aktif.");
    }
}
