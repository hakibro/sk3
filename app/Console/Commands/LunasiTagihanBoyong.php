<?php

namespace App\Console\Commands;

use App\Models\Boyong;
use App\Services\BoyongService;
use Illuminate\Console\Command;

class LunasiTagihanBoyong extends Command
{
    protected $signature = 'lunas {idperson : idperson santri yang diajukan boyong}';

    protected $description = 'Data uji: isi lunas tagihan boyong santri (bisa juga ditulis lunas:{idperson})';

    public function handle(BoyongService $boyongService): int
    {
        // Menulis langsung ke data pembayaran, jadi tidak boleh jalan di server sungguhan.
        if (! app()->environment('local', 'testing')) {
            $this->error('Command ini hanya untuk environment local/testing.');

            return self::FAILURE;
        }

        $idperson = $this->argument('idperson');
        $boyong = Boyong::where('idperson', $idperson)
            ->whereIn('status', ['pending', 'approved'])
            ->latest()
            ->first();

        if (! $boyong) {
            $this->error("Tidak ada pengajuan boyong aktif untuk idperson {$idperson}.");

            return self::FAILURE;
        }

        $jumlah = $boyongService->lunasiTagihan($boyong);
        $sisa = $boyongService->getTotalBelumLunasSaatIni($boyong);

        $this->info("{$jumlah} baris tagihan dilunasi. Sisa tagihan boyong: Rp ".number_format($sisa, 0, ',', '.'));

        return self::SUCCESS;
    }
}
