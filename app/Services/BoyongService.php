<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Boyong;
use App\Models\Siswa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class BoyongService
{
    public function __construct(
        protected PembayaranService $pembayaranService,
        protected MutasiSantriService $mutasiSantriService
    ) {}

    /**
     * Tagihan yang dihitung mengikuti cakupan dan tanggal boyong (default hari ini).
     */
    public function cekKelayakanBoyong(string $idperson, ?string $tanggalBoyong = null, array $scope = [], array $ipssiswaTerCut = []): array
    {
        $siswa = Siswa::findOrFail($idperson);
        $batas = $this->batasTagihan($tanggalBoyong ?? now()->toDateString(), $scope);
        $sisaTagihan = $this->pembayaranService->getTotalBelumLunas($idperson, batas: $batas, ipssiswaTerCut: $ipssiswaTerCut);
        $detailBelumLunas = $this->pembayaranService->getDetailBelumLunas($idperson, batas: $batas, ipssiswaTerCut: $ipssiswaTerCut);
        $pengajuanAktif = Boyong::where('idperson', $idperson)
            ->whereIn('status', ['pending', 'approved'])
            ->latest()
            ->first();

        return [
            'boleh_boyong' => ! $pengajuanAktif,
            'sisa_tagihan' => $sisaTagihan,
            'formatted_tagihan' => 'Rp '.number_format($sisaTagihan, 0, ',', '.'),
            'detail_belum_lunas' => $detailBelumLunas,
            'pengajuan_aktif' => $pengajuanAktif,
            'siswa' => $siswa,
        ];
    }

    public function ajukanBoyong(string $idperson, array $data): Boyong
    {
        $user = Auth::user();
        $siswa = Siswa::findOrFail($idperson);

        if ($user->isAsrama() && $siswa->asrama !== $user->lembaga) {
            throw new RuntimeException('Anda hanya dapat mengajukan santri dari asrama Anda.');
        }

        $kelayakan = $this->cekKelayakanBoyong($idperson, $data['tanggal_boyong'], $data['boyong_scope'] ?? []);

        if ($kelayakan['pengajuan_aktif']) {
            throw new RuntimeException('Santri ini sudah memiliki pengajuan boyong yang masih aktif.');
        }

        return DB::transaction(function () use ($user, $siswa, $idperson, $data, $kelayakan) {
            $boyong = Boyong::create([
                'idperson' => $idperson,
                'user_id' => $user->id,
                'asrama_asal' => $siswa->asrama,
                'status' => 'pending',
                'cut_off_status' => 'belum',
                ...$this->dataPengajuan($idperson, $data, $kelayakan),
            ]);

            // Jalankan cut-off pembayaran segera saat pengajuan SK3 disimpan.
            $this->cutOff($boyong);

            return $boyong;
        });
    }

    /**
     * Ubah pengajuan yang masih pending. Cut-off lama dipulihkan dulu, lalu tagihan
     * dihitung ulang dan cut-off dijalankan kembali sesuai isian baru.
     */
    public function ubahPengajuan(Boyong $boyong, array $data): Boyong
    {
        return DB::transaction(function () use ($boyong, $data) {
            // Dikunci agar tidak berubah selagi SK3 diterbitkan.
            $boyong = Boyong::lockForUpdate()->findOrFail($boyong->id);

            if (! $boyong->bisaDiubahOleh(Auth::user())) {
                throw new RuntimeException('Pengajuan ini tidak dapat diubah.');
            }

            if ($boyong->cut_off_status === 'sudah') {
                $this->pembayaranService->batalkanCutOff($boyong->cut_off_rows ?? []);
            }

            $kelayakan = $this->cekKelayakanBoyong($boyong->idperson, $data['tanggal_boyong'], $data['boyong_scope'] ?? []);

            // Nominal kos makan berubah berarti konfirmasi lama tidak berlaku lagi.
            if ((int) ($data['kos_makan_bulan_berjalan'] ?? 0) !== (int) $boyong->kos_makan_bulan_berjalan) {
                $boyong->fill(['kos_makan_dibayar_at' => null, 'kos_makan_dikonfirmasi_oleh' => null]);
            }

            $boyong->update([
                ...$this->dataPengajuan($boyong->idperson, $data, $kelayakan),
                'cut_off_status' => 'belum',
                'cut_off_at' => null,
                'cut_off_by' => null,
                'cut_off_rows' => null,
            ]);

            $this->cutOff($boyong);

            return $boyong;
        });
    }

    /**
     * Kolom pengajuan yang berasal dari isian form beserta hitungan tagihannya.
     */
    protected function dataPengajuan(string $idperson, array $data, array $kelayakan): array
    {
        $tanggalBoyong = Carbon::parse($data['tanggal_boyong']);
        $sisaTagihan = (int) $kelayakan['sisa_tagihan'];
        $batasTanggal = AppSetting::cutOffTanggalMax();
        $kosMakan = (int) ($data['kos_makan_bulan_berjalan'] ?? 0);
        $alasanKategori = $data['alasan_kategori'] === 'Lainnya'
            ? trim($data['alasan_lainnya'] ?? 'Lainnya')
            : $data['alasan_kategori'];
        $alasanDetail = trim($data['alasan_detail']);

        return [
            'tanggal_boyong' => $tanggalBoyong,
            'alasan' => $alasanKategori.' - '.$alasanDetail,
            'alasan_kategori' => $alasanKategori,
            'alasan_detail' => $alasanDetail,
            'pembayaran_belum_lunas' => $sisaTagihan > 0,
            'total_tagihan_saat_pengajuan' => $sisaTagihan,
            'kos_makan_bulan_berjalan' => $kosMakan,
            'spp_bulan_berjalan_full' => $tanggalBoyong->day > $batasTanggal,
            'status_cut_pembayaran' => $sisaTagihan > 0 ? 'menunggu_cut' : 'tidak_perlu',
            'snapshot_tagihan' => $this->buatSnapshotTagihan($idperson, $kelayakan, $tanggalBoyong, $kosMakan, $batasTanggal),
            'boyong_scope' => $this->normalisasiScope($data['boyong_scope'] ?? []),
            'jenis_mutasi' => array_filter(
                $data['jenis_mutasi'] ?? [],
                fn (string $lembaga) => $this->normalisasiScope($data['boyong_scope'] ?? [])[$lembaga] ?? false,
                ARRAY_FILTER_USE_KEY
            ),
            'data_santri' => $kelayakan['siswa']->attributesToArray(),
        ];
    }

    /**
     * Terbitkan SK3 untuk pengajuan yang tagihan sistemnya sudah lunas (pemanggil wajib memeriksa).
     * Status 'approved' berarti SK3 sudah terbit; idempoten untuk cetak ulang.
     * Terbit pertama sekaligus mengeluarkan santri di SIS (tidak bisa dibatalkan dari aplikasi ini).
     */
    public function terbitkan(Boyong $boyong): Boyong
    {
        return DB::transaction(function () use ($boyong) {
            $boyong = Boyong::lockForUpdate()->findOrFail($boyong->id);

            if ($boyong->status === 'rejected') {
                throw new RuntimeException('Pengajuan yang dibatalkan tidak dapat diterbitkan SK3-nya.');
            }

            if ($boyong->kosMakanBelumDibayar()) {
                throw new RuntimeException('Pembayaran kos makan belum dikonfirmasi.');
            }

            // Cetak ulang tidak memutasi lagi.
            $terbitPertama = $boyong->status === 'pending';
            $santri = $terbitPertama ? Siswa::find($boyong->idperson) : null;

            $boyong->update([
                ...($santri ? ['data_santri' => $santri->attributesToArray()] : []),
                ...($terbitPertama ? ['mutasi_rows' => $this->mutasiSantriService->keluarkan($boyong)] : []),
                'status' => 'approved',
                'tgl_disetujui' => $boyong->tgl_disetujui ?? now(),
                'nomor_surat' => $boyong->nomor_surat ?: $this->generateNomorSurat($boyong),
                'public_token' => $boyong->public_token ?: $this->generatePublicToken(),
            ]);

            return $boyong;
        });
    }

    /**
     * Jalankan cut-off pembayaran untuk boyong (set ips_siswa.status = 0 pada unit tercentang).
     * Idempoten: hanya dieksekusi sekali (cut_off_status 'belum' -> 'sudah').
     *
     * @return array list ipssiswa baris yang di-cut (kosong bila sudah dilakukan)
     */
    public function cutOff(Boyong $boyong): array
    {
        if ($boyong->cut_off_status === 'sudah') {
            return [];
        }

        $scope = $boyong->boyong_scope ?: ['asrama' => true];
        $tanggalBoyong = optional($boyong->tanggal_boyong)->toDateString() ?? now()->toDateString();

        $cutRows = $this->pembayaranService->cutOffPembayaran(
            $boyong->idperson,
            $scope,
            $tanggalBoyong,
            AppSetting::cutOffTanggalMax()
        );

        $boyong->update([
            'cut_off_status' => 'sudah',
            'cut_off_at' => now(),
            'cut_off_by' => Auth::id(),
            'cut_off_rows' => $cutRows,
        ]);

        return $cutRows;
    }

    /**
     * Sisa tagihan wajib lunas boyong yang belum dibayar saat ini.
     */
    public function getTotalBelumLunasSaatIni(Boyong $boyong): int
    {
        $tanggalBoyong = optional($boyong->tanggal_boyong)->toDateString() ?? now()->toDateString();

        return $this->pembayaranService->getTotalBelumLunas(
            $boyong->idperson,
            batas: $this->batasTagihan($tanggalBoyong, $boyong->boyong_scope ?: [])
        );
    }

    /**
     * Rincian tagihan wajib lunas boyong yang belum dibayar saat ini.
     */
    public function getDetailBelumLunasSaatIni(Boyong $boyong): array
    {
        $tanggalBoyong = optional($boyong->tanggal_boyong)->toDateString() ?? now()->toDateString();

        return $this->pembayaranService->getDetailBelumLunas(
            $boyong->idperson,
            batas: $this->batasTagihan($tanggalBoyong, $boyong->boyong_scope ?: [])
        );
    }

    /**
     * Khusus data uji: lunasi tagihan wajib lunas boyong.
     */
    public function lunasiTagihan(Boyong $boyong): int
    {
        $tanggalBoyong = optional($boyong->tanggal_boyong)->toDateString() ?? now()->toDateString();

        $jumlah = $this->pembayaranService->lunasiTagihan(
            $boyong->idperson,
            $this->batasTagihan($tanggalBoyong, $boyong->boyong_scope ?: [])
        );

        $this->pembayaranService->refreshStatusLunasSiswa($boyong->idperson);

        return $jumlah;
    }

    protected function batasTagihan(string $tanggalBoyong, array $scope): array
    {
        return $this->pembayaranService->batasTagihanBoyong(
            $tanggalBoyong,
            AppSetting::cutOffTanggalMax(),
            $this->normalisasiScope($scope)
        );
    }

    public function buatPayloadTagihanTerakhir(Boyong $boyong): array
    {
        $snapshot = $boyong->snapshot_tagihan ?: [];
        $detailTagihan = collect($snapshot['detail_belum_lunas'] ?? []);

        return [
            'boyong_id' => $boyong->id,
            'idperson' => $boyong->idperson,
            'nama' => $boyong->santri->nama ?? null,
            'asrama_asal' => $boyong->asrama_asal,
            'tanggal_boyong' => optional($boyong->tanggal_boyong)->toDateString(),
            'status_boyong' => $boyong->status,
            'status_cut_pembayaran' => $boyong->status_cut_pembayaran,
            'pembayaran_belum_lunas' => $boyong->pembayaran_belum_lunas,
            'total_tagihan_saat_pengajuan' => (int) $boyong->total_tagihan_saat_pengajuan,
            'kos_makan_bulan_berjalan' => (int) $boyong->kos_makan_bulan_berjalan,
            'spp_bulan_berjalan_full' => (bool) $boyong->spp_bulan_berjalan_full,
            'boyong_scope' => $boyong->boyong_scope ?: [],
            'cut_off_status' => $boyong->cut_off_status,
            'aturan_cut' => [
                'spp' => $boyong->spp_bulan_berjalan_full
                    ? 'Tagihan SPP bulan berjalan tetap full karena tanggal boyong lebih dari tanggal '.AppSetting::cutOffTanggalMax().'.'
                    : 'Tagihan SPP bulan berjalan dapat dicut karena tanggal boyong sampai tanggal '.AppSetting::cutOffTanggalMax().'.',
                'kos_makan' => 'Gunakan nominal kos makan bulan berjalan yang diinput pengurus.',
            ],
            'periode_terakhir' => $detailTagihan->max('idperiode'),
            'detail_belum_lunas' => $detailTagihan->values()->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Batalkan pengajuan yang SK3-nya belum terbit dan pulihkan cut-off pembayarannya.
     * Disimpan sebagai 'rejected' agar riwayatnya tetap ada dan santri bisa diajukan lagi.
     */
    public function batalkan(Boyong $boyong): Boyong
    {
        return DB::transaction(function () use ($boyong) {
            $boyong = Boyong::lockForUpdate()->findOrFail($boyong->id);

            if (! $boyong->bisaDiubahOleh(Auth::user())) {
                throw new RuntimeException('Pengajuan ini tidak dapat dibatalkan.');
            }

            if ($boyong->cut_off_status === 'sudah') {
                $this->pembayaranService->batalkanCutOff($boyong->cut_off_rows ?? []);
            }

            $boyong->update([
                'status' => 'rejected',
                'cut_off_status' => 'belum',
                'cut_off_at' => null,
                'cut_off_by' => null,
                'cut_off_rows' => null,
            ]);

            return $boyong;
        });
    }

    /**
     * Catat bahwa kos makan yang diinput manual sudah dibayar.
     */
    public function konfirmasiKosMakan(Boyong $boyong): Boyong
    {
        return DB::transaction(function () use ($boyong) {
            $boyong = Boyong::lockForUpdate()->findOrFail($boyong->id);

            if (! $boyong->bisaDiubahOleh(Auth::user()) || ! $boyong->kosMakanBelumDibayar()) {
                throw new RuntimeException('Tidak ada kos makan yang perlu dikonfirmasi.');
            }

            $boyong->update([
                'kos_makan_dibayar_at' => now(),
                'kos_makan_dikonfirmasi_oleh' => Auth::id(),
            ]);

            return $boyong;
        });
    }

    public function generateNomorSurat(Boyong $boyong): string
    {
        return sprintf(
            '%03d/SK3/%s/%s',
            $boyong->id,
            Str::upper(Str::of($boyong->asrama_asal ?: 'PUSAT')->replace(' ', '-')->limit(12, '')),
            now()->format('Y')
        );
    }

    public function generatePublicToken(): string
    {
        do {
            $token = Str::random(48);
        } while (Boyong::where('public_token', $token)->exists());

        return $token;
    }

    protected function buatSnapshotTagihan(string $idperson, array $kelayakan, Carbon $tanggalBoyong, int $kosMakan, int $batasTanggal): array
    {
        return [
            'idperson' => $idperson,
            'tanggal_pengajuan' => now()->toDateTimeString(),
            'tanggal_boyong' => $tanggalBoyong->toDateString(),
            'total_belum_lunas' => (int) $kelayakan['sisa_tagihan'],
            'kos_makan_bulan_berjalan' => $kosMakan,
            'spp_bulan_berjalan_full' => $tanggalBoyong->day > $batasTanggal,
            'detail_belum_lunas' => collect($kelayakan['detail_belum_lunas'])
                ->map(fn ($item) => (array) $item)
                ->values()
                ->all(),
        ];
    }

    /**
     * Normalisasi & jamin scope boyong: asrama selalu aktif; madin/formal boolean opsional.
     *
     * @param  array  $scope  data mentah dari request ('asrama'/'madin'/'formal')
     * @return array<string, bool>
     */
    protected function normalisasiScope(array $scope): array
    {
        return [
            'asrama' => true,
            'madin' => (bool) ($scope['madin'] ?? false),
            'formal' => (bool) ($scope['formal'] ?? false),
        ];
    }
}
