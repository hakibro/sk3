<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Bentuk singkat `php artisan lunas:{idperson}`. Nama command Artisan tidak bisa berparameter,
// jadi didaftarkan sesuai yang diketik.
if (preg_match('/^lunas:(\w+)$/', $_SERVER['argv'][1] ?? '', $cocok)) {
    Artisan::command($cocok[0], fn () => $this->call('lunas', ['idperson' => $cocok[1]]));
}
