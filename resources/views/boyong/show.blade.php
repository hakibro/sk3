<x-app-layout>
    @php
        [$statusClass, $statusLabel] = match ($boyong->status) {
            'approved' => ['bg-emerald-100 text-emerald-700', 'SK3 Terbit'],
            'rejected' => ['bg-red-100 text-red-700', 'Dibatalkan'],
            default => ['bg-amber-100 text-amber-700', 'Belum Terbit'],
        };
        $rupiah = fn ($nilai) => 'Rp '.number_format((float) $nilai, 0, ',', '.');
        $nama = $boyong->santri->nama ?? 'Data santri tidak ditemukan';
        $totalWajib = (int) ($tagihanWajib?->sum('selisih') ?? 0);
        $kosMakanBelumDibayar = $boyong->kosMakanBelumDibayar();
        $bisaCetak = $tagihanWajib !== null && $totalWajib <= 0 && ! $kosMakanBelumDibayar;
        $tagihanTersimpan = $boyong->snapshot_tagihan['detail_belum_lunas'] ?? [];

        $langkah = [
            ['Diajukan', $boyong->created_at, 'oleh '.($boyong->pengurus->name ?? '-'), true],
            ['Cut-off pembayaran', $boyong->cut_off_at, $boyong->cut_off_status === 'sudah' ? 'Sudah dijalankan' : 'Belum dijalankan', $boyong->cut_off_status === 'sudah'],
            match ($boyong->status) {
                'approved' => ['SK3 terbit', $boyong->tgl_disetujui, null, true],
                'rejected' => ['Dibatalkan', null, null, true],
                default => ['Penerbitan SK3', null, $bisaCetak ? 'Siap dicetak' : ($kosMakanBelumDibayar && $totalWajib <= 0 ? 'Menunggu konfirmasi kos makan' : 'Menunggu pelunasan'), false],
            },
        ];
    @endphp

    <a href="{{ route('boyong.index') }}" class="mb-3 inline-flex items-center text-sm font-semibold text-gray-500 hover:text-emerald-700">
        <x-heroicon-o-arrow-left class="mr-1 h-4 w-4" /> Data Boyong
    </a>

    @if (session('success'))
        <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ session('error') }}</div>
    @endif

    {{-- Identitas santri --}}
    <div class="rounded-2xl bg-emerald-800 p-5 text-white shadow-sm md:p-6">
        <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
            <div class="flex min-w-0 items-center gap-4">
                <div class="flex h-14 w-14 shrink-0 items-center justify-center rounded-full bg-white/15 text-2xl font-bold">
                    {{ mb_strtoupper(mb_substr($nama, 0, 1)) }}
                </div>
                <div class="min-w-0">
                    <h2 class="truncate text-xl font-bold md:text-2xl">{{ $nama }}</h2>
                    <p class="text-sm text-emerald-100">
                        ID {{ $boyong->idperson }} &middot; {{ $boyong->asrama_asal ?? '-' }} &middot; Kamar {{ $boyong->santri->kamar ?? '-' }}
                    </p>
                    @if ($boyong->nomor_surat)
                        <p class="mt-1 text-sm font-semibold">{{ $boyong->nomor_surat }}</p>
                    @endif
                </div>
            </div>
            <span class="self-start rounded-full px-3 py-1 text-xs font-bold {{ $statusClass }}">{{ $statusLabel }}</span>
        </div>

        <div class="mt-5 flex flex-col gap-2 sm:flex-row sm:flex-wrap">
            @if ($bisaCetak)
                <a href="{{ route('boyong.cetak', $boyong->id) }}" target="_blank"
                    class="inline-flex items-center justify-center rounded-lg bg-white px-4 py-2 text-sm font-bold text-emerald-800 hover:bg-emerald-50">
                    <x-heroicon-o-printer class="mr-2 h-5 w-5" /> Cetak SK3
                </a>
            @endif
            @if ($boyong->kosMakanBelumDibayar() && $boyong->bisaDiubahOleh(Auth::user()))
                <form action="{{ route('boyong.kos-makan', $boyong->id) }}" method="POST" class="flex flex-col"
                    onsubmit="return confirm('Konfirmasi kos makan Rp {{ number_format($boyong->kos_makan_bulan_berjalan, 0, ',', '.') }} sudah dibayar? Tindakan ini tidak bisa dibatalkan.')">
                    @csrf
                    @method('PATCH')
                    <button class="inline-flex items-center justify-center rounded-lg bg-amber-400 px-4 py-2 text-sm font-bold text-amber-950 hover:bg-amber-300">
                        <x-heroicon-o-banknotes class="mr-2 h-5 w-5" /> Konfirmasi Kos Makan Lunas
                    </button>
                </form>
            @endif
            
            @if ($boyong->pembayaran_belum_lunas && $boyong->status !== 'rejected')
                <a href="{{ route('boyong.cetak-keterangan', $boyong->id) }}" target="_blank"
                    class="inline-flex items-center justify-center rounded-lg border border-white/40 px-4 py-2 text-sm font-bold text-white hover:bg-white/10">
                    <x-heroicon-o-document-text class="mr-2 h-5 w-5" /> Cetak Keterangan
                </a>
            @endif
            @if ($boyong->bisaDiubahOleh(Auth::user()))
                <a href="{{ route('boyong.edit', $boyong->id) }}"
                    class="inline-flex items-center justify-center rounded-lg border border-white/40 px-4 py-2 text-sm font-bold text-white hover:bg-white/10">
                    <x-heroicon-o-pencil-square class="mr-2 h-5 w-5" /> Edit
                </a>
                <form action="{{ route('boyong.batalkan', $boyong->id) }}" method="POST" class="flex flex-col"
                    onsubmit="return confirm('Batalkan pengajuan ini? Tagihan yang di-cut akan dipulihkan.')">
                    @csrf
                    @method('PATCH')
                    <button class="inline-flex items-center justify-center rounded-lg border border-red-300 px-4 py-2 text-sm font-bold text-red-100 hover:bg-red-500/20">
                        <x-heroicon-o-x-circle class="mr-2 h-5 w-5" /> Batalkan Pengajuan
                    </button>
                </form>
            @endif
        </div>
    </div>

    <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="min-w-0 space-y-4 lg:col-span-2">
            {{-- Rincian yang harus dilunasi --}}
            @if ($tagihanWajib !== null)
                <section class="overflow-hidden rounded-xl border bg-white shadow-sm {{ $totalWajib > 0 ? 'border-amber-200' : 'border-emerald-200' }}">
                    <div class="px-5 py-4 {{ $totalWajib > 0 ? 'bg-amber-50' : 'bg-emerald-50' }}">
                        <h3 class="text-xs font-bold uppercase tracking-wide {{ $totalWajib > 0 ? 'text-amber-700' : 'text-emerald-700' }}">Harus Dilunasi</h3>
                        <p class="mt-1 text-3xl font-bold {{ $totalWajib > 0 ? 'text-amber-800' : 'text-emerald-800' }}">{{ $rupiah($totalWajib) }}</p>
                        <p class="mt-1 text-sm text-gray-600">
                            @if ($totalWajib > 0)
                                {{ $tagihanWajib->count() }} tagihan belum lunas. SK3 belum bisa dicetak sebelum semuanya dibayar.
                            @elseif ($kosMakanBelumDibayar)
                                Tagihan sistem sudah lunas, tetapi pembayaran kos makan belum dikonfirmasi.
                            @else
                                Tidak ada sisa tagihan yang menghalangi pencetakan SK3.
                            @endif
                        </p>
                    </div>

                    @foreach ($tagihanWajib->groupBy('nama_unit') as $unit => $daftar)
                        <div class="border-t border-gray-100">
                            <div class="flex items-center justify-between gap-3 bg-gray-50 px-5 py-2">
                                <h4 class="text-sm font-bold text-gray-700">{{ $unit ?: 'Lainnya' }}</h4>
                                <span class="whitespace-nowrap text-sm font-bold text-gray-700">{{ $rupiah($daftar->sum('selisih')) }}</span>
                            </div>
                            <ul class="divide-y divide-gray-100">
                                @foreach ($daftar->sortBy('tgl_jurnal') as $tagihan)
                                    <li class="flex items-start justify-between gap-3 px-5 py-3 text-sm">
                                        <div class="min-w-0">
                                            <p class="font-semibold text-gray-800">{{ $tagihan['judul'] ?? '-' }}</p>
                                            <p class="text-xs text-gray-500">
                                                Periode {{ $tagihan['idperiode'] ?? '-' }}
                                                @if (! empty($tagihan['tgl_jurnal']))
                                                    &middot; {{ \Illuminate\Support\Carbon::parse($tagihan['tgl_jurnal'])->translatedFormat('d M Y') }}
                                                @endif
                                            </p>
                                        </div>
                                        <div class="shrink-0 text-right">
                                            <p class="font-bold text-amber-700">{{ $rupiah($tagihan['selisih'] ?? 0) }}</p>
                                            @if (($tagihan['jml_debet'] ?? 0) > 0)
                                                <p class="text-xs text-gray-500">dibayar {{ $rupiah($tagihan['jml_debet']) }} dari {{ $rupiah($tagihan['jml_kredit'] ?? 0) }}</p>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach

                    @if ($boyong->kos_makan_bulan_berjalan > 0)
                        <div class="flex items-start justify-between gap-3 border-t border-dashed border-gray-300 px-5 py-3 text-sm">
                            <div>
                                <p class="font-semibold text-gray-800">Kos makan bulan berjalan</p>
                                <p class="text-xs text-gray-500">Diisi manual oleh pengurus, di luar total tagihan sistem di atas.</p>
                                @if ($boyong->kos_makan_dibayar_at)
                                    <p class="mt-1 text-xs font-bold text-emerald-700">Sudah dibayar &middot; dikonfirmasi {{ $boyong->konfirmatorKosMakan->name ?? '-' }}, {{ $boyong->kos_makan_dibayar_at->translatedFormat('d M Y H:i') }}</p>
                                @elseif ($kosMakanBelumDibayar)
                                    <p class="mt-1 text-xs font-bold text-amber-700">Belum dikonfirmasi</p>
                                @endif
                            </div>
                            <p class="shrink-0 font-bold text-gray-800">{{ $rupiah($boyong->kos_makan_bulan_berjalan) }}</p>
                        </div>
                    @endif
                </section>
            @endif

            {{-- Alasan --}}
            <section class="rounded-xl border border-gray-100 bg-white p-5 shadow-sm">
                <h3 class="mb-2 font-bold text-gray-700">Alasan Boyong</h3>
                <p class="font-semibold text-gray-800">{{ $boyong->alasan_kategori ?? $boyong->alasan }}</p>
                @if ($boyong->alasan_detail)
                    <p class="mt-1 break-words text-sm text-gray-600">{{ $boyong->alasan_detail }}</p>
                @endif
                @if ($boyong->catatan_pusat)
                    <div class="mt-4 rounded-lg bg-slate-50 px-4 py-3">
                        <p class="text-xs font-bold uppercase text-gray-400">Catatan Pusat</p>
                        <p class="mt-1 text-sm text-gray-700">{{ $boyong->catatan_pusat }}</p>
                    </div>
                @endif
            </section>

            {{-- Snapshot saat pengajuan --}}
            <details class="rounded-xl border border-gray-100 bg-white shadow-sm">
                <summary class="flex cursor-pointer items-center justify-between gap-3 px-5 py-4">
                    <span class="font-bold text-gray-700">Tagihan Saat Pengajuan</span>
                    <span class="whitespace-nowrap text-sm font-bold text-gray-600">{{ $rupiah($boyong->total_tagihan_saat_pengajuan) }}</span>
                </summary>
                <ul class="divide-y divide-gray-100 border-t border-gray-100">
                    @forelse ($tagihanTersimpan as $tagihan)
                        <li class="flex items-start justify-between gap-3 px-5 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="font-semibold text-gray-800">{{ $tagihan['judul'] ?? '-' }}</p>
                                <p class="text-xs text-gray-500">{{ $tagihan['nama_unit'] ?? '-' }} &middot; Periode {{ $tagihan['idperiode'] ?? '-' }}</p>
                            </div>
                            <p class="shrink-0 font-semibold text-gray-700">{{ $rupiah($tagihan['selisih'] ?? 0) }}</p>
                        </li>
                    @empty
                        <li class="px-5 py-8 text-center text-sm text-gray-400">Tidak ada rincian tagihan tersimpan.</li>
                    @endforelse
                </ul>
            </details>
        </div>

        <div class="space-y-4">
            <section class="rounded-xl border border-gray-100 bg-white p-5 shadow-sm">
                <h3 class="mb-4 font-bold text-gray-700">Perjalanan Pengajuan</h3>
                <ol class="space-y-4">
                    @foreach ($langkah as [$judul, $waktu, $keterangan, $selesai])
                        <li class="flex gap-3 text-sm">
                            <span class="mt-1 h-3 w-3 shrink-0 rounded-full {{ $selesai ? ($judul === 'Dibatalkan' ? 'bg-red-500' : 'bg-emerald-600') : 'bg-gray-300' }}"></span>
                            <div>
                                <p class="font-semibold text-gray-800">{{ $judul }}</p>
                                @if ($waktu)
                                    <p class="text-xs text-gray-500">{{ $waktu->translatedFormat('d F Y H:i') }}</p>
                                @endif
                                @if ($keterangan)
                                    <p class="text-xs text-gray-500">{{ $keterangan }}</p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            </section>

            <section class="rounded-xl border border-gray-100 bg-white p-5 shadow-sm">
                <h3 class="mb-3 font-bold text-gray-700">Ketentuan Boyong</h3>
                <dl class="space-y-3 text-sm">
                    <div class="flex justify-between gap-3">
                        <dt class="text-gray-500">Tanggal boyong</dt>
                        <dd class="text-right font-semibold text-gray-800">{{ $boyong->tanggal_boyong?->translatedFormat('d F Y') ?? '-' }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-gray-500">Cakupan</dt>
                        <dd class="text-right font-semibold text-gray-800">{{ $boyong->scope_summary }}</dd>
                    </div>
                    <div class="flex justify-between gap-3">
                        <dt class="text-gray-500">SPP bulan berjalan</dt>
                        <dd class="text-right font-semibold text-gray-800">{{ $boyong->spp_bulan_berjalan_full ? 'Full' : 'Cut' }}</dd>
                    </div>
                </dl>
            </section>
        </div>
    </div>
</x-app-layout>
