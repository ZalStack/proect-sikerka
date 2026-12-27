{{-- views/karyawan/absensi.blade.php --}}
@extends('layouts.app')

@section('content')
    <div class="flex min-h">
        @include('layouts.sidebar')
        <div class="flex-1 transition-all duration-300 md:ml-64">
            <div class="p-3 sm:p-4 lg:p-6">
                <div class="mb-6 flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                    <div>
                        <h1 class="text-xl sm:text-2xl font-bold font-['Poppins'] text-[#161758]">Absensi Karyawan
                        </h1>
                        <p class="text-sm sm:text-base text-[#27438D]">Check-in / Check-out dengan lokasi GPS</p>
                        <p class="text-xs text-gray-500 mt-1">📍 Radius absensi: 50 meter dari kantor KPM</p>
                        <p class="text-xs text-gray-500">⏰ Batas keterlambatan: 07:45</p>
                    </div>
                    <a href="{{ route('karyawan.absensi.perizinan') }}"
                        class="inline-flex items-center justify-center gap-2 bg-[#FCC626] text-[#1B1B1B] px-4 py-2.5 rounded-lg hover:bg-[#e6b420] transition-colors duration-200 text-sm font-semibold shadow-sm w-full sm:w-auto">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                        </svg>
                        Perizinan (Izin/Sakit)
                    </a>
                </div>

                {{-- Banner blokir presensi (anti remote access) --}}
                @include('karyawan.partials.ban-banner')

                <!-- Jam Realtime -->
                <div class="bg-[#161758] rounded-2xl shadow-sm p-4 sm:p-6 mb-4 text-center">
                    <p class="text-sm text-white/70 mb-1">Jam Sekarang (Realtime Server)</p>
                    <p id="liveClock" class="text-2xl sm:text-4xl font-bold text-white font-['Poppins'] tracking-widest">--:--:--
                    </p>
                    <p id="liveDate" class="text-sm text-white/80 mt-1">Memuat tanggal...</p>
                </div>

                <!-- Status Lokasi - AUTO DETECT -->
                <div id="locationStatus"
                    class="bg-white rounded-2xl shadow-sm p-4 mb-4 border-2 {{ session('location_valid', false) ? 'border-[#2E7D3E]' : 'border-gray-200' }}">
                    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
                        <div class="flex items-center space-x-3">
                            <svg class="w-6 h-6 {{ session('location_valid', false) ? 'text-[#2E7D3E]' : 'text-[#27438D]' }}"
                                fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" />
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                            </svg>
                            <div>
                                <span id="locationStatusText" class="font-semibold text-[#FCC626]">⏳ Mendeteksi lokasi
                                    otomatis...</span>
                                <p id="locationDetailText" class="text-xs text-[#1B1B1B] mt-1">Mengambil lokasi GPS...</p>
                                <p id="locationDistanceText" class="text-xs mt-1"></p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            <span id="locationDot" class="w-3 h-3 rounded-full bg-yellow-400 animate-pulse"></span>
                            <button onclick="getLocation(true)"
                                class="bg-[#27438D] text-white px-3 py-1.5 rounded-lg hover:bg-[#161758] transition-colors duration-200 text-xs">
                                🔄 Refresh Lokasi
                            </button>
                        </div>
                    </div>
                    <div class="mt-3 w-full bg-gray-200 rounded-full h-1.5">
                        <div id="locationProgress" class="bg-[#27438D] h-1.5 rounded-full transition-all duration-500"
                            style="width: 0%"></div>
                    </div>
                    <div id="gpsSuspicionWarning"
                        class="hidden mt-3 bg-[#FCC626]/20 border border-[#FCC626] text-[#1B1B1B] rounded-lg p-3 text-xs sm:text-sm">
                    </div>
                </div>

                <!-- Tombol Absensi -->
                <div class="bg-white rounded-2xl shadow-sm border border-slate-100 hover:shadow-lg transition-all duration-300 p-4 sm:p-6 mb-6">
                    <h2 class="text-lg font-semibold text-[#161758] mb-4">Absensi Hari Ini</h2>

                    @if (!empty($isHariLibur))
                        @php
                            $hasCheckedInLibur = (bool) ($todayAbsensi && $todayAbsensi->check_in);
                            $hasSavedKeterangan = $hasCheckedInLibur && trim((string) ($todayAbsensi->keterangan ?? '')) !== '';
                        @endphp
                        <!-- Keterangan Jobdesk Khusus Hari Libur / Tanggal Merah -->
                        <div id="holidayKeteranganBox" class="mb-4 rounded-xl border-2 border-slate-300 bg-slate-50/80 p-3.5 sm:p-4">
                            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-0.5 sm:gap-2 mb-2">
                                <div class="flex items-center gap-2">
                                    <label for="keteranganJobdesk" class="text-xs sm:text-sm font-semibold text-[#161758]">
                                        Keterangan Jobdesk <span class="text-[#ec1d1d]">*</span>
                                    </label>
                                    <span id="keteranganSavedBadge" class="{{ $hasSavedKeterangan ? '' : 'hidden' }} inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-semibold text-[#2E7D3E]">
                                        ✓ Tersimpan
                                    </span>
                                </div>
                                <span class="text-[11px] font-medium text-slate-500">
                                    {{ $keteranganLibur ?: 'Hari Libur' }}
                                </span>
                            </div>
                            <textarea id="keteranganJobdesk" rows="3" maxlength="500"
                                {{ $hasSavedKeterangan ? 'readonly' : '' }}
                                placeholder="Contoh: Pengawasan lomba, mengajar kelas khusus, piket kantor..."
                                class="w-full rounded-lg border-2 border-slate-300 px-3 py-2 text-sm text-[#1B1B1B] placeholder:text-slate-400 focus:border-[#27438D] focus:outline-none focus:ring-2 focus:ring-[#00a2e9]/20 {{ $hasSavedKeterangan ? 'bg-slate-100 text-slate-700 cursor-default' : 'bg-white' }}">{{ $todayAbsensi->keterangan ?? '' }}</textarea>
                            <div class="mt-1.5 flex flex-wrap items-center justify-between gap-2">
                                <p id="keteranganHelperText" class="text-xs text-slate-600">
                                    @if ($hasSavedKeterangan)
                                        Keterangan sudah tersimpan. Klik Edit jika ingin mengubah (berlaku hari ini).
                                    @else
                                        Isi keterangan dulu untuk melakukan check-in atau check-out.
                                    @endif
                                </p>
                                <div id="btnSaveKeteranganWrapper" class="{{ $hasCheckedInLibur ? '' : 'hidden' }} flex items-center gap-2">
                                    <button type="button" id="btnEditKeterangan" onclick="enterEditKeterangan()"
                                        class="{{ $hasSavedKeterangan ? '' : 'hidden' }} inline-flex items-center gap-1 rounded-lg bg-slate-700 hover:bg-slate-800 text-white px-3 py-1.5 text-xs font-medium transition-colors duration-200 cursor-pointer">
                                        ✏️ Edit
                                    </button>
                                    <button type="button" id="btnCancelEditKeterangan" onclick="cancelEditKeterangan()"
                                        class="hidden inline-flex items-center gap-1 rounded-lg bg-slate-200 hover:bg-slate-300 text-slate-700 px-3 py-1.5 text-xs font-medium transition-colors duration-200 cursor-pointer">
                                        Batal
                                    </button>
                                    <button type="button" id="btnSaveKeterangan" onclick="saveHolidayKeterangan()"
                                        class="{{ $hasSavedKeterangan ? 'hidden' : '' }} inline-flex items-center gap-1 rounded-lg bg-[#27438D] hover:bg-[#161758] text-white px-3 py-1.5 text-xs font-medium transition-colors duration-200 disabled:opacity-50 cursor-pointer">
                                        Simpan
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <button id="btnCheckIn" onclick="handleCheckIn()"
                            class="inline-flex items-center justify-center gap-2 bg-[#2E7D3E] text-white px-6 py-4 rounded-lg hover:bg-[#009a4b] transition-colors duration-200 disabled:opacity-50 disabled:cursor-not-allowed text-lg font-semibold">
                            <svg class="w-4 h-4 shrink-0" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="7" fill="#4ade80" stroke="rgba(255,255,255,0.75)" stroke-width="1.2"/></svg>
                            <span>Check-in</span>
                        </button>
                        <button id="btnCheckOut" onclick="handleCheckOut()"
                            class="inline-flex items-center justify-center gap-2 bg-[#ec1d1d] text-white px-6 py-4 rounded-lg hover:bg-red-700 transition-colors duration-200 disabled:opacity-50 disabled:cursor-not-allowed text-lg font-semibold"
                            disabled>
                            <svg class="w-4 h-4 shrink-0" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="7" fill="#ff5252" stroke="rgba(255,255,255,0.75)" stroke-width="1.2"/></svg>
                            <span>Check-out</span>
                        </button>
                    </div>
                    <div class="mt-4 text-sm text-[#1B1B1B] bg-[#F5F5F5] p-3 rounded-lg">
                        <p class="font-semibold">ℹ️ Informasi:</p>
                        <ul class="list-disc list-inside mt-1 space-y-1 text-xs sm:text-sm">
                            <li>Absensi dilakukan dengan <strong>deteksi lokasi GPS</strong></li>
                            <li>Lokasi Anda harus berada dalam <strong>radius kantor</strong> (50 meter, atau lebih luas untuk gedung tertentu)</li>
                            <li>Sinyal GPS harus cukup akurat (akurasi lebih baik dari 75 meter)</li>
                            <li>Check-in hanya 1 kali per hari, Check-out setelah Check-in</li>
                            <li><strong>Keterlambatan:</strong> dihitung jika check-in setelah pukul <strong>07:45</strong>
                            </li>
                            <li>Jam yang digunakan adalah <strong>jam server</strong> (realtime)</li>
                            <li>Sistem mendeteksi <strong>fake GPS/lokasi palsu</strong></li>
                        </ul>
                    </div>
                </div>

                <!-- Status Absensi Hari Ini -->
                <div id="statusContainer" class="bg-white rounded-2xl shadow-sm border border-slate-100 hover:shadow-lg transition-all duration-300 p-4 sm:p-6 mb-6">
                    <h2 class="text-lg font-semibold text-[#161758] mb-4">Status Absensi Hari Ini</h2>
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                        <div class="bg-[#F5F5F5] rounded-lg p-3">
                            <p class="text-xs text-[#1B1B1B]">Status</p>
                            <p id="statusText" class="text-lg font-bold text-[#161758]">Loading...</p>
                        </div>
                        <div class="bg-[#F5F5F5] rounded-lg p-3">
                            <p class="text-xs text-[#1B1B1B]">Check-in</p>
                            <p id="checkInText" class="text-lg font-bold text-[#161758]">-</p>
                        </div>
                        <div class="bg-[#F5F5F5] rounded-lg p-3">
                            <p class="text-xs text-[#1B1B1B]">Check-out</p>
                            <p id="checkOutText" class="text-lg font-bold text-[#161758]">-</p>
                        </div>
                        <div class="bg-[#F5F5F5] rounded-lg p-3">
                            <p class="text-xs text-[#1B1B1B]">Lokasi</p>
                            <p id="locationValidText" class="text-lg font-bold text-[#161758]">-</p>
                        </div>
                    </div>
                    <div
                        class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-2 text-sm text-[#1B1B1B] bg-[#F5F5F5] p-3 rounded-lg">
                        <div>
                            <p>📅 Tanggal: <span id="tanggalText" class="font-semibold"></span></p>
                            <p>📆 Hari: <span id="hariText" class="font-semibold"></span></p>
                        </div>
                        <div>
                            <p>🏢 Kantor: <span id="kantorText" class="font-semibold">-</span></p>
                            <p>⏱️ Total Jam: <span id="totalJamText" class="font-semibold">0</span> jam</p>
                        </div>
                        @if (!empty($isHariLibur))
                            <div class="md:col-span-2 pt-2 mt-1 border-t border-slate-200">
                                <p>📝 Keterangan Jobdesk: <span id="keteranganStatusText" class="font-semibold text-[#161758]">{{ $todayAbsensi->keterangan ?? '-' }}</span></p>
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Lokasi Kantor -->
                @if (!empty($officeLocations))
                    <div class="bg-white rounded-2xl shadow-sm border border-slate-100 hover:shadow-lg transition-all duration-300 p-4 sm:p-6 mb-6">
                        <h2 class="text-lg font-semibold text-[#161758] mb-4">📍 Lokasi Kantor KPM</h2>
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2 text-sm">
                            @foreach ($officeLocations as $name => $coords)
                                <div class="bg-[#F5F5F5] rounded-lg p-3">
                                    <p class="font-semibold text-[#161758]">{{ $name }}</p>
                                    <p class="text-xs text-gray-500">{{ number_format($coords['latitude'], 6) }},
                                        {{ number_format($coords['longitude'], 6) }}</p>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                <!-- Riwayat dengan Filter & Pagination -->
                <div class="bg-white rounded-2xl shadow-sm border border-slate-100 hover:shadow-lg transition-all duration-300 p-4 sm:p-6">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-4">
                        <h2 class="text-lg font-semibold text-[#161758]">Riwayat Absensi</h2>
                        <button onclick="resetFilters()"
                            class="text-xs text-[#27438D] hover:text-[#161758] transition-colors">
                            Reset Filter
                        </button>
                    </div>

                    <!-- Filter -->
                    <form id="filterForm" method="GET" action="{{ route('karyawan.absensi') }}"
                        class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-4">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1">Dari Tanggal</label>
                            <input type="date" name="start_date" id="filterStartDate"
                                value="{{ request('start_date') }}"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-[#00a2e9]">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1">Sampai Tanggal</label>
                            <input type="date" name="end_date" id="filterEndDate"
                                value="{{ request('end_date') }}"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-[#00a2e9]">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1">Status</label>
                            <select name="status" id="filterStatus"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-[#00a2e9]">
                                <option value="semua" {{ request('status', 'semua') == 'semua' ? 'selected' : '' }}>
                                    Semua Status</option>
                                @foreach (['Hadir', 'Izin', 'Sakit', 'Alpha', 'Perjalanan Dinas', 'Cuti'] as $status)
                                    <option value="{{ $status }}"
                                        {{ request('status') == $status ? 'selected' : '' }}>
                                        {{ $status }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="sm:col-span-3 flex gap-2">
                            <button type="submit"
                                class="px-4 py-2 bg-[#00a2e9] text-white rounded-lg hover:bg-[#0088c4] transition-colors text-sm">
                                Filter
                            </button>
                            <button type="button" onclick="resetFilters()"
                                class="px-4 py-2 bg-gray-200 text-gray-700 rounded-lg hover:bg-gray-300 transition-colors text-sm">
                                Reset
                            </button>
                        </div>
                    </form>

                    <!-- Tabel Riwayat -->
                    <div class="overflow-x-auto -mx-4 sm:mx-0">
                        <div class="inline-block min-w-full align-middle">
                            <table class="min-w-full">
                                <thead>
                                    <tr class="bg-[#F5F5F5]">
                                        <th class="px-3 sm:px-4 py-2 text-left text-xs font-semibold text-[#1B1B1B]">
                                            Tanggal</th>
                                        <th class="px-3 sm:px-4 py-2 text-left text-xs font-semibold text-[#1B1B1B] hidden sm:table-cell">
                                            Hari</th>
                                        <th class="px-3 sm:px-4 py-2 text-left text-xs font-semibold text-[#1B1B1B]">
                                            Check-in</th>
                                        <th class="px-3 sm:px-4 py-2 text-left text-xs font-semibold text-[#1B1B1B] hidden sm:table-cell">
                                            Check-out</th>
                                        <th class="px-3 sm:px-4 py-2 text-left text-xs font-semibold text-[#1B1B1B]">
                                            Status</th>
                                        <th class="px-3 sm:px-4 py-2 text-left text-xs font-semibold text-[#1B1B1B] hidden md:table-cell">
                                            Terlambat</th>
                                        <th class="px-3 sm:px-4 py-2 text-left text-xs font-semibold text-[#1B1B1B] hidden lg:table-cell">
                                            Lokasi</th>
                                    </tr>
                                </thead>
                                <tbody id="riwayatBody">
                                    @forelse($formattedRiwayat as $day)
                                        <tr class="border-b border-gray-200 hover:bg-gray-50/50 transition-colors">
                                            <td class="px-3 sm:px-4 py-2 text-xs">{{ $day['tanggal'] }}</td>
                                            <td class="px-3 sm:px-4 py-2 text-xs hidden sm:table-cell">
                                                {{ $day['tanggal_raw'] ? \Carbon\Carbon::parse($day['tanggal_raw'])->locale('id')->isoFormat('dddd') : '-' }}
                                            </td>
                                            <td class="px-3 sm:px-4 py-2 text-xs font-medium">
                                                {{ $day['check_in'] }}
                                            </td>
                                            <td class="px-3 sm:px-4 py-2 text-xs hidden sm:table-cell">
                                                {{ $day['check_out'] }}
                                            </td>
                                            <td class="px-3 sm:px-4 py-2 text-xs">
                                                @php
                                                    $statusColors = [
                                                        'Hadir' => 'bg-[#2E7D3E] text-white',
                                                        'Izin' => 'bg-[#FCC626] text-[#1B1B1B]',
                                                        'Sakit' => 'bg-[#00a2e9] text-white',
                                                        'Alpha' => 'bg-[#ec1d1d] text-white',
                                                        'Perjalanan Dinas' => 'bg-purple-600 text-white',
                                                        'Cuti' => 'bg-[#27438D] text-white',
                                                    ];
                                                    $color = $statusColors[$day['status']] ?? 'bg-gray-200 text-gray-800';
                                                @endphp
                                                <span
                                                    class="px-2 py-1 rounded-full text-[10px] font-medium {{ $color }}">
                                                    {{ $day['status'] }}
                                                </span>
                                                @if ($day['is_terlambat'] && $day['status'] == 'Hadir')
                                                    <span
                                                        class="ml-1 text-[10px] text-red-500 font-semibold">⏰</span>
                                                @endif
                                            </td>
                                            <td class="px-3 sm:px-4 py-2 text-xs hidden md:table-cell">
                                                @if ($day['is_terlambat'] && $day['status'] == 'Hadir')
                                                    <span class="text-red-500 font-semibold">
                                                        +{{ $day['terlambat_menit'] }} min
                                                    </span>
                                                @else
                                                    <span class="text-gray-400">-</span>
                                                @endif
                                            </td>
                                            <td class="px-3 sm:px-4 py-2 text-xs hidden lg:table-cell">
                                                @if ($day['is_valid'])
                                                    <span class="text-[#2E7D3E]">✅ {{ $day['kantor'] }}</span>
                                                    @if ($day['distance'])
                                                        <span
                                                            class="text-[10px] text-gray-500 block">{{ $day['distance'] }}m</span>
                                                    @endif
                                                @else
                                                    <span class="text-[#ec1d1d]">❌ Invalid</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="px-4 py-8 text-center text-gray-500">
                                                Belum ada data absensi.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Pagination -->
                    @if (isset($riwayat) && $riwayat->total() > 0)
                        <div
                            class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-t border-gray-100 px-4 py-3 mt-3">
                            <p class="text-xs sm:text-sm text-gray-500 text-center sm:text-left">
                                Menampilkan
                                <span class="font-semibold text-gray-700">{{ $riwayat->firstItem() }}</span>
                                –
                                <span class="font-semibold text-gray-700">{{ $riwayat->lastItem() }}</span>
                                dari
                                <span class="font-semibold text-gray-700">{{ $riwayat->total() }}</span> data
                                &middot; Halaman {{ $riwayat->currentPage() }} dari {{ $riwayat->lastPage() }}
                            </p>
                            <div class="flex items-center justify-center gap-2">
                                @if ($riwayat->onFirstPage())
                                    <span
                                        class="inline-flex items-center gap-1 px-4 py-2 rounded-xl text-sm font-medium text-gray-300 bg-gray-50 cursor-not-allowed select-none">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M15 19l-7-7 7-7" />
                                        </svg>
                                        Previous
                                    </span>
                                @else
                                    <a href="{{ $riwayat->appends(request()->query())->previousPageUrl() }}"
                                        class="inline-flex items-center gap-1 px-4 py-2 rounded-xl text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 transition-colors">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M15 19l-7-7 7-7" />
                                        </svg>
                                        Previous
                                    </a>
                                @endif

                                @if ($riwayat->hasMorePages())
                                    <a href="{{ $riwayat->appends(request()->query())->nextPageUrl() }}"
                                        class="inline-flex items-center gap-1 px-4 py-2 rounded-xl text-sm font-medium text-white bg-[#00a2e9] hover:bg-[#0088c4] transition-colors">
                                        Next
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M9 5l7 7-7 7" />
                                        </svg>
                                    </a>
                                @else
                                    <span
                                        class="inline-flex items-center gap-1 px-4 py-2 rounded-xl text-sm font-medium text-gray-300 bg-gray-50 cursor-not-allowed select-none">
                                        Next
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M9 5l7 7-7 7" />
                                        </svg>
                                    </span>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <!-- SweetAlert2 & Script -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <script>
        // ==========================================================
        // KONFIGURASI
        // ==========================================================
        const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
        const MAX_RADIUS = 50;
        const MAX_GPS_ACCURACY = 75;
        const LOCATION_SEARCH_INTERVAL = 3000;
        const LOCATION_LOCK_DURATION = 60000;
        const LOCATION_RETRY_INTERVAL = 3000;

        let currentLocation = null;
        let isLocationValid = false;
        let isLocationChecking = false;
        let locationLockedUntil = 0;

        // Anti Fake GPS
        const locationSampleHistory = [];
        const MAX_SAMPLE_HISTORY = 5;
        const MAX_REALISTIC_SPEED_KMH = 200;
        let clientSuspicionFlags = new Set();

        function markSuspicion(flag) {
            clientSuspicionFlags.add(flag);
        }

        function clearTransientSuspicion() {
            clientSuspicionFlags.delete('lokasi_melompat_tidak_wajar');
            clientSuspicionFlags.delete('lokasi_tanpa_variasi');
        }

        function detectAutomation() {
            try {
                if (navigator.webdriver === true) {
                    markSuspicion('automasi_browser_terdeteksi');
                }
            } catch (e) {}
        }

        function detectGeolocationTampering() {
            try {
                const fnStr = navigator.geolocation.getCurrentPosition.toString();
                if (fnStr.indexOf('[native code]') === -1) {
                    markSuspicion('geolocation_api_dimodifikasi');
                }
            } catch (e) {
                markSuspicion('geolocation_api_dimodifikasi');
            }
        }

        function analyzeLocationSamples(newSample) {
            clearTransientSuspicion();

            locationSampleHistory.push(newSample);
            if (locationSampleHistory.length > MAX_SAMPLE_HISTORY) {
                locationSampleHistory.shift();
            }

            if (locationSampleHistory.length >= 2) {
                const prev = locationSampleHistory[locationSampleHistory.length - 2];
                const curr = newSample;
                const distanceMeters = haversineDistance(prev.latitude, prev.longitude, curr.latitude, curr.longitude);
                const elapsedHours = Math.max((curr.timestamp - prev.timestamp) / 1000 / 3600, 1 / 3600);
                const speedKmh = (distanceMeters / 1000) / elapsedHours;

                if (speedKmh > MAX_REALISTIC_SPEED_KMH) {
                    markSuspicion('lokasi_melompat_tidak_wajar');
                }
            }

            if (locationSampleHistory.length >= MAX_SAMPLE_HISTORY) {
                const allIdentical = locationSampleHistory.every(s =>
                    s.latitude === locationSampleHistory[0].latitude &&
                    s.longitude === locationSampleHistory[0].longitude &&
                    s.accuracy === locationSampleHistory[0].accuracy
                );
                if (allIdentical) {
                    markSuspicion('lokasi_tanpa_variasi');
                }
            }
        }

        detectAutomation();
        detectGeolocationTampering();

        // ==========================================================
        // ANTI REMOTE ACCESS (TeamViewer / AnyDesk / RustDesk / RDP / VNC)
        // ==========================================================
        // Browser tidak bisa membaca proses komputer, jadi deteksi memakai sinyal:
        // - Driver display virtual yang terpasang oleh aplikasi remote access
        //   (sering muncul di string WebGL UNMASKED_RENDERER/VENDOR).
        // - Nama aplikasi remote di user-agent.
        // - Anomali resolusi layar (umum pada sesi remote control).
        // Hasilnya dikirim ke server yang menggabungkannya dengan pemeriksaan
        // konsistensi perangkat (IP, fingerprint, perubahan perangkat antar sesi).
        // ==========================================================
        const REMOTE_TOOL_KEYWORDS = [
            'teamviewer', 'anydesk', 'rustdesk', 'parsec', 'moonlight', 'sunshine',
            'splashtop', 'logmein', 'screenconnect', 'connectwise', 'dameware',
            'ultravnc', 'realvnc', 'tightvnc', 'remotepc', 'ammyy', 'vnc',
            'remote desktop', 'rdp', 'mstsc'
        ];

        let accountBanned = false;

        function getWebGLInfo() {
            try {
                const canvas = document.createElement('canvas');
                const gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');
                if (!gl) return null;
                const dbg = gl.getExtension('WEBGL_debug_renderer_info');
                if (!dbg) return null;
                return {
                    renderer: String(gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL) || ''),
                    vendor: String(gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL) || '')
                };
            } catch (e) {
                return null;
            }
        }

        function detectRemoteAccessTools() {
            try {
                const info = getWebGLInfo();
                const haystack = (((info && info.renderer) || '') + ' ' + ((info && info.vendor) || '')).toLowerCase();
                if (haystack.trim() !== '') {
                    for (let i = 0; i < REMOTE_TOOL_KEYWORDS.length; i++) {
                        if (haystack.indexOf(REMOTE_TOOL_KEYWORDS[i]) !== -1) {
                            markSuspicion('driver_remote_desktop_terdeteksi:' + REMOTE_TOOL_KEYWORDS[i]);
                            break;
                        }
                    }
                }
            } catch (e) {}

            try {
                const ua = (navigator.userAgent || '').toLowerCase();
                for (let i = 0; i < REMOTE_TOOL_KEYWORDS.length; i++) {
                    if (ua.indexOf(REMOTE_TOOL_KEYWORDS[i]) !== -1) {
                        markSuspicion('user_agent_remote_tool_terdeteksi:' + REMOTE_TOOL_KEYWORDS[i]);
                        break;
                    }
                }
                if (/headlesschrome|phantomjs/i.test(navigator.userAgent || '')) {
                    markSuspicion('headless_browser_terdeteksi');
                }
            } catch (e) {}
        }

        function detectScreenAnomalies() {
            try {
                if (window.outerWidth === 0 || window.outerHeight === 0) {
                    markSuspicion('resolusi_layar_tidak_wajar');
                } else if (screen.availWidth === 0 || screen.availHeight === 0) {
                    markSuspicion('resolusi_layar_tidak_wajar');
                }
            } catch (e) {}
        }

        // Fingerprint perangkat dikirim ke server untuk cek konsistensi
        // (check-in vs check-out, dan satu perangkat dipakai banyak akun).
        function buildDeviceFingerprint() {
            try {
                const info = getWebGLInfo();
                return {
                    renderer: (info && info.renderer) ? info.renderer : '',
                    vendor: (info && info.vendor) ? info.vendor : '',
                    screen: screen.width + 'x' + screen.height,
                    avail: screen.availWidth + 'x' + screen.availHeight,
                    dpr: window.devicePixelRatio || 1,
                    colorDepth: screen.colorDepth || 0,
                    tz: (Intl.DateTimeFormat().resolvedOptions().timeZone) || '',
                    lang: navigator.language || '',
                    platform: navigator.platform || '',
                    ua: navigator.userAgent || ''
                };
            } catch (e) {
                return null;
            }
        }

        detectRemoteAccessTools();
        detectScreenAnomalies();

        // Server time
        let serverTimeOffsetMs = 0;
        let clockSynced = false;

        function syncServerTime(timestampMs) {
            serverTimeOffsetMs = timestampMs - Date.now();
            clockSynced = true;
        }

        function tickClock() {
            const el = document.getElementById('liveClock');
            const dateEl = document.getElementById('liveDate');

            if (!clockSynced) {
                el.textContent = '--:--:--';
                return;
            }

            const now = new Date(Date.now() + serverTimeOffsetMs);
            const hh = String(now.getHours()).padStart(2, '0');
            const mm = String(now.getMinutes()).padStart(2, '0');
            const ss = String(now.getSeconds()).padStart(2, '0');
            el.textContent = `${hh}:${mm}:${ss}`;

            const hariList = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
            const bulanList = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September',
                'Oktober', 'November', 'Desember'
            ];
            dateEl.textContent =
                `${hariList[now.getDay()]}, ${now.getDate()} ${bulanList[now.getMonth()]} ${now.getFullYear()}`;
        }

        function fetchServerTime() {
            fetch('{{ route('karyawan.absensi.server-time') }}', {
                    headers: {
                        'Accept': 'application/json'
                    }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        syncServerTime(data.timestamp_ms);
                    }
                })
                .catch(() => {});
        }

        setInterval(tickClock, 1000);
        setInterval(fetchServerTime, 30000);

        // ==========================================================
        // GEOLOKASI
        // ==========================================================
        function getLocation(force = false) {
            if (!force && Date.now() < locationLockedUntil) {
                return;
            }

            if (isLocationChecking) return;
            isLocationChecking = true;

            const statusText = document.getElementById('locationStatusText');
            const detailText = document.getElementById('locationDetailText');
            const distanceText = document.getElementById('locationDistanceText');
            const progress = document.getElementById('locationProgress');
            const dot = document.getElementById('locationDot');

            statusText.textContent = '⏳ Mendeteksi lokasi otomatis...';
            statusText.className = 'font-semibold text-[#FCC626]';
            detailText.textContent = 'Mengambil sinyal GPS...';
            distanceText.textContent = '';
            dot.className = 'w-3 h-3 rounded-full bg-yellow-400 animate-pulse';
            progress.style.width = '30%';

            if (!navigator.geolocation) {
                statusText.textContent = '❌ GPS tidak didukung';
                statusText.className = 'font-semibold text-[#ec1d1d]';
                detailText.textContent = 'Browser Anda tidak mendukung GPS';
                dot.className = 'w-3 h-3 rounded-full bg-red-500';
                isLocationChecking = false;
                return;
            }

            navigator.geolocation.getCurrentPosition(
                function(position) {
                    progress.style.width = '70%';

                    currentLocation = {
                        latitude: position.coords.latitude,
                        longitude: position.coords.longitude,
                        accuracy: position.coords.accuracy,
                        timestamp: position.timestamp || Date.now()
                    };

                    analyzeLocationSamples(currentLocation);
                    renderSuspicionWarning();

                    detailText.textContent =
                        `📍 ${currentLocation.latitude.toFixed(6)}, ${currentLocation.longitude.toFixed(6)} | Akurasi: ${(currentLocation.accuracy || 0).toFixed(1)}m`;
                    progress.style.width = '100%';

                    validateLocation(currentLocation);

                    if (currentLocation.accuracy && currentLocation.accuracy <= MAX_GPS_ACCURACY) {
                        locationLockedUntil = Date.now() + LOCATION_LOCK_DURATION;
                    } else {
                        locationLockedUntil = 0;
                    }

                    setTimeout(() => {
                        progress.style.width = '0%';
                    }, 1000);

                    isLocationChecking = false;
                },
                function(error) {
                    let msg = 'Gagal mendapatkan lokasi';
                    switch (error.code) {
                        case error.PERMISSION_DENIED:
                            msg = 'Izin lokasi ditolak. Izinkan akses lokasi di browser.';
                            break;
                        case error.POSITION_UNAVAILABLE:
                            msg = 'Informasi lokasi tidak tersedia. Pastikan GPS aktif.';
                            break;
                        case error.TIMEOUT:
                            msg = 'Waktu pengambilan lokasi habis. Coba lagi.';
                            break;
                    }
                    statusText.textContent = '❌ ' + msg;
                    statusText.className = 'font-semibold text-[#ec1d1d]';
                    detailText.textContent = 'Error: ' + error.message;
                    dot.className = 'w-3 h-3 rounded-full bg-red-500';
                    progress.style.width = '100%';
                    isLocationValid = false;
                    isLocationChecking = false;
                    locationLockedUntil = 0;
                    updateButtons();

                    setTimeout(() => {
                        progress.style.width = '0%';
                    }, 1000);

                    setTimeout(() => getLocation(true), LOCATION_RETRY_INTERVAL);
                }, {
                    enableHighAccuracy: true,
                    timeout: 10000,
                    maximumAge: 5000
                }
            );
        }

        function validateLocation(location) {
            const statusText = document.getElementById('locationStatusText');
            const detailText = document.getElementById('locationDetailText');
            const distanceText = document.getElementById('locationDistanceText');
            const dot = document.getElementById('locationDot');
            const container = document.getElementById('locationStatus');

            const officeLocations = {!! json_encode($officeLocations ?? []) !!};
            let nearest = null;
            let nearestDist = Infinity;
            let validLocationName = null;
            let validLocationDist = Infinity;
            let validLocationRadius = MAX_RADIUS;

            for (const [name, coords] of Object.entries(officeLocations)) {
                const dist = haversineDistance(
                    location.latitude,
                    location.longitude,
                    coords.latitude,
                    coords.longitude
                );
                const locRadius = coords.radius || MAX_RADIUS;
                if (dist < nearestDist) {
                    nearestDist = dist;
                    nearest = name;
                }
                if (dist <= locRadius && dist < validLocationDist) {
                    validLocationName = name;
                    validLocationDist = dist;
                    validLocationRadius = locRadius;
                }
            }

            const isValid = validLocationName !== null;

            if (isValid) {
                statusText.textContent = '✅ Lokasi VALID - ' + validLocationName + ' (' + validLocationDist.toFixed(1) + 'm)';
                statusText.className = 'font-semibold text-[#2E7D3E]';
                dot.className = 'w-3 h-3 rounded-full bg-[#2E7D3E]';
                container.className = 'bg-white rounded-2xl shadow-sm p-4 mb-4 border-2 border-[#2E7D3E]';
                distanceText.textContent = `✅ Dalam radius ${validLocationRadius}m dari ${validLocationName} (${validLocationDist.toFixed(1)}m)`;
                distanceText.className = 'text-xs text-[#2E7D3E] font-semibold';
                isLocationValid = true;
            } else {
                statusText.textContent = '❌ Di LUAR radius kantor (terdekat: ' + nearestDist.toFixed(1) + 'm)';
                statusText.className = 'font-semibold text-[#ec1d1d]';
                dot.className = 'w-3 h-3 rounded-full bg-[#ec1d1d]';
                container.className = 'bg-white rounded-2xl shadow-sm p-4 mb-4 border-2 border-[#ec1d1d]';
                distanceText.textContent =
                    `❌ Jarak terdekat ${nearestDist.toFixed(1)}m dari ${nearest} (maks ${MAX_RADIUS}m)`;
                distanceText.className = 'text-xs text-[#ec1d1d] font-semibold';
                isLocationValid = false;
            }

            detailText.textContent =
                `📍 ${location.latitude.toFixed(6)}, ${location.longitude.toFixed(6)} | Akurasi: ${(location.accuracy || 0).toFixed(1)}m | ${nearest}: ${nearestDist.toFixed(1)}m`;

            updateButtons();
        }

        function renderSuspicionWarning() {
            const box = document.getElementById('gpsSuspicionWarning');
            if (!box) return;

            if (clientSuspicionFlags.size === 0) {
                box.classList.add('hidden');
                box.textContent = '';
                return;
            }

            const labels = {
                automasi_browser_terdeteksi: 'Terdeteksi browser otomatis',
                geolocation_api_dimodifikasi: 'Terdeteksi modifikasi pada API lokasi (kemungkinan fake GPS)',
                lokasi_melompat_tidak_wajar: 'Lokasi berpindah tidak wajar',
                lokasi_tanpa_variasi: 'Sinyal GPS tidak wajar (tidak ada variasi)'
            };

            const messages = Array.from(clientSuspicionFlags).map(f => labels[f] || f);
            box.textContent = '⚠️ ' + messages.join(', ') +
                '. Pastikan Anda menggunakan lokasi GPS asli perangkat, bukan aplikasi fake GPS.';
            box.classList.remove('hidden');
        }

        function haversineDistance(lat1, lon1, lat2, lon2) {
            const R = 6371000;
            const dLat = (lat2 - lat1) * Math.PI / 180;
            const dLon = (lon2 - lon1) * Math.PI / 180;
            const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
                Math.sin(dLon / 2) * Math.sin(dLon / 2);
            const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
            return R * c;
        }

        // ==========================================================
        // ABSENSI
        // ==========================================================
        function performAbsensi(action) {
            if (accountBanned) {
                Swal.fire({
                    icon: 'error',
                    title: 'Presensi Diblokir',
                    text: 'Akun Anda sedang diblokir dari fitur presensi. Hubungi Superadmin / HR untuk peninjauan.',
                    confirmButtonColor: '#ec1d1d'
                });
                return;
            }

            if (!currentLocation) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Lokasi Tidak Diketahui',
                    text: 'Silakan tunggu deteksi lokasi otomatis atau tekan Refresh Lokasi.',
                    confirmButtonColor: '#FCC626'
                });
                return;
            }

            if (!isLocationValid) {
                Swal.fire({
                    icon: 'error',
                    title: 'Lokasi Tidak Valid',
                    text: 'Anda harus berada dalam radius kantor KPM.',
                    confirmButtonColor: '#ec1d1d'
                });
                return;
            }

            const isHariLiburToday = {{ !empty($isHariLibur) ? 'true' : 'false' }};
            const keteranganEl = document.getElementById('keteranganJobdesk');
            const keteranganVal = keteranganEl ? keteranganEl.value.trim() : '';

            if (action === 'checkin' && isHariLiburToday && keteranganVal.length < 5) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Keterangan Jobdesk Wajib Diisi',
                    text: 'Isi keterangan dulu untuk melakukan check-in atau check-out (minimal 5 karakter).',
                    confirmButtonColor: '#27438D'
                });
                if (keteranganEl) keteranganEl.focus();
                return;
            }

            document.getElementById('btnCheckIn').disabled = true;
            document.getElementById('btnCheckOut').disabled = true;

            const url = action === 'checkin' ?
                '{{ route('karyawan.absensi.checkin') }}' :
                '{{ route('karyawan.absensi.checkout') }}';

            const payload = {
                latitude: currentLocation.latitude,
                longitude: currentLocation.longitude,
                accuracy: currentLocation.accuracy || 0,
                client_flags: Array.from(clientSuspicionFlags),
                device_fingerprint: buildDeviceFingerprint()
            };

            if (action === 'checkin' && isHariLiburToday) {
                payload.keterangan = keteranganVal;
            }

            fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify(payload)
                })
                .then(response => response.json().then(data => ({
                    status: response.status,
                    data
                })))
                .then(({
                    status,
                    data
                }) => {
                    if (data.success) {
                        if (action === 'checkin') {
                            hasCheckedInToday = true;
                        }
                        if (data.data && data.data.server_timestamp_ms) {
                            syncServerTime(data.data.server_timestamp_ms);
                        }

                        const title = action === 'checkin' ? '✅ Check-in Berhasil!' : '✅ Check-out Berhasil!';

                        Swal.fire({
                            icon: 'success',
                            title: title,
                            html: `
                            <div class="text-left">
                                <p><strong>Waktu:</strong> ${data.data.waktu}</p>
                                <p><strong>Tanggal:</strong> ${data.data.tanggal}</p>
                                <p><strong>Kantor:</strong> ${data.data.kantor || 'KPM'}</p>
                                <p><strong>Jarak:</strong> ${data.data.distance || 0} meter</p>
                                ${data.data.total_jam ? `<p><strong>Total Jam:</strong> ${data.data.total_jam} jam</p>` : ''}
                            </div>
                        `,
                            timer: 4000,
                            confirmButtonColor: '#2E7D3E'
                        });

                        loadStatus();
                        setTimeout(() => window.location.reload(), 1500);
                        updateButtons();
                    } else {
                        let errorMsg = data.message;
                        if (data.code === 'INVALID_LOCATION') {
                            errorMsg = 'Lokasi tidak valid! Jarak terdekat: ' + (data.distance || 0) + 'm dari ' + (data
                                .nearest_location || 'kantor');
                            getLocation(true);
                        } else if (data.code === 'POOR_GPS_ACCURACY') {
                            errorMsg = data.message || 'Sinyal GPS kurang akurat. Coba pindah ke area terbuka.';
                            getLocation(true);
                        } else if (data.code === 'FAKE_GPS_DETECTED') {
                            errorMsg = data.message || 'Terindikasi penggunaan lokasi palsu (fake GPS).';
                            if (data.reasons && data.reasons.length) {
                                errorMsg += '\n\nAlasan: ' + data.reasons.join(', ');
                            }
                        } else if (data.code === 'ACCOUNT_BANNED') {
                            errorMsg = data.message || 'Akun Anda diblokir dari fitur presensi.';
                            accountBanned = true;
                        } else if (data.code === 'REMOTE_ACCESS_DETECTED') {
                            errorMsg = data.message || 'Terindikasi penggunaan akses remote desktop (TeamViewer/AnyDesk/RDP).';
                        }

                        Swal.fire({
                            icon: 'error',
                            title: 'Absensi Gagal!',
                            text: errorMsg,
                            confirmButtonColor: '#ec1d1d'
                        });

                        updateButtons();

                        // Segarkan halaman agar banner blokir tampil langsung
                        if (data.code === 'ACCOUNT_BANNED' || data.code === 'REMOTE_ACCESS_DETECTED') {
                            setTimeout(() => window.location.reload(), 3000);
                        }
                    }
                })
                .catch(error => {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error!',
                        text: 'Terjadi kesalahan pada server',
                        confirmButtonColor: '#ec1d1d'
                    });
                    updateButtons();
                });
        }

        function handleCheckIn() {
            performAbsensi('checkin');
        }

        function handleCheckOut() {
            performAbsensi('checkout');
        }

        let hasCheckedInToday = {{ $todayAbsensi && $todayAbsensi->check_in ? 'true' : 'false' }};
        let isEditingKeterangan = false;
        let lastSavedKeterangan = @json($todayAbsensi->keterangan ?? '');

        function setKeteranganMode(savedMode) {
            const ketEl = document.getElementById('keteranganJobdesk');
            const badgeEl = document.getElementById('keteranganSavedBadge');
            const helperEl = document.getElementById('keteranganHelperText');
            const btnEdit = document.getElementById('btnEditKeterangan');
            const btnCancel = document.getElementById('btnCancelEditKeterangan');
            const btnSave = document.getElementById('btnSaveKeterangan');
            if (!ketEl) return;

            if (savedMode) {
                isEditingKeterangan = false;
                ketEl.readOnly = true;
                ketEl.classList.remove('bg-white');
                ketEl.classList.add('bg-slate-100', 'text-slate-700', 'cursor-default');
                if (badgeEl) badgeEl.classList.remove('hidden');
                if (helperEl) helperEl.textContent = 'Keterangan sudah tersimpan. Klik Edit jika ingin mengubah (berlaku hari ini).';
                if (btnEdit) btnEdit.classList.remove('hidden');
                if (btnCancel) btnCancel.classList.add('hidden');
                if (btnSave) btnSave.classList.add('hidden');
            } else {
                isEditingKeterangan = true;
                ketEl.readOnly = false;
                ketEl.classList.remove('bg-slate-100', 'text-slate-700', 'cursor-default');
                ketEl.classList.add('bg-white');
                if (badgeEl) badgeEl.classList.add('hidden');
                if (helperEl) helperEl.textContent = 'Ubah keterangan jobdesk, lalu klik Simpan.';
                if (btnEdit) btnEdit.classList.add('hidden');
                if (btnCancel && lastSavedKeterangan.trim() !== '') btnCancel.classList.remove('hidden');
                if (btnSave) btnSave.classList.remove('hidden');
            }
        }

        function enterEditKeterangan() {
            setKeteranganMode(false);
            const ketEl = document.getElementById('keteranganJobdesk');
            if (ketEl) {
                ketEl.focus();
                ketEl.setSelectionRange(ketEl.value.length, ketEl.value.length);
            }
        }

        function cancelEditKeterangan() {
            const ketEl = document.getElementById('keteranganJobdesk');
            if (ketEl) {
                ketEl.value = lastSavedKeterangan;
            }
            setKeteranganMode(true);
        }

        function saveHolidayKeterangan() {
            const keteranganEl = document.getElementById('keteranganJobdesk');
            const btnSave = document.getElementById('btnSaveKeterangan');
            if (!keteranganEl) return;

            if (!hasCheckedInToday) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Harus Check-in Terlebih Dahulu',
                    text: 'Silakan lakukan Check-in terlebih dahulu sebelum mengisi dan menyimpan keterangan jobdesk.',
                    confirmButtonColor: '#27438D'
                });
                return;
            }

            const keteranganVal = keteranganEl.value.trim();
            if (keteranganVal.length < 5) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Keterangan Terlalu Singkat',
                    text: 'Mohon isi keterangan jobdesk minimal 5 karakter.',
                    confirmButtonColor: '#27438D'
                });
                keteranganEl.focus();
                return;
            }

            if (btnSave) {
                btnSave.disabled = true;
                btnSave.textContent = '⏳ Menyimpan...';
            }

            fetch('{{ route('karyawan.absensi.keterangan') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        keterangan: keteranganVal
                    })
                })
                .then(response => response.json().then(data => ({
                    status: response.status,
                    data
                })))
                .then(({ data }) => {
                    if (data.success) {
                        const savedText = data.data?.keterangan || keteranganVal;
                        lastSavedKeterangan = savedText;
                        keteranganEl.value = savedText;
                        setKeteranganMode(true);

                        const statusKetEl = document.getElementById('keteranganStatusText');
                        if (statusKetEl) {
                            statusKetEl.textContent = savedText;
                        }
                        Swal.fire({
                            icon: 'success',
                            title: 'Keterangan Tersimpan',
                            text: data.message || 'Keterangan jobdesk hari libur berhasil disimpan.',
                            timer: 2200,
                            confirmButtonColor: '#2E7D3E'
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Gagal Menyimpan',
                            text: data.message || 'Gagal memperbarui keterangan jobdesk.',
                            confirmButtonColor: '#ec1d1d'
                        });
                    }
                })
                .catch(() => {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error!',
                        text: 'Terjadi kesalahan pada server.',
                        confirmButtonColor: '#ec1d1d'
                    });
                })
                .finally(() => {
                    if (btnSave) {
                        btnSave.disabled = false;
                        btnSave.textContent = 'Simpan';
                    }
                });
        }

        // ==========================================================
        // UPDATE BUTTONS
        // ==========================================================
        function updateButtons() {
            const btnCheckIn = document.getElementById('btnCheckIn');
            const btnCheckOut = document.getElementById('btnCheckOut');
            const checkInText = document.getElementById('checkInText').textContent;
            const checkOutText = document.getElementById('checkOutText').textContent;

            if (accountBanned) {
                btnCheckIn.disabled = true;
                btnCheckOut.disabled = true;
                btnCheckIn.title = 'Akun diblokir dari fitur presensi';
                btnCheckOut.title = 'Akun diblokir dari fitur presensi';
                return;
            }

            if (!isLocationValid) {
                btnCheckIn.disabled = true;
                btnCheckOut.disabled = true;
                btnCheckIn.title = 'Harus berada dalam radius kantor';
                btnCheckOut.title = 'Harus berada dalam radius kantor';
                return;
            }

            const greenDotSvg = '<svg class="w-4 h-4 shrink-0" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="7" fill="#4ade80" stroke="rgba(255,255,255,0.75)" stroke-width="1.2"/></svg>';
            const redDotSvg = '<svg class="w-4 h-4 shrink-0" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="7" fill="#ff5252" stroke="rgba(255,255,255,0.75)" stroke-width="1.2"/></svg>';

            if (checkInText !== '-' && checkInText !== 'null' && checkOutText !== '-' && checkOutText !== 'null') {
                btnCheckIn.disabled = true;
                btnCheckOut.disabled = true;
                btnCheckIn.innerHTML = '<span>✅ Selesai</span>';
                btnCheckOut.innerHTML = '<span>✅ Selesai</span>';
            } else if (checkInText !== '-' && checkInText !== 'null' && (checkOutText === '-' || checkOutText === 'null')) {
                btnCheckIn.disabled = true;
                btnCheckOut.disabled = false;
                btnCheckIn.innerHTML = '<span>✅ Check-in</span>';
                btnCheckOut.innerHTML = redDotSvg + '<span>Check-out</span>';
            } else {
                const isHariLiburToday = {{ !empty($isHariLibur) ? 'true' : 'false' }};
                const keteranganEl = document.getElementById('keteranganJobdesk');
                const keteranganOk = !isHariLiburToday || (keteranganEl && keteranganEl.value.trim().length >= 5);

                btnCheckIn.disabled = !keteranganOk;
                btnCheckIn.title = keteranganOk ? '' : 'Isi keterangan dulu untuk melakukan check-in atau check-out';
                btnCheckOut.disabled = true;
                btnCheckIn.innerHTML = greenDotSvg + '<span>Check-in</span>';
                btnCheckOut.innerHTML = redDotSvg + '<span>Check-out</span>';
            }
        }

        // ==========================================================
        // LOAD STATUS
        // ==========================================================
        function loadStatus() {
            fetch('{{ route('karyawan.absensi.status') }}', {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        const d = data.data;

                        if (d.account_ban) {
                            accountBanned = !!d.account_ban.is_banned;
                        }

                        document.getElementById('statusText').textContent = d.status || '-';
                        document.getElementById('checkInText').textContent = d.check_in || '-';
                        document.getElementById('checkOutText').textContent = d.check_out || '-';
                        document.getElementById('kantorText').textContent = d.kantor || '-';
                        document.getElementById('tanggalText').textContent = d.tanggal || '-';
                        document.getElementById('hariText').textContent = d.hari || '-';
                        document.getElementById('totalJamText').textContent = d.total_jam || '0';

                        const statusKetEl = document.getElementById('keteranganStatusText');
                        if (statusKetEl) {
                            statusKetEl.textContent = d.keterangan && d.keterangan.trim() !== '' ? d.keterangan : '-';
                        }
                        const inputKetEl = document.getElementById('keteranganJobdesk');
                        if (inputKetEl && !isEditingKeterangan && document.activeElement !== inputKetEl && d.keterangan) {
                            inputKetEl.value = d.keterangan;
                            lastSavedKeterangan = d.keterangan;
                        }
                        const saveKetWrap = document.getElementById('btnSaveKeteranganWrapper');
                        if (saveKetWrap) {
                            if (d.check_in && d.check_in !== '-' && d.check_in !== 'null') {
                                hasCheckedInToday = true;
                                saveKetWrap.classList.remove('hidden');
                                if (!isEditingKeterangan && d.keterangan && d.keterangan.trim() !== '') {
                                    setKeteranganMode(true);
                                }
                            } else {
                                saveKetWrap.classList.add('hidden');
                            }
                        }

                        if (d.server_timestamp_ms) {
                            syncServerTime(d.server_timestamp_ms);
                        }

                        const locationValid = document.getElementById('locationValidText');
                        if (d.is_valid_location) {
                            locationValid.textContent = '✅ Valid';
                            locationValid.className = 'text-lg font-bold text-[#2E7D3E]';
                        } else {
                            locationValid.textContent = d.latitude ? '❌ Invalid' : '⏳ Belum absen';
                            locationValid.className = 'text-lg font-bold text-[#ec1d1d]';
                        }

                        updateButtons();
                    }
                })
                .catch(error => {
                    console.error('Error loading status:', error);
                });
        }

        // ==========================================================
        // RESET FILTER
        // ==========================================================
        function resetFilters() {
            document.getElementById('filterStartDate').value = '';
            document.getElementById('filterEndDate').value = '';
            document.getElementById('filterStatus').value = 'semua';
            document.getElementById('filterForm').submit();
        }

        // ==========================================================
        // INITIALIZATION
        // ==========================================================
        document.addEventListener('DOMContentLoaded', function() {
            fetchServerTime();
            loadStatus();

            const ketInput = document.getElementById('keteranganJobdesk');
            if (ketInput) {
                ketInput.addEventListener('input', updateButtons);
            }

            setTimeout(getLocation, 500);
        });

        setInterval(() => getLocation(), LOCATION_SEARCH_INTERVAL);
        setInterval(loadStatus, 15000);
    </script>
@endsection
