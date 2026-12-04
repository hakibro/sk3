<?php

use App\Models\Boyong;
use App\Models\User;
use App\Services\PembayaranService;

// PembayaranService di-mock agar tes tidak menyentuh data pembayaran eksternal.
beforeEach(function () {
    $this->pembayaran = $this->mock(PembayaranService::class);
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getDetailBelumLunas')->andReturn([
        (object) ['idperiode' => '20262027', 'nama_unit' => 'MADIN', 'judul' => 'Syahriah Oktober', 'jml_kredit' => 60000, 'jml_debet' => 20000, 'selisih' => 40000, 'tgl_jurnal' => '2026-10-01'],
        (object) ['idperiode' => '20262027', 'nama_unit' => 'PPN', 'judul' => 'SPP Oktober', 'jml_kredit' => 50000, 'jml_debet' => 0, 'selisih' => 50000, 'tgl_jurnal' => '2026-10-01'],
    ])->byDefault();
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(90000)->byDefault();

    $this->pengurus = User::factory()->create();
    $this->pengurus->forceFill(['role' => 'pengurus_asrama', 'lembaga' => 'Asrama Uji'])->save();

    $this->boyong = Boyong::create([
        'idperson' => 'uji-1',
        'user_id' => $this->pengurus->id,
        'asrama_asal' => 'Asrama Uji',
        'tanggal_boyong' => '2026-12-01',
        'alasan' => 'Alasan khusus - Dijemput wali',
        'alasan_kategori' => 'Alasan khusus',
        'alasan_detail' => 'Dijemput wali',
        'status' => 'pending',
        'snapshot_tagihan' => ['detail_belum_lunas' => [
            ['idperiode' => '20262027', 'nama_unit' => 'PPN', 'judul' => 'SPP November', 'selisih' => 75000],
        ]],
    ]);
});

test('menampilkan data boyong beserta rincian tagihan tersimpan', function () {
    $this->actingAs($this->pengurus)
        ->get(route('boyong.show', $this->boyong->id))
        ->assertOk()
        ->assertSee('Dijemput wali')
        ->assertSee('SPP November')
        ->assertSee('Rp 75.000')
        ->assertSee(route('boyong.edit', $this->boyong->id));
});

test('merinci tagihan yang harus dilunasi per unit beserta totalnya', function () {
    $this->boyong->update(['status' => 'approved']);

    $this->actingAs($this->pengurus)
        ->get(route('boyong.show', $this->boyong->id))
        ->assertOk()
        ->assertSeeInOrder(['Harus Dilunasi', 'Rp 90.000', 'MADIN', 'Syahriah Oktober', 'PPN', 'SPP Oktober'])
        ->assertSee('dibayar Rp 20.000 dari Rp 60.000')
        ->assertDontSee(route('boyong.cetak', $this->boyong->id).'"', false);
});

test('tombol cetak sk3 muncul begitu tagihan lunas tanpa persetujuan', function () {
    $this->pembayaran->shouldReceive('getDetailBelumLunas')->andReturn([]);

    $this->actingAs($this->pengurus)
        ->get(route('boyong.show', $this->boyong->id))
        ->assertSee('Cetak SK3')
        ->assertSee(route('boyong.cetak', $this->boyong->id).'"', false);
});

test('pengajuan ditolak tidak menampilkan kewajiban pelunasan', function () {
    $this->boyong->update(['status' => 'rejected']);

    $this->actingAs($this->pengurus)
        ->get(route('boyong.show', $this->boyong->id))
        ->assertOk()
        ->assertDontSee('Harus Dilunasi');
});

test('pengurus pusat dapat melihat data dari asrama mana pun', function () {
    $this->pengurus->forceFill(['role' => 'pengurus_pusat', 'lembaga' => null])->save();

    $this->actingAs($this->pengurus)->get(route('boyong.show', $this->boyong->id))->assertOk();
});

test('pengurus asrama lain tidak bisa melihat', function () {
    $this->pengurus->forceFill(['lembaga' => 'Asrama Lain'])->save();

    $this->actingAs($this->pengurus)->get(route('boyong.show', $this->boyong->id))->assertForbidden();
});

test('tamu diarahkan ke login', function () {
    $this->get(route('boyong.show', $this->boyong->id))->assertRedirect(route('login'));
});

test('daftar dan laporan menautkan ke data boyong', function (string $rute) {
    $this->actingAs($this->pengurus)
        ->get(route($rute))
        ->assertOk()
        ->assertSee(route('boyong.show', $this->boyong->id));
})->with(['boyong.index', 'boyong.laporan']);
