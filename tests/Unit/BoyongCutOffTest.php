<?php

use App\Models\Boyong;
use App\Services\PembayaranService;

test('scope summary mengikuti cakupan boyong', function () {
    $boyong = new Boyong([
        'boyong_scope' => ['asrama' => true, 'madin' => true, 'formal' => false],
    ]);

    expect($boyong->getScopeLabelsAttribute())->toBe(['Asrama', 'Madin'])
        ->and($boyong->scope_summary)->toBe('Asrama + Madin');
});

test('scope default hanya asrama bila kosong', function () {
    $boyong = new Boyong;

    expect($boyong->getScopeLabelsAttribute())->toBe([])
        ->and($boyong->scope_summary)->toBe('Asrama');
});

test('mapping unit kategori boyong', function () {
    expect(PembayaranService::UNIT_ASRAMA)->toBe(['07'])
        ->and(PembayaranService::UNIT_MADIN)->toBe(['01'])
        ->and(PembayaranService::UNIT_FORMAL)->toBe(['02', '03', '04', '05', '06', '08'])
        ->and(PembayaranService::UNIT_KANTIN)->toBe(['KANTIN']);
});

test('batas bulan tagihan mengikuti tanggal boyong', function (string $tanggal, string $lembaga, string $kantin) {
    $batas = (new PembayaranService)->batasTagihanBoyong($tanggal, 6, ['asrama' => true]);

    expect($batas['lembaga'])->toBe($lembaga)
        ->and($batas['kantin'])->toBe($kantin);
})->with([
    'sampai tanggal batas: bulan pengajuan di-cut' => ['2026-12-06', '2026-12-01', '2026-12-01'],
    'lewat batas: bulan pengajuan dilunasi, kantin tetap di-cut' => ['2026-12-07', '2027-01-01', '2026-12-01'],
    'akhir bulan' => ['2027-01-31', '2027-02-01', '2027-01-01'],
]);

test('unit tagihan mengikuti cakupan boyong', function () {
    $batas = (new PembayaranService)->batasTagihanBoyong('2026-12-07', 6, ['asrama' => true, 'madin' => true, 'formal' => false]);

    expect($batas['units'])->toBe(['07', '01', 'KANTIN']);
});
