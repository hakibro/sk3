<?php

use App\Models\Boyong;
use App\Models\Siswa;
use App\Models\User;
use App\Services\PembayaranService;

// PembayaranService selalu di-mock agar tes tidak menyentuh data pembayaran eksternal.
// Data santri (v_siswa) hanya dibaca.
beforeEach(function () {
    $this->siswa = Siswa::query()->first();

    if (! $this->siswa) {
        $this->markTestSkipped('v_siswa kosong.');
    }

    $this->pembayaran = $this->mock(PembayaranService::class);

    $this->pengurus = User::factory()->create();
    $this->pengurus->forceFill(['role' => 'pengurus_asrama', 'lembaga' => $this->siswa->asrama])->save();

    $this->boyong = Boyong::create([
        'idperson' => $this->siswa->idperson,
        'user_id' => $this->pengurus->id,
        'asrama_asal' => $this->siswa->asrama,
        'tanggal_boyong' => '2026-12-01',
        'alasan' => 'Alasan khusus - Dijemput wali',
        'alasan_kategori' => 'Alasan khusus',
        'alasan_detail' => 'Dijemput wali',
        'status' => 'pending',
        'cut_off_status' => 'sudah',
        'cut_off_rows' => ['lama-1'],
    ]);

    $this->isian = [
        'tanggal_boyong' => '2026-12-20',
        'alasan_kategori' => 'Lainnya',
        'alasan_lainnya' => 'Pindah sekolah',
        'alasan_detail' => 'Ikut orang tua pindah kota',
        'kos_makan_bulan_berjalan' => 50000,
        'boyong_scope' => ['madin' => '1'],
        'jenis_mutasi' => ['asrama' => 'JM0013', 'madin' => 'JM0003', 'formal' => 'JM0001'],
    ];
});

test('form edit terisi data lama dan menghitung baris yang sudah di-cut', function () {
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getTotalBelumLunas')
        ->withArgs(fn (...$args) => in_array(['lama-1'], $args, true))->once()->andReturn(0);
    $this->pembayaran->shouldReceive('getDetailBelumLunas')->once()->andReturn([]);

    $this->actingAs($this->pengurus)
        ->get(route('boyong.edit', $this->boyong->id))
        ->assertOk()
        ->assertSee('Ubah Pengajuan SK3')
        ->assertSee('Dijemput wali')
        ->assertSee('value="Alasan khusus"', false)
        ->assertSee(route('boyong.update', $this->boyong->id));
});

test('menyimpan perubahan memulihkan cut-off lama lalu menjalankan yang baru', function () {
    $this->pembayaran->shouldReceive('batalkanCutOff')->with(['lama-1'])->once()->globally()->ordered()->andReturn(1);
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->once()->globally()->ordered()->andReturn(75000);
    $this->pembayaran->shouldReceive('getDetailBelumLunas')->once()->andReturn([]);
    $this->pembayaran->shouldReceive('cutOffPembayaran')->once()->globally()->ordered()->andReturn(['baru-1']);

    $this->actingAs($this->pengurus)
        ->put(route('boyong.update', $this->boyong->id), $this->isian)
        ->assertRedirect(route('boyong.index'))
        ->assertSessionHas('success');

    expect($this->boyong->fresh())
        ->status->toBe('pending')
        ->alasan_kategori->toBe('Pindah sekolah')
        ->total_tagihan_saat_pengajuan->toEqual(75000)
        ->boyong_scope->toMatchArray(['asrama' => true, 'madin' => true, 'formal' => false])
        ->jenis_mutasi->toEqual(['asrama' => 'JM0013', 'madin' => 'JM0003'])
        ->data_santri->toHaveKey('nama', $this->siswa->nama)
        ->cut_off_rows->toBe(['baru-1']);
});

test('konfirmasi kos makan hanya direset bila nominalnya berubah', function (int $nominal, bool $tetap) {
    $this->boyong->update(['kos_makan_bulan_berjalan' => 50000, 'kos_makan_dibayar_at' => now(), 'cut_off_status' => 'belum']);
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(0);
    $this->pembayaran->shouldReceive('getDetailBelumLunas')->andReturn([]);
    $this->pembayaran->shouldReceive('cutOffPembayaran')->andReturn([]);

    $this->actingAs($this->pengurus)
        ->put(route('boyong.update', $this->boyong->id), ['kos_makan_bulan_berjalan' => $nominal] + $this->isian)
        ->assertSessionHas('success');

    expect($this->boyong->fresh()->kos_makan_dibayar_at !== null)->toBe($tetap);
})->with([[50000, true], [75000, false]]);

test('pengajuan yang sudah diproses tidak bisa diubah', function (string $status) {
    $this->boyong->update(['status' => $status]);

    $this->actingAs($this->pengurus)->get(route('boyong.edit', $this->boyong->id))->assertForbidden();
    $this->actingAs($this->pengurus)->put(route('boyong.update', $this->boyong->id), $this->isian)->assertForbidden();
})->with(['approved', 'rejected']);

test('pengurus asrama lain tidak bisa mengubah', function () {
    $this->pengurus->forceFill(['lembaga' => 'Asrama Lain'])->save();

    $this->actingAs($this->pengurus)->put(route('boyong.update', $this->boyong->id), $this->isian)->assertForbidden();
});

test('daftar boyong membedakan tanggal pengajuan dan pembuatan, serta menampilkan tombol edit', function () {
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(0);

    $this->actingAs($this->pengurus)
        ->get(route('boyong.index'))
        ->assertOk()
        ->assertSeeInOrder(['Tanggal Pengajuan', 'Tanggal Pembuatan'])
        ->assertSee('01/12/2026')
        ->assertSee($this->boyong->created_at->format('d/m/Y H:i'))
        ->assertSee(route('boyong.edit', $this->boyong->id));
});
