<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Boyong extends Model
{
    use HasFactory;

    protected $fillable = [
        'idperson',
        'user_id',
        'asrama_asal',
        'data_santri',
        'tanggal_boyong',
        'alasan',
        'alasan_kategori',
        'alasan_detail',
        'status',
        'catatan_pusat',
        'pembayaran_belum_lunas',
        'total_tagihan_saat_pengajuan',
        'kos_makan_bulan_berjalan',
        'kos_makan_dibayar_at',
        'kos_makan_dikonfirmasi_oleh',
        'spp_bulan_berjalan_full',
        'status_cut_pembayaran',
        'snapshot_tagihan',
        'boyong_scope',
        'jenis_mutasi',
        'mutasi_rows',
        'cut_off_status',
        'cut_off_at',
        'cut_off_by',
        'cut_off_rows',
        'tgl_disetujui',
        'approved_by',
        'nomor_surat',
        'public_token',
    ];

    protected $casts = [
        'tanggal_boyong' => 'date',
        'pembayaran_belum_lunas' => 'boolean',
        'spp_bulan_berjalan_full' => 'boolean',
        'kos_makan_dibayar_at' => 'datetime',
        'snapshot_tagihan' => 'array',
        'boyong_scope' => 'array',
        'data_santri' => 'array',
        'jenis_mutasi' => 'array',
        'mutasi_rows' => 'array',
        'cut_off_rows' => 'array',
        'tgl_disetujui' => 'datetime',
        'cut_off_at' => 'datetime',
    ];

    /**
     * Relasi ke data Siswa (View)
     */
    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class, 'idperson', 'idperson');
    }

    /**
     * Data santri untuk tampilan. SK3 terbit memakai salinan saat terbit, karena santri
     * yang sudah dimutasi tidak ada lagi di v_siswa.
     */
    public function getSantriAttribute(): ?object
    {
        $salinan = $this->data_santri ? (object) $this->data_santri : null;

        return $this->status === 'approved'
            ? $salinan ?? $this->siswa
            : $this->siswa ?? $salinan;
    }

    /**
     * Relasi ke User (Pengurus yang mengajukan)
     */
    public function pengurus(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function konfirmatorKosMakan(): BelongsTo
    {
        return $this->belongsTo(User::class, 'kos_makan_dikonfirmasi_oleh');
    }

    /**
     * Kos makan diisi manual (tidak ada di sistem pembayaran), jadi harus dikonfirmasi sebelum SK3 terbit.
     * SK3 yang sudah terbit tidak ditagih ulang.
     */
    public function kosMakanBelumDibayar(): bool
    {
        return $this->status === 'pending' && $this->kos_makan_bulan_berjalan > 0 && ! $this->kos_makan_dibayar_at;
    }

    /**
     * Hanya pengajuan yang SK3-nya belum terbit yang boleh diubah, dan hanya oleh asrama asalnya.
     */
    public function bisaDiubahOleh(User $user): bool
    {
        if ($this->status !== 'pending') {
            return false;
        }

        return $user->isAsrama() && $this->asrama_asal === $user->lembaga;
    }

    /**
     * Label status untuk tampilan. Nilai 'approved' di database berarti SK3 sudah terbit.
     */
    public static function labelStatus(string $status): string
    {
        return match ($status) {
            'approved' => 'SK3 Terbit',
            'rejected' => 'Dibatalkan',
            default => 'Belum Terbit',
        };
    }

    /**
     * Scope untuk mempermudah filter status
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }

    /**
     * Daftar label cakupan boyong yang aktif (Asrama/Madin/Formal).
     */
    public function getScopeLabelsAttribute(): array
    {
        $scope = $this->boyong_scope ?: [];

        $labels = [];
        if (! empty($scope['asrama'])) {
            $labels[] = 'Asrama';
        }
        if (! empty($scope['madin'])) {
            $labels[] = 'Madin';
        }
        if (! empty($scope['formal'])) {
            $labels[] = 'Formal';
        }

        return $labels;
    }

    /**
     * Ringkasan cakupan boyong dalam satu string, mis. "Asrama + Madin".
     */
    public function getScopeSummaryAttribute(): string
    {
        $labels = $this->getScopeLabelsAttribute();

        return $labels ? implode(' + ', $labels) : 'Asrama';
    }
}
