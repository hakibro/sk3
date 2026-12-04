<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boyongs', function (Blueprint $table) {
            // Salinan data santri, karena santri hilang dari v_siswa setelah dimutasi.
            $table->json('data_santri')->nullable()->after('asrama_asal');
            $table->json('jenis_mutasi')->nullable()->after('boyong_scope');
            $table->json('mutasi_rows')->nullable()->after('jenis_mutasi');
        });
    }

    public function down(): void
    {
        Schema::table('boyongs', function (Blueprint $table) {
            $table->dropColumn(['data_santri', 'jenis_mutasi', 'mutasi_rows']);
        });
    }
};
