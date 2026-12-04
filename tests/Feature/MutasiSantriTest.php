<?php

use App\Models\Boyong;
use App\Models\User;
use App\Services\MutasiSantriService;
use App\Services\PembayaranService;
use Illuminate\Support\Facades\DB;

// Tabel SIS diganti tabel sementara di database testing; data daruttaqwa_sisda tidak disentuh.
beforeEach(function () {
    $skema = DB::getDatabaseName();
    config(['database.sis_schema' => $skema]);

    foreach (['tbl_siswa', 'tbl_siswa_mutasi', 'tbl_kelas'] as $tabel) {
        DB::statement("DROP TEMPORARY TABLE IF EXISTS {$skema}.{$tabel}");
        DB::statement("CREATE TEMPORARY TABLE {$skema}.{$tabel} LIKE daruttaqwa_sisda.{$tabel}");
    }

    $periode = DB::table('daruttaqwa_referensi.tbl_periode')->where('aktif', 1)->value('idperiode');

    foreach (['asrama' => '07', 'madin' => '01', 'formal' => '03', 'lama' => '07'] as $nama => $unit) {
        DB::table("{$skema}.tbl_kelas")->insert([
            'idkelas' => "k-{$nama}",
            'idunit' => $unit,
            'idtingkat' => 'A',
            'idperiode' => $nama === 'lama' ? '20212022' : $periode,
        ]);
        DB::table("{$skema}.tbl_siswa")->insert(['idsiswa' => "s-{$nama}", 'idperson' => 'uji-1', 'idkelas' => "k-{$nama}", 'status' => '1']);
    }

    $this->pembayaran = $this->mock(PembayaranService::class);
    $this->pembayaran->shouldReceive('batasTagihanBoyong')->andReturn([]);
    $this->pembayaran->shouldReceive('getTotalBelumLunas')->andReturn(0);

    $this->pengurus = User::factory()->create();
    $this->pengurus->forceFill(['role' => 'pengurus_asrama', 'lembaga' => 'Asrama Uji'])->save();

    $this->boyong = Boyong::create([
        'idperson' => 'uji-1',
        'user_id' => $this->pengurus->id,
        'asrama_asal' => 'Asrama Uji',
        'data_santri' => ['nama' => 'Santri Uji', 'kamar' => '7'],
        'tanggal_boyong' => '2026-12-01',
        'alasan' => 'Alasan khusus - Dijemput wali',
        'status' => 'pending',
        'boyong_scope' => ['asrama' => true, 'madin' => true, 'formal' => false],
        'jenis_mutasi' => ['asrama' => 'JM0002', 'madin' => 'JM0001'],
    ]);

    $this->statusSiswa = fn () => DB::table("{$skema}.tbl_siswa")->pluck('status', 'idsiswa')->all();
    $this->mutasi = fn () => DB::table("{$skema}.tbl_siswa_mutasi")->orderBy('idunit')->get();
});

test('terbit pertama mengeluarkan santri sesuai cakupan, cetak ulang tidak menambah mutasi', function () {
    $this->actingAs($this->pengurus)->get(route('boyong.cetak', $this->boyong->id))
        ->assertOk()
        ->assertSee('Santri Uji');

    expect(($this->statusSiswa)())->toEqual(['s-asrama' => '0', 's-madin' => '0', 's-formal' => '1', 's-lama' => '1']);

    $mutasi = ($this->mutasi)();

    expect($mutasi->pluck('idjenismutasi', 'idkelas_lama')->all())->toBe(['k-madin' => 'JM0001', 'k-asrama' => 'JM0002'])
        ->and($mutasi->pluck('status')->unique()->all())->toBe(['1'])
        ->and($this->boyong->fresh()->mutasi_rows)->toHaveCount(2);

    $this->get(route('boyong.cetak', $this->boyong->id))->assertOk()->assertSee('Santri Uji');

    expect(($this->mutasi)())->toHaveCount(2);
});

test('sk3 tidak terbit dan tidak ada yang berubah bila jenis mutasi belum dipilih', function () {
    $this->boyong->update(['jenis_mutasi' => null]);

    $this->actingAs($this->pengurus)->get(route('boyong.cetak', $this->boyong->id))->assertSessionHas('error');

    expect($this->boyong->fresh()->status)->toBe('pending')
        ->and(($this->mutasi)())->toBeEmpty()
        ->and(($this->statusSiswa)()['s-asrama'])->toBe('1');
});

test('sk3 lama yang sudah terbit tidak disusulkan mutasinya', function () {
    $this->boyong->update(['status' => 'approved']);

    $this->actingAs($this->pengurus)->get(route('boyong.cetak', $this->boyong->id))->assertOk();

    expect(($this->mutasi)())->toBeEmpty();
});

test('jenis mutasi wajib dipilih untuk madin dan formal yang dicentang', function () {
    $this->actingAs($this->pengurus)
        ->put(route('boyong.update', $this->boyong->id), ['boyong_scope' => ['madin' => '1', 'formal' => '1']])
        ->assertSessionHasErrors(['jenis_mutasi.asrama', 'jenis_mutasi.madin', 'jenis_mutasi.formal']);
});

test('pilihan jenis mutasi mengikuti tabel referensi per lembaga', function () {
    expect(MutasiSantriService::pilihanJenis('asrama'))->toHaveKeys(['JM0001', 'JM0013'])
        ->not->toHaveKey('JM0004')
        ->not->toHaveKey('JM0006')
        ->not->toHaveKey('JM0010')
        ->and(MutasiSantriService::pilihanJenis('formal'))->toHaveKey('JM0003')
        ->not->toHaveKey('JM0013');
});
