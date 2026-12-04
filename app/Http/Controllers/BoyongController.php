<?php

namespace App\Http\Controllers;

use App\Models\AlasanBoyong;
use App\Models\AppSetting;
use App\Models\Boyong;
use App\Models\Siswa;
use App\Services\BoyongService;
use App\Services\MutasiSantriService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class BoyongController extends Controller
{
    protected $boyongService;

    public function __construct(BoyongService $boyongService)
    {
        $this->boyongService = $boyongService;
    }

    /**
     * Menampilkan daftar pengajuan boyong
     * (Pusat melihat semua, Asrama melihat milik sendiri)
     */
    public function index()
    {
        $query = Boyong::with(['siswa', 'pengurus', 'validator']);

        if (Auth::user()->isAsrama()) {
            $query->where('asrama_asal', Auth::user()->lembaga);
        }

        $daftarBoyong = $query->latest()->paginate(20);

        // Tagihan dibayar di sistem lain, jadi kelunasan dicek langsung per baris.
        $bisaCetak = $daftarBoyong->getCollection()->mapWithKeys(fn (Boyong $boyong) => [
            $boyong->id => $boyong->status !== 'rejected'
                && ! $boyong->kosMakanBelumDibayar()
                && $this->boyongService->getTotalBelumLunasSaatIni($boyong) <= 0,
        ]);

        return view('boyong.index', compact('daftarBoyong', 'bisaCetak'));
    }

    public function laporan(Request $request)
    {
        if (! Auth::user()->isAsrama() && ! Auth::user()->isPusat()) {
            abort(403, 'Hanya pengurus asrama atau pengurus pusat yang dapat melihat laporan boyong.');
        }

        $query = Boyong::with(['siswa', 'pengurus', 'validator']);

        if (Auth::user()->isAsrama()) {
            $query->where('asrama_asal', Auth::user()->lembaga);
        } elseif ($request->filled('asrama')) {
            $query->where('asrama_asal', $request->asrama);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('dari')) {
            $query->whereDate('created_at', '>=', $request->dari);
        }

        if ($request->filled('sampai')) {
            $query->whereDate('created_at', '<=', $request->sampai);
        }

        $summaryBase = clone $query;
        $summary = [
            'total' => (clone $summaryBase)->count(),
            'pending' => (clone $summaryBase)->where('status', 'pending')->count(),
            'approved' => (clone $summaryBase)->where('status', 'approved')->count(),
            'rejected' => (clone $summaryBase)->where('status', 'rejected')->count(),
            'perlu_cut' => (clone $summaryBase)->where('pembayaran_belum_lunas', true)->count(),
            'total_tagihan_cut' => (clone $summaryBase)->sum('total_tagihan_saat_pengajuan'),
        ];

        $asramas = Boyong::query()
            ->whereNotNull('asrama_asal')
            ->distinct()
            ->orderBy('asrama_asal')
            ->pluck('asrama_asal');

        $daftarBoyong = $query->latest()->paginate(25)->withQueryString();

        return view('boyong.laporan', compact('daftarBoyong', 'summary', 'asramas'));
    }

    /**
     * Lihat data satu pengajuan boyong (hanya baca).
     */
    public function show($id)
    {
        $boyong = Boyong::with(['siswa', 'pengurus', 'validator'])->findOrFail($id);

        if (Auth::user()->isAsrama() && $boyong->asrama_asal !== Auth::user()->lembaga) {
            abort(403, 'Anda tidak memiliki akses ke data ini.');
        }

        // Pengajuan yang dibatalkan tidak lagi punya kewajiban pelunasan.
        $tagihanWajib = $boyong->status === 'rejected'
            ? null
            : collect($this->boyongService->getDetailBelumLunasSaatIni($boyong))->map(fn ($item) => (array) $item);

        return view('boyong.show', compact('boyong', 'tagihanWajib'));
    }

    /**
     * Form pengajuan boyong (Halaman detail siswa)
     */
    public function create(Request $request, $idperson)
    {
        if (! Auth::user()->isAsrama()) {
            abort(403, 'Hanya pengurus asrama yang dapat membuat SK3.');
        }

        $siswa = Siswa::findOrFail($idperson);

        if ($siswa->asrama !== Auth::user()->lembaga) {
            abort(403, 'Anda tidak memiliki akses ke santri di asrama lain.');
        }

        $request->validate(['tanggal_boyong' => 'nullable|date', 'boyong_scope' => 'nullable|array']);
        $tanggalBoyong = $request->query('tanggal_boyong') ?: old('tanggal_boyong', now()->toDateString());

        $scope = (array) ($request->query('boyong_scope') ?: old('boyong_scope', []));

        // Cek kelayakan lewat Service
        $kelayakan = $this->boyongService->cekKelayakanBoyong($idperson, $tanggalBoyong, $scope);
        $alasans = AlasanBoyong::orderBy('nama_alasan')->get();

        $jenisMutasi = $this->pilihanJenisMutasi();

        return view('boyong.create', compact('siswa', 'kelayakan', 'alasans', 'tanggalBoyong', 'scope', 'jenisMutasi'));
    }

    /**
     * Proses simpan pengajuan
     */
    public function store(Request $request)
    {
        if (! Auth::user()->isAsrama()) {
            abort(403, 'Hanya pengurus asrama yang dapat membuat SK3.');
        }

        $request->validate(['idperson' => 'required'] + $this->aturanPengajuan());

        try {
            $boyong = $this->boyongService->ajukanBoyong($request->idperson, $request->all());
            $message = $boyong->pembayaran_belum_lunas || $boyong->kosMakanBelumDibayar()
                ? 'Pengajuan tersimpan. Tombol Cetak SK3 muncul setelah tagihan dan kos makan lunas.'
                : 'Pengajuan tersimpan. SK3 sudah bisa dicetak.';

            return redirect()->route('boyong.index')->with('success', $message);
        } catch (\Exception $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    /**
     * Form ubah pengajuan yang masih pending.
     */
    public function edit(Request $request, $id)
    {
        $boyong = Boyong::findOrFail($id);
        abort_unless($boyong->bisaDiubahOleh(Auth::user()), 403, 'Pengajuan ini tidak dapat diubah.');

        $request->validate(['tanggal_boyong' => 'nullable|date', 'boyong_scope' => 'nullable|array']);
        $tanggalBoyong = $request->query('tanggal_boyong')
            ?: old('tanggal_boyong', $boyong->tanggal_boyong?->toDateString() ?? now()->toDateString());

        // Setelah validasi gagal, checkbox yang tidak dicentang tidak boleh kembali ke nilai tersimpan.
        $scope = (array) ($request->query('boyong_scope')
            ?: ($request->session()->hasOldInput() ? old('boyong_scope', []) : $boyong->boyong_scope));

        // Baris yang di-cut pengajuan ini ikut dihitung, karena akan dipulihkan saat disimpan.
        $kelayakan = $this->boyongService->cekKelayakanBoyong($boyong->idperson, $tanggalBoyong, $scope, $boyong->cut_off_rows ?? []);
        $kelayakan['pengajuan_aktif'] = null;

        $siswa = $kelayakan['siswa'];
        $alasans = AlasanBoyong::orderBy('nama_alasan')->get();

        $jenisMutasi = $this->pilihanJenisMutasi();

        return view('boyong.create', compact('boyong', 'siswa', 'kelayakan', 'alasans', 'tanggalBoyong', 'scope', 'jenisMutasi'));
    }

    public function update(Request $request, $id)
    {
        $boyong = Boyong::findOrFail($id);
        abort_unless($boyong->bisaDiubahOleh(Auth::user()), 403, 'Pengajuan ini tidak dapat diubah.');

        $request->validate($this->aturanPengajuan());

        try {
            $this->boyongService->ubahPengajuan($boyong, $request->all());

            return redirect()->route('boyong.index')->with('success', 'Pengajuan boyong berhasil diperbarui.');
        } catch (\Exception $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function batalkan($id)
    {
        $boyong = Boyong::findOrFail($id);
        abort_unless($boyong->bisaDiubahOleh(Auth::user()), 403, 'Pengajuan ini tidak dapat dibatalkan.');

        try {
            $this->boyongService->batalkan($boyong);

            return back()->with('success', 'Pengajuan dibatalkan. Tagihan yang di-cut sudah dipulihkan.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function konfirmasiKosMakan($id)
    {
        $boyong = Boyong::findOrFail($id);
        abort_unless($boyong->bisaDiubahOleh(Auth::user()), 403, 'Hanya pengurus asrama pembuat surat yang dapat mengonfirmasi.');

        try {
            $this->boyongService->konfirmasiKosMakan($boyong);

            return back()->with('success', 'Pembayaran kos makan dikonfirmasi.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Cetak SK3: terbit otomatis begitu tagihan wajib lunas dan kos makan sudah dibayar.
     */
    public function cetakSurat($id)
    {
        $boyong = Boyong::with(['siswa', 'pengurus', 'validator'])->findOrFail($id);

        if (Auth::user()->isAsrama() && $boyong->asrama_asal !== Auth::user()->lembaga) {
            abort(403, 'Anda tidak memiliki akses ke surat ini.');
        }

        if ($boyong->status === 'rejected') {
            return back()->with('error', 'Pengajuan ini dibatalkan, SK3 tidak dapat dicetak.');
        }

        // Cetak SK3 hanya bila seluruh sisa tagihan aktif telah lunas (sisa potongan kos makan/SPP).
        $sisaTagihanSaatIni = $this->boyongService->getTotalBelumLunasSaatIni($boyong);

        if ($sisaTagihanSaatIni > 0) {
            return back()->with('error', 'SK3 belum bisa dicetak karena masih ada sisa tagihan Rp '.number_format($sisaTagihanSaatIni, 0, ',', '.').'. Lunasi sisa potongan (kos makan/SPP) terlebih dahulu.');
        }

        if ($boyong->kosMakanBelumDibayar()) {
            return back()->with('error', 'SK3 belum bisa dicetak karena pembayaran kos makan belum dikonfirmasi pengurus asrama.');
        }

        try {
            $boyong = $this->boyongService->terbitkan($boyong);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $kopSurat = AppSetting::kopSurat();

        return view('boyong.cetak', compact('boyong', 'kopSurat'));
    }

    public function cetakKeteranganPengajuan($id)
    {
        $boyong = Boyong::with(['siswa', 'pengurus', 'validator'])->findOrFail($id);

        if (Auth::user()->isAsrama() && $boyong->asrama_asal !== Auth::user()->lembaga) {
            abort(403, 'Anda tidak memiliki akses ke surat ini.');
        }

        if ($boyong->status === 'rejected') {
            return back()->with('error', 'Pengajuan ini sudah dibatalkan.');
        }

        $sisaTagihanSaatIni = $this->boyongService->getTotalBelumLunasSaatIni($boyong);

        if ($sisaTagihanSaatIni <= 0 && ! $boyong->pembayaran_belum_lunas) {
            return back()->with('error', 'Surat keterangan pengajuan hanya diperlukan untuk pengajuan yang masih memiliki catatan tagihan.');
        }

        $kopSurat = AppSetting::kopSurat();
        $snapshotTagihan = collect($boyong->snapshot_tagihan['detail_belum_lunas'] ?? []);

        return view('boyong.keterangan-pengajuan', compact('boyong', 'kopSurat', 'snapshotTagihan', 'sisaTagihanSaatIni'));
    }

    public function verifikasi(string $token)
    {
        $boyong = Boyong::with(['siswa', 'pengurus', 'validator'])
            ->where('public_token', $token)
            ->where('status', 'approved')
            ->firstOrFail();

        return view('boyong.verifikasi', compact('boyong'));
    }

    public function apiTagihanTerakhir($idperson)
    {
        $token = config('services.boyong_payment_api.token');

        if ($token && ! hash_equals($token, (string) request()->bearerToken())) {
            return response()->json([
                'success' => false,
                'message' => 'Token API tidak valid.',
            ], 401);
        }

        $boyong = Boyong::with('siswa')
            ->where('idperson', $idperson)
            ->whereIn('status', ['pending', 'approved'])
            ->latest()
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => $this->boyongService->buatPayloadTagihanTerakhir($boyong),
        ]);
    }

    /**
     * Pilihan jenis mutasi per lembaga untuk form pengajuan.
     */
    protected function pilihanJenisMutasi(): array
    {
        return collect(['asrama', 'madin', 'formal'])
            ->mapWithKeys(fn (string $lembaga) => [$lembaga => MutasiSantriService::pilihanJenis($lembaga)])
            ->all();
    }

    /**
     * Aturan validasi isian pengajuan, dipakai saat membuat dan mengubah.
     */
    protected function aturanPengajuan(): array
    {
        return [
            'tanggal_boyong' => 'required|date',
            'alasan_kategori' => 'required|string|max:255',
            'alasan_lainnya' => 'required_if:alasan_kategori,Lainnya|nullable|string|max:255',
            'alasan_detail' => 'required|string|min:5',
            'kos_makan_bulan_berjalan' => 'nullable|integer|min:0',
            'boyong_scope' => 'nullable|array',
            'boyong_scope.asrama' => 'sometimes|boolean',
            'boyong_scope.madin' => 'sometimes|boolean',
            'boyong_scope.formal' => 'sometimes|boolean',
            'jenis_mutasi' => 'nullable|array',
            'jenis_mutasi.asrama' => ['required', Rule::in(array_keys(MutasiSantriService::pilihanJenis('asrama')))],
            'jenis_mutasi.madin' => ['required_if_accepted:boyong_scope.madin', 'nullable', Rule::in(array_keys(MutasiSantriService::pilihanJenis('madin')))],
            'jenis_mutasi.formal' => ['required_if_accepted:boyong_scope.formal', 'nullable', Rule::in(array_keys(MutasiSantriService::pilihanJenis('formal')))],
        ];
    }
}
