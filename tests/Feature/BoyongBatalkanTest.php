<?php

use App\Models\Boyong;
use App\Models\User;
use App\Services\PembayaranService;

// PembayaranService di-mock agar tes tidak menyentuh data pembayaran eksternal.
beforeEach(function () {
    $this->pembayaran = $this->mock(PembayaranService::class);
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(50000);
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
        'pembayaran_belum_lunas' => true,
        'cut_off_status' => 'sudah',
        'cut_off_rows' => ['10', '11'],
    ]);
});

test('asrama membatalkan pengajuan dan cut-off dipulihkan', function () {
    $this->pembayaran->shouldReceive('batalkanCutOff')->once()->with(['10', '11'])->andReturn(2);

    $this->actingAs($this->pengurus)
        ->patch(route('boyong.batalkan', $this->boyong->id))
        ->assertSessionHas('success');

    expect($this->boyong->fresh())
        ->status->toBe('rejected')
        ->cut_off_status->toBe('belum')
        ->cut_off_rows->toBeNull();

    $this->get(route('boyong.index'))
        ->assertSee('Dibatalkan')
        ->assertDontSee(route('boyong.batalkan', $this->boyong->id))
        ->assertDontSee(route('boyong.cetak-keterangan', $this->boyong->id));
});

test('tombol batalkan tampil untuk asrama asal', function (string $rute) {
    $this->actingAs($this->pengurus)
        ->get(route($rute, $rute === 'boyong.show' ? $this->boyong->id : []))
        ->assertOk()
        ->assertSee(route('boyong.batalkan', $this->boyong->id));
})->with(['boyong.show', 'boyong.index']);

test('pengajuan tidak bisa dibatalkan bila sk3 terbit atau bukan haknya', function (array $user, string $status) {
    $this->pembayaran->shouldNotReceive('batalkanCutOff');
    $this->pengurus->forceFill($user)->save();
    $this->boyong->update(['status' => $status]);

    $this->actingAs($this->pengurus)
        ->patch(route('boyong.batalkan', $this->boyong->id))
        ->assertForbidden();

    expect($this->boyong->fresh()->status)->toBe($status);
})->with([
    'sk3 sudah terbit' => [[], 'approved'],
    'sudah dibatalkan' => [[], 'rejected'],
    'asrama lain' => [['lembaga' => 'Asrama Lain'], 'pending'],
    'pengurus pusat' => [['role' => 'pengurus_pusat', 'lembaga' => null], 'pending'],
]);
