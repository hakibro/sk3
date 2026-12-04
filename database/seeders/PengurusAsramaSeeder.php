<?php

namespace Database\Seeders;

use App\Models\Asrama;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PengurusAsramaSeeder extends Seeder
{
    /**
     * Satu akun pengurus untuk tiap asrama di v_asrama. Akun yang sudah ada
     * dilewati agar password yang sudah diganti tidak ter-reset.
     */
    public function run(): void
    {
        $daftarAsrama = Asrama::query()->distinct()->orderBy('asrama')->pluck('asrama');

        foreach ($daftarAsrama as $asrama) {
            $kode = Str::slug($asrama);

            User::firstOrCreate(['email' => "{$kode}@daruttaqwa.or.id"], [
                'username' => "asrama.{$kode}",
                'name' => "Pengurus Asrama {$asrama}",
                'password' => Hash::make('PPNgalah'),
                'role' => 'pengurus_asrama',
                'lembaga' => $asrama,
            ]);
        }
    }
}
