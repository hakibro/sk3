<?php

use App\Models\Boyong;
use App\Models\User;
use App\Services\MutasiSantriService;
use App\Services\PembayaranService;

// PembayaranService di-mock; tagihan sistem dianggap sudah lunas.
beforeEach(function () {
    // Mutasi SIS diuji terpisah di MutasiSantriTest.
    $this->mock(MutasiSantriService::class)->shouldReceive('keluarkan')->andReturn([]);

    $this->pembayaran = $this->mock(PembayaranService::class);
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(0);
    $this->pembayaran->shouldReceive('getDetailBelumLunas')->andReturn([]);

    $this->pengurus = User::factory()->create();
    $this->pengurus->forceFill(['role' => 'pengurus_asrama', 'lembaga' => 'Asrama Uji'])->save();

    $this->boyong = Boyong::create([
        'idperson' => 'uji-1',
        'user_id' => $this->pengurus->id,
        'asrama_asal' => 'Asrama Uji',
        'tanggal_boyong' => '2026-12-01',
        'alasan' => 'Alasan khusus - Dijemput wali',
        'status' => 'pending',
        'kos_makan_bulan_berjalan' => 150000,
    ]);
});

test('sk3 tertahan sampai kos makan dikonfirmasi', function (string $rute) {
    $url = route($rute, $rute === 'boyong.show' ? $this->boyong->id : []);
    $cetak = route('boyong.cetak', $this->boyong->id);
    $this->actingAs($this->pengurus);

    $this->get($url)
        ->assertSee('Konfirmasi Kos Makan Lunas')
        ->assertDontSee($cetak.'"', false);
    $this->get($cetak)->assertSessionHas('error');
    expect($this->boyong->fresh()->status)->toBe('pending');

    $this->patch(route('boyong.kos-makan', $this->boyong->id))->assertSessionHas('success');

    expect($this->boyong->fresh())
        ->kos_makan_dibayar_at->not->toBeNull()
        ->kos_makan_dikonfirmasi_oleh->toBe($this->pengurus->id);

    $this->get($url)
        ->assertDontSee('Konfirmasi Kos Makan Lunas')
        ->assertSee($cetak.'"', false);
    $this->get($cetak)->assertOk();
})->with(['boyong.show', 'boyong.index']);

test('hanya asrama asal yang bisa mengonfirmasi', function (array $user) {
    $this->pengurus->forceFill($user)->save();

    $this->actingAs($this->pengurus)
        ->patch(route('boyong.kos-makan', $this->boyong->id))
        ->assertForbidden();

    expect($this->boyong->fresh()->kos_makan_dibayar_at)->toBeNull();
})->with([
    'asrama lain' => [['lembaga' => 'Asrama Lain']],
    'pengurus pusat' => [['role' => 'pengurus_pusat', 'lembaga' => null]],
]);

test('sk3 yang sudah terbit tetap bisa dicetak ulang tanpa konfirmasi', function () {
    $this->boyong->update(['status' => 'approved']);

    $this->actingAs($this->pengurus)->get(route('boyong.cetak', $this->boyong->id))->assertOk();
});
