@extends('layouts.app')

@section('content')
<div class="flex min-h">
    @include('layouts.sidebar')
    <div class="flex-1 min-w-0 transition-all duration-300 md:ml-64 pt-4 sm:pt-6">
        <div class="p-4 sm:p-6 lg:p-8">

            <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-lg bg-amber-500/15 border border-amber-500/30 text-amber-700 text-xs font-semibold mb-2">
                        <i class="fa-solid fa-crown"></i>
                        <span>ROOT SUPER ADMIN ONLY</span>
                    </div>
                    <h1 class="text-2xl sm:text-3xl font-bold text-[#161758] tracking-tight">Monitoring &amp; Reset Cuti Tahunan</h1>
                    <p class="text-sm text-gray-500 mt-1">
                        Jadwal otomatis berjalan setiap <strong>1 Januari pukul 00:05 WIB</strong>, sekaligus dapat dipantau dan dijalankan manual di sini.
                    </p>
                </div>
            </div>

            @if(session('success'))
                <div class="mb-5 rounded-xl bg-[#2E7D3E] text-white px-4 py-3 text-sm font-medium shadow-sm flex items-center gap-2">
                    <span>✅</span>
                    <span>{{ session('success') }}</span>
                </div>
            @endif

            {{-- Status Jadwal & Tombol Eksekusi Manual --}}
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-5 sm:p-6 mb-6">
                <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-5">
                    <div class="space-y-1.5">
                        <h2 class="text-base font-bold text-[#161758]">Status Reset Otomatis &amp; Manual</h2>
                        <div class="text-xs sm:text-sm text-gray-600 space-y-1">
                            <p>
                                <strong>Jadwal Otomatis:</strong>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-md bg-emerald-50 text-[#2E7D3E] font-semibold">
                                    Aktif — Setiap 1 Januari (00:05)
                                </span>
                            </p>
                            <p>
                                <strong>Reset Terakhir:</strong>
                                @if(!empty($lastReset['at']))
                                    Tahun <strong>{{ $lastReset['year'] }}</strong> pada <strong>{{ \Carbon\Carbon::parse($lastReset['at'])->format('d/m/Y H:i:s') }}</strong>
                                    ({{ $lastReset['count'] ?? 0 }} karyawan · oleh <em>{{ $lastReset['by'] ?? '-' }}</em>)
                                @else
                                    <span class="text-amber-600 font-medium">Belum pernah dijalankan</span>
                                @endif
                            </p>
                        </div>
                    </div>

                    <form action="{{ route('superadmin.secret.cuti-reset.run') }}" method="POST"
                          onsubmit="return confirm('Reset kuota Cuti Tahunan seluruh karyawan aktif untuk tahun ' + this.year.value + ' menjadi 12 hari? (Riwayat cuti tahun lalu & jenis cuti lain tetap aman.)');"
                          class="flex flex-wrap items-end gap-3">
                        @csrf
                        <div>
                            <label for="resetYear" class="block text-xs font-semibold text-gray-500 uppercase tracking-wider mb-1">Tahun Target</label>
                            <select name="year" id="resetYear"
                                    class="px-3.5 py-2.5 bg-gray-50 border border-gray-300 rounded-xl text-sm font-semibold text-[#161758] focus:ring-2 focus:ring-[#00a2e9]">
                                @for($y = $now->year + 1; $y >= $now->year - 1; $y--)
                                    <option value="{{ $y }}" @selected($selectedYear === $y)>{{ $y }}</option>
                                @endfor
                            </select>
                        </div>
                        <button type="submit"
                                class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-[#27438D] hover:bg-[#161758] text-white text-sm font-semibold shadow-sm transition-colors cursor-pointer">
                            <i class="fa-solid fa-rotate"></i>
                            <span>Reset Kuota Sekarang (12 Hari)</span>
                        </button>
                    </form>
                </div>
            </div>

            {{-- Statistik Ringkas --}}
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                <div class="bg-white rounded-2xl shadow-sm border border-slate-100 p-4">
                    <p class="text-xs font-medium text-gray-400 uppercase">Karyawan Aktif</p>
                    <p class="text-2xl font-bold text-[#161758] mt-1">{{ $stats['total_karyawan'] }}</p>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-slate-100 p-4">
                    <p class="text-xs font-medium text-gray-400 uppercase">Kuota Penuh (12/12)</p>
                    <p class="text-2xl font-bold text-[#2E7D3E] mt-1">{{ $stats['sudah_12_penuh'] }}</p>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-slate-100 p-4">
                    <p class="text-xs font-medium text-gray-400 uppercase">Sudah Terpakai (&gt; 0)</p>
                    <p class="text-2xl font-bold text-[#00a2e9] mt-1">{{ $stats['sudah_terpakai'] }}</p>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-slate-100 p-4">
                    <p class="text-xs font-medium text-gray-400 uppercase">Belum Ada Baris Kuota</p>
                    <p class="text-2xl font-bold text-amber-600 mt-1">{{ $stats['belum_ada_kuota'] }}</p>
                </div>
            </div>

            {{-- Tabel Kuota Cuti Tahunan Saat Ini --}}
            <div class="bg-white rounded-2xl shadow-sm border border-slate-100 overflow-hidden">
                <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
                    <h3 class="text-sm sm:text-base font-bold text-[#161758]">Saldo Cuti Tahunan Karyawan Aktif</h3>
                    <span class="text-xs text-gray-400">{{ $rows->count() }} karyawan</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-100 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Karyawan</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Divisi</th>
                                <th class="px-4 py-3 text-center text-xs font-semibold text-gray-500 uppercase">Jatah</th>
                                <th class="px-4 py-3 text-center text-xs font-semibold text-gray-500 uppercase">Dipakai</th>
                                <th class="px-4 py-3 text-center text-xs font-semibold text-gray-500 uppercase">Sisa</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Diperbarui</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($rows as $r)
                                <tr class="hover:bg-gray-50/70">
                                    <td class="px-4 py-3">
                                        <p class="font-medium text-gray-900">{{ $r['nama_lengkap'] }}</p>
                                        <p class="text-xs text-gray-400">{{ $r['kode_pegawai'] }}</p>
                                    </td>
                                    <td class="px-4 py-3 text-gray-600">{{ $r['divisi'] }}</td>
                                    <td class="px-4 py-3 text-center font-semibold text-[#161758]">
                                        {{ $r['jatah_cuti'] !== null ? $r['jatah_cuti'] . ' hari' : '-' }}
                                    </td>
                                    <td class="px-4 py-3 text-center text-gray-600">
                                        {{ $r['cuti_digunakan'] !== null ? $r['cuti_digunakan'] . ' hari' : '-' }}
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        @if($r['sisa_cuti'] === null)
                                            <span class="text-gray-400">-</span>
                                        @else
                                            <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold {{ $r['sisa_cuti'] > 0 ? 'bg-emerald-100 text-[#2E7D3E]' : 'bg-red-100 text-[#ec1d1d]' }}">
                                                {{ $r['sisa_cuti'] }} hari
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-500">{{ $r['updated_at'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>
@endsection
