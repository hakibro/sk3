<?php

use App\Models\Boyong;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

// Partial dirender langsung agar tes tidak bergantung pada data v_siswa eksternal.
beforeEach(function () {
    $pengurus = User::factory()->create();
    $pengurus->forceFill(['role' => 'pengurus_asrama', 'lembaga' => 'Asrama Uji'])->save();
    $this->actingAs($pengurus);
});

function renderDaftarSantri(array $pengajuan): string
{
    $siswa = (new Siswa)->forceFill(['idperson' => 'uji-1', 'nama' => 'Santri Uji']);
    $siswa->setRelation('boyong', new Collection($pengajuan));

    return view('siswa._list', ['siswas' => [$siswa], 'statusLunas' => ['uji-1' => 0]])->render();
}

test('santri tanpa pengajuan aktif menampilkan tombol sk3', function () {
    expect(renderDaftarSantri([]))
        ->toContain(route('boyong.create', 'uji-1'))
        ->not->toContain('Lihat Pengajuan');
});

test('santri dengan pengajuan aktif menautkan ke data pengajuan', function (string $status, string $label) {
    $boyong = (new Boyong)->forceFill(['id' => 7, 'status' => $status]);

    expect(renderDaftarSantri([$boyong]))
        ->toContain($label)
        ->toContain(route('boyong.show', 7))
        ->not->toContain(route('boyong.create', 'uji-1'));
})->with([
    ['pending', 'Lihat Pengajuan'],
    ['approved', 'Lihat SK3'],
]);
