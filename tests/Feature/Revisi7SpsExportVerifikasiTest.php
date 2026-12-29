<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\HariLibur;
use App\Models\Karyawan;
use App\Models\SunnahDaily;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class Revisi7SpsExportVerifikasiTest extends TestCase
{
    use RefreshDatabase;

    private function createKaryawan(array $overrides = []): Karyawan
    {
        static $counter = 1;
        $idx = $counter++;

        return Karyawan::create(array_merge([
            'kode_pegawai' => 'PEG-' . str_pad((string) $idx, 3, '0', STR_PAD_LEFT),
            'email' => "user{$idx}@example.com",
            'kata_sandi' => bcrypt('password123'),
            'nama_lengkap' => "Karyawan {$idx}",
            'posisi' => 'karyawan',
            'jabatan' => 'Staff',
            'divisi' => 'Operasional',
            'status' => 'Karyawan Tetap',
            'tanggal_bergabung' => '2025-01-01',
        ], $overrides));
    }

    public function test_sunnah_7sps_allows_last_7_days_and_rejects_older_or_future(): void
    {
        $karyawan = $this->createKaryawan();
        $this->actingAs($karyawan);

        $today = Carbon::today();
        $hMinus6 = $today->copy()->subDays(6)->format('Y-m-d');
        $hMinus7 = $today->copy()->subDays(7)->format('Y-m-d');
        $tomorrow = $today->copy()->addDay()->format('Y-m-d');

        // H-0 (hari ini) diizinkan
        $resToday = $this->postJson(route('karyawan.sunnah.save'), [
            'field_name' => 'sholat_tahajud',
            'tanggal' => $today->format('Y-m-d'),
            'sholat_tahajud' => true,
        ]);
        $resToday->assertStatus(200)->assertJson(['success' => true]);

        // H-6 (hari ke-7 mundur) diizinkan
        $resH6 = $this->postJson(route('karyawan.sunnah.save'), [
            'field_name' => 'sholat_tahajud',
            'tanggal' => $hMinus6,
            'sholat_tahajud' => true,
        ]);
        $resH6->assertStatus(200)->assertJson(['success' => true]);
        $this->assertTrue(SunnahDaily::where('karyawan_id', $karyawan->id)->whereDate('tanggal', $hMinus6)->exists());

        // H-7 ditolak (422)
        $resH7 = $this->postJson(route('karyawan.sunnah.save'), [
            'field_name' => 'sholat_tahajud',
            'tanggal' => $hMinus7,
            'sholat_tahajud' => true,
        ]);
        $resH7->assertStatus(422)->assertJson(['success' => false]);

        // Besok ditolak (422)
        $resTomorrow = $this->postJson(route('karyawan.sunnah.save'), [
            'field_name' => 'sholat_tahajud',
            'tanggal' => $tomorrow,
            'sholat_tahajud' => true,
        ]);
        $resTomorrow->assertStatus(422)->assertJson(['success' => false]);
    }

    public function test_export_excel_uses_cutoff_26_to_25_and_includes_alpha_for_missing_days(): void
    {
        $hr = $this->createKaryawan(['posisi' => 'hr', 'nama_lengkap' => 'HR Manager']);
        $karyawanHadir = $this->createKaryawan(['nama_lengkap' => 'Ahmad Hadir']);
        $karyawanKosong = $this->createKaryawan(['nama_lengkap' => 'Budi Tanpa Absen']);

        Absensi::create([
            'karyawan_id' => $karyawanHadir->id,
            'tanggal' => '2026-12-01',
            'check_in' => '07:40:00',
            'check_out' => '16:10:00',
            'status' => 'Hadir',
            'total_jam_kerja' => 8,
        ]);

        $this->actingAs($hr);

        $response = $this->get(route('hr.absensi.export', [
            'month' => 12,
            'year' => 2026,
        ]));

        $response->assertStatus(200);

        $tmpFile = tempnam(sys_get_temp_dir(), 'absensi_test_') . '.xlsx';
        file_put_contents($tmpFile, $response->streamedContent());

        try {
            $spreadsheet = IOFactory::load($tmpFile);
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, false, false, false);
            $flatText = collect($rows)->flatten()->filter()->implode("\n");

            // Periode cut-off 26 Nov - 25 Des 2026 tercantum
            $this->assertStringContainsString('26 November 2026', $flatText);
            $this->assertStringContainsString('25 Desember 2026', $flatText);

            // Kedua karyawan (termasuk yang tidak punya record absensi sama sekali) muncul
            $this->assertStringContainsString('AHMAD HADIR', $flatText);
            $this->assertStringContainsString('BUDI TANPA ABSEN', $flatText);

            // Status Alpha dan Hadir muncul
            $this->assertStringContainsString('Alpha', $flatText);
            $this->assertStringContainsString('Hadir', $flatText);

            // Tanggal 26-11-2026 dan 25-12-2026 muncul
            $this->assertStringContainsString('26-11-2026', $flatText);
            $this->assertStringContainsString('25-12-2026', $flatText);

            // Pastikan DB tidak dikotori baris Alpha sintetis
            $this->assertEquals(1, Absensi::count());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_verifikasi_index_supports_month_and_year_cutoff_26_to_25(): void
    {
        $hr = $this->createKaryawan(['posisi' => 'hr', 'nama_lengkap' => 'HR Manager']);
        $this->actingAs($hr);

        $response = $this->get(route('hr.absensi.verifikasi', [
            'month' => 12,
            'year' => 2026,
        ]));

        $response->assertStatus(200);
        $response->assertViewHas('filters', function ($filters) {
            return $filters['start_date'] === '2026-11-26'
                && $filters['end_date'] === '2026-12-25'
                && (int) $filters['month'] === 12
                && (int) $filters['year'] === 2026;
        });
    }

    public function test_empty_days_resolve_to_libur_tanggal_merah_alpha_and_future_dash(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 16, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $hr = $this->createKaryawan(['posisi' => 'hr', 'nama_lengkap' => 'HR Manager']);
            $karyawan = $this->createKaryawan(['nama_lengkap' => 'Siti Uji Status']);

            // 2026-12-09 (Rabu) didaftarkan sebagai Tanggal Merah
            HariLibur::create([
                'tanggal' => '2026-12-09',
                'keterangan' => 'Libur Uji Nasional',
                'jenis' => 'nasional',
                'tahun' => 2026,
            ]);

            // 2026-12-13 (Minggu) karyawan tetap hadir -> harus tetap Hadir (bukan Libur)
            Absensi::create([
                'karyawan_id' => $karyawan->id,
                'tanggal' => '2026-12-13',
                'check_in' => '08:00:00',
                'check_out' => '15:00:00',
                'status' => 'Hadir',
                'total_jam_kerja' => 7,
            ]);

            $this->actingAs($hr);

            $response = $this->get(route('hr.absensi.verifikasi', [
                'start_date' => '2026-12-09',
                'end_date' => '2026-12-18',
                'q' => 'Siti Uji Status',
            ]));

            $response->assertStatus(200);
            $paginator = $response->viewData('paginator');
            $byDate = collect($paginator->items())->keyBy('tanggal');

            // 09 Des (Tanggal Merah) kosong -> 'Tanggal Merah'
            $this->assertEquals('Tanggal Merah', $byDate['2026-12-09']['status']);
            // 13 Des (Minggu) ada absensi -> 'Hadir'
            $this->assertEquals('Hadir', $byDate['2026-12-13']['status']);
            // 14 Des (Senin) kosong -> 'Libur'
            $this->assertEquals('Libur', $byDate['2026-12-14']['status']);
            // 15 Des (Selasa) kosong -> 'Alpha'
            $this->assertEquals('Alpha', $byDate['2026-12-15']['status']);
            // 18 Des (> today 16 Des) kosong -> '-'
            $this->assertEquals('-', $byDate['2026-12-18']['status']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_hr_sunnah_select_all_across_pages_and_bulk_approve_ids_json(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 18, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $hr = $this->createKaryawan(['posisi' => 'hr', 'nama_lengkap' => 'HR Manager']);
            $karyawan = $this->createKaryawan(['nama_lengkap' => 'Karyawan Banyak Data']);

            // Buat 15 data pending di bulan Desember 2026 (melebihi 1 halaman paginate(10))
            $createdIds = [];
            for ($day = 1; $day <= 15; $day++) {
                $row = SunnahDaily::create([
                    'karyawan_id' => $karyawan->id,
                    'tanggal' => sprintf('2026-12-%02d', $day),
                    'total_poin' => 20,
                    'status_approval' => 'pending',
                ]);
                $createdIds[] = (string) $row->id;
            }

            $this->actingAs($hr);

            $indexResponse = $this->get(route('hr.sunnah.index'));
            $indexResponse->assertStatus(200);
            $indexResponse->assertViewHas('allSelectableIds', function ($ids) use ($createdIds) {
                return count($ids) === 15 && empty(array_diff($createdIds, $ids));
            });

            $bulkResponse = $this->post(route('hr.sunnah.bulk-approve'), [
                'ids_json' => json_encode($createdIds),
                'target_status' => 'approved',
                'catatan_hr' => 'Approve semua halaman Desember',
            ]);

            $bulkResponse->assertRedirect(route('hr.sunnah.index'));
            $this->assertEquals(15, SunnahDaily::where('status_approval', 'approved')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_verifikasi_store_saves_manual_keterangan_and_exports_to_excel(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $hr = $this->createKaryawan(['posisi' => 'hr', 'nama_lengkap' => 'HR Manager']);
            $karyawan = $this->createKaryawan(['nama_lengkap' => 'Rathri Candra Dewi']);

            $this->actingAs($hr);

            $storeResponse = $this->postJson(route('hr.absensi.verifikasi.store'), [
                'karyawan_id' => $karyawan->id,
                'tanggal' => '2026-12-20',
                'jam_masuk' => '08:00',
                'jam_keluar' => '14:00',
                'status' => 'Hadir',
                'keterangan' => 'Mengajar Pelatihan Olimpiade (Hari Libur)',
            ]);

            $storeResponse->assertStatus(200)->assertJson([
                'success' => true,
                'data' => [
                    'keterangan' => 'Mengajar Pelatihan Olimpiade (Hari Libur)',
                ],
            ]);

            $this->assertDatabaseHas('absensis', [
                'karyawan_id' => $karyawan->id,
                'keterangan' => 'Mengajar Pelatihan Olimpiade (Hari Libur)',
            ]);

            $exportResponse = $this->get(route('hr.absensi.export', [
                'start_date' => '2026-12-20',
                'end_date' => '2026-12-20',
            ]));
            $exportResponse->assertStatus(200);

            $tmpFile = tempnam(sys_get_temp_dir(), 'absensi_ket_') . '.xlsx';
            file_put_contents($tmpFile, $exportResponse->streamedContent());

            try {
                $spreadsheet = IOFactory::load($tmpFile);
                $rows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
                $flatText = collect($rows)->flatten()->filter()->implode("\n");

                $this->assertStringContainsString('Mengajar Pelatihan Olimpiade (Hari Libur)', $flatText);
            } finally {
                @unlink($tmpFile);
            }

            // Jika HR mengosongkan keterangan saat verifikasi manual, otomatis diisi 'Verifikasi manual'
            $clearResponse = $this->postJson(route('hr.absensi.verifikasi.store'), [
                'karyawan_id' => $karyawan->id,
                'tanggal' => '2026-12-20',
                'jam_masuk' => '08:00',
                'jam_keluar' => '14:00',
                'status' => 'Hadir',
                'keterangan' => null,
            ]);

            $clearResponse->assertStatus(200)->assertJson([
                'success' => true,
                'data' => [
                    'keterangan' => 'Verifikasi manual',
                ],
            ]);

            $this->assertDatabaseHas('absensis', [
                'karyawan_id' => $karyawan->id,
                'keterangan' => 'Verifikasi manual',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_manajemen_absensi_index_uses_cutoff_26_to_25_matching_export(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 26, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $hr = $this->createKaryawan(['posisi' => 'hr', 'nama_lengkap' => 'HR Manager']);
            $karyawan = $this->createKaryawan(['nama_lengkap' => 'Karyawan Cutoff 26 Des']);

            Absensi::create([
                'karyawan_id' => $karyawan->id,
                'tanggal' => '2026-12-26',
                'check_in' => '07:40:00',
                'status' => 'Hadir',
            ]);

            $this->actingAs($hr);

            // Default (26 Des 2026) otomatis memilih periode Januari 2027 (26 Des 2026 - 25 Jan 2027)
            $defaultRes = $this->get(route('hr.absensi.index'));
            $defaultRes->assertStatus(200);
            $defaultRes->assertViewHas('selectedMonth', 1);
            $defaultRes->assertViewHas('selectedYear', 2027);
            $defaultRes->assertViewHas('absensis', fn ($p) => $p->total() === 1);

            // Filter eksplisit Desember 2026 (26 Nov - 25 Des 2026) TIDAK menampilkan absensi 26 Des 2026
            $decRes = $this->get(route('hr.absensi.index', ['month' => 12, 'year' => 2026]));
            $decRes->assertStatus(200);
            $decRes->assertViewHas('absensis', fn ($p) => $p->total() === 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_holiday_keterangan_requires_checkin_first_and_hidden_on_workdays(): void
    {
        // Kondisi 1: Hari Libur (Minggu, 27 Des 2026)
        Carbon::setTestNow(Carbon::create(2026, 12, 27, 8, 30, 0, 'Asia/Jakarta'));

        try {
            $karyawan = $this->createKaryawan(['nama_lengkap' => 'Budi Libur']);
            $this->actingAs($karyawan);

            $pageRes = $this->get(route('karyawan.absensi'));
            $pageRes->assertStatus(200);
            $pageRes->assertSee('holidayKeteranganBox', false);
            $pageRes->assertSee('Isi keterangan dulu untuk melakukan check-in atau check-out.');

            // Check-in di hari libur tanpa keterangan wajib ditolak (422)
            $checkinWithoutKet = $this->postJson(route('karyawan.absensi.checkin'), [
                'latitude' => -6.586887,
                'longitude' => 106.758900,
                'accuracy' => 10,
            ]);
            $checkinWithoutKet->assertStatus(422)->assertJsonValidationErrors(['keterangan']);

            // Sebelum Check-in, simpan perubahan keterangan juga ditolak (422)
            $beforeRes = $this->postJson(route('karyawan.absensi.keterangan'), [
                'keterangan' => 'Pengawasan Lomba ITMC',
            ]);
            $beforeRes->assertStatus(422)->assertJson(['code' => 'NOT_CHECKED_IN']);

            // Simulasikan sudah Check-in, lalu simpan & edit keterangan berhasil (200)
            Absensi::create([
                'karyawan_id' => $karyawan->id,
                'tanggal' => '2026-12-27',
                'check_in' => '08:30:00',
                'status' => 'Hadir',
            ]);

            $afterRes = $this->postJson(route('karyawan.absensi.keterangan'), [
                'keterangan' => 'Pengawasan Lomba ITMC',
            ]);
            $afterRes->assertStatus(200)->assertJson([
                'success' => true,
                'data' => ['keterangan' => 'Pengawasan Lomba ITMC'],
            ]);

            // Check-out di hari libur TIDAK boleh ditolak karena keterangan tidak dikirim ulang di payload checkout
            $checkoutRes = $this->postJson(route('karyawan.absensi.checkout'), [
                'latitude' => -6.586887,
                'longitude' => 106.758900,
                'accuracy' => 10,
            ]);
            $this->assertNotEquals(422, $checkoutRes->getStatusCode());

            $this->assertDatabaseHas('absensis', [
                'karyawan_id' => $karyawan->id,
                'keterangan' => 'Pengawasan Lomba ITMC',
            ]);

            // Kondisi 2: Hari Kerja Biasa (Selasa, 29 Des 2026)
            Carbon::setTestNow(Carbon::create(2026, 12, 29, 8, 30, 0, 'Asia/Jakarta'));

            $workdayPage = $this->get(route('karyawan.absensi'));
            $workdayPage->assertStatus(200);
            $workdayPage->assertDontSee('id="holidayKeteranganBox"', false);

            $workdayPost = $this->postJson(route('karyawan.absensi.keterangan'), [
                'keterangan' => 'Percobaan hari kerja',
            ]);
            $workdayPost->assertStatus(403)->assertJson(['code' => 'NOT_HOLIDAY']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_verifikasi_store_supports_libur_and_wfh_and_exports_to_excel(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $hr = $this->createKaryawan(['posisi' => 'hr', 'nama_lengkap' => 'HR Manager']);
            $karyawan = $this->createKaryawan(['nama_lengkap' => 'Dedi Wahyudi']);

            $this->actingAs($hr);

            // 1. Ubah tgl 13 Des menjadi Libur (jam masuk/keluar otomatis dibersihkan)
            $liburRes = $this->postJson(route('hr.absensi.verifikasi.store'), [
                'karyawan_id' => $karyawan->id,
                'tanggal' => '2026-12-13',
                'jam_masuk' => '08:00',
                'jam_keluar' => '16:00',
                'status' => 'Libur',
                'keterangan' => 'Pindah perjalanan dinas ke tgl 12',
            ]);

            $liburRes->assertStatus(200)->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'Libur',
                    'check_in' => '-',
                    'check_out' => '-',
                    'total_jam_kerja' => 0,
                ],
            ]);

            // 2. Verifikasi tgl 14 Des sebagai WFH (tetap menyimpan jam masuk/keluar)
            $wfhRes = $this->postJson(route('hr.absensi.verifikasi.store'), [
                'karyawan_id' => $karyawan->id,
                'tanggal' => '2026-12-14',
                'jam_masuk' => '08:00',
                'jam_keluar' => '16:00',
                'status' => 'WFH',
                'keterangan' => 'Rekap soal ITMC dari rumah',
            ]);

            $wfhRes->assertStatus(200)->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'WFH',
                    'check_in' => '08:00',
                    'check_out' => '16:00',
                    'total_jam_kerja' => 8,
                ],
            ]);

            $exportRes = $this->get(route('hr.absensi.export', [
                'start_date' => '2026-12-13',
                'end_date' => '2026-12-14',
                'karyawan_id' => $karyawan->id,
            ]));
            $exportRes->assertStatus(200);

            $tmpFile = tempnam(sys_get_temp_dir(), 'absensi_wfh_libur_') . '.xlsx';
            file_put_contents($tmpFile, $exportRes->streamedContent());

            try {
                $spreadsheet = IOFactory::load($tmpFile);
                $rows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
                $flatText = collect($rows)->flatten()->filter()->implode("\n");

                $this->assertStringContainsString('Libur', $flatText);
                $this->assertStringContainsString('WFH', $flatText);
                $this->assertStringContainsString('Jumlah WFH', $flatText);
                $this->assertStringContainsString('Total WFH', $flatText);
                $this->assertStringContainsString('Rekap soal ITMC dari rumah', $flatText);

                // Pastikan rumus Jumlah Masuk di Hari Libur memakai COUNTIFS (cek status Hadir), bukan COUNTIF saja
                $rawFormulas = collect($rows)->flatten()->filter(fn ($v) => is_string($v) && str_contains($v, 'COUNTIFS'))->implode("\n");
                $this->assertStringContainsString('COUNTIFS(', $rawFormulas);
            } finally {
                @unlink($tmpFile);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cuti_tahunan_reset_command_and_root_superadmin_menu(): void
    {
        $karyawan = $this->createKaryawan(['nama_lengkap' => 'Karyawan Cuti Lama']);
        $regularSuperAdmin = $this->createKaryawan(['posisi' => 'superadmin', 'nama_lengkap' => 'Superadmin Biasa']);

        // Saldo sisa tahun 2026 tinggal 2 hari (terpakai 10)
        \App\Models\Cuti::create([
            'karyawan_id' => $karyawan->id,
            'jenis_cuti' => 'Cuti Tahunan',
            'jatah_cuti' => 12,
            'sisa_cuti' => 2,
            'cuti_digunakan' => 10,
            'status' => 'approved',
            'tanggal_pengajuan' => '2026-01-10',
        ]);

        // Jenis cuti lain (Umroh/Haji) TIDAK boleh tersentuh reset tahunan
        \App\Models\Cuti::create([
            'karyawan_id' => $karyawan->id,
            'jenis_cuti' => 'Cuti Umroh/Haji',
            'jatah_cuti' => 15,
            'sisa_cuti' => 10,
            'cuti_digunakan' => 5,
            'status' => 'approved',
            'tanggal_pengajuan' => '2026-05-01',
        ]);

        // Jalankan command reset untuk tahun 2027
        $this->artisan('cuti:reset-tahunan', ['--year' => 2027])->assertExitCode(0);

        $this->assertDatabaseHas('cuti', [
            'karyawan_id' => $karyawan->id,
            'jenis_cuti' => 'Cuti Tahunan',
            'jatah_cuti' => 12,
            'cuti_digunakan' => 0,
            'sisa_cuti' => 12,
        ]);

        $this->assertDatabaseHas('cuti', [
            'karyawan_id' => $karyawan->id,
            'jenis_cuti' => 'Cuti Umroh/Haji',
            'jatah_cuti' => 15,
            'cuti_digunakan' => 5,
            'sisa_cuti' => 10,
        ]);

        // Superadmin biasa ditolak 403 pada menu Root Super Admin
        $this->actingAs($regularSuperAdmin)
            ->get(route('superadmin.secret.cuti-reset'))
            ->assertStatus(403);

        // Root Super Admin (virtual) bisa mengakses & menjalankan reset manual
        $this->post(route('logout'));
        $this->post(route('superadmin.login.store'), [
            'email' => config('auth.root_superadmin.email'),
            'password' => config('auth.root_superadmin.password'),
        ])->assertRedirect(route('superadmin.dashboard'));

        $this->get(route('superadmin.secret.cuti-reset'))
            ->assertStatus(200)
            ->assertSee('Monitoring &amp; Reset Cuti Tahunan', false);

        $this->post(route('superadmin.secret.cuti-reset.run'), ['year' => 2027])
            ->assertRedirect(route('superadmin.secret.cuti-reset', ['year' => 2027]));
    }
}
