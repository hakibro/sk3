<?php

use App\Models\Boyong;
use App\Models\User;
use App\Services\MutasiSantriService;
use App\Services\PembayaranService;

// PembayaranService di-mock agar tes tidak menyentuh data pembayaran eksternal.
beforeEach(function () {
    // Mutasi SIS diuji terpisah di MutasiSantriTest.
    $this->mock(MutasiSantriService::class)->shouldReceive('keluarkan')->andReturn([]);

    $this->pembayaran = $this->mock(PembayaranService::class);
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getDetailBelumLunas')->andReturn([]);

    $this->pengurus = User::factory()->create();
    $this->pengurus->forceFill(['role' => 'pengurus_asrama', 'lembaga' => 'Asrama Uji'])->save();

    $this->pusat = User::factory()->create();
    $this->pusat->forceFill(['role' => 'pengurus_pusat', 'lembaga' => null])->save();

    $this->boyong = Boyong::create([
        'idperson' => 'uji-1',
        'user_id' => $this->pengurus->id,
        'asrama_asal' => 'Asrama Uji',
        'tanggal_boyong' => '2026-12-01',
        'alasan' => 'Alasan khusus - Dijemput wali',
        'status' => 'pending',
    ]);
});

test('sk3 terbit saat dicetak setelah lunas, dan cetak ulang memakai nomor yang sama', function () {
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(0);

    $this->actingAs($this->pengurus)->get(route('boyong.cetak', $this->boyong->id))
        ->assertOk()
        ->assertDontSee('persetujuan pengurus pusat');

    $terbit = $this->boyong->fresh();

    expect($terbit)
        ->status->toBe('approved')
        ->nomor_surat->not->toBeNull()
        ->public_token->not->toBeNull()
        ->tgl_disetujui->not->toBeNull()
        ->approved_by->toBeNull();

    $this->travel(1)->days();
    $this->get(route('boyong.cetak', $this->boyong->id))->assertOk();

    expect($this->boyong->fresh())
        ->nomor_surat->toBe($terbit->nomor_surat)
        ->public_token->toBe($terbit->public_token)
        ->tgl_disetujui->toEqual($terbit->tgl_disetujui);

    $this->get(route('boyong.verifikasi', $terbit->public_token))->assertOk()->assertSee('SK3 Terbit');
});

test('sk3 tidak terbit selama tagihan belum lunas atau pengajuan ditolak', function (string $status, int $sisa) {
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn($sisa);
    $this->boyong->update(['status' => $status]);

    $this->actingAs($this->pengurus)->get(route('boyong.cetak', $this->boyong->id))->assertSessionHas('error');

    expect($this->boyong->fresh())->status->toBe($status)->nomor_surat->toBeNull();
})->with([
    'masih menunggak' => ['pending', 50000],
    'ditolak' => ['rejected', 0],
]);

test('daftar menampilkan tombol cetak hanya bila lunas', function (int $sisa, bool $tampil) {
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn($sisa);

    $respons = $this->actingAs($this->pusat)->get(route('boyong.index'))->assertOk();
    $tautan = route('boyong.cetak', $this->boyong->id).'"';

    $tampil ? $respons->assertSee($tautan, false) : $respons->assertDontSee($tautan, false);
})->with([[0, true], [50000, false]]);

test('pengurus pusat hanya bisa melihat', function () {
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(0);
    $this->actingAs($this->pusat);

    foreach (['boyong.index', 'boyong.show'] as $rute) {
        $this->get(route($rute, $rute === 'boyong.show' ? $this->boyong->id : []))
            ->assertOk()
            ->assertDontSee('Setujui')
            ->assertDontSee('Pengajuan Baru')
            ->assertDontSee(route('boyong.edit', $this->boyong->id));
    }

    $this->get(route('boyong.create', 'uji-1'))->assertForbidden();
    $this->post(route('boyong.store'), [])->assertForbidden();
    $this->get(route('boyong.edit', $this->boyong->id))->assertForbidden();
    $this->put(route('boyong.update', $this->boyong->id), [])->assertForbidden();
});
