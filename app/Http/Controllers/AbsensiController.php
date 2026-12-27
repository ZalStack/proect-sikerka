<?php

namespace App\Http\Controllers;

use App\Models\Absensi;
use App\Models\HariLibur;
use App\Models\Karyawan;
use App\Models\RemoteAccessViolation;
use App\Services\RemoteAccessDetectionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class AbsensiController extends Controller
{
    /**
     * Timezone resmi yang dipakai untuk SEMUA perhitungan jam absensi.
     */
    private string $officeTimezone = 'Asia/Jakarta';

    /**
     * Radius maksimum absensi dalam meter (50 meter)
     */
    private int $maxRadius = 50;

    public function __construct(private RemoteAccessDetectionService $remoteAccessDetector)
    {
    }

    /**
     * Konfigurasi titik koordinat kantor KPM.
     */
    private function getOfficeLocations(): array
    {
        return Absensi::getOfficeLocations();
    }

    /**
     * Hitung jarak antara dua koordinat dalam meter (Haversine formula)
     */
    private function haversineDistance($lat1, $lon1, $lat2, $lon2): float
    {
        return Absensi::haversineDistance($lat1, $lon1, $lat2, $lon2);
    }

    /**
     * Cek apakah lokasi (dan akurasi GPS-nya) valid untuk absensi.
     */
    private function isValidLocation($latitude, $longitude, $radius = 50, $accuracy = null, $karyawanId = null): array
    {
        return Absensi::isValidLocation($latitude, $longitude, $radius, $accuracy, $karyawanId);
    }

    /**
     * ==========================================================
     * ANTI FAKE GPS
     * ==========================================================
     * Menggabungkan sinyal dari client (browser) dan pola historis di
     * database untuk mendeteksi kemungkinan penggunaan fake GPS / lokasi palsu.
     */
    private function checkFakeGpsAttempt(int $karyawanId, float $lat, float $lng, float $accuracy, array $clientFlags, Request $request): array
    {
        $suspicion = Absensi::detectSuspiciousAttempt($karyawanId, $lat, $lng, $accuracy, $clientFlags);

        if ($suspicion['is_suspicious']) {
            Log::warning('Percobaan absensi mencurigakan (indikasi fake GPS)', [
                'karyawan_id' => $karyawanId,
                'reasons' => $suspicion['reasons'],
                'high_confidence' => $suspicion['is_high_confidence'],
                'lat' => $lat,
                'lng' => $lng,
                'accuracy' => $accuracy,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return $suspicion;
    }

    /**
     * Response standar saat absensi ditolak karena terindikasi fake GPS (high confidence).
     */
    private function rejectFakeGps(array $suspicion)
    {
        return response()->json(
            [
                'success' => false,
                'message' => 'Absensi ditolak! Sistem mendeteksi indikasi penggunaan lokasi palsu (fake GPS) pada perangkat Anda. Nonaktifkan aplikasi/mode fake GPS lalu coba lagi menggunakan lokasi GPS asli.',
                'code' => 'FAKE_GPS_DETECTED',
                'reasons' => array_map(fn($r) => Absensi::suspiciousReasonLabel($r), $suspicion['reasons']),
            ],
            403,
        );
    }

    /**
     * Response standar saat absensi ditolak karena terindikasi akses remote
     * (TeamViewer / AnyDesk / RDP dll.).
     *
     * PENTING: akun TIDAK diblokir/di-ban di sini. Pelanggaran hanya dicatat
     * dan masuk antrean review Superadmin — blokir baru diterapkan SETELAH
     * Superadmin mengonfirmasi pelanggaran (tangga 1 hari / 2 hari / permanen).
     */
    private function rejectRemoteAccess(Karyawan $user)
    {
        return response()->json(
            [
                'success' => false,
                'message' => 'Absensi ditolak! Sistem mendeteksi penggunaan akses remote desktop (TeamViewer/AnyDesk/RDP dll.) pada perangkat Anda. Pelanggaran telah dicatat dan dilaporkan ke Superadmin untuk ditinjau. Akun Anda belum diblokir selama menunggu review.',
                'code' => 'REMOTE_ACCESS_DETECTED',
                'pending_review' => true,
            ],
            403,
        );
    }

    /**
     * Gabungkan alasan kecurigaan (fake GPS + indikasi akses remote) menjadi
     * satu string maksimal 100 karakter (ukuran kolom suspicious_reason).
     */
    private function combinedSuspiciousReason(array $suspicion, bool $remoteIndication): ?string
    {
        $reasons = [];

        $formatted = $this->formatSuspiciousReason($suspicion);
        if ($formatted) {
            $reasons[] = $formatted;
        }

        if ($remoteIndication) {
            $reasons[] = RemoteAccessDetectionService::REASON_LABEL;
        }

        if (empty($reasons)) {
            return null;
        }

        return mb_substr(implode('; ', $reasons), 0, 100);
    }

    /**
     * Ubah kumpulan kode alasan kecurigaan menjadi satu string yang mudah dibaca HR.
     */
    private function formatSuspiciousReason(array $suspicion): ?string
    {
        if (empty($suspicion['reasons'])) {
            return null;
        }

        return implode('; ', array_map(fn($r) => Absensi::suspiciousReasonLabel($r), $suspicion['reasons']));
    }

    /**
     * Check-in
     */
    public function checkIn(Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'required|numeric|min:0.1|max:5000',
            'client_flags' => 'nullable|array',
            'client_flags.*' => 'nullable|string|max:100',
            'device_fingerprint' => 'nullable|array',
        ]);

        $user = Auth::user();
        $today = Carbon::today($this->officeTimezone);
        $now = Carbon::now($this->officeTimezone);
        $isHariLibur = HariLibur::isHariLibur($today);

        if ($isHariLibur) {
            $request->validate([
                'keterangan' => 'required|string|min:5|max:500',
            ], [
                'keterangan.required' => 'Keterangan jobdesk wajib diisi saat check-in di hari libur / tanggal merah.',
                'keterangan.min' => 'Keterangan jobdesk minimal 5 karakter.',
                'keterangan.max' => 'Keterangan jobdesk maksimal 500 karakter.',
            ]);
        }

        // ==========================================================
        // ANTI FAKE GPS: cek sinyal kecurangan SEBELUM validasi lokasi
        // ==========================================================
        $suspicion = $this->checkFakeGpsAttempt($user->id, (float) $request->latitude, (float) $request->longitude, (float) $request->accuracy, (array) $request->input('client_flags', []), $request);

        if ($suspicion['is_high_confidence']) {
            return $this->rejectFakeGps($suspicion);
        }

        // ==========================================================
        // ANTI REMOTE ACCESS (TeamViewer / AnyDesk / RDP dll.)
        // Risiko tinggi → tolak percobaan + catat pelanggaran (TANPA blokir akun).
        // Risiko rendah → absensi jalan, catat pelanggaran.
        // Keduanya masuk antrean review Superadmin — blokir HANYA setelah konfirmasi.
        // Dijalankan HANYA jika fitur pelanggaran_presensi aktif.
        // ==========================================================
        $remoteViolation = null;
        if (\App\Models\SystemSetting::isFeatureEnabled('pelanggaran_presensi')) {
            $remoteAssessment = $this->remoteAccessDetector->assess($request, $user, 'checkin');

            if ($remoteAssessment['risk_level'] === RemoteAccessViolation::RISK_HIGH) {
                $this->remoteAccessDetector->recordViolation($request, $user, 'checkin', $remoteAssessment);

                Log::error('Check-in ditolak: terindikasi akses remote desktop (menunggu review Superadmin)', [
                    'karyawan_id' => $user->id,
                    'signals' => array_column($remoteAssessment['signals'], 'code'),
                    'ip' => $request->ip(),
                ]);

                return $this->rejectRemoteAccess($user);
            }

            if ($remoteAssessment['risk_level'] === RemoteAccessViolation::RISK_LOW) {
                $remoteViolation = $this->remoteAccessDetector->recordViolation($request, $user, 'checkin', $remoteAssessment);
            }
        }

        $locationCheck = $this->isValidLocation((float) $request->latitude, (float) $request->longitude, $this->maxRadius, (float) $request->accuracy, $user->id);

        if (!$locationCheck['valid']) {
            Log::warning('Percobaan check-in ditolak', [
                'karyawan_id' => $user->id,
                'reason' => $locationCheck['accuracy_reason'] ?? 'out_of_radius',
                'distance' => $locationCheck['distance'],
                'accuracy' => $request->accuracy,
                'lat' => $request->latitude,
                'lng' => $request->longitude,
                'ip' => $request->ip(),
            ]);

            if (!$locationCheck['accuracy_ok']) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Absensi ditolak! Sinyal GPS Anda kurang akurat (± ' . $request->accuracy . ' meter). Coba pindah ke area terbuka lalu ulangi.',
                        'distance' => $locationCheck['distance'],
                        'nearest_location' => $locationCheck['nearest'],
                        'code' => 'POOR_GPS_ACCURACY',
                    ],
                    403,
                );
            }

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Absensi ditolak! Anda berada di luar radius kantor (50 meter). ' . 'Jarak terdekat: ' . $locationCheck['distance'] . ' meter dari ' . ($locationCheck['nearest'] ?? 'lokasi terdekat'),
                    'distance' => $locationCheck['distance'],
                    'nearest_location' => $locationCheck['nearest'],
                    'code' => 'INVALID_LOCATION',
                ],
                403,
            );
        }

        $absensi = Absensi::where('karyawan_id', $user->id)->whereDate('tanggal', $today)->first();

        if ($absensi && $absensi->check_in) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Anda sudah melakukan check-in hari ini!',
                    'code' => 'ALREADY_CHECKIN',
                ],
                400,
            );
        }

        $absensiData = [
            'check_in' => $now,
            'kantor_cabang' => $locationCheck['location_name'] ?? $locationCheck['nearest'],
            'status' => 'Hadir',
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'location_accuracy' => $request->accuracy,
            'is_valid_location' => $locationCheck['valid'],
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'device_fingerprint_hash' => $remoteAssessment['fingerprint']['hash'] ?? null,
            'is_suspicious' => $suspicion['is_suspicious'] || $remoteViolation !== null,
            'suspicious_reason' => $this->combinedSuspiciousReason($suspicion, $remoteViolation !== null),
        ];

        // Keterangan jobdesk hanya disimpan dari input karyawan pada hari libur / tanggal merah
        if ($isHariLibur) {
            $absensiData['keterangan'] = trim((string) $request->input('keterangan'));
        }

        $absensi = Absensi::updateOrCreate(
            [
                'karyawan_id' => $user->id,
                'tanggal' => $today,
            ],
            $absensiData,
        );

        // Tautkan record pelanggaran (antrean review Superadmin) ke data absensi hari ini
        if ($remoteViolation && !$remoteViolation->absensi_id) {
            $remoteViolation->absensi_id = $absensi->id;
            $remoteViolation->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Check-in berhasil!',
            'data' => [
                'waktu' => $now->format('H:i:s'),
                'tanggal' => $now->format('d-m-Y'),
                'kantor' => $locationCheck['location_name'] ?? $locationCheck['nearest'],
                'status' => 'Hadir',
                'keterangan' => $absensi->keterangan,
                'distance' => $locationCheck['distance'],
                'location' => [
                    'latitude' => $request->latitude,
                    'longitude' => $request->longitude,
                ],
                'server_timestamp_ms' => $now->getTimestampMs(),
            ],
        ]);
    }

    /**
     * Check-out
     */
    public function checkOut(Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'required|numeric|min:0.1|max:5000',
            'client_flags' => 'nullable|array',
            'client_flags.*' => 'nullable|string|max:100',
            'device_fingerprint' => 'nullable|array',
        ]);

        $user = Auth::user();
        $today = Carbon::today($this->officeTimezone);
        $now = Carbon::now($this->officeTimezone);
        $isHariLibur = HariLibur::isHariLibur($today);

        if ($isHariLibur) {
            $request->validate([
                'keterangan' => 'required|string|min:5|max:500',
            ], [
                'keterangan.required' => 'Keterangan jobdesk wajib diisi saat check-in di hari libur / tanggal merah.',
                'keterangan.min' => 'Keterangan jobdesk minimal 5 karakter.',
                'keterangan.max' => 'Keterangan jobdesk maksimal 500 karakter.',
            ]);
        }

        // ==========================================================
        // ANTI FAKE GPS: cek sinyal kecurangan SEBELUM validasi lokasi
        // ==========================================================
        $suspicion = $this->checkFakeGpsAttempt($user->id, (float) $request->latitude, (float) $request->longitude, (float) $request->accuracy, (array) $request->input('client_flags', []), $request);

        if ($suspicion['is_high_confidence']) {
            return $this->rejectFakeGps($suspicion);
        }

        // ==========================================================
        // ANTI REMOTE ACCESS (TeamViewer / AnyDesk / RDP dll.)
        // Risiko tinggi → tolak percobaan + catat pelanggaran (TANPA blokir akun).
        // Risiko rendah → absensi jalan, catat pelanggaran.
        // Keduanya masuk antrean review Superadmin — blokir HANYA setelah konfirmasi.
        // Dijalankan HANYA jika fitur pelanggaran_presensi aktif.
        // ==========================================================
        $remoteViolation = null;
        if (\App\Models\SystemSetting::isFeatureEnabled('pelanggaran_presensi')) {
            $remoteAssessment = $this->remoteAccessDetector->assess($request, $user, 'checkout');

            if ($remoteAssessment['risk_level'] === RemoteAccessViolation::RISK_HIGH) {
                $this->remoteAccessDetector->recordViolation($request, $user, 'checkout', $remoteAssessment);

                Log::error('Check-out ditolak: terindikasi akses remote desktop (menunggu review Superadmin)', [
                    'karyawan_id' => $user->id,
                    'signals' => array_column($remoteAssessment['signals'], 'code'),
                    'ip' => $request->ip(),
                ]);

                return $this->rejectRemoteAccess($user);
            }

            if ($remoteAssessment['risk_level'] === RemoteAccessViolation::RISK_LOW) {
                $remoteViolation = $this->remoteAccessDetector->recordViolation($request, $user, 'checkout', $remoteAssessment);
            }
        }

        $locationCheck = $this->isValidLocation((float) $request->latitude, (float) $request->longitude, $this->maxRadius, (float) $request->accuracy, $user->id);

        if (!$locationCheck['valid']) {
            if (!$locationCheck['accuracy_ok']) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Absensi ditolak! Sinyal GPS Anda kurang akurat (± ' . $request->accuracy . ' meter). Coba pindah ke area terbuka lalu ulangi.',
                        'distance' => $locationCheck['distance'],
                        'nearest_location' => $locationCheck['nearest'],
                        'code' => 'POOR_GPS_ACCURACY',
                    ],
                    403,
                );
            }

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Absensi ditolak! Anda berada di luar radius kantor (50 meter). ' . 'Jarak terdekat: ' . $locationCheck['distance'] . ' meter dari ' . ($locationCheck['nearest'] ?? 'lokasi terdekat'),
                    'distance' => $locationCheck['distance'],
                    'nearest_location' => $locationCheck['nearest'],
                    'code' => 'INVALID_LOCATION',
                ],
                403,
            );
        }

        $absensi = Absensi::where('karyawan_id', $user->id)->whereDate('tanggal', $today)->first();

        if (!$absensi || !$absensi->check_in) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Anda belum melakukan check-in!',
                    'code' => 'NO_CHECKIN',
                ],
                400,
            );
        }

        if ($absensi->check_out) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Anda sudah melakukan check-out hari ini!',
                    'code' => 'ALREADY_CHECKOUT',
                ],
                400,
            );
        }

        $checkInTime = Carbon::parse($absensi->check_in);
        $totalJamKerja = max(0, (int) round($checkInTime->diffInMinutes($now) / 60));

        $absensi->total_jam_kerja = $totalJamKerja;
        $absensi->check_out = $now;
        $absensi->latitude = $request->latitude;
        $absensi->longitude = $request->longitude;
        $absensi->location_accuracy = $request->accuracy;
        $absensi->is_valid_location = $locationCheck['valid'];
        $absensi->ip_address = $request->ip();
        $absensi->user_agent = substr((string) $request->userAgent(), 0, 255);

        if (!empty($remoteAssessment['fingerprint']['hash'])) {
            $absensi->device_fingerprint_hash = $remoteAssessment['fingerprint']['hash'];
        }

        // Kalau check-out terindikasi mencurigakan (fake GPS maupun indikasi akses
        // remote), tandai (tanpa menghapus tanda yang mungkin sudah ada dari check-in)
        if ($suspicion['is_suspicious'] || $remoteViolation !== null) {
            $absensi->is_suspicious = true;
            $existingReason = $absensi->suspicious_reason;
            $newReason = $this->combinedSuspiciousReason($suspicion, $remoteViolation !== null);
            if ($newReason) {
                $absensi->suspicious_reason = $existingReason && !str_contains($existingReason, $newReason)
                    ? mb_substr($existingReason . '; ' . $newReason, 0, 100)
                    : ($existingReason ?? $newReason);
            }
        }

        $absensi->save();

        return response()->json([
            'success' => true,
            'message' => 'Check-out berhasil!',
            'data' => [
                'waktu' => $now->format('H:i:s'),
                'tanggal' => $now->format('d-m-Y'),
                'total_jam' => $totalJamKerja,
                'kantor' => $absensi->kantor_cabang,
                'distance' => $locationCheck['distance'],
                'location' => [
                    'latitude' => $request->latitude,
                    'longitude' => $request->longitude,
                ],
                'server_timestamp_ms' => $now->getTimestampMs(),
            ],
        ]);
    }

    /**
     * Cek status absensi
     */
    /**
     * Perbarui keterangan jobdesk khusus hari libur / tanggal merah
     * (hanya berlaku untuk absensi milik sendiri di hari yang sama setelah check-in).
     */
    public function updateKeterangan(Request $request)
    {
        $user = Auth::user();
        $today = Carbon::today($this->officeTimezone);

        if (!HariLibur::isHariLibur($today)) {
            return response()->json([
                'success' => false,
                'message' => 'Pengisian keterangan jobdesk hanya tersedia pada hari libur atau tanggal merah.',
                'code' => 'NOT_HOLIDAY',
            ], 403);
        }

        $request->validate([
            'keterangan' => 'required|string|min:5|max:500',
        ], [
            'keterangan.required' => 'Keterangan jobdesk wajib diisi.',
            'keterangan.min' => 'Keterangan jobdesk minimal 5 karakter.',
            'keterangan.max' => 'Keterangan jobdesk maksimal 500 karakter.',
        ]);

        $absensi = Absensi::where('karyawan_id', $user->id)->whereDate('tanggal', $today)->first();

        if (!$absensi || !$absensi->check_in) {
            return response()->json([
                'success' => false,
                'message' => 'Anda harus melakukan check-in terlebih dahulu sebelum mengisi keterangan jobdesk.',
                'code' => 'NOT_CHECKED_IN',
            ], 422);
        }

        $absensi->keterangan = trim((string) $request->input('keterangan'));
        $absensi->save();

        return response()->json([
            'success' => true,
            'message' => 'Keterangan jobdesk hari libur berhasil diperbarui.',
            'data' => [
                'keterangan' => $absensi->keterangan,
            ],
        ]);
    }

    public function status()
    {
        $user = Auth::user();
        $today = Carbon::today($this->officeTimezone);
        $now = Carbon::now($this->officeTimezone);

        $absensi = Absensi::where('karyawan_id', $user->id)->whereDate('tanggal', $today)->first();

        $todayName = $now->locale('id')->isoFormat('dddd');
        $isHariLibur = HariLibur::isHariLibur($today);
        $keteranganLibur = HariLibur::getKeteranganLibur($today);

        return response()->json([
            'success' => true,
            'data' => [
                'check_in' => $absensi && $absensi->check_in ? Carbon::parse($absensi->check_in)->format('H:i:s') : null,
                'check_out' => $absensi && $absensi->check_out ? Carbon::parse($absensi->check_out)->format('H:i:s') : null,
                'status' => $absensi ? $absensi->status : 'Belum Absen',
                'keterangan' => $absensi ? ($absensi->keterangan ?? '') : '',
                'is_hari_libur' => $isHariLibur,
                'keterangan_libur' => $keteranganLibur,
                'kantor' => $absensi ? $absensi->kantor_cabang : null,
                'total_jam' => $absensi ? $absensi->total_jam_kerja : 0,
                'tanggal' => $today->format('d-m-Y'),
                'hari' => $todayName,
                'is_valid_location' => $absensi ? $absensi->is_valid_location : false,
                'latitude' => $absensi ? $absensi->latitude : null,
                'longitude' => $absensi ? $absensi->longitude : null,
                'server_timestamp_ms' => $now->getTimestampMs(),
                'server_time_iso' => $now->toIso8601String(),
                'office_locations' => $this->getOfficeLocations(),
                'max_radius' => $this->maxRadius,
                'max_gps_accuracy' => Absensi::MAX_GPS_ACCURACY,
                'account_ban' => [
                    'is_banned' => $user->isBanned(),
                    'permanent' => (bool) $user->is_banned_permanent,
                    'sisa_hari' => $user->banDaysRemaining(),
                    'banned_until' => $user->banned_until ? $user->banned_until->toDateTimeString() : null,
                    'pesan_superadmin' => $user->ban_message,
                    'violation_count' => (int) $user->violation_count,
                ],
            ],
        ]);
    }

    /**
     * Server time
     */
    public function serverTime()
    {
        $now = Carbon::now($this->officeTimezone);

        return response()->json([
            'success' => true,
            'timestamp_ms' => $now->getTimestampMs(),
            'iso' => $now->toIso8601String(),
            'tanggal' => $now->format('d-m-Y'),
            'jam' => $now->format('H:i:s'),
            'hari' => $now->locale('id')->isoFormat('dddd'),
        ]);
    }

    // ==========================================================
    // HR Methods
    // ==========================================================

    /**
     * Terapkan filter tanggal/bulan-tahun/karyawan/status secara konsisten.
     * Dipakai bareng oleh index(), getChartData(), dan exportExcel() supaya
     * hasil filter di halaman, di chart, dan di export SELALU sinkron.
     *
     * Prioritas filter tanggal: kalau start_date & end_date diisi, itu yang
     * dipakai (bulan/tahun diabaikan). Kalau tidak, baru pakai bulan/tahun.
     */
    private function applyAbsensiFilters($query, Request $request)
    {
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereDate('tanggal', '>=', $request->start_date)
                ->whereDate('tanggal', '<=', $request->end_date);
        } elseif ($request->filled('month') && $request->filled('year')) {
            [$rangeStart, $rangeEnd] = $this->resolveCutOffPeriodRange((int) $request->month, (int) $request->year);
            $query->whereDate('tanggal', '>=', $rangeStart->format('Y-m-d'))
                ->whereDate('tanggal', '<=', $rangeEnd->format('Y-m-d'));
        }

        if ($request->filled('karyawan_id')) {
            $query->where('karyawan_id', $request->karyawan_id);
        }

        if ($request->filled('status') && $request->status !== 'semua') {
            $query->where('status', $request->status);
        }

        return $query;
    }

    /**
     * Tentukan bulan & tahun periode cut-off (tgl 26 – 25) yang sedang berjalan.
     * Jika hari ini tanggal 26 atau lebih, otomatis masuk periode bulan berikutnya.
     */
    private function resolveActiveCutOffMonthYear(?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now($this->officeTimezone);
        $target = $now->day >= 26
            ? $now->copy()->startOfMonth()->addMonthNoOverflow()
            : $now->copy()->startOfMonth();

        return [$target->month, $target->year];
    }

    /**
     * Kalau HR belum memilih filter apapun, defaultkan ke periode cut-off berjalan
     * supaya halaman tidak tampil kosong saat pertama dibuka. HR tetap bebas
     * mengganti/reset filter seperti biasa (reset akan kembali ke periode ini juga).
     */
    private function withDefaultMonthFilter(Request $request): Request
    {
        $hasExplicitFilter = $request->filled('start_date') || $request->filled('end_date') || $request->filled('month') || $request->filled('year') || $request->filled('karyawan_id') || ($request->filled('status') && $request->status !== 'semua') || $request->filled('sort_by');

        if (!$hasExplicitFilter) {
            [$activeMonth, $activeYear] = $this->resolveActiveCutOffMonthYear();
            $request->merge([
                'month' => $activeMonth,
                'year' => $activeYear,
            ]);
        }

        return $request;
    }

    public function index(Request $request)
    {
        $request = $this->withDefaultMonthFilter($request);

        $query = $this->applyAbsensiFilters(Absensi::with('karyawan'), $request);

        /*
    |--------------------------------------------------------------------------
    | Pagination (10 data per halaman, dengan tombol Previous/Next)
    |--------------------------------------------------------------------------
    */

        $perPage = 10;
        $page = LengthAwarePaginator::resolveCurrentPage();

        $allMatching = $query->orderBy('tanggal', 'desc')->get();
        $displayRows = Absensi::mergeConsecutivePerjalananDinas($allMatching);

        // ==========================================================
        // SORTING OPSIONAL
        // ==========================================================
        $sortBy = $request->input('sort_by', 'tanggal_desc');
        if ($sortBy === 'paling_telat') {
            $displayRows = $displayRows->sortByDesc(function ($item) {
                if ($item->is_periode) {
                    return -1;
                }
                return $item->terlambat_menit ?? 0;
            })->values();
        } elseif ($sortBy === 'nama') {
            $displayRows = $displayRows->sortBy(function ($item) {
                return $item->karyawan->nama_lengkap ?? '';
            })->values();
        }

        $total = $displayRows->count();

        $results = $displayRows->slice(($page - 1) * $perPage, $perPage)->values();

        $absensis = new LengthAwarePaginator($results, $total, $perPage, $page, [
            'path' => request()->url(),
            'query' => request()->query(),
        ]);

        $chartData = $this->getChartData($request);

        $karyawans = Karyawan::orderBy('nama_lengkap')->get();

        // Supaya form filter bulan/tahun tetap menampilkan pilihan yang sedang
        // aktif (termasuk saat default bulan-berjalan diterapkan otomatis).
        $selectedMonth = $request->input('month');
        $selectedYear = $request->input('year');

        return view('hr.absensi.index', compact('absensis', 'karyawans', 'chartData', 'selectedMonth', 'selectedYear', 'sortBy'));
    }

    /**
     * Get riwayat absensi karyawan dengan filter dan pagination
     * Untuk halaman dashboard karyawan
     */
    public function getRiwayat(Request $request)
    {
        $user = Auth::user();

        $query = Absensi::where('karyawan_id', $user->id);

        // Filter tanggal
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('tanggal', [$request->start_date, $request->end_date]);
        }

        // Filter status
        if ($request->filled('status') && $request->status !== 'semua') {
            $query->where('status', $request->status);
        }

        // Pagination 7 data per halaman
        $perPage = 7;
        $riwayat = $query->orderBy('tanggal', 'desc')->paginate($perPage);

        // Format data untuk ditampilkan
        $riwayatData = $riwayat->map(function ($absensi) {
            $locations = $this->getOfficeLocations();
            $minDist = null;
            if ($absensi->latitude && $absensi->longitude) {
                $minDist = PHP_FLOAT_MAX;
                foreach ($locations as $coords) {
                    $d = $this->haversineDistance($absensi->latitude, $absensi->longitude, $coords['latitude'], $coords['longitude']);
                    if ($d < $minDist) {
                        $minDist = $d;
                    }
                }
                $minDist = $minDist < PHP_FLOAT_MAX ? round($minDist, 1) : null;
            }

            return [
                'id' => $absensi->id,
                'tanggal' => $absensi->tanggal->format('d/m/Y'),
                'check_in' => $absensi->check_in ? Carbon::parse($absensi->check_in)->format('H:i') : '-',
                'check_out' => $absensi->check_out ? Carbon::parse($absensi->check_out)->format('H:i') : '-',
                'status' => $absensi->status ?? 'Alpha',
                'total_jam' => $absensi->total_jam_kerja ?? 0,
                'is_valid' => $absensi->is_valid_location ?? false,
                'distance' => $minDist,
                'kantor' => $absensi->kantor_cabang ?? '-',
                'terlambat_menit' => $absensi->terlambat_menit ?? 0,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $riwayatData,
            'pagination' => [
                'total' => $riwayat->total(),
                'per_page' => $riwayat->perPage(),
                'current_page' => $riwayat->currentPage(),
                'last_page' => $riwayat->lastPage(),
                'from' => $riwayat->firstItem(),
                'to' => $riwayat->lastItem(),
                'has_previous' => $riwayat->previousPageUrl() !== null,
                'has_next' => $riwayat->nextPageUrl() !== null,
                'previous_page_url' => $riwayat->previousPageUrl(),
                'next_page_url' => $riwayat->nextPageUrl(),
            ],
        ]);
    }

    /**
     * Dashboard karyawan - revisi dengan filter dan pagination
     */
    public function dashboard(Request $request)
    {
        $user = Auth::user();
        $today = Carbon::today($this->officeTimezone);

        $todayAbsensi = Absensi::where('karyawan_id', $user->id)->whereDate('tanggal', $today)->first();

        // Ambil riwayat dengan filter dan pagination
        $query = Absensi::where('karyawan_id', $user->id);

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('tanggal', [$request->start_date, $request->end_date]);
        }

        if ($request->filled('status') && $request->status !== 'semua') {
            $query->where('status', $request->status);
        }

        $riwayat = $query->orderBy('tanggal', 'desc')->paginate(7);

        // Format riwayat
        $formattedRiwayat = $riwayat->map(function ($absensi) {
            $locations = $this->getOfficeLocations();
            $minDist = null;
            if ($absensi->latitude && $absensi->longitude) {
                $minDist = PHP_FLOAT_MAX;
                foreach ($locations as $coords) {
                    $d = $this->haversineDistance($absensi->latitude, $absensi->longitude, $coords['latitude'], $coords['longitude']);
                    if ($d < $minDist) {
                        $minDist = $d;
                    }
                }
                $minDist = $minDist < PHP_FLOAT_MAX ? round($minDist, 1) : null;
            }

            return [
                'id' => $absensi->id,
                'tanggal' => $absensi->tanggal->format('d/m/Y'),
                'tanggal_raw' => $absensi->tanggal,
                'check_in' => $absensi->check_in ? Carbon::parse($absensi->check_in)->format('H:i') : '-',
                'check_out' => $absensi->check_out ? Carbon::parse($absensi->check_out)->format('H:i') : '-',
                'status' => $absensi->status ?? 'Alpha',
                'total_jam' => $absensi->total_jam_kerja ?? 0,
                'is_valid' => $absensi->is_valid_location ?? false,
                'distance' => $minDist,
                'kantor' => $absensi->kantor_cabang ?? '-',
                'terlambat_menit' => $absensi->terlambat_menit ?? 0,
                'is_terlambat' => $absensi->is_terlambat ?? false,
            ];
        });

        $officeLocations = $this->getOfficeLocations();

        // Data untuk filter
        $statuses = ['semua', 'Hadir', 'Izin', 'Sakit', 'Alpha', 'Perjalanan Dinas', 'Cuti'];
        $selectedStatus = $request->input('status', 'semua');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        $isHariLibur = HariLibur::isHariLibur($today);
        $keteranganLibur = HariLibur::getKeteranganLibur($today);

        return view('karyawan.absensi', compact('todayAbsensi', 'formattedRiwayat', 'riwayat', 'officeLocations', 'statuses', 'selectedStatus', 'startDate', 'endDate', 'isHariLibur', 'keteranganLibur'));
    }

    /**
     * ==========================================================
     * PERIZINAN (KARYAWAN) — PENGAJUAN IZIN / SAKIT
     * ==========================================================
     * Karyawan mengajukan izin/sakit lewat tabel `perizinans` (status awal
     * selalu 'pending'). Pengajuan BELUM masuk ke rekap absensi sebelum
     * disetujui HRD. Begitu HRD approve, baris absensi (Izin/Sakit) dibuat
     * otomatis lewat Perizinan::syncToAbsensi() -- lihat method
     * perizinanApprove() di bawah -- sehingga langsung tercermin di rekap
     * absensi karyawan (halaman karyawan sendiri maupun halaman HR).
     */

    /**
     * Halaman riwayat + form pengajuan izin/sakit milik karyawan yang sedang login.
     */
    public function perizinan(Request $request)
    {
        $user = Auth::user();

        $query = \App\Models\Perizinan::where('karyawan_id', $user->id);

        if ($request->filled('jenis') && in_array($request->jenis, \App\Models\Perizinan::JENIS, true)) {
            $query->where('jenis', $request->jenis);
        }

        if ($request->filled('status') && in_array($request->status, \App\Models\Perizinan::STATUSES, true)) {
            $query->where('status', $request->status);
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('tanggal_mulai', [$request->start_date, $request->end_date]);
        }

        $perizinan = $query->orderBy('created_at', 'desc')->paginate(10)->withQueryString();

        $selectedJenis = $request->input('jenis', 'semua');
        $selectedStatus = $request->input('status', 'semua');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        return view('karyawan.perizinan', compact('perizinan', 'selectedJenis', 'selectedStatus', 'startDate', 'endDate'));
    }

    /**
     * [KARYAWAN] Ajukan izin/sakit baru. Status awal selalu 'pending'
     * (menunggu review HRD) -- TIDAK langsung tercatat di absensi.
     */
    public function perizinanStore(Request $request)
    {
        $request->validate(
            [
                'jenis' => 'required|in:Izin,Sakit',
                'tanggal_mulai' => 'required|date',
                'tanggal_selesai' => 'required|date|after_or_equal:tanggal_mulai',
                'keterangan' => 'required|string|min:5|max:1000',
            ],
            [
                'jenis.required' => 'Silakan pilih jenis pengajuan (Izin/Sakit).',
                'tanggal_mulai.required' => 'Tanggal mulai wajib diisi.',
                'tanggal_selesai.required' => 'Tanggal selesai wajib diisi.',
                'tanggal_selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
                'keterangan.required' => 'Keterangan/alasan wajib diisi.',
                'keterangan.min' => 'Keterangan minimal 5 karakter, mohon dijelaskan lebih lengkap.',
            ],
        );

        $user = Auth::user();

        if (\App\Models\Perizinan::hasOverlap($user->id, $request->tanggal_mulai, $request->tanggal_selesai)) {
            return back()
                ->withInput()
                ->with('error', 'Anda sudah punya pengajuan izin/sakit (menunggu atau disetujui) yang tanggalnya bertabrakan dengan rentang ini.');
        }

        \App\Models\Perizinan::create([
            'karyawan_id' => $user->id,
            'jenis' => $request->jenis,
            'tanggal_mulai' => $request->tanggal_mulai,
            'tanggal_selesai' => $request->tanggal_selesai,
            'keterangan' => trim($request->keterangan),
            'status' => 'pending',
        ]);

        return redirect()
            ->route('karyawan.absensi.perizinan')
            ->with('success', 'Pengajuan ' . $request->jenis . ' berhasil dikirim dan menunggu persetujuan HRD.');
    }

    /**
     * [KARYAWAN] Batalkan pengajuan izin/sakit milik sendiri -- hanya boleh
     * selagi masih 'pending' (belum diproses HRD).
     */
    public function perizinanCancel($id)
    {
        $perizinan = \App\Models\Perizinan::findOrFail($id);

        if ($perizinan->karyawan_id !== Auth::id()) {
            return back()->with('error', 'Akses ditolak!');
        }

        if ($perizinan->status !== 'pending') {
            return back()->with('error', 'Pengajuan yang sudah diproses HRD tidak bisa dibatalkan.');
        }

        $perizinan->delete();

        return back()->with('success', 'Pengajuan berhasil dibatalkan.');
    }

    /**
     * ==========================================================
     * PERIZINAN (HRD) — REVIEW & APPROVAL
     * ==========================================================
     */

    /**
     * [HR] Daftar seluruh pengajuan izin/sakit untuk direview, dengan filter status/jenis/karyawan.
     */
    public function perizinanIndex(Request $request)
    {
        $query = \App\Models\Perizinan::with(['karyawan', 'approver'])->orderBy('created_at', 'desc');

        $status = $request->input('status', 'pending');
        if (in_array($status, \App\Models\Perizinan::STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($request->filled('jenis') && in_array($request->jenis, \App\Models\Perizinan::JENIS, true)) {
            $query->where('jenis', $request->jenis);
        }

        if ($request->filled('karyawan_id')) {
            $query->where('karyawan_id', $request->karyawan_id);
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('tanggal_mulai', [$request->start_date, $request->end_date]);
        }

        $perizinan = $query->paginate(10)->withQueryString();

        $counts = [
            'pending' => \App\Models\Perizinan::where('status', 'pending')->count(),
            'approved' => \App\Models\Perizinan::where('status', 'approved')->count(),
            'rejected' => \App\Models\Perizinan::where('status', 'rejected')->count(),
        ];

        $karyawans = Karyawan::orderBy('nama_lengkap')->get();

        return view('hr.perizinan.index', compact('perizinan', 'counts', 'status', 'karyawans'));
    }

    /**
     * [HR] Setujui pengajuan -> otomatis tercatat sebagai Izin/Sakit di
     * tabel absensi karyawan yang bersangkutan untuk seluruh rentang tanggalnya.
     */
    public function perizinanApprove(Request $request, $id)
    {
        $request->validate([
            'catatan_hr' => 'nullable|string|max:1000',
        ]);

        $perizinan = \App\Models\Perizinan::with('karyawan')->findOrFail($id);

        if ($perizinan->status !== 'pending') {
            return back()->with('error', 'Pengajuan ini sudah pernah diproses sebelumnya.');
        }

        $perizinan->update([
            'status' => 'approved',
            'catatan_hr' => $request->catatan_hr,
            'approved_by' => Auth::id(),
            'approved_at' => now($this->officeTimezone),
        ]);

        // Terapkan ke tabel absensi karyawan (lihat Perizinan::syncToAbsensi())
        $perizinan->syncToAbsensi();

        return back()->with(
            'success',
            'Pengajuan ' . $perizinan->jenis . ' atas nama ' . ($perizinan->karyawan->nama_lengkap ?? 'karyawan') . ' berhasil disetujui dan tercatat di absensi.',
        );
    }

    /**
     * [HR] Tolak pengajuan -- WAJIB disertai catatan/alasan penolakan untuk karyawan.
     */
    public function perizinanReject(Request $request, $id)
    {
        $request->validate(
            [
                'catatan_hr' => 'required|string|min:3|max:1000',
            ],
            [
                'catatan_hr.required' => 'Mohon isi alasan penolakan supaya karyawan tahu penyebabnya.',
            ],
        );

        $perizinan = \App\Models\Perizinan::with('karyawan')->findOrFail($id);

        if ($perizinan->status !== 'pending') {
            return back()->with('error', 'Pengajuan ini sudah pernah diproses sebelumnya.');
        }

        $perizinan->update([
            'status' => 'rejected',
            'catatan_hr' => $request->catatan_hr,
            'approved_by' => Auth::id(),
            'approved_at' => now($this->officeTimezone),
        ]);

        return back()->with('success', 'Pengajuan ' . $perizinan->jenis . ' atas nama ' . ($perizinan->karyawan->nama_lengkap ?? 'karyawan') . ' berhasil ditolak.');
    }

    /**
     * [HR] Kembalikan pengajuan yang sudah diproses (approved/rejected) ke
     * status 'pending' lagi -- dipakai untuk membatalkan keputusan yang keliru.
     * Kalau sebelumnya 'approved', baris absensi yang sempat dibuat otomatis
     * juga akan dikembalikan (lihat Perizinan::revertAbsensi()).
     */
    public function perizinanReset($id)
    {
        $perizinan = \App\Models\Perizinan::findOrFail($id);

        if ($perizinan->status === 'approved') {
            $perizinan->revertAbsensi();
        }

        $perizinan->update([
            'status' => 'pending',
            'catatan_hr' => null,
            'approved_by' => null,
            'approved_at' => null,
        ]);

        return back()->with('success', 'Status pengajuan dikembalikan ke "Menunggu Persetujuan".');
    }

    public function exportExcel(Request $request)
    {
        // ==========================================================
        // Tentukan rentang tanggal export:
        // - Jika start_date & end_date diisi manual -> pakai rentang manual
        // - Jika pakai Bulan/Tahun (atau default) -> pakai periode cut-off 26 - 25
        // ==========================================================
        [$rangeStart, $rangeEnd] = $this->resolveExportDateRange($request);

        $absensiQuery = Absensi::with('karyawan')
            ->whereDate('tanggal', '>=', $rangeStart->format('Y-m-d'))
            ->whereDate('tanggal', '<=', $rangeEnd->format('Y-m-d'));

        if ($request->filled('karyawan_id')) {
            $absensiQuery->where('karyawan_id', $request->karyawan_id);
        }

        $existingAbsensis = $absensiQuery->orderBy('tanggal', 'asc')->get();

        // Indeks data absensi yang ada di DB berdasarkan karyawan_id|Y-m-d
        $absensiMap = [];
        foreach ($existingAbsensis as $abs) {
            $tglKey = $abs->tanggal ? Carbon::parse($abs->tanggal)->format('Y-m-d') : null;
            if ($tglKey) {
                $absensiMap[$abs->karyawan_id . '|' . $tglKey] = $abs;
            }
        }

        // Ambil daftar karyawan target (1 karyawan jika difilter, atau semua karyawan)
        $karyawanQuery = Karyawan::orderBy('nama_lengkap');
        if ($request->filled('karyawan_id')) {
            $karyawanQuery->where('id', $request->karyawan_id);
        }
        $karyawans = $karyawanQuery->get();

        // Susun seluruh tanggal pada rentang periode
        $dates = [];
        for ($cursor = $rangeStart->copy()->startOfDay(); $cursor->lte($rangeEnd); $cursor->addDay()) {
            $dates[] = $cursor->copy();
        }

        $statusFilter = $request->input('status');
        $hasStatusFilter = $request->filled('status') && $statusFilter !== 'semua';
        $today = Carbon::today($this->officeTimezone);

        // Rekonstruksi matriks lengkap (semua karyawan x semua tanggal).
        // Tanggal kosong mengikuti aturan: > hari ini => '-', hari libur => 'Libur'/'Tanggal Merah', hari kerja => 'Alpha'.
        $absensis = collect();
        foreach ($karyawans as $karyawan) {
            foreach ($dates as $dateObj) {
                $tglStr = $dateObj->format('Y-m-d');
                $record = $absensiMap[$karyawan->id . '|' . $tglStr] ?? null;

                if (!$record) {
                    $emptyInfo = $this->resolveEmptyDayStatus($dateObj, $today);
                    $record = new Absensi([
                        'karyawan_id' => $karyawan->id,
                        'tanggal' => $tglStr,
                        'check_in' => null,
                        'check_out' => null,
                        'status' => $emptyInfo['status'],
                        'total_jam_kerja' => 0,
                        'keterangan' => $emptyInfo['keterangan'],
                    ]);
                    $record->setRelation('karyawan', $karyawan);
                } elseif (!$record->relationLoaded('karyawan') || !$record->karyawan) {
                    $record->setRelation('karyawan', $karyawan);
                }

                if ($hasStatusFilter && $record->status !== $statusFilter) {
                    continue;
                }

                $absensis->push($record);
            }
        }

        // ==========================================================
        // Ambil juga data Perjalanan Dinas & Cuti pada periode/karyawan
        // yang sama dengan filter absensi, supaya laporan Excel lengkap.
        // ==========================================================
        $perjalananDinasQuery = \App\Models\PerjalananDinas::with('karyawan');
        $cutiQuery = \App\Models\Cuti::pengajuan()->with('karyawan');

        if ($rangeStart && $rangeEnd) {
            $overlapFilter = function ($q) use ($rangeStart, $rangeEnd) {
                $q->whereBetween('tanggal_mulai', [$rangeStart, $rangeEnd])
                    ->orWhereBetween('tanggal_selesai', [$rangeStart, $rangeEnd])
                    ->orWhere(function ($q2) use ($rangeStart, $rangeEnd) {
                        $q2->where('tanggal_mulai', '<=', $rangeStart)->where('tanggal_selesai', '>=', $rangeEnd);
                    });
            };
            $perjalananDinasQuery->where($overlapFilter);
            $cutiQuery->where($overlapFilter);
        }

        if ($request->filled('karyawan_id')) {
            $perjalananDinasQuery->where('karyawan_id', $request->karyawan_id);
            $cutiQuery->where('karyawan_id', $request->karyawan_id);
        }

        $perjalananDinasList = $perjalananDinasQuery->orderBy('tanggal_mulai', 'asc')->get();
        $cutiList = $cutiQuery->orderBy('tanggal_mulai', 'asc')->get();

        $sortBy = $request->input('sort_by', 'tanggal_desc');

        return $this->generateExcel($absensis, $perjalananDinasList, $cutiList, $sortBy, $rangeStart, $rangeEnd);
    }

    /**
     * Tentukan status & keterangan default untuk tanggal yang belum memiliki
     * record absensi di database:
     * - Tanggal Merah (tabel hari_liburs): 'Tanggal Merah' + nama libur (baik lewat maupun masa depan)
     * - Hari Minggu / Senin              : 'Libur' (baik lewat maupun masa depan)
     * - Hari kerja masa depan (> hari ini): '-'
     * - Hari kerja biasa (<= hari ini)   : 'Alpha'
     */
    private function resolveEmptyDayStatus(Carbon $date, Carbon $today): array
    {
        $dateStr = $date->format('Y-m-d');
        $datesMap = \App\Models\HariLibur::getDatesMap((int) $date->format('Y'));
        if (isset($datesMap[$dateStr])) {
            return ['status' => 'Tanggal Merah', 'keterangan' => $datesMap[$dateStr]];
        }

        if (in_array($date->dayOfWeekIso, [1, 7], true)) {
            return ['status' => 'Libur', 'keterangan' => '-'];
        }

        if ($date->copy()->startOfDay()->gt($today->copy()->startOfDay())) {
            return ['status' => '-', 'keterangan' => '-'];
        }

        return ['status' => 'Alpha', 'keterangan' => '-'];
    }

    /**
     * Hitung rentang periode cut-off tanggal 26 bulan sebelumnya s/d
     * tanggal 25 bulan terpilih.
     */
    private function resolveCutOffPeriodRange(int $month, int $year): array
    {
        $end = Carbon::create($year, $month, 25, 0, 0, 0, $this->officeTimezone)->endOfDay();
        $start = Carbon::create($year, $month, 1, 0, 0, 0, $this->officeTimezone)
            ->subMonthNoOverflow()
            ->day(26)
            ->startOfDay();

        return [$start, $end];
    }

    /**
     * Tentukan rentang tanggal (start, end) dari filter request yang sama
     * dipakai untuk absensi, supaya seluruh sheet Excel konsisten
     * dengan periode yang sedang diexport (default cut-off 26 - 25).
     */
    private function resolveExportDateRange(Request $request): array
    {
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $start = Carbon::parse($request->start_date, $this->officeTimezone)->startOfDay();
            $end = Carbon::parse($request->end_date, $this->officeTimezone)->endOfDay();
            if ($end->lt($start)) {
                [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
            }
            return [$start, $end];
        }

        if ($request->filled('month') && $request->filled('year')) {
            return $this->resolveCutOffPeriodRange((int) $request->month, (int) $request->year);
        }

        [$activeMonth, $activeYear] = $this->resolveActiveCutOffMonthYear();
        return $this->resolveCutOffPeriodRange($activeMonth, $activeYear);
    }

    /**
     * Generate laporan absensi dalam bentuk EXCEL (.xlsx) yang rapi & profesional,
     * DIKELOMPOKKAN PER KARYAWAN. Tiap karyawan mendapat blok tersendiri berisi:
     *   - Data harian: tanggal, hari, check-in, check-out, status, terlambat
     *     (menit), total jam kerja (menit), lembur (menit), keterangan.
     *   - Ringkasan per karyawan: jumlah hari kerja, total jam kerja, total
     *     lembur, total keterlambatan, rekap status, dan jumlah masuk di hari
     *     Minggu & Senin (hari libur).
     * Di akhir file ditambahkan ringkasan total untuk seluruh karyawan.
     *
     * SEMUA RINGKASAN MENGGUNAKAN RUMUS SUM/COUNT DARI BARIS DATA,
     * sehingga jika user mengedit data di Excel, ringkasan otomatis menyesuaikan.
     */
    private function generateExcel($absensis, $perjalananDinasList = null, $cutiList = null, $sortBy = 'tanggal_desc', $rangeStart = null, $rangeEnd = null)
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laporan Absensi');

        // ==========================================================
        // PALET WARNA
        // ==========================================================
        $colorPrimary = '1F4E78';
        $colorSecondary = '2E75B6';
        $colorHeader = '4472C4';
        $colorBandA = 'FFFFFF';
        $colorBandB = 'DCE6F1';
        $colorBorder = 'B7B7B7';
        $colorSummaryBg = 'F2F2F2';
        $colorGrandBg = 'BDD7EE';
        $colorHariLibur = 'FFCC00';

        $statusFill = [
            'Hadir' => 'C6EFCE',
            'Izin' => 'FFEB9C',
            'Sakit' => 'FCE4D6',
            'Alpha' => 'F8CBAD',
            'Perjalanan Dinas' => 'D9D2E9',
            'Cuti' => 'BDD7EE',
            'WFH' => 'CCFBF1',
            'Libur' => 'FFF2CC',
            'Tanggal Merah' => 'FCE4D6',
            '-' => 'F1F5F9',
        ];
        $statusFont = [
            'Hadir' => '1E7B34',
            'Izin' => '9C6500',
            'Sakit' => 'C55A11',
            'Alpha' => 'C00000',
            'Perjalanan Dinas' => '5B2C87',
            'Cuti' => '1F4E78',
            'WFH' => '0F766E',
            'Libur' => '7F6000',
            'Tanggal Merah' => 'C00000',
            '-' => '64748B',
        ];

        // ==========================================================
        // KOLOM
        // ==========================================================
        $columns = ['No', 'Tanggal', 'Hari', 'Check In', 'Check Out', 'Status', 'Terlambat (menit)', 'Total Jam Kerja (menit)', 'Lembur (menit)', 'Pulang Lebih Awal (menit)', 'Keterangan'];
        $lastCol = 'K';
        $colWidths = ['A' => 6, 'B' => 14, 'C' => 13, 'D' => 12, 'E' => 12, 'F' => 22, 'G' => 18, 'H' => 22, 'I' => 17, 'J' => 24, 'K' => 48];

        foreach ($colWidths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $thinBorder = [
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]],
            ],
        ];

        $row = 1;

        // ==========================================================
        // JUDUL LAPORAN
        // ==========================================================
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", 'LAPORAN ABSENSI KARYAWAN');
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(32);
        $row++;

        $periodeLabel = ($rangeStart && $rangeEnd)
            ? 'Periode: ' . $rangeStart->translatedFormat('d F Y') . ' – ' . $rangeEnd->translatedFormat('d F Y') . '   |   '
            : '';

        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", $periodeLabel . 'Dicetak pada ' . Carbon::now($this->officeTimezone)->translatedFormat('d F Y, H:i') . ' WIB');
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(18);
        $row += 2;

        // Kelompokkan per karyawan
        $groups = $absensis->groupBy('karyawan_id')->sortBy(function ($items) {
            return $items->first()->karyawan->nama_lengkap ?? '';
        });

        $grandTotalStartRow = null;
        $grandTotalEndRow = null;

        foreach ($groups as $items) {
            $items = $items->sortBy(fn($item) => $item->tanggal->timestamp)->values();
            $karyawan = $items->first()->karyawan;

            // Simpan posisi baris data untuk ringkasan
            $dataStartRow = $row + 1;

            // ==========================================================
            // NAMA & KODE KARYAWAN
            // ==========================================================
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", strtoupper($karyawan->nama_lengkap ?? '-') . '   |   Kode Pegawai: ' . ($karyawan->kode_pegawai ?? '-'));
            $sheet->getStyle("A{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSecondary]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
            ]);
            $sheet->getRowDimension($row)->setRowHeight(24);
            $row++;

            // ==========================================================
            // HEADER TABEL
            // ==========================================================
            foreach ($columns as $i => $colName) {
                $col = chr(65 + $i);
                $sheet->setCellValue("{$col}{$row}", $colName);
            }
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorHeader]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
            ]);
            $sheet->getRowDimension($row)->setRowHeight(22);
            $row++;

            // ==========================================================
            // DATA BARIS DENGAN RUMUS EXCEL
            // ==========================================================
            $no = 1;
            $dataRowStart = $row;

            foreach ($items as $absen) {
                $colD = "D{$row}";
                $colE = "E{$row}";
                $colG = "G{$row}";
                $colH = "H{$row}";
                $colI = "I{$row}";
                $colJ = "J{$row}";

                // ==========================================================
                // DATA MENTAH (hardcoded values)
                // ==========================================================
                $sheet->setCellValue("A{$row}", $no);
                $sheet->setCellValue("B{$row}", $absen->tanggal->format('d-m-Y'));
                $sheet->setCellValue("C{$row}", $absen->hari);

                // D: Check In (format HH:MM)
                $checkIn = $absen->check_in ? $absen->check_in->format('H:i') : '';
                $sheet->setCellValue($colD, $checkIn);

                // E: Check Out (format HH:MM)
                $checkOut = $absen->check_out ? $absen->check_out->format('H:i') : '';
                $sheet->setCellValue($colE, $checkOut);

                // F: Status
                $sheet->setCellValue("F{$row}", $absen->status);

                // K: Keterangan
                $sheet->setCellValue("K{$row}", $absen->keterangan ?? '-');

                // ==========================================================
                // RUMUS EXCEL - PERHITUNGAN DALAM MENIT
                // ==========================================================

                /**
                 * KONSTANTA WAKTU (dalam menit dari jam 00:00)
                 * - 07:45 = 7*60 + 45 = 465 menit
                 * - 16:00 = 16*60 = 960 menit
                 */
                $startMinute = 465; // 07:45
                $endMinute = 960; // 16:00

                /**
                 * CEK APAKAH HARI LIBUR (Minggu, Senin, atau Tanggal Merah)
                 * - Hari Minggu = 7, Senin = 1
                 * - Tanggal Merah terdaftar di tabel hari_liburs
                 *
                 * ATURAN PENGGAJIAN KPM:
                 * Karyawan yang masuk di hari libur dibayar melalui "Uang Sesi" terpisah.
                 * Oleh karena itu:
                 * - TETAP MENAMBAH HARI KERJA (Status Hadir)
                 * - LEMBUR = 0 MENIT (TIDAK ADA LEMBUR HARIAN)
                 * - TERLAMBAT & PULANG AWAL = 0 MENIT
                 */
                $isHariLibur = $absen->is_hari_libur;

                // ==========================================================
                // RUMUS 1: TERLAMBAT (Kolom G) - dalam MENIT
                // ==========================================================
                /**
                 * Logika:
                 * - Untuk hari libur (Minggu/Senin/Tanggal Merah): tidak ada terlambat (0 menit)
                 * - Untuk hari biasa: check-in > 07:45 dihitung selisih menit
                 */
                if ($isHariLibur) {
                    // Hari libur: tidak ada keterlambatan
                    $formulaTerlambat = '=0';
                } else {
                    $formulaTerlambat = "=IF(AND({$colD}<>\"\", (HOUR({$colD})*60+MINUTE({$colD}))>{$startMinute}), (HOUR({$colD})*60+MINUTE({$colD}))-{$startMinute}, 0)";
                }
                $sheet->setCellValue($colG, $formulaTerlambat);

                // ==========================================================
                // RUMUS 2: TOTAL JAM KERJA (Kolom H) - dalam MENIT
                // ==========================================================
                $formulaTotalJam = "=IF(AND({$colD}<>\"\", {$colE}<>\"\"), (HOUR({$colE})*60+MINUTE({$colE})) - (HOUR({$colD})*60+MINUTE({$colD})), 0)";
                $sheet->setCellValue($colH, $formulaTotalJam);

                // ==========================================================
                // RUMUS 3: LEMBUR (Kolom I) - dalam MENIT
                // ==========================================================
                /**
                 * Logika:
                 * 1. Jika hari libur (Minggu, Senin, Tanggal Merah):
                 *    - LEMBUR SELALU 0 MENIT (Kompensasi masuk uang sesi).
                 *
                 * 2. Jika hari biasa (Selasa - Sabtu):
                 *    - Check-out > 16:00 dihitung selisih menit terhadap jam 16:00.
                 */
                if ($isHariLibur) {
                    // Hari libur: TIDAK ADA LEMBUR (0 menit)
                    $formulaLembur = '=0';
                } else {
                    // Hari biasa: lembur hanya jika check-out > 16:00
                    $formulaLembur = "=IF(AND({$colE}<>\"\", (HOUR({$colE})*60+MINUTE({$colE}))>{$endMinute}), (HOUR({$colE})*60+MINUTE({$colE}))-{$endMinute}, 0)";
                }
                $sheet->setCellValue($colI, $formulaLembur);

                // ==========================================================
                // RUMUS 4: PULANG LEBIH AWAL (Kolom J) - dalam MENIT
                // ==========================================================
                /**
                 * Logika:
                 * - Untuk hari libur: tidak dihitung pulang lebih awal (0 menit)
                 * - Untuk hari biasa: check-out < 16:00 dihitung selisih menit (16:00 - jam pulang)
                 */
                if ($isHariLibur) {
                    $formulaPulangAwal = '=0';
                } else {
                    $formulaPulangAwal = "=IF(AND({$colE}<>\"\", (HOUR({$colE})*60+MINUTE({$colE}))<{$endMinute}), {$endMinute}-(HOUR({$colE})*60+MINUTE({$colE})), 0)";
                }
                $sheet->setCellValue($colJ, $formulaPulangAwal);

                // ==========================================================
                // STYLING
                // ==========================================================
                $bandColor = $no % 2 === 0 ? $colorBandB : $colorBandA;
                $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bandColor]],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                    'font' => ['size' => 10],
                ]);
                $sheet->getStyle("K{$row}")->getAlignment()->setWrapText(true);
                $ketText = (string) ($sheet->getCell("K{$row}")->getValue() ?? '-');
                $wrappedLines = 0;
                foreach (explode("\n", $ketText) as $part) {
                    $wrappedLines += max(1, (int) ceil(mb_strlen(trim($part)) / 42));
                }
                $sheet->getRowDimension($row)->setRowHeight(max(20, ($wrappedLines * 15) + 6));

                // Alignment center untuk kolom tertentu
                $sheet
                    ->getStyle("A{$row}:E{$row}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet
                    ->getStyle("G{$row}:J{$row}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);

                // Format angka untuk kolom G, H, I, J (tanpa desimal)
                $sheet
                    ->getStyle("G{$row}:J{$row}")
                    ->getNumberFormat()
                    ->setFormatCode('0');

                // Tandai hari libur (Minggu, Senin, atau Tanggal Merah) dengan warna khusus
                if ($isHariLibur) {
                    $sheet->getStyle("C{$row}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => 'C00000']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorHariLibur]],
                    ]);
                    // Tambahkan catatan libur di kolom keterangan jika kosong
                    if ($absen->keterangan_libur && empty($sheet->getCell("K{$row}")->getValue())) {
                        $sheet->setCellValue("K{$row}", $absen->keterangan_libur);
                    }
                }

                // Jika kolom keterangan kosong / '-', tampilkan '-' rata tengah dan tebal
                $finalKet = trim((string) ($sheet->getCell("K{$row}")->getValue() ?? ''));
                if ($finalKet === '' || $finalKet === '-') {
                    $sheet->setCellValue("K{$row}", '-');
                    $sheet->getStyle("K{$row}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '64748B']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    ]);
                }

                // Warna badge status
                $fillColor = $statusFill[$absen->status] ?? 'FFFFFF';
                $fontColor = $statusFont[$absen->status] ?? '000000';
                $sheet->getStyle("F{$row}")->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fillColor]],
                    'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => $fontColor]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);

                $no++;
                $row++;
            }

            $dataRowEnd = $row - 1;

            // ==========================================================
            // BARIS TOTAL PER KARYAWAN (MENGGUNAKAN RUMUS SUM)
            // ==========================================================
            if ($dataRowStart <= $dataRowEnd) {
                $sheet->setCellValue("A{$row}", '');
                $sheet->setCellValue("B{$row}", '');
                $sheet->setCellValue("C{$row}", '');
                $sheet->setCellValue("D{$row}", '');
                $sheet->setCellValue("E{$row}", '');
                $sheet->setCellValue("F{$row}", 'TOTAL');

                // Rumus SUM untuk kolom G, H, I, J
                $sheet->setCellValue("G{$row}", "=SUM(G{$dataRowStart}:G{$dataRowEnd})");
                $sheet->setCellValue("H{$row}", "=SUM(H{$dataRowStart}:H{$dataRowEnd})");
                $sheet->setCellValue("I{$row}", "=SUM(I{$dataRowStart}:I{$dataRowEnd})");
                $sheet->setCellValue("J{$row}", "=SUM(J{$dataRowStart}:J{$dataRowEnd})");
                $sheet->setCellValue("K{$row}", '');

                // Style baris total
                $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 10],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E6E6E6']],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
                ]);
                $sheet
                    ->getStyle("A{$row}:F{$row}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet
                    ->getStyle("G{$row}:J{$row}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet
                    ->getStyle("G{$row}:J{$row}")
                    ->getNumberFormat()
                    ->setFormatCode('0');

                // Simpan posisi baris total untuk ringkasan
                $totalRow = $row;
                $row++;
            }

            $row++; // spasi

            // ==========================================================
            // RINGKASAN PER KARYAWAN (MENGGUNAKAN RUMUS DARI BARIS DATA)
            // ==========================================================
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'RINGKASAN — ' . strtoupper($karyawan->nama_lengkap ?? '-'));
            $sheet->getStyle("A{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '808080']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
            ]);
            $sheet->getRowDimension($row)->setRowHeight(20);
            $row++;

            // ==========================================================
            // RINGKASAN MENGGUNAKAN RUMUS DARI BARIS DATA
            // ==========================================================

            // 1. Jumlah Hari Kerja (menghitung baris dengan status Hadir, WFH, Perjalanan Dinas, atau Cuti)
            $sheet->mergeCells("A{$row}:F{$row}");
            $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Jumlah Hari Kerja (Hadir + WFH + Perjalanan Dinas + Cuti)');
            $sheet->setCellValue("G{$row}", "=COUNTIF(F{$dataRowStart}:F{$dataRowEnd},\"Hadir\")+COUNTIF(F{$dataRowStart}:F{$dataRowEnd},\"WFH\")+COUNTIF(F{$dataRowStart}:F{$dataRowEnd},\"Perjalanan Dinas\")+COUNTIF(F{$dataRowStart}:F{$dataRowEnd},\"Cuti\")");
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSummaryBg]],
                'font' => ['size' => 10],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
            ]);
            $sheet->getStyle("G{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $row++;

            // 2. Total Jam Kerja (menit) - dari kolom H
            $sheet->mergeCells("A{$row}:F{$row}");
            $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Total Jam Kerja (menit)');
            $sheet->setCellValue("G{$row}", "=SUM(H{$dataRowStart}:H{$dataRowEnd})");
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSummaryBg]],
                'font' => ['size' => 10],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
            ]);
            $sheet->getStyle("G{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            // Simpan row untuk referensi di rumus berikutnya
            $totalJamRow = $row;
            $row++;

            // 3. Total Lembur (menit) - dari kolom I
            $sheet->mergeCells("A{$row}:F{$row}");
            $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Total Lembur (menit)');
            $sheet->setCellValue("G{$row}", "=SUM(I{$dataRowStart}:I{$dataRowEnd})");
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSummaryBg]],
                'font' => ['size' => 10],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
            ]);
            $sheet->getStyle("G{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $row++;

            // 5. Total Keterlambatan (menit) - dari kolom G
            $sheet->mergeCells("A{$row}:F{$row}");
            $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Total Keterlambatan (menit)');
            $sheet->setCellValue("G{$row}", "=SUM(G{$dataRowStart}:G{$dataRowEnd})");
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSummaryBg]],
                'font' => ['size' => 10],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
            ]);
            $sheet->getStyle("G{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $row++;

            // 5b. Total Pulang Lebih Awal (menit) - dari kolom J
            $sheet->mergeCells("A{$row}:F{$row}");
            $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Total Pulang Lebih Awal (menit)');
            $sheet->setCellValue("G{$row}", "=SUM(J{$dataRowStart}:J{$dataRowEnd})");
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSummaryBg]],
                'font' => ['size' => 10],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
            ]);
            $sheet->getStyle("G{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $row++;

            // 6-12. Rekap Status (COUNTIF)
            $statuses = ['Hadir', 'WFH', 'Izin', 'Sakit', 'Alpha', 'Perjalanan Dinas', 'Cuti'];
            $statusLabels = ['Jumlah Hadir', 'Jumlah WFH', 'Jumlah Izin', 'Jumlah Sakit', 'Jumlah Alpha', 'Jumlah Perjalanan Dinas', 'Jumlah Cuti'];

            foreach ($statuses as $idx => $status) {
                $sheet->mergeCells("A{$row}:F{$row}");
                $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
                $sheet->setCellValue("A{$row}", $statusLabels[$idx]);
                $sheet->setCellValue("G{$row}", "=COUNTIF(F{$dataRowStart}:F{$dataRowEnd},\"{$status}\")");
                $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSummaryBg]],
                    'font' => ['size' => 10],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
                ]);
                $sheet->getStyle("G{$row}")->applyFromArray([
                    'font' => ['bold' => true],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
                $row++;
            }

            // 13. Jumlah Masuk di Hari Minggu & Senin (hanya yang benar-benar Hadir/WFH, bukan status Libur)
            $sheet->mergeCells("A{$row}:F{$row}");
            $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Jumlah Masuk di Hari Libur (Minggu & Senin)');
            $sheet->setCellValue("G{$row}", "=COUNTIFS(C{$dataRowStart}:C{$dataRowEnd},\"Minggu\",F{$dataRowStart}:F{$dataRowEnd},\"Hadir\")+COUNTIFS(C{$dataRowStart}:C{$dataRowEnd},\"Senin\",F{$dataRowStart}:F{$dataRowEnd},\"Hadir\")");
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSummaryBg]],
                'font' => ['size' => 10],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
            ]);
            $sheet->getStyle("G{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $row++;

            $row += 2;

            // ==========================================================
            // SIMPAN POSISI DATA UNTUK GRAND TOTAL
            // ==========================================================
            if ($grandTotalStartRow === null) {
                $grandTotalStartRow = $dataRowStart;
            }
            $grandTotalEndRow = $dataRowEnd;
        }

        // ==========================================================
        // RINGKASAN TOTAL SELURUH KARYAWAN (RUMUS DARI SEMUA DATA)
        // ==========================================================
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", 'RINGKASAN TOTAL SELURUH KARYAWAN');
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(26);
        $row++;

        // Grand Total menggunakan SUM dari semua baris data
        $totalKaryawanCount = $groups->count();
        if ($totalKaryawanCount === 0 || $grandTotalStartRow === null || $grandTotalEndRow === null) {
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Tidak ada data absensi pada periode/filter yang dipilih.');
            $sheet->getStyle("A{$row}")->applyFromArray([
                'font' => ['italic' => true, 'color' => ['rgb' => '808080']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
            $row++;
        } else {
            $grandPairs = [
                ['Jumlah Karyawan', $totalKaryawanCount],
                ['Total Hari Kerja (Hadir + WFH + Perjalanan Dinas + Cuti)', "=COUNTIF(F{$grandTotalStartRow}:F{$grandTotalEndRow},\"Hadir\")+COUNTIF(F{$grandTotalStartRow}:F{$grandTotalEndRow},\"WFH\")+COUNTIF(F{$grandTotalStartRow}:F{$grandTotalEndRow},\"Perjalanan Dinas\")+COUNTIF(F{$grandTotalStartRow}:F{$grandTotalEndRow},\"Cuti\")"],
                ['Total WFH', "=COUNTIF(F{$grandTotalStartRow}:F{$grandTotalEndRow},\"WFH\")"],
                ['Total Jam Kerja (menit)', "=SUM(H{$grandTotalStartRow}:H{$grandTotalEndRow})"],
                ['Total Lembur (menit)', "=SUM(I{$grandTotalStartRow}:I{$grandTotalEndRow})"],
                ['Total Keterlambatan (menit)', "=SUM(G{$grandTotalStartRow}:G{$grandTotalEndRow})"],
                ['Total Pulang Lebih Awal (menit)', "=SUM(J{$grandTotalStartRow}:J{$grandTotalEndRow})"]
            ];

            foreach ($grandPairs as [$label, $formula]) {
                $sheet->mergeCells("A{$row}:F{$row}");
                $sheet->mergeCells("G{$row}:{$lastCol}{$row}");
                $sheet->setCellValue("A{$row}", $label);
                $sheet->setCellValue("G{$row}", $formula);
                $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorGrandBg]],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $colorPrimary]]],
                ]);
                $sheet
                    ->getStyle("G{$row}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $row++;
            }
        }

        $sheet->freezePane('A4');
        $sheet->setSelectedCell('A1');

        // ==========================================================
        // SHEET TAMBAHAN: PERJALANAN DINAS & CUTI
        // ==========================================================
        $this->addPerjalananDinasSheet($spreadsheet, $perjalananDinasList ?? collect());
        $this->addCutiSheet($spreadsheet, $cutiList ?? collect());

        // ==========================================================
        // SHEET REKAP KETERLAMBATAN (otomatis, ranking paling telat)
        // ==========================================================
        $this->addRekapKeterlambatanSheet($spreadsheet, $absensis);

        $spreadsheet->setActiveSheetIndex(0);

        $fileName = 'Laporan_Absensi_' . Carbon::now($this->officeTimezone)->format('Ymd_His') . '.xlsx';
        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(
            function () use ($writer) {
                $writer->save('php://output');
            },
            $fileName,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
            ],
        );
    }

    /**
     * Tambahkan sheet "Perjalanan Dinas" berisi seluruh pengajuan perjalanan
     * dinas pada periode/filter yang sama dengan laporan absensi.
     */
    private function addPerjalananDinasSheet(Spreadsheet $spreadsheet, $items): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Perjalanan Dinas');

        $colorPrimary = '1F4E78';
        $colorHeader = '4472C4';
        $colorBandA = 'FFFFFF';
        $colorBandB = 'DCE6F1';
        $colorBorder = 'B7B7B7';

        $statusLabel = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'];

        $columns = ['No', 'Nama Karyawan', 'Kode Pegawai', 'Judul', 'Agenda', 'Tanggal Mulai', 'Tanggal Selesai', 'Durasi (hari)', 'Status', 'Tanggal Pengajuan', 'Catatan HR'];
        $lastCol = 'K';
        $colWidths = ['A' => 5, 'B' => 24, 'C' => 14, 'D' => 26, 'E' => 30, 'F' => 13, 'G' => 13, 'H' => 12, 'I' => 13, 'J' => 15, 'K' => 32];
        foreach ($colWidths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $row = 1;
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", 'LAPORAN PERJALANAN DINAS');
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(32);
        $row += 2;

        foreach ($columns as $i => $colName) {
            $col = chr(65 + $i);
            $sheet->setCellValue("{$col}{$row}", $colName);
        }
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorHeader]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(22);
        $row++;

        $no = 1;
        foreach ($items as $item) {
            $durasi = $item->tanggal_mulai && $item->tanggal_selesai ? $item->tanggal_mulai->diffInDays($item->tanggal_selesai) + 1 : 0;

            $sheet->setCellValue("A{$row}", $no);
            $sheet->setCellValue("B{$row}", $item->karyawan->nama_lengkap ?? '-');
            $sheet->setCellValue("C{$row}", $item->karyawan->kode_pegawai ?? '-');
            $sheet->setCellValue("D{$row}", $item->judul ?? '-');
            $sheet->setCellValue("E{$row}", $item->agenda ?? '-');
            $sheet->setCellValue("F{$row}", $item->tanggal_mulai ? $item->tanggal_mulai->format('d-m-Y') : '-');
            $sheet->setCellValue("G{$row}", $item->tanggal_selesai ? $item->tanggal_selesai->format('d-m-Y') : '-');
            $sheet->setCellValue("H{$row}", $durasi);
            $sheet->setCellValue("I{$row}", $statusLabel[$item->status] ?? $item->status);
            $sheet->setCellValue("J{$row}", $item->tanggal_pengajuan ? $item->tanggal_pengajuan->format('d-m-Y') : '-');
            $sheet->setCellValue("K{$row}", $item->catatan_hr ?? '-');

            $bandColor = $no % 2 === 0 ? $colorBandB : $colorBandA;
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bandColor]],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                'font' => ['size' => 10],
            ]);
            $sheet
                ->getStyle("A{$row}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet
                ->getStyle("F{$row}:I{$row}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $no++;
            $row++;
        }

        if ($no === 1) {
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Tidak ada data perjalanan dinas pada periode ini.');
            $sheet->getStyle("A{$row}")->applyFromArray([
                'font' => ['italic' => true, 'color' => ['rgb' => '808080']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
        }

        $sheet->freezePane('A4');
        $sheet->setSelectedCell('A1');
    }

    /**
     * Tambahkan sheet "Cuti" berisi seluruh pengajuan cuti pada periode/filter
     * yang sama dengan laporan absensi.
     */
    private function addCutiSheet(Spreadsheet $spreadsheet, $items): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Cuti');

        $colorPrimary = '1F4E78';
        $colorHeader = '4472C4';
        $colorBandA = 'FFFFFF';
        $colorBandB = 'DCE6F1';
        $colorBorder = 'B7B7B7';

        $statusLabel = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'];

        $columns = ['No', 'Nama Karyawan', 'Kode Pegawai', 'Jenis Cuti', 'Tanggal Mulai', 'Tanggal Selesai', 'Durasi (hari)', 'Status', 'Tanggal Pengajuan', 'Keterangan', 'Catatan HR'];
        $lastCol = 'K';
        $colWidths = ['A' => 5, 'B' => 24, 'C' => 14, 'D' => 18, 'E' => 13, 'F' => 13, 'G' => 12, 'H' => 13, 'I' => 15, 'J' => 28, 'K' => 28];
        foreach ($colWidths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $row = 1;
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", 'LAPORAN CUTI');
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(32);
        $row += 2;

        foreach ($columns as $i => $colName) {
            $col = chr(65 + $i);
            $sheet->setCellValue("{$col}{$row}", $colName);
        }
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorHeader]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(22);
        $row++;

        $no = 1;
        foreach ($items as $item) {
            $durasi = $item->tanggal_mulai && $item->tanggal_selesai ? $item->tanggal_mulai->diffInDays($item->tanggal_selesai) + 1 : 0;

            $sheet->setCellValue("A{$row}", $no);
            $sheet->setCellValue("B{$row}", $item->karyawan->nama_lengkap ?? '-');
            $sheet->setCellValue("C{$row}", $item->karyawan->kode_pegawai ?? '-');
            $sheet->setCellValue("D{$row}", $item->jenis_cuti ?? '-');
            $sheet->setCellValue("E{$row}", $item->tanggal_mulai ? $item->tanggal_mulai->format('d-m-Y') : '-');
            $sheet->setCellValue("F{$row}", $item->tanggal_selesai ? $item->tanggal_selesai->format('d-m-Y') : '-');
            $sheet->setCellValue("G{$row}", $durasi);
            $sheet->setCellValue("H{$row}", $statusLabel[$item->status] ?? $item->status);
            $sheet->setCellValue("I{$row}", $item->tanggal_pengajuan ? $item->tanggal_pengajuan->format('d-m-Y') : '-');
            $sheet->setCellValue("J{$row}", $item->keterangan ?? '-');
            $sheet->setCellValue("K{$row}", $item->catatan_hr ?? '-');

            $bandColor = $no % 2 === 0 ? $colorBandB : $colorBandA;
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bandColor]],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                'font' => ['size' => 10],
            ]);
            $sheet
                ->getStyle("A{$row}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet
                ->getStyle("E{$row}:H{$row}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $no++;
            $row++;
        }

        if ($no === 1) {
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Tidak ada data cuti pada periode ini.');
            $sheet->getStyle("A{$row}")->applyFromArray([
                'font' => ['italic' => true, 'color' => ['rgb' => '808080']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
        }

        $sheet->freezePane('A4');
        $sheet->setSelectedCell('A1');
    }

    /**
     * Tambahkan sheet "Rekap Keterlambatan" berisi ranking karyawan berdasarkan
     * total keterlambatan check-in. Otomatis diurutkan dari yang paling banyak
     * telat. Disertakan juga detail jumlah hari terlambat dan rata-rata telat.
     */
    private function addRekapKeterlambatanSheet(Spreadsheet $spreadsheet, $absensis): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Rekap Keterlambatan');

        $colorPrimary = 'C00000';
        $colorHeader = 'D9534F';
        $colorBandA = 'FFFFFF';
        $colorBandB = 'FDE8E8';
        $colorBorder = 'B7B7B7';
        $colorGold = 'FFD700';
        $colorSilver = 'C0C0C0';
        $colorBronze = 'CD7F32';

        $columns = ['Ranking', 'Nama Karyawan', 'Kode Pegawai', 'Divisi', 'Jabatan', 'Total Keterlambatan (menit)', 'Jumlah Hari Telat', 'Rata-rata Telat (menit)', 'Waktu Check-in Terparah', 'Keterangan'];
        $lastCol = 'J';
        $colWidths = ['A' => 10, 'B' => 24, 'C' => 14, 'D' => 18, 'E' => 20, 'F' => 22, 'G' => 16, 'H' => 22, 'I' => 20, 'J' => 24];
        foreach ($colWidths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $row = 1;
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", 'REKAP KETERLAMBATAN KARYAWAN');
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(32);
        $row++;

        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", 'Dicetak pada ' . Carbon::now($this->officeTimezone)->translatedFormat('d F Y, H:i') . ' WIB — Diurutkan berdasarkan total keterlambatan (terbanyak)');
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorPrimary]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(18);
        $row += 2;

        // Kelompokkan per karyawan, hitung total keterlambatan
        $grouped = $absensis->groupBy('karyawan_id');
        $rekap = collect();

        foreach ($grouped as $karyawanId => $items) {
            $karyawan = $items->first()->karyawan;
            $totalTerlambat = 0;
            $jumlahHariTelat = 0;
            $terparahCheckin = '';
            $terparahMenit = 0;

            foreach ($items as $item) {
                if ($item->check_in && $item->status === 'Hadir') {
                    $menit = $item->terlambat_menit;
                    $totalTerlambat += $menit;
                    if ($menit > 0) {
                        $jumlahHariTelat++;
                        if ($menit > $terparahMenit) {
                            $terparahMenit = $menit;
                            $terparahCheckin = $item->check_in->format('H:i') . ' (' . $item->tanggal->format('d/m/Y') . ')';
                        }
                    }
                }
            }

            $rataRata = $jumlahHariTelat > 0 ? round($totalTerlambat / $jumlahHariTelat) : 0;

            $rekap->push([
                'karyawan' => $karyawan,
                'total_terlambat' => $totalTerlambat,
                'jumlah_hari_telat' => $jumlahHariTelat,
                'rata_rata' => $rataRata,
                'terparah_checkin' => $terparahCheckin ?: '-',
                'keterangan' => $totalTerlambat > 60 ? 'Sangat Sering Telat' : ($totalTerlambat > 30 ? 'Sering Telat' : ($totalTerlambat > 0 ? 'Kadang Telat' : 'Tepat Waktu')),
            ]);
        }

        // Urutkan dari yang paling banyak telat
        $rekap = $rekap->sortByDesc('total_terlambat')->values();

        // HEADER TABEL
        foreach ($columns as $i => $colName) {
            $col = chr(65 + $i);
            $sheet->setCellValue("{$col}{$row}", $colName);
        }
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorHeader]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(22);
        $row++;

        $no = 1;
        $dataRowStart = $row;

        foreach ($rekap as $item) {
            $k = $item['karyawan'];

            $sheet->setCellValue("A{$row}", $no);
            $sheet->setCellValue("B{$row}", $k->nama_lengkap ?? '-');
            $sheet->setCellValue("C{$row}", $k->kode_pegawai ?? '-');
            $sheet->setCellValue("D{$row}", $k->divisi ?? '-');
            $sheet->setCellValue("E{$row}", $k->jabatan ?? '-');
            $sheet->setCellValue("F{$row}", $item['total_terlambat']);
            $sheet->setCellValue("G{$row}", $item['jumlah_hari_telat']);
            $sheet->setCellValue("H{$row}", $item['rata_rata']);
            $sheet->setCellValue("I{$row}", $item['terparah_checkin']);
            $sheet->setCellValue("J{$row}", $item['keterangan']);

            $bandColor = $no % 2 === 0 ? $colorBandB : $colorBandA;
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bandColor]],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                'font' => ['size' => 10],
            ]);

            // Ranking badges
            if ($no === 1) {
                $sheet->getStyle("A{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'B8860B']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorGold]],
                ]);
            } elseif ($no === 2) {
                $sheet->getStyle("A{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '555555']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorSilver]],
                ]);
            } elseif ($no === 3) {
                $sheet->getStyle("A{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '8B4513']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $colorBronze]],
                ]);
            }

            // Warna keterangan berdasarkan tingkat keterlambatan
            $ketColor = match ($item['keterangan']) {
                'Sangat Sering Telat' => 'F8CBAD',
                'Sering Telat' => 'FCE4D6',
                'Kadang Telat' => 'FFEB9C',
                default => 'C6EFCE',
            };
            $ketFontColor = match ($item['keterangan']) {
                'Sangat Sering Telat' => 'C00000',
                'Sering Telat' => 'C55A11',
                'Kadang Telat' => '9C6500',
                default => '1E7B34',
            };
            $sheet->getStyle("J{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $ketColor]],
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => $ketFontColor]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);

            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$row}:H{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$row}:H{$row}")->getNumberFormat()->setFormatCode('0');

            $no++;
            $row++;
        }

        $dataRowEnd = $row - 1;

        // BARIS TOTAL
        if ($dataRowStart <= $dataRowEnd) {
            $sheet->setCellValue("A{$row}", '');
            $sheet->setCellValue("B{$row}", '');
            $sheet->setCellValue("C{$row}", '');
            $sheet->setCellValue("D{$row}", '');
            $sheet->setCellValue("E{$row}", 'TOTAL');
            $sheet->setCellValue("F{$row}", "=SUM(F{$dataRowStart}:F{$dataRowEnd})");
            $sheet->setCellValue("G{$row}", "=SUM(G{$dataRowStart}:G{$dataRowEnd})");
            $sheet->setCellValue("H{$row}", "=IF(G{$row}>0, F{$row}/G{$row}, 0)");
            $sheet->setCellValue("I{$row}", '');
            $sheet->setCellValue("J{$row}", '');

            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E6E6E6']],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $colorBorder]]],
            ]);
            $sheet->getStyle("A{$row}:E{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$row}:H{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$row}:H{$row}")->getNumberFormat()->setFormatCode('0');
        }

        if ($rekap->isEmpty()) {
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->setCellValue("A{$row}", 'Tidak ada data keterlambatan pada periode ini.');
            $sheet->getStyle("A{$row}")->applyFromArray([
                'font' => ['italic' => true, 'color' => ['rgb' => '808080']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
        }

        $sheet->freezePane('A5');
        $sheet->setSelectedCell('A1');
    }

    private function getChartData($request)
    {
        $query = $this->applyAbsensiFilters(Absensi::with('karyawan'), $request);

        $absensis = $query->get();

        $workStart = Carbon::parse(Absensi::WORK_START_TIME, $this->officeTimezone);
        $terlambatCount = $absensis->filter(function ($item) use ($workStart) {
            if ($item->status !== 'Hadir' || !$item->check_in || !$item->tanggal) {
                return false;
            }
            $checkIn = Carbon::parse($item->tanggal->format('Y-m-d') . ' ' . $item->check_in->format('H:i:s'));
            return $checkIn->greaterThan($workStart);
        })->count();

        return [
            'hadir' => $absensis->where('status', 'Hadir')->count(),
            'izin' => $absensis->where('status', 'Izin')->count(),
            'sakit' => $absensis->where('status', 'Sakit')->count(),
            'alpha' => $absensis->where('status', 'Alpha')->count(),
            'perjalanan_dinas' => $absensis->where('status', 'Perjalanan Dinas')->count(),
            'cuti' => $absensis->where('status', 'Cuti')->count(),
            'total' => $absensis->count(),
            'terlambat' => $terlambatCount,
            'valid_location' => $absensis->where('is_valid_location', true)->count(),
            'invalid_location' => $absensis->where('is_valid_location', false)->count(),
        ];
    }

    public function detail($id)
    {
        $absensi = Absensi::with('karyawan')->findOrFail($id);

        $distances = [];
        if ($absensi->latitude && $absensi->longitude) {
            foreach ($this->getOfficeLocations() as $name => $coords) {
                $distances[$name] = $this->haversineDistance($absensi->latitude, $absensi->longitude, $coords['latitude'], $coords['longitude']);
            }
        }

        // Kalau statusnya "Perjalanan Dinas", cari data perjalanan dinas terkait
        // supaya HR bisa lihat konteks periode & surat tugasnya.
        $perjalananDinas = null;
        if ($absensi->status === 'Perjalanan Dinas') {
            $perjalananDinas = \App\Models\PerjalananDinas::where('karyawan_id', $absensi->karyawan_id)->whereDate('tanggal_mulai', '<=', $absensi->tanggal)->whereDate('tanggal_selesai', '>=', $absensi->tanggal)->latest('id')->first();
        }

        // Kalau statusnya "Cuti", cari pengajuan cuti terkait (pending atau approved)
        // supaya HR bisa lihat konteks periode & keterangan pengajuannya.
        $cutiInfo = null;
        if ($absensi->status === 'Cuti') {
            $cutiInfo = \App\Models\Cuti::pengajuan()
                ->where('karyawan_id', $absensi->karyawan_id)
                ->whereIn('status', ['pending', 'approved'])
                ->whereDate('tanggal_mulai', '<=', $absensi->tanggal)
                ->whereDate('tanggal_selesai', '>=', $absensi->tanggal)
                ->latest('id')
                ->first();
        }

        // Ambil previous dan next ID
        $prevNext = $this->getPrevNextIds($id);

        return view('hr.absensi.detail', compact('absensi', 'distances', 'perjalananDinas', 'cutiInfo', 'prevNext'));
    }

    private function getPrevNextIds($currentId)
    {
        $ids = Absensi::orderBy('tanggal', 'desc')->pluck('id')->toArray();
        $index = array_search($currentId, $ids);
        return [
            'prev' => $index > 0 ? $ids[$index - 1] : null,
            'next' => $index < count($ids) - 1 ? $ids[$index + 1] : null,
        ];
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:Hadir,Izin,Sakit,Alpha,Perjalanan Dinas,Cuti,WFH,Libur',
            'keterangan' => 'nullable|string',
        ]);

        $absensi = Absensi::findOrFail($id);
        $absensi->status = $request->status;
        $absensi->keterangan = $request->keterangan;
        $absensi->save();

        return redirect()->route('hr.absensi.index')->with('success', 'Status absensi berhasil diupdate');
    }

    /**
     * ==========================================================
     * VERIFIKASI ABSEN MANUAL OLEH HR
     * ==========================================================
     * Dipakai kalau karyawan lupa/tidak bisa check-in atau check-out sendiri.
     * Lokasi TIDAK diinput manual -- diambil otomatis dari lokasi GPS HR saat
     * menekan tombol verifikasi, lalu dicocokkan ke kantor terdekat, supaya
     * kolom Lokasi tetap konsisten dengan data absensi karyawan biasa.
     */

    /**
     * Verifikasi check-in manual oleh HR.
     */
    public function manualCheckIn(Request $request, $id)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        $absensi = Absensi::findOrFail($id);

        if ($absensi->check_in) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Karyawan ini sudah punya data check-in.',
                ],
                400,
            );
        }

        $now = Carbon::now($this->officeTimezone);

        // Cocokkan lokasi HR saat ini ke kantor terdekat (tanpa batas radius/akurasi,
        // karena ini verifikasi manual oleh HR, bukan absensi mandiri karyawan).
        $locationCheck = $this->isValidLocation((float) $request->latitude, (float) $request->longitude, $this->maxRadius, null, $absensi->karyawan_id);
        $hrName = Auth::user()->nama_lengkap ?? 'HR';

        $absensi->check_in = $now;
        $absensi->kantor_cabang = $locationCheck['location_name'] ?? $locationCheck['nearest'];
        $absensi->latitude = $request->latitude;
        $absensi->longitude = $request->longitude;
        $absensi->is_valid_location = true;

        if (!$absensi->status || $absensi->status === 'Alpha') {
            $absensi->status = 'Hadir';
        }

        $catatanVerifikasi = 'Check-in diverifikasi manual oleh HR (' . $hrName . ') pada ' . $now->format('d-m-Y H:i');
        $absensi->keterangan = $absensi->keterangan ? $absensi->keterangan . ' | ' . $catatanVerifikasi : $catatanVerifikasi;

        $absensi->save();

        return response()->json([
            'success' => true,
            'message' => 'Check-in berhasil diverifikasi secara manual.',
            'data' => [
                'check_in' => $now->format('H:i'),
                'kantor_cabang' => $absensi->kantor_cabang,
            ],
        ]);
    }

    /**
     * Verifikasi check-out manual oleh HR.
     */
    public function manualCheckOut(Request $request, $id)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        $absensi = Absensi::findOrFail($id);

        if (!$absensi->check_in) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Karyawan ini belum check-in, tidak bisa diverifikasi check-out.',
                ],
                400,
            );
        }

        if ($absensi->check_out) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Karyawan ini sudah punya data check-out.',
                ],
                400,
            );
        }

        $now = Carbon::now($this->officeTimezone);

        $locationCheck = $this->isValidLocation((float) $request->latitude, (float) $request->longitude, $this->maxRadius, null, $absensi->karyawan_id);
        $hrName = Auth::user()->nama_lengkap ?? 'HR';

        $checkInTime = Carbon::parse($absensi->check_in);
        $totalJamKerja = max(0, (int) round($checkInTime->diffInMinutes($now) / 60));

        $absensi->check_out = $now;
        $absensi->total_jam_kerja = $totalJamKerja;

        // Kalau kolom lokasi belum kebisi (mis. checkin lama tanpa lokasi), lengkapi
        // dari lokasi HR sekarang. Kalau sudah ada (dari checkin karyawan/HR), biarkan.
        if (!$absensi->kantor_cabang) {
            $absensi->kantor_cabang = $locationCheck['location_name'] ?? $locationCheck['nearest'];
        }

        $catatanVerifikasi = 'Check-out diverifikasi manual oleh HR (' . $hrName . ') pada ' . $now->format('d-m-Y H:i');
        $absensi->keterangan = $absensi->keterangan ? $absensi->keterangan . ' | ' . $catatanVerifikasi : $catatanVerifikasi;

        $absensi->save();

        return response()->json([
            'success' => true,
            'message' => 'Check-out berhasil diverifikasi secara manual.',
            'data' => [
                'check_out' => $now->format('H:i'),
                'total_jam_kerja' => $totalJamKerja,
            ],
        ]);
    }

    /**
     * ==========================================================
     * VERIFIKASI ABSEN - HALAMAN HR
     * ==========================================================
     * HR dapat melihat seluruh data absensi karyawan hari ini dan
     * melakukan verifikasi check-in / check-out secara manual.
     * Lokasi diambil dari device HR (latitude & longitude).
     */

    /**
     * Halaman verifikasi absen - menampilkan data presensi karyawan dalam
     * RENTANG TANGGAL terpilih (1 baris = 1 karyawan x 1 tanggal).
     *
     * Filter yang didukung (semua diproses di server supaya hasilnya
     * mencakup seluruh halaman, bukan hanya baris yang sedang tampil):
     *   - start_date & end_date : rentang tanggal absensi
     *   - tanggal (legacy)      : dipakai kalau rentang tidak diisi
     *   - q                     : cari nama / kode pegawai / jabatan
     *   - divisi                : filter divisi karyawan
     *   - status                : filter status absensi
     */
    public function verifikasiIndex(Request $request)
    {
        $today = Carbon::today($this->officeTimezone);
        $maxRangeDays = 31; // batas rentang supaya query & loop tetap ringan

        // --------------------------------------------------
        // 1. Rentang tanggal (dari - sampai, atau via Bulan/Tahun periode 26-25)
        //    Default saat halaman pertama dibuka/reset: hari ini ($today)
        // --------------------------------------------------
        $startDate = $this->parseFilterDate($request->input('start_date'));
        $endDate   = $this->parseFilterDate($request->input('end_date'));

        $selectedMonth = $request->filled('month') ? (int) $request->input('month') : null;
        $selectedYear  = $request->filled('year') ? (int) $request->input('year') : $today->year;

        if ((!$startDate || !$endDate) && $selectedMonth && $selectedMonth >= 1 && $selectedMonth <= 12) {
            [$periodStart, $periodEnd] = $this->resolveCutOffPeriodRange($selectedMonth, $selectedYear);
            $startDate = $startDate ?: $periodStart->startOfDay();
            $endDate   = $endDate ?: $periodEnd->startOfDay();
        }

        // Kompatibilitas dengan parameter lama "tanggal" (single date)
        if (!$startDate || !$endDate) {
            $legacy = $this->parseFilterDate($request->input('tanggal'));
            if ($legacy) {
                $startDate = $startDate ?: $legacy;
                $endDate   = $endDate ?: $legacy;
            }
        }

        $startDate = $startDate ?: $today->copy();
        $endDate   = $endDate ?: $startDate->copy();

        if ($endDate->lt($startDate)) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        if ($startDate->diffInDays($endDate) >= $maxRangeDays) {
            $startDate = $endDate->copy()->subDays($maxRangeDays - 1);
        }

        // --------------------------------------------------
        // 2. Filter karyawan (server-side)
        // --------------------------------------------------
        $q            = is_string($request->input('q')) ? trim($request->input('q')) : '';
        $divisiFilter = is_string($request->input('divisi')) ? trim($request->input('divisi')) : '';
        $statusFilter = is_string($request->input('status')) ? trim($request->input('status')) : '';

        $karyawanQuery = Karyawan::query();

        if ($q !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            $karyawanQuery->where(function ($query) use ($like) {
                $query->where('nama_lengkap', 'like', $like)
                    ->orWhere('kode_pegawai', 'like', $like)
                    ->orWhere('jabatan', 'like', $like);
            });
        }

        if ($divisiFilter !== '') {
            $karyawanQuery->where('divisi', $divisiFilter);
        }

        $karyawans = $karyawanQuery->orderBy('nama_lengkap')->get();

        $divisiList = Karyawan::query()
            ->whereNotNull('divisi')
            ->where('divisi', '!=', '')
            ->distinct()
            ->orderBy('divisi')
            ->pluck('divisi');

        // --------------------------------------------------
        // 3. Data absensi untuk seluruh rentang (1 query)
        // --------------------------------------------------
        $absensiMap = [];
        $absensis = Absensi::whereBetween('tanggal', [$startDate, $endDate])->get();
        foreach ($absensis as $absensi) {
            $key = $absensi->karyawan_id . '|' . Carbon::parse($absensi->tanggal)->format('Y-m-d');
            $absensiMap[$key] = $absensi;
        }

        // --------------------------------------------------
        // 4. Susun baris: tanggal terbaru dulu, lalu nama karyawan
        // --------------------------------------------------
        $dates = [];
        for ($cursor = $startDate->copy(); $cursor->lte($endDate); $cursor->addDay()) {
            $dates[] = $cursor->format('Y-m-d');
        }
        $dates = array_reverse($dates);

        $allRows = collect();
        foreach ($dates as $tanggalStr) {
            $tanggalDate = Carbon::createFromFormat('Y-m-d', $tanggalStr, $this->officeTimezone);
            $hariTeks = $tanggalDate->format('D');

            foreach ($karyawans as $karyawan) {
                $absensi = $absensiMap[$karyawan->id . '|' . $tanggalStr] ?? null;
                if ($absensi) {
                    $status = $absensi->status ?? 'Alpha';
                } else {
                    $emptyInfo = $this->resolveEmptyDayStatus($tanggalDate, $today);
                    $status = $emptyInfo['status'];
                }

                if ($statusFilter !== '' && $status !== $statusFilter) {
                    continue;
                }

                $durasiTeks = '-';
                if ($absensi && $absensi->check_in && $absensi->check_out) {
                    $durasiTeks = Absensi::formatDurasiKerja($absensi->check_in, $absensi->check_out, $tanggalStr);
                }

                $allRows->push([
                    'id' => $karyawan->id,
                    'tanggal' => $tanggalStr,
                    'tanggal_teks' => $tanggalDate->format('d/m/Y'),
                    'hari' => $hariTeks,
                    'nama' => $karyawan->nama_lengkap ?? '-',
                    'kode_pegawai' => $karyawan->kode_pegawai ?? '-',
                    'jabatan' => $karyawan->jabatan ?? '-',
                    'divisi' => $karyawan->divisi ?? '-',
                    'absensi_id' => $absensi ? $absensi->id : null,
                    'check_in' => $absensi && $absensi->check_in ? Carbon::parse($absensi->check_in)->format('H:i') : null,
                    'check_out' => $absensi && $absensi->check_out ? Carbon::parse($absensi->check_out)->format('H:i') : null,
                    'total_jam_kerja' => $absensi ? ($absensi->total_jam_kerja ?? 0) : 0,
                    'durasi_teks' => $durasiTeks,
                    'status' => $status,
                    'kantor_cabang' => $absensi ? ($absensi->kantor_cabang ?? '-') : '-',
                    'keterangan' => $absensi ? ($absensi->keterangan ?? '') : '',
                ]);
            }
        }

        $stats = [
            'total' => $allRows->count(),
            'sudah_checkin' => $allRows->where('check_in', '!=', null)->count(),
            'sudah_checkout' => $allRows->where('check_out', '!=', null)->count(),
            'belum_absen' => $allRows->where('status', 'Alpha')->count(),
            'jumlah_hari' => count($dates),
            'jumlah_karyawan' => $karyawans->count(),
        ];

        $perPage = 10;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $total = $allRows->count();

        // Clamp halaman aktif supaya tidak pernah melewati halaman terakhir
        // (mis. URL membawa ?page=99 setelah filter menyempit).
        $maxPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $maxPage);

        $rowsData = $allRows->slice(($page - 1) * $perPage, $perPage)->values();

        $paginator = new LengthAwarePaginator($rowsData, $total, $perPage, $page, [
            'path' => route('hr.absensi.verifikasi'),
            'query' => $request->query(),
        ]);

        $filters = [
            'start_date' => $startDate->format('Y-m-d'),
            'end_date' => $endDate->format('Y-m-d'),
            'month' => $selectedMonth,
            'year' => $selectedYear,
            'q' => $q,
            'divisi' => $divisiFilter,
            'status' => $statusFilter,
        ];

        $karyawanSuggestions = Karyawan::orderBy('nama_lengkap')
            ->get(['id', 'nama_lengkap', 'kode_pegawai', 'jabatan', 'divisi'])
            ->map(fn ($k) => [
                'nama' => $k->nama_lengkap,
                'kode' => $k->kode_pegawai ?? '',
                'jabatan' => $k->jabatan ?? '',
                'divisi' => $k->divisi ?? '',
            ])
            ->values();

        return view('hr.absensi.verifikasi', compact('paginator', 'stats', 'filters', 'divisiList', 'karyawanSuggestions'));
    }

    /**
     * Parse nilai input tanggal filter dengan aman.
     * Mengembalikan null (bukan exception) kalau kosong / format salah,
     * supaya parameter URL yang rusak tidak membuat halaman error 500.
     */
    private function parseFilterDate($value): ?Carbon
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value), $this->officeTimezone)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Simpan verifikasi absen manual dari halaman verifikasi.
     * HR input jam check-in dan/atau jam check-out SECARA MANUAL (bukan jam server).
     * GPS diambil dari device HR.
     * Menerima JSON request via AJAX.
     */
    public function verifikasiStore(Request $request)
    {
        $request->validate([
            'karyawan_id'  => 'required|exists:karyawans,id',
            'latitude'     => 'nullable|numeric|between:-90,90',
            'longitude'    => 'nullable|numeric|between:-180,180',
            'tanggal'      => 'required|date',
            'jam_masuk'    => 'nullable|string',
            'jam_keluar'   => 'nullable|string',
            'status'       => 'nullable|string|in:Hadir,Izin,Sakit,Alpha,Perjalanan Dinas,Cuti,WFH,Libur',
            'keterangan'   => 'nullable|string|max:500',
        ]);

        $karyawanId   = $request->karyawan_id;
        $selectedDate = Carbon::parse($request->tanggal, $this->officeTimezone)->startOfDay();
        $tanggalStr   = $selectedDate->format('Y-m-d');
        $now          = Carbon::now($this->officeTimezone);
        $hrName       = Auth::user()->nama_lengkap ?? 'HR';

        $cleanIn = null;
        if ($request->filled('jam_masuk')) {
            $cleanIn = trim($request->jam_masuk);
            if (strlen($cleanIn) === 5) $cleanIn .= ':00';
        }

        $cleanOut = null;
        if ($request->filled('jam_keluar')) {
            $cleanOut = trim($request->jam_keluar);
            if (strlen($cleanOut) === 5) $cleanOut .= ':00';
        }

        // Otomatis hitung total jam kerja menggunakan helper model Absensi
        $totalJamKerja = 0;
        $durasiTeks = '0 Jam';
        if ($cleanIn && $cleanOut) {
            $totalJamKerja = Absensi::calculateTotalJamKerja($cleanIn, $cleanOut, $tanggalStr);
            $durasiTeks = Absensi::formatDurasiKerja($cleanIn, $cleanOut, $tanggalStr);
        }

        $lat = $request->filled('latitude') ? (float) $request->latitude : null;
        $lng = $request->filled('longitude') ? (float) $request->longitude : null;
        $locationCheck = null;
        if ($lat && $lng) {
            $locationCheck = $this->isValidLocation($lat, $lng, $this->maxRadius, null, $karyawanId);
        }

        $absensi = Absensi::where('karyawan_id', $karyawanId)
            ->whereDate('tanggal', $selectedDate)
            ->first();

        // Tentukan status yang sesuai
        $statusToSet = $request->input('status');
        if (!$statusToSet) {
            if ($cleanIn || $cleanOut) {
                $statusToSet = 'Hadir';
            } elseif ($absensi) {
                $statusToSet = $absensi->status ?? 'Alpha';
            } else {
                $statusToSet = 'Alpha';
            }
        }

        // Jika HR menetapkan status Libur, kosongkan jam masuk/keluar & total jam kerja
        if ($statusToSet === 'Libur') {
            $cleanIn = null;
            $cleanOut = null;
            $totalJamKerja = 0;
            $durasiTeks = '0 Jam';
        }

        // Catatan Verifikasi HR:
        // - Jika HR mengisi keterangan kegiatan manual (mis. WFH, Mengajar, Lomba), simpan teksnya apa adanya.
        // - Jika dikosongkan saat verifikasi manual, beri penanda singkat 'Verifikasi manual'
        //   (tidak lagi memakai kalimat panjang "Check-in ... diverifikasi/diperbarui manual oleh HR...").
        $manualKeterangan = trim((string) $request->input('keterangan', ''));
        $keteranganFinal = $manualKeterangan !== '' ? $manualKeterangan : 'Verifikasi manual';

        if ($absensi) {
            $absensi->check_in = $cleanIn;
            $absensi->check_out = $cleanOut;
            $absensi->total_jam_kerja = $totalJamKerja;
            $absensi->status = $statusToSet;
            if ($locationCheck) {
                $absensi->kantor_cabang = $locationCheck['location_name'] ?? $locationCheck['nearest'];
                $absensi->latitude = $lat;
                $absensi->longitude = $lng;
                $absensi->is_valid_location = true;
            }
            $absensi->keterangan = $keteranganFinal;
            $absensi->save();
        } else {
            $kantorCabang = $locationCheck ? ($locationCheck['location_name'] ?? $locationCheck['nearest']) : 'Kantor Pusat';
            $absensi = Absensi::create([
                'karyawan_id' => $karyawanId,
                'tanggal' => $selectedDate,
                'check_in' => $cleanIn,
                'check_out' => $cleanOut,
                'total_jam_kerja' => $totalJamKerja,
                'kantor_cabang' => $kantorCabang,
                'latitude' => $lat,
                'longitude' => $lng,
                'is_valid_location' => ($lat && $lng) ? true : false,
                'status' => $statusToSet,
                'keterangan' => $keteranganFinal,
            ]);
        }

        $karyawan = Karyawan::find($karyawanId);
        $namaKaryawan = $karyawan->nama_lengkap ?? 'Karyawan';
        $inDisplay = $cleanIn ? substr($cleanIn, 0, 5) : '-';
        $outDisplay = $cleanOut ? substr($cleanOut, 0, 5) : '-';

        return response()->json([
            'success' => true,
            'message' => "Presensi {$namaKaryawan} berhasil diperbarui. Jam Masuk: {$inDisplay}, Jam Keluar: {$outDisplay}, Total Jam Kerja: {$totalJamKerja} Jam ({$durasiTeks}).",
            'data' => [
                'id' => $absensi->id,
                'karyawan_id' => $karyawanId,
                'check_in' => $inDisplay,
                'check_out' => $outDisplay,
                'total_jam_kerja' => $totalJamKerja,
                'durasi_teks' => $durasiTeks,
                'status' => $absensi->status,
                'kantor_cabang' => $absensi->kantor_cabang ?? '-',
                'keterangan' => $absensi->keterangan ?? '',
            ],
        ]);
    }

    /**
     * ==========================================================
     * RESUME ABSENSI — RINGKASAN PERFORMA KARYAWAN
     * ==========================================================
     * Halaman HR yang menampilkan:
     *   - Statistik ringkas periode yang dipilih
     *   - Top 10 karyawan paling banyak jam kerja
     *   - Bottom 5 karyawan paling sering telat
     *
     * Menggunakan filter yang sama dengan halaman index absensi.
     */
    public function resume(Request $request)
    {
        $request = $this->withDefaultMonthFilter($request);

        $query = $this->applyAbsensiFilters(Absensi::with('karyawan'), $request);
        $absensis = $query->get();

        // ==========================================================
        // STATISTIK RINGKAS
        // ==========================================================
        $totalKaryawanHadir = $absensis->where('status', 'Hadir')->pluck('karyawan_id')->unique()->count();
        $totalAbsensi = $absensis->count();
        $totalHadir = $absensis->where('status', 'Hadir')->count();
        $totalIzin = $absensis->where('status', 'Izin')->count();
        $totalSakit = $absensis->where('status', 'Sakit')->count();
        $totalAlpha = $absensis->where('status', 'Alpha')->count();
        $totalDinas = $absensis->where('status', 'Perjalanan Dinas')->count();
        $totalCuti = $absensis->where('status', 'Cuti')->count();

        // Rata-rata jam kerja (dari yang hadir & punya check_in & check_out)
        $rataRataJamKerja = 0;
        $hadirWithTime = $absensis->filter(fn($a) => $a->status === 'Hadir' && $a->check_in && $a->check_out);
        if ($hadirWithTime->count() > 0) {
            $totalMenitAll = $hadirWithTime->sum(fn($a) => $a->total_menit_kerja);
            $rataRataJamKerja = round($totalMenitAll / $hadirWithTime->count() / 60, 1);
        }

        // Total hari terlambat
        $totalHariTerlambat = $absensis->filter(fn($a) => $a->status === 'Hadir' && $a->check_in && $a->terlambat_menit > 0)->count();

        // ==========================================================
        // TOP 10 — PALING BANYAK JAM KERJA
        // ==========================================================
        $grouped = $absensis->where('status', 'Hadir')->where('check_in', '!=', null)->where('check_out', '!=', null)
            ->groupBy('karyawan_id');

        $topJamKerja = collect();
        foreach ($grouped as $karyawanId => $items) {
            $karyawan = $items->first()->karyawan;
            $totalMenit = $items->sum(fn($a) => $a->total_menit_kerja);
            $jumlahHari = $items->count();

            $topJamKerja->push([
                'karyawan' => $karyawan,
                'total_menit' => $totalMenit,
                'total_jam' => floor($totalMenit / 60),
                'total_sisa_menit' => $totalMenit % 60,
                'jumlah_hari' => $jumlahHari,
            ]);
        }

        $topJamKerja = $topJamKerja->sortByDesc('total_menit')->take(10)->values();

        // ==========================================================
        // BOTTOM 5 — PALING SERING TELAT
        // ==========================================================
        $telatGrouped = $absensis->filter(fn($a) => $a->status === 'Hadir' && $a->check_in)
            ->groupBy('karyawan_id');

        $bottomTelat = collect();
        foreach ($telatGrouped as $karyawanId => $items) {
            $karyawan = $items->first()->karyawan;
            $jumlahHariTelat = 0;
            $totalMenitTelat = 0;
            $terparahMenit = 0;
            $terparahCheckin = '';

            foreach ($items as $item) {
                $menit = $item->terlambat_menit;
                if ($menit > 0) {
                    $jumlahHariTelat++;
                    $totalMenitTelat += $menit;
                    if ($menit > $terparahMenit) {
                        $terparahMenit = $menit;
                        $terparahCheckin = $item->check_in->format('H:i') . ' (' . $item->tanggal->format('d/m/Y') . ')';
                    }
                }
            }

            if ($jumlahHariTelat > 0) {
                $bottomTelat->push([
                    'karyawan' => $karyawan,
                    'jumlah_hari_telat' => $jumlahHariTelat,
                    'total_menit_telat' => $totalMenitTelat,
                    'rata_rata' => round($totalMenitTelat / $jumlahHariTelat),
                    'terparah_checkin' => $terparahCheckin,
                    'keterangan' => $totalMenitTelat > 60 ? 'Sangat Sering Telat' : ($totalMenitTelat > 30 ? 'Sering Telat' : 'Kadang Telat'),
                ]);
            }
        }

        $bottomTelat = $bottomTelat->sortByDesc('total_menit_telat')->take(5)->values();

        // Data untuk filter
        $selectedMonth = $request->input('month');
        $selectedYear = $request->input('year');

        return view('hr.absensi.resume', compact(
            'absensis',
            'topJamKerja',
            'bottomTelat',
            'totalKaryawanHadir',
            'totalAbsensi',
            'totalHadir',
            'totalIzin',
            'totalSakit',
            'totalAlpha',
            'totalDinas',
            'totalCuti',
            'rataRataJamKerja',
            'totalHariTerlambat',
            'selectedMonth',
            'selectedYear',
        ));
    }
}
