<?php

namespace App\Services;

use App\Models\Boyong;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Mutasi keluar santri di database SIS (daruttaqwa_sisda), dijalankan saat SK3 terbit.
 */
class MutasiSantriService
{
    /** Jenis mutasi 'Boyong', pilihan awal untuk asrama. */
    const JENIS_BOYONG = 'JM0013';

    /**
     * Jenis mutasi keluar yang aktif untuk satu lembaga, dari daruttaqwa_referensi.tbl_jenismutasi.
     * Jenis yang terikat unit pondok hanya ditawarkan untuk asrama.
     *
     * @param  string  $lembaga  'asrama', 'madin', atau 'formal'
     * @return array<string, string> kode => nama
     */
    public static function pilihanJenis(string $lembaga): array
    {
        $unit = $lembaga === 'asrama' ? PembayaranService::UNIT_ASRAMA : [];

        return DB::table('daruttaqwa_referensi.tbl_jenismutasi')
            ->where('keluar', '1')
            ->where('aktif', '1')
            // Kolom bertipe SET, jadi dibandingkan sebagai string. kelas = '1' adalah pindah kelas, bukan keluar.
            ->where('kelas', '0')
            ->where(fn ($query) => $query->whereNull('idunit')->orWhereIn('idunit', $unit))
            ->orderBy('idjenismutasi')
            ->pluck('title', 'idjenismutasi')
            ->all();
    }

    /**
     * Nonaktifkan baris kelas santri pada periode aktif sesuai cakupan boyong, dan catat mutasinya.
     * Baris yang sudah nonaktif dilewati. Harus dipanggil di dalam transaksi.
     *
     * @return array<int, array{idmutasi: string, idsiswa: string, idunit: string}>
     */
    public function keluarkan(Boyong $boyong): array
    {
        $scope = $boyong->boyong_scope ?: [];
        $jenisPerUnit = array_fill_keys(
            PembayaranService::UNIT_ASRAMA,
            $boyong->jenis_mutasi['asrama'] ?? self::JENIS_BOYONG
        );

        foreach (['madin' => PembayaranService::UNIT_MADIN, 'formal' => PembayaranService::UNIT_FORMAL] as $lembaga => $units) {
            if (! empty($scope[$lembaga])) {
                $jenisPerUnit += array_fill_keys($units, $boyong->jenis_mutasi[$lembaga] ?? null);
            }
        }

        $sis = config('database.sis_schema');
        $units = array_map('strval', array_keys($jenisPerUnit));
        $placeholders = implode(',', array_fill(0, count($units), '?'));

        $baris = DB::select("
            SELECT s.idsiswa, k.idkelas, k.idunit, k.idtingkat
            FROM {$sis}.tbl_siswa s
            JOIN {$sis}.tbl_kelas k ON k.idkelas = s.idkelas
            JOIN daruttaqwa_referensi.tbl_periode p ON p.idperiode = k.idperiode AND p.aktif = 1
            WHERE s.idperson = ?
              AND s.status = '1'
              AND k.idunit IN ({$placeholders})
            FOR UPDATE
        ", [$boyong->idperson, ...$units]);

        $hasil = [];

        foreach ($baris as $kelas) {
            $jenis = $jenisPerUnit[$kelas->idunit]
                ?? throw new RuntimeException('Jenis mutasi madin/formal belum dipilih. Lengkapi lewat Ubah Pengajuan.');

            $idmutasi = 'M'.time().Str::upper(Str::random(4));

            DB::table("{$sis}.tbl_siswa_mutasi")->insert([
                'idmutasi' => $idmutasi,
                'idunit' => $kelas->idunit,
                'idtingkat' => $kelas->idtingkat,
                'idjenismutasi' => $jenis,
                'idsiswa' => $kelas->idsiswa,
                'idperson' => $boyong->idperson,
                'mutasimasuk' => 0,
                'idkelas_lama' => $kelas->idkelas,
                'idkelas_baru' => '',
                'tgl_mutasi' => $boyong->tanggal_boyong?->toDateString() ?? now()->toDateString(),
                'keterangan' => Str::limit((string) $boyong->alasan, 490),
                'user1' => 'sk3:'.Auth::id(),
                'status' => '1',
            ]);

            DB::table("{$sis}.tbl_siswa")
                ->where('idsiswa', $kelas->idsiswa)
                ->update(['status' => '0', 'idmutasi' => $idmutasi]);

            $hasil[] = ['idmutasi' => $idmutasi, 'idsiswa' => $kelas->idsiswa, 'idunit' => $kelas->idunit];
        }

        return $hasil;
    }
}
