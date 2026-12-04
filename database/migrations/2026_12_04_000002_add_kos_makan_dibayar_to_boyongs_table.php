<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boyongs', function (Blueprint $table) {
            $table->timestamp('kos_makan_dibayar_at')->nullable()->after('kos_makan_bulan_berjalan');
            $table->foreignId('kos_makan_dikonfirmasi_oleh')->nullable()->after('kos_makan_dibayar_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('boyongs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kos_makan_dikonfirmasi_oleh');
            $table->dropColumn('kos_makan_dibayar_at');
        });
    }
};
