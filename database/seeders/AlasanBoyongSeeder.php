<?php

namespace Database\Seeders;

use App\Models\AlasanBoyong;
use Illuminate\Database\Seeder;

class AlasanBoyongSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    // database/seeders/AlasanBoyongSeeder.php
    public function run(): void
    {
        $alasans = [
            ['nama_alasan' => 'Lulus / Tamat Belajar'],
            ['nama_alasan' => 'Pindah Sekolah (Mutasi)'],
            ['nama_alasan' => 'Permintaan Sendiri (Berhenti)'],
            ['nama_alasan' => 'Dikeluarkan (Pelanggaran Berat)'],
            ['nama_alasan' => 'Sakit / Kesehatan'],
        ];

        foreach ($alasans as $alasan) {
            AlasanBoyong::create($alasan);
        }
    }
}
