<?php

namespace App\Http\Controllers;

use App\Models\SunnahDaily;
use App\Models\Karyawan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Pagination\LengthAwarePaginator;
use Carbon\Carbon;

class SunnahController extends Controller
{
    // Dashboard Karyawan - 7SPS
    public function dashboard(Request $request)
    {
        $user = Auth::user();
        $today = Carbon::today();
        $yesterday = Carbon::yesterday();
        $minDate = $today->copy()->subDays(6); // Masa tenggang 7 hari terakhir (H-6 s/d hari ini)
        $month = Carbon::now()->month;
        $year = Carbon::now()->year;

        // Karyawan boleh mengisi/melihat checklist untuk 7 hari terakhir (H-6 s/d hari ini)
        $selectedDate = $today;
        if ($request->filled('tanggal')) {
            try {
                $requested = Carbon::parse($request->input('tanggal'))->startOfDay();
                if ($requested->betweenIncluded($minDate, $today)) {
                    $selectedDate = $requested;
                }
            } catch (\Throwable $e) {
                // Abaikan tanggal tidak valid, tetap pakai hari ini
            }
        }

        // Susun daftar 7 hari terakhir (dari H-6 sampai Hari Ini) untuk tombol pemilih tanggal
        $availableDates = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = $today->copy()->subDays($i);
            $availableDates[] = [
                'date' => $d,
                'iso' => $d->format('Y-m-d'),
                'is_today' => $d->isSameDay($today),
                'is_yesterday' => $d->isSameDay($yesterday),
                'label' => $d->isSameDay($today)
                    ? 'Hari Ini'
                    : ($d->isSameDay($yesterday) ? 'Kemarin' : $d->locale('id')->isoFormat('ddd, D MMM')),
            ];
        }

        $todayData = SunnahDaily::where('karyawan_id', $user->id)
            ->whereDate('tanggal', $selectedDate)
            ->first();

        $monthlyData = SunnahDaily::where('karyawan_id', $user->id)
            ->whereMonth('tanggal', $month)
            ->whereYear('tanggal', $year)
            ->orderBy('tanggal', 'desc')
            ->get();

        $totalPoin = $monthlyData->sum('total_poin');
        $poinConfig = SunnahDaily::getPoinConfig();
        $sholatWajibKeys = SunnahDaily::getSholatWajibKeys();

        $statistik = [
            'total_hari' => $monthlyData->count(),
            'total_poin' => $totalPoin,
            'rata_rata' => $monthlyData->count() > 0 ? round($totalPoin / $monthlyData->count(), 1) : 0,
            'tertinggi' => $monthlyData->max('total_poin') ?? 0,
        ];

        $last30Days = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i);
            $data = SunnahDaily::where('karyawan_id', $user->id)
                ->whereDate('tanggal', $date)
                ->first();

            $last30Days[] = [
                'iso' => $date->format('Y-m-d'),
                'tanggal' => $date->format('d/m'),
                'poin' => $data ? $data->total_poin : 0,
                'status' => $data ? $data->status_label : 'Belum',
            ];
        }

        return view('karyawan.sunnah.dashboard', compact(
            'todayData',
            'monthlyData',
            'totalPoin',
            'poinConfig',
            'sholatWajibKeys',
            'statistik',
            'last30Days',
            'month',
            'year',
            'today',
            'yesterday',
            'minDate',
            'availableDates',
            'selectedDate'
        ));
    }

    // Simpan checklist harian (langsung tersimpan tanpa modal konfirmasi)
    public function saveDaily(Request $request)
    {
        try {
            $user = Auth::user();
            $today = Carbon::today();
            $minDate = $today->copy()->subDays(6); // Masa tenggang 7 hari terakhir (H-6 s/d hari ini)

            $config = SunnahDaily::getPoinConfig();
            $fields = array_keys($config);

            $request->validate([
                'field_name' => 'required|string|in:' . implode(',', $fields),
                'tanggal' => 'nullable|date',
            ]);

            // Karyawan hanya boleh mengisi untuk 7 hari terakhir (H-6 s/d hari ini)
            $tanggal = $today;
            if ($request->filled('tanggal')) {
                $parsed = Carbon::parse($request->input('tanggal'))->startOfDay();
                if ($parsed->betweenIncluded($minDate, $today)) {
                    $tanggal = $parsed;
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'Checklist hanya dapat diisi untuk 7 hari terakhir (termasuk hari ini).',
                    ], 422);
                }
            }

            $fieldName = $request->input('field_name');
            $fieldValue = $request->boolean($fieldName);

            // Ambil atau buat record untuk tanggal terpilih
            $sunnah = SunnahDaily::firstOrNew([
                'karyawan_id' => $user->id,
                'tanggal' => $tanggal->format('Y-m-d'),
            ]);

            // Jika record baru, set default semua field false
            if (!$sunnah->exists) {
                foreach ($fields as $field) {
                    $sunnah->$field = false;
                }
                $jamaahFields = ['sholat_subuh_berjamaah', 'sholat_zuhur_berjamaah', 'sholat_asar_berjamaah', 'sholat_maghrib_berjamaah', 'sholat_isya_berjamaah'];
                foreach ($jamaahFields as $jf) {
                    $sunnah->$jf = false;
                }
            }

            // Cek jika sudah approved
            if ($sunnah->exists && $sunnah->status_approval === 'approved') {
                return response()->json([
                    'success' => false,
                    'message' => 'Data tanggal ini sudah disetujui HR dan tidak dapat diubah lagi.',
                ], 403);
            }

            // Update field yang dikirim
            $sunnah->$fieldName = $fieldValue;
            $sunnah->karyawan_id = $user->id;
            $sunnah->tanggal = $tanggal->format('Y-m-d');

            // Cek apakah field ini adalah sholat wajib yang memiliki opsi berjamaah
            if (isset($config[$fieldName]) && ($config[$fieldName]['has_jamaah'] ?? false)) {
                $jamaahKey = $fieldName . '_berjamaah';
                if ($request->has($jamaahKey)) {
                    $sunnah->$jamaahKey = $request->boolean($jamaahKey);
                } elseif (!$fieldValue) {
                    // Jika checklist sholat dibatalkan, otomatis batalkan status berjamaahnya juga
                    $sunnah->$jamaahKey = false;
                }
            }

            // Hitung total poin dari semua checklist
            $currentData = [];
            foreach ($fields as $field) {
                $currentData[$field] = (bool) $sunnah->$field;
            }
            $jamaahFields = ['sholat_subuh_berjamaah', 'sholat_zuhur_berjamaah', 'sholat_asar_berjamaah', 'sholat_maghrib_berjamaah', 'sholat_isya_berjamaah'];
            foreach ($jamaahFields as $jf) {
                $currentData[$jf] = (bool) $sunnah->$jf;
            }

            $oldPoin = $sunnah->total_poin ?? 0;
            $newPoin = SunnahDaily::calculateTotalPoin($currentData);
            $sunnah->total_poin = $newPoin;

            // Jika status masih pending atau null, set ke pending
            if (!$sunnah->status_approval || $sunnah->status_approval === '') {
                $sunnah->status_approval = 'pending';
            }

            $sunnah->save();
            $sunnah->refresh();

            // Kirim response dengan data yang diperlukan untuk update UI
            return response()->json([
                'success' => true,
                'message' => 'Checklist berhasil disimpan',
                'data' => [
                    'total_poin' => $sunnah->total_poin,
                    'poin_sholat_wajib' => $sunnah->poin_sholat_wajib,
                    'jumlah_sholat_berjamaah' => $sunnah->jumlah_sholat_berjamaah,
                    'tanggal' => $sunnah->tanggal->format('Y-m-d'),
                    'status' => $sunnah->status_label,
                    'status_approval' => $sunnah->status_approval,
                    'old_poin' => $oldPoin,
                    'new_poin' => $newPoin,
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server: ' . $e->getMessage(),
            ], 500);
        }
    }

    // HR View - Monitoring 7SPS
    public function index(Request $request)
    {
        $query = SunnahDaily::with('karyawan');

        // Filter berdasarkan rentang tanggal (dari - sampai)
        $startDate = $request->filled('start_date') ? Carbon::parse($request->start_date)->startOfDay() : null;
        $endDate = $request->filled('end_date') ? Carbon::parse($request->end_date)->endOfDay() : null;

        if ($startDate && $endDate) {
            $query->whereBetween('tanggal', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')]);
        } elseif ($startDate) {
            $query->whereDate('tanggal', '>=', $startDate->format('Y-m-d'));
        } elseif ($endDate) {
            $query->whereDate('tanggal', '<=', $endDate->format('Y-m-d'));
        } else {
            // Default: bulan berjalan
            $month = $request->filled('month') ? $request->month : date('m');
            $year = $request->filled('year') ? $request->year : date('Y');
            $query->whereMonth('tanggal', $month)->whereYear('tanggal', $year);
        }

        if ($request->filled('karyawan_id')) {
            $query->where('karyawan_id', $request->karyawan_id);
        }

        if ($request->filled('status')) {
            $query->where('status_approval', $request->status);
        }

        if ($request->filled('divisi')) {
            $divisi = $request->input('divisi');
            $query->whereHas('karyawan', function ($q) use ($divisi) {
                $q->where('divisi', $divisi);
            });
        }

        if ($request->filled('jenis_kelamin')) {
            $jk = $request->input('jenis_kelamin');
            $query->whereHas('karyawan', function ($q) use ($jk) {
                $q->whereRaw('LOWER(jenis_kelamin) = ?', [strtolower($jk)]);
            });
        }

        // Ambil seluruh data (tanpa limit) untuk statistik & ranking divisi
        $allSunnahData = (clone $query)->orderBy('tanggal', 'desc')->get();

        $statistik = [
            'total' => $allSunnahData->count(),
            'pending' => $allSunnahData->where('status_approval', 'pending')->count(),
            'approved' => $allSunnahData->where('status_approval', 'approved')->count(),
            'rejected' => $allSunnahData->where('status_approval', 'rejected')->count(),
            'total_poin' => $allSunnahData->sum('total_poin'),
        ];

        // Daftar semua ID yang memenuhi syarat approval (30 hari terakhir) di seluruh halaman filter aktif
        $batasWaktuApproval = Carbon::today()->subDays(29)->startOfDay();
        $allSelectableIds = $allSunnahData
            ->filter(function ($item) use ($batasWaktuApproval) {
                return Carbon::parse($item->tanggal)->greaterThanOrEqualTo($batasWaktuApproval);
            })
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();

        // Data yang ditampilkan di tabel dipaginasi 10 data per halaman
        $sunnahData = (clone $query)
            ->orderBy('tanggal', 'desc')
            ->paginate(10)
            ->withQueryString();

        // Pengelompokan berdasarkan divisi karyawan
        $groupedData = collect($sunnahData->items())
            ->groupBy(function ($item) {
                return $item->karyawan->divisi ?? 'Tanpa Divisi';
            })
            ->sortKeys();

        $karyawans = Karyawan::orderBy('nama_lengkap')->get();

        $divisiList = Karyawan::query()
            ->whereNotNull('divisi')
            ->where('divisi', '!=', '')
            ->distinct()
            ->orderBy('divisi')
            ->pluck('divisi');

        // Default values untuk filter date
        $defaultStartDate = Carbon::now()->startOfMonth()->format('Y-m-d');
        $defaultEndDate = Carbon::now()->endOfMonth()->format('Y-m-d');

        return view('hr.sunnah.index', compact(
            'groupedData',
            'karyawans',
            'statistik',
            'divisiList',
            'sunnahData',
            'allSelectableIds',
            'startDate',
            'endDate',
            'defaultStartDate',
            'defaultEndDate'
        ));
    }

    // HR View - Rekap Bulanan per Karyawan
    public function rekapBulanan(Request $request)
    {
        $month = $request->input('month', date('m'));
        $year = $request->input('year', date('Y'));
        $filterSudahMengisi = $request->input('sudah_mengisi', false);

        // Ambil seluruh rekap
        $rekapAll = SunnahDaily::rekapPerKaryawan($month, $year);

        // Filter hanya yang sudah mengisi (total_hari > 0)
        if ($filterSudahMengisi) {
            $rekapAll = $rekapAll->filter(function ($item) {
                return $item['total_hari'] > 0;
            });
        }

        $totalPoinBulanan = $rekapAll->sum('total_poin');
        $totalKaryawanAktif = $rekapAll->where('total_hari', '>', 0)->count();
        $totalKaryawan = $rekapAll->count();

        // Paginasi manual 10 data per halaman
        $perPage = 10;
        $currentPage = LengthAwarePaginator::resolveCurrentPage() ?: 1;
        $items = $rekapAll->forPage($currentPage, $perPage)->values();

        $rekap = new LengthAwarePaginator(
            $items,
            $rekapAll->count(),
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        return view('hr.sunnah.rekap', compact(
            'rekap',
            'month',
            'year',
            'totalPoinBulanan',
            'totalKaryawanAktif',
            'totalKaryawan',
            'filterSudahMengisi'
        ));
    }

    // HR View - Rekapitulasi Karyawan Berdasarkan Jenis Kelamin
    public function rekapitulasiKaryawan(Request $request)
    {
        $month = $request->input('month', date('m'));
        $year = $request->input('year', date('Y'));

        // Ambil rekap per karyawan
        $rekapAll = SunnahDaily::rekapPerKaryawan($month, $year);

        // Ambil data karyawan (yang belum resign) dengan join jenis_kelamin
        $karyawans = Karyawan::where('is_resigned', false)->get();
        $karyawanGenderMap = $karyawans->pluck('jenis_kelamin', 'id');

        // Filter by gender if requested
        $filterGender = $request->input('jenis_kelamin', '');

        // Gabungkan data rekap dengan jenis kelamin
        $rekapWithGender = $rekapAll->map(function ($item) use ($karyawanGenderMap) {
            $item['jenis_kelamin'] = $karyawanGenderMap->get($item['karyawan_id'], 'Tidak Diketahui');
            return $item;
        });

        // Filter Laki-laki dan Perempuan (case-insensitive)
        $lakiLaki = $rekapWithGender->filter(function ($item) {
            return strtolower($item['jenis_kelamin'] ?? '') === 'laki-laki';
        })->values();
        $perempuan = $rekapWithGender->filter(function ($item) {
            return strtolower($item['jenis_kelamin'] ?? '') === 'perempuan';
        })->values();

        // Apply gender filter if requested
        if ($filterGender === 'Laki-laki') {
            $perempuan = collect();
        } elseif ($filterGender === 'Perempuan') {
            $lakiLaki = collect();
        }

        // Statistik Laki-laki
        $totalLakiLaki = $lakiLaki->count();
        $totalPoinLakiLaki = $lakiLaki->sum('total_poin');
        $rataRataLakiLaki = $totalLakiLaki > 0 ? round($totalPoinLakiLaki / $totalLakiLaki, 1) : 0;
        $topLakiLaki = $lakiLaki->sortByDesc('total_poin')->first();

        // Statistik Perempuan
        $totalPerempuan = $perempuan->count();
        $totalPoinPerempuan = $perempuan->sum('total_poin');
        $rataRataPerempuan = $totalPerempuan > 0 ? round($totalPoinPerempuan / $totalPerempuan, 1) : 0;
        $topPerempuan = $perempuan->sortByDesc('total_poin')->first();

        // Statistik Umum
        $totalKaryawan = $totalLakiLaki + $totalPerempuan;
        $totalPoinSemua = $totalPoinLakiLaki + $totalPoinPerempuan;

        return view('hr.sunnah.rekapitulasi-karyawan', compact(
            'month',
            'year',
            'lakiLaki',
            'perempuan',
            'totalLakiLaki',
            'totalPoinLakiLaki',
            'rataRataLakiLaki',
            'topLakiLaki',
            'totalPerempuan',
            'totalPoinPerempuan',
            'rataRataPerempuan',
            'topPerempuan',
            'totalKaryawan',
            'totalPoinSemua'
        ));
    }

    // HR View - Rekap Divisi (Menu Terpisah)
    public function rekapDivisi(Request $request)
    {
        $startDate = $request->filled('start_date') ? Carbon::parse($request->start_date)->startOfDay() : Carbon::now()->startOfMonth();
        $endDate = $request->filled('end_date') ? Carbon::parse($request->end_date)->endOfDay() : Carbon::now()->endOfMonth();

        $divisiRanking = SunnahDaily::rekapPerDivisiByDateRange($startDate, $endDate);

        return view('hr.sunnah.rekap-divisi', compact(
            'divisiRanking',
            'startDate',
            'endDate'
        ));
    }

    // HR Detail
    public function detail($id)
    {
        $sunnah = SunnahDaily::with('karyawan')->findOrFail($id);
        $poinConfig = SunnahDaily::getPoinConfig();
        $sholatWajibKeys = SunnahDaily::getSholatWajibKeys();
        return view('hr.sunnah.detail', compact('sunnah', 'poinConfig', 'sholatWajibKeys'));
    }

    // HR Approve/Reject (satuan)
    public function approve(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:approved,rejected,pending',
            'catatan_hr' => 'nullable|string',
        ]);

        $sunnah = SunnahDaily::findOrFail($id);

        // Cek apakah data masih dalam periode 1 BULAN terakhir (diubah dari 1 minggu)
        $tanggalData = Carbon::parse($sunnah->tanggal);
        $batasWaktu = Carbon::today()->subDays(29)->startOfDay(); // 30 hari (1 bulan)

        if ($tanggalData->lessThan($batasWaktu)) {
            return redirect()->route('hr.sunnah.index')
                ->with('error', 'Approval hanya dapat dilakukan untuk data 1 bulan terakhir! Data tanggal ' . $tanggalData->format('d-m-Y') . ' sudah melewati batas waktu approval.');
        }

        $sunnah->status_approval = $request->status;
        $sunnah->catatan_hr = $request->catatan_hr;
        $sunnah->save();

        $statusLabel = $request->status === 'approved' ? 'Disetujui' : ($request->status === 'rejected' ? 'Ditolak' : 'Menunggu');

        return redirect()->route('hr.sunnah.index')
            ->with('success', "Status approval berhasil diubah menjadi {$statusLabel}");
    }

    // HR Approve/Reject (bulk)
    public function bulkApprove(Request $request)
    {
        if (!$request->filled('ids') && $request->filled('ids_json')) {
            $decoded = json_decode((string) $request->input('ids_json'), true);
            if (is_array($decoded)) {
                $request->merge(['ids' => $decoded]);
            }
        }

        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:sunnah_daily,id',
            'target_status' => 'required|in:approved,rejected,pending',
            'catatan_hr' => 'nullable|string',
        ]);

        $ids = $request->input('ids');

        $dataToUpdate = SunnahDaily::whereIn('id', $ids)->get();
        $batasWaktu = Carbon::today()->subDays(29)->startOfDay(); // 30 hari (1 bulan)

        $validIds = [];
        $expiredTanggal = [];

        foreach ($dataToUpdate as $data) {
            $tanggalData = Carbon::parse($data->tanggal);
            if ($tanggalData->greaterThanOrEqualTo($batasWaktu)) {
                $validIds[] = $data->id;
            } else {
                $expiredTanggal[] = $tanggalData->format('d-m-Y');
            }
        }

        if (empty($validIds)) {
            return redirect()->route('hr.sunnah.index')
                ->with('error', 'Tidak ada data yang dapat di-approve karena semua data sudah melewati batas waktu approval (1 bulan terakhir).');
        }

        $warningMessage = '';
        if (!empty($expiredTanggal)) {
            $warningMessage = ' ' . count($expiredTanggal) . ' data tidak dapat di-approve karena sudah melewati batas waktu (tanggal ' . implode(', ', array_unique($expiredTanggal)) . ').';
        }

        $jumlah = SunnahDaily::whereIn('id', $validIds)
            ->update([
                'status_approval' => $request->input('target_status'),
                'catatan_hr' => $request->input('catatan_hr'),
            ]);

        $statusLabelMap = [
            'approved' => 'Disetujui',
            'rejected' => 'Ditolak',
            'pending' => 'Menunggu',
        ];
        $statusLabel = $statusLabelMap[$request->input('target_status')];

        return redirect()->route('hr.sunnah.index')
            ->with('success', "{$jumlah} data berhasil diubah menjadi {$statusLabel} secara massal." . $warningMessage);
    }
}