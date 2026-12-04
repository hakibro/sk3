<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PembayaranService
{
    /** Periode awal (floor) untuk penghitungan tunggakan historis. */
    const PERIODE_MIN = '20212022';

    /** Mapping kategori boyong ke idunit di daruttaqwa_referensi.tbl_departemen. */
    const UNIT_ASRAMA = ['07'];                       // PPN

    const UNIT_MADIN = ['01'];                        // MADIN

    const UNIT_FORMAL = ['02', '03', '04', '05', '06', '08']; // SMK/SMA/SMP/MTS/MI/MA

    const UNIT_KANTIN = ['KANTIN'];                   // Kantin (selalu di-cut)

    /**
     * Resolve periode aktif dari sumber kebenaran daruttaqwa_referensi.tbl_periode (aktif = 1).
     * Fallback ke periode dengan idperiode tertinggi bila tidak ada yang bertanda aktif.
     */
    public function periodeAktif(): array
    {
        $periode = DB::selectOne(
            'SELECT idperiode, tglmulai, tglakhir, keterangan
             FROM daruttaqwa_referensi.tbl_periode
             WHERE aktif = 1
             ORDER BY idperiode DESC
             LIMIT 1'
        );

        if (! $periode) {
            $periode = DB::selectOne(
                'SELECT idperiode, tglmulai, tglakhir, keterangan
                 FROM daruttaqwa_referensi.tbl_periode
                 ORDER BY idperiode DESC
                 LIMIT 1'
            );
        }

        if (! $periode) {
            return [
                'idperiode' => self::PERIODE_MIN,
                'tglmulai' => null,
                'tglakhir' => null,
                'keterangan' => null,
            ];
        }

        return [
            'idperiode' => $periode->idperiode,
            'tglmulai' => $periode->tglmulai,
            'tglakhir' => $periode->tglakhir,
            'keterangan' => $periode->keterangan,
        ];
    }

    /**
     * Daftar periode untuk penghitungan tunggakan: semua periode dari floor
     * (20212022) sampai & termasuk periode aktif dari tbl_periode.
     */
    public function periodesAktif(): array
    {
        $aktif = $this->periodeAktif()['idperiode'];

        return array_map(
            fn ($row) => $row->idperiode,
            DB::select(
                'SELECT idperiode
                 FROM daruttaqwa_referensi.tbl_periode
                 WHERE idperiode >= ? AND idperiode <= ?
                 ORDER BY idperiode ASC',
                [self::PERIODE_MIN, $aktif]
            )
        );
    }

    /**
     * Unit dan batas bulan tagihan boyong. Tagihan dengan tgl_jurnal sebelum batas
     * wajib dilunasi; mulai batas ke atas dinonaktifkan.
     *
     * Unit lembaga yang dicentang: bila tanggal boyong > batas tanggal, bulan pengajuan
     * ikut dilunasi; selain itu hanya sampai bulan sebelumnya.
     * Kantin selalu di-cut mulai bulan pengajuan (kos makan bulan berjalan diinput manual).
     *
     * @param  array<string, bool>  $scope  e.g. ['asrama'=>true,'madin'=>false,'formal'=>false]
     * @return array{units: array<int, string>, lembaga: string, kantin: string}
     */
    public function batasTagihanBoyong(string $tanggalBoyong, int $batasTanggal, array $scope): array
    {
        $tanggal = Carbon::parse($tanggalBoyong);
        $bulanPengajuan = $tanggal->copy()->startOfMonth();

        return [
            'units' => array_merge(
                ! empty($scope['asrama']) ? self::UNIT_ASRAMA : [],
                ! empty($scope['madin']) ? self::UNIT_MADIN : [],
                ! empty($scope['formal']) ? self::UNIT_FORMAL : [],
                self::UNIT_KANTIN,
            ),
            'lembaga' => ($tanggal->day > $batasTanggal ? $bulanPengajuan->copy()->addMonth() : $bulanPengajuan)->toDateString(),
            'kantin' => $bulanPengajuan->toDateString(),
        ];
    }

    /**
     * Kondisi SQL tagihan wajib lunas. Tanpa batas boyong: semua unit yang sudah jatuh tempo.
     *
     * @return array{0: string, 1: string, 2: array<int, string>} [filter unit, filter tanggal, bindings]
     */
    protected function filterTagihan(?array $batas): array
    {
        if (! $batas) {
            return ['1 = 1', 'iis.tgl_jurnal < NOW()', []];
        }

        $placeholders = implode(',', array_fill(0, count($batas['units']), '?'));

        return [
            "iis.idunit IN ({$placeholders})",
            "iis.tgl_jurnal < CASE WHEN iis.idunit = 'KANTIN' THEN ? ELSE ? END",
            [...$batas['units'], $batas['kantin'], $batas['lembaga']],
        ];
    }

    /**
     * Kondisi SQL baris tagihan aktif, ditambah baris ter-cut tertentu bila diminta.
     *
     * @return array{0: string, 1: array<int, mixed>} [filter status, bindings]
     */
    protected function filterStatus(array $ipssiswaTerCut): array
    {
        $ids = array_values(array_filter($ipssiswaTerCut));

        if (! $ids) {
            return ["iis.status = '1'", []];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return ["(iis.status = '1' OR iis.ipssiswa IN ({$placeholders}))", $ids];
    }

    public function refreshStatusLunasSiswa(string $idperson): void
    {
        $periodes = $this->periodesAktif();
        $placeholders = implode(',', array_fill(0, count($periodes), '?'));

        $summary = DB::selectOne("
            SELECT
                ? AS idperson,
                COALESCE(SUM(
                    CASE
                        WHEN (iis.jml_kredit - iis.jml_debet) > 0
                            THEN iis.jml_kredit - iis.jml_debet
                        ELSE 0
                    END
                ), 0) AS total_tunggakan
            FROM daruttaqwa_trans.ips_siswa iis
            WHERE iis.idperson = ?
              AND iis.idperiode IN ({$placeholders})
              AND iis.status = '1'
              AND iis.tgl_jurnal < NOW()
        ", array_merge([$idperson, $idperson], $periodes));

        $totalTunggakan = (float) ($summary->total_tunggakan ?? 0);

        DB::table('siswa_status_pembayaran')->updateOrInsert(
            ['idperson' => $idperson],
            [
                'total_tunggakan' => $totalTunggakan,
                'is_lunas' => $totalTunggakan > 0 ? 0 : 1,
                'refreshed_at' => now(),
            ]
        );
    }

    public function refreshStatusLunasSemuaSiswa(): int
    {
        $periodes = $this->periodesAktif();
        // Nilai periode berasal dari DB (aman untuk interpolasi dalam SQL literal).
        $quoted = collect($periodes)->map(fn ($p) => DB::getPdo()->quote($p))->implode(', ');

        DB::statement('DROP TEMPORARY TABLE IF EXISTS tmp_siswa_status_pembayaran');

        DB::statement("
            CREATE TEMPORARY TABLE tmp_siswa_status_pembayaran AS
            SELECT
                summary.idperson,
                summary.total_tunggakan,
                CASE WHEN summary.total_tunggakan > 0 THEN 0 ELSE 1 END AS is_lunas,
                NOW() AS refreshed_at
            FROM (
                SELECT
                    iis.idperson,
                    COALESCE(SUM(
                        CASE
                            WHEN (iis.jml_kredit - iis.jml_debet) > 0
                                THEN iis.jml_kredit - iis.jml_debet
                            ELSE 0
                        END
                    ), 0) AS total_tunggakan
                FROM daruttaqwa_trans.ips_siswa iis
                WHERE iis.idperiode IN ({$quoted})
                  AND iis.status = '1'
                  AND iis.tgl_jurnal < NOW()
                GROUP BY iis.idperson
            ) summary
        ");

        DB::transaction(function () {
            DB::table('siswa_status_pembayaran')->delete();
            DB::statement('
                INSERT INTO siswa_status_pembayaran (idperson, total_tunggakan, is_lunas, refreshed_at)
                SELECT idperson, total_tunggakan, is_lunas, refreshed_at
                FROM tmp_siswa_status_pembayaran
            ');
        });

        return DB::table('siswa_status_pembayaran')->count();
    }

    /**
     * Seluruh tagihan siswa (lunas maupun belum) lintas periode.
     */
    public function getDetailPembayaran(string $idperson, ?array $periodes = null): array
    {
        $periodes = $periodes ?? $this->periodesAktif();
        $placeholders = implode(',', array_fill(0, count($periodes), '?'));

        return DB::select("
            SELECT
                iis.idperson, iis.idperiode,
                tim.judul,
                td.title AS nama_unit,
                iis.jml_kredit, iis.jml_debet,
                (iis.jml_kredit - iis.jml_debet) AS selisih,
                CASE
                    WHEN (iis.jml_kredit - iis.jml_debet) > 0 THEN 0
                    ELSE 1
                END AS lunas,
                iis.tgl_jurnal, iis.tgl_update
            FROM daruttaqwa_trans.ips_siswa iis
            JOIN daruttaqwa_trans.tbl_ips_unit tiu ON tiu.ipsunit = iis.ipsunit
            JOIN daruttaqwa_trans.tbl_ips_main tim ON tim.ipsmain = tiu.ipsmain
            JOIN daruttaqwa_referensi.tbl_departemen td ON td.idunit = iis.idunit
            WHERE iis.idperson = ?
              AND iis.idperiode IN ({$placeholders})
              AND iis.status = '1'
              AND iis.tgl_jurnal < NOW()
            ORDER BY lunas DESC, idperiode DESC, tgl_jurnal, judul ASC
        ", array_merge([$idperson], $periodes));
    }

    /**
     * Hanya item yang masih punya sisa tagihan.
     *
     * @param  array  $ipssiswaTerCut  baris ter-cut yang tetap dihitung (pratinjau edit pengajuan)
     */
    public function getDetailBelumLunas(string $idperson, ?array $periodes = null, ?array $batas = null, array $ipssiswaTerCut = []): array
    {
        $periodes = $periodes ?? $this->periodesAktif();
        $placeholders = implode(',', array_fill(0, count($periodes), '?'));
        [$unit, $jatuhTempo, $filter] = $this->filterTagihan($batas);

        [$status, $terCut] = $this->filterStatus($ipssiswaTerCut);

        return DB::select("
            SELECT
                iis.idperson, iis.idperiode,
                tim.judul,
                td.title AS nama_unit,
                iis.jml_kredit, iis.jml_debet,
                (iis.jml_kredit - iis.jml_debet) AS selisih,
                CASE
                    WHEN (iis.jml_kredit - iis.jml_debet) > 0 THEN 0
                    ELSE 1
                END AS lunas,
                iis.tgl_jurnal, iis.tgl_update
            FROM daruttaqwa_trans.ips_siswa iis
            JOIN daruttaqwa_trans.tbl_ips_unit tiu ON tiu.ipsunit = iis.ipsunit
            JOIN daruttaqwa_trans.tbl_ips_main tim ON tim.ipsmain = tiu.ipsmain
            JOIN daruttaqwa_referensi.tbl_departemen td ON td.idunit = iis.idunit
            WHERE iis.idperson = ?
              AND iis.idperiode IN ({$placeholders})
              AND {$status}
              AND {$unit}
              AND {$jatuhTempo}
              AND (iis.jml_kredit - iis.jml_debet) > 0
            ORDER BY lunas DESC, idperiode DESC, tgl_jurnal, judul ASC
        ", array_merge([$idperson], $periodes, $terCut, $filter));
    }

    /**
     * Ringkasan total kredit/debet per periode.
     */
    public function getSummaryPerPeriode(string $idperson, ?array $periodes = null): array
    {
        $periodes = $periodes ?? $this->periodesAktif();
        $placeholders = implode(',', array_fill(0, count($periodes), '?'));

        return DB::select("
            SELECT
                person.idperson,
                person.nama,
                (SELECT GROUP_CONCAT(l.title, ' - ', k.keterangan SEPARATOR ' | ')
                 FROM daruttaqwa_sisda.tbl_siswa s
                 JOIN daruttaqwa_sisda.tbl_kelas k ON s.idkelas = k.idkelas
                 JOIN daruttaqwa_referensi.tbl_departemen l ON k.idunit = l.idunit
                 WHERE s.idperson = person.idperson
                   AND k.idperiode = iis.idperiode
                   AND s.status = 1) AS kelas_history,
                iis.idperiode,
                SUM(iis.jml_kredit)                          AS total_kredit,
                SUM(iis.jml_debet)                           AS total_debet,
                (SUM(iis.jml_kredit) - SUM(iis.jml_debet))  AS sisa_tagihan,
                CASE
                    WHEN SUM(iis.jml_debet) >= SUM(iis.jml_kredit) THEN 1
                    ELSE 0
                END AS lunas
            FROM daruttaqwa_trans.ips_siswa iis
            JOIN daruttaqwa_person.tbl_person person ON person.idperson = iis.idperson
            WHERE iis.idperson = ?
              AND iis.idperiode IN ({$placeholders})
              AND iis.status = '1'
              AND iis.tgl_jurnal < NOW()
            GROUP BY person.idperson, person.nama, iis.idperiode
            ORDER BY iis.idperiode ASC
        ", array_merge([$idperson], $periodes));
    }

    /**
     * Total rupiah kurang bayar siswa saat ini.
     */
    public function getTotalBelumLunas(string $idperson, ?array $periodes = null, ?array $batas = null, array $ipssiswaTerCut = []): int
    {
        $periodes = $periodes ?? $this->periodesAktif();
        $placeholders = implode(',', array_fill(0, count($periodes), '?'));
        [$unit, $jatuhTempo, $filter] = $this->filterTagihan($batas);

        [$status, $terCut] = $this->filterStatus($ipssiswaTerCut);

        $summary = DB::selectOne("
            SELECT
                COALESCE(SUM(
                    CASE
                        WHEN (iis.jml_kredit - iis.jml_debet) > 0
                            THEN iis.jml_kredit - iis.jml_debet
                        ELSE 0
                    END
                ), 0) AS total_tunggakan
            FROM daruttaqwa_trans.ips_siswa iis
            WHERE iis.idperson = ?
              AND iis.idperiode IN ({$placeholders})
              AND {$status}
              AND {$unit}
              AND {$jatuhTempo}
        ", array_merge([$idperson], $periodes, $terCut, $filter));

        return (int) ($summary->total_tunggakan ?? 0);
    }

    /**
     * Khusus data uji: isi lunas (debet = kredit) tagihan wajib lunas boyong,
     * tanpa membuat transaksi di tbl_ips_trans.
     *
     * @return int jumlah baris yang dilunasi
     */
    public function lunasiTagihan(string $idperson, array $batas): int
    {
        $periodes = $this->periodesAktif();
        $placeholders = implode(',', array_fill(0, count($periodes), '?'));
        [$unit, $jatuhTempo, $filter] = $this->filterTagihan($batas);

        return DB::update("
            UPDATE daruttaqwa_trans.ips_siswa iis
            SET iis.jml_debet = iis.jml_kredit, iis.lunas = 1, iis.lunas_tgl = CURDATE()
            WHERE iis.idperson = ?
              AND iis.idperiode IN ({$placeholders})
              AND iis.status = '1'
              AND {$unit}
              AND {$jatuhTempo}
              AND (iis.jml_kredit - iis.jml_debet) > 0
        ", array_merge([$idperson], $periodes, $filter));
    }

    /**
     * Jalankan cut-off pembayaran boyong: set status='0' pada semua baris tagihan
     * (ips_siswa) unit terpilih mulai batas tanggal boyong, lintas periode.
     * Lihat batasTagihanBoyong() untuk aturan batas bulan per unit.
     *
     * @param  array<string, bool>  $scope  e.g. ['asrama'=>true,'madin'=>false,'formal'=>false]
     * @return array list ipssiswa (PK) baris yang berhasil di-set status 0
     */
    public function cutOffPembayaran(
        string $idperson,
        array $scope,
        string $tanggalBoyong,
        int $batasTanggal
    ): array {
        [$unit, $jatuhTempo, $filter] = $this->filterTagihan(
            $this->batasTagihanBoyong($tanggalBoyong, $batasTanggal, $scope)
        );

        $where = "iis.idperson = ?
              AND iis.status = '1'
              AND {$unit}
              AND NOT ({$jatuhTempo})";
        $bindings = array_merge([$idperson], $filter);

        return DB::transaction(function () use ($where, $bindings) {
            $targets = DB::select("SELECT iis.ipssiswa FROM daruttaqwa_trans.ips_siswa iis WHERE {$where} FOR UPDATE", $bindings);

            DB::update("UPDATE daruttaqwa_trans.ips_siswa iis SET iis.status = '0' WHERE {$where}", $bindings);

            return array_map(fn ($row) => $row->ipssiswa, $targets);
        });
    }

    /**
     * Batalkan cut-off: kembalikan status='1' pada baris ips_siswa yang tercatat ter-cut.
     *
     * @param  array  $ipssiswaIds  daftar PK ipssiswa
     * @return int jumlah baris yang dipulihkan
     */
    public function batalkanCutOff(array $ipssiswaIds): int
    {
        $ids = array_values(array_filter($ipssiswaIds));
        if (empty($ids)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return DB::update("
            UPDATE daruttaqwa_trans.ips_siswa
            SET status = '1'
            WHERE ipssiswa IN ({$placeholders})
              AND status = '0'
        ", $ids);
    }
}
