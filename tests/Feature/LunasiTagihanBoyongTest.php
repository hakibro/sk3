<?php

use App\Models\Boyong;
use App\Models\User;
use App\Services\PembayaranService;

// PembayaranService di-mock agar tes tidak menyentuh data pembayaran eksternal.
beforeEach(function () {
    $this->pembayaran = $this->mock(PembayaranService::class);
});

test('melunasi tagihan sesuai pengajuan boyong aktif', function () {
    Boyong::create([
        'idperson' => 'uji-1',
        'user_id' => User::factory()->create()->id,
        'asrama_asal' => 'Asrama Uji',
        'tanggal_boyong' => '2026-12-01',
        'alasan' => 'Alasan khusus - Dijemput wali',
        'status' => 'pending',
    ]);

    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn(['batas']);
    $this->pembayaran->shouldReceive('lunasiTagihan')->once()->with('uji-1', ['batas'])->andReturn(3);
    $this->pembayaran->shouldReceive('refreshStatusLunasSiswa')->once()->with('uji-1');
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(0);

    $this->artisan('lunas', ['idperson' => 'uji-1'])
        ->expectsOutputToContain('3 baris tagihan dilunasi')
        ->assertSuccessful();
});

test('gagal bila tidak ada pengajuan aktif', function () {
    $this->pembayaran->shouldNotReceive('lunasiTagihan');

    $this->artisan('lunas', ['idperson' => 'uji-1'])->assertFailed();
});

test('ditolak di luar environment local/testing', function () {
    $this->pembayaran->shouldNotReceive('lunasiTagihan');
    $this->app['env'] = 'production';

    $this->artisan('lunas', ['idperson' => 'uji-1'])->assertFailed();
});
