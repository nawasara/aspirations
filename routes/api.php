<?php

use Illuminate\Support\Facades\Route;
use Nawasara\Aspirations\Http\Api\OpdAdminController;

/*
|--------------------------------------------------------------------------
| Endpoint TOKEN APLIKASI (nawasara/api), di /api/v1/aspirations
|--------------------------------------------------------------------------
| Di-mount AspirationsServiceProvider::registerApiRoutes() dengan middleware
| api + api.auth + api.log. Berbeda dari routes/staff.php (JWT pegawai) dan
| routes/citizen.php (JWT warga): pemanggilnya aplikasi, bukan orang.
|
| Kelola admin OPD Lapor GO. Baca dan tulis dipisah scope-nya, supaya token
| yang hanya menampilkan daftar tidak dapat mengangkat siapa pun.
|
| `{code}` kode OPD Registry, `{nip}` NIP 18 digit.
*/

Route::middleware('scope:aspirations.opd-admin.read')->group(function () {
    Route::get('/opds', [OpdAdminController::class, 'index'])->name('opds.index');
    Route::get('/opds/{code}', [OpdAdminController::class, 'show'])->name('opds.show');
    Route::get('/opds/{code}/employees/{nip}', [OpdAdminController::class, 'employee'])
        ->where('nip', '[0-9]{18}')
        ->name('opds.employees.show');
});

Route::middleware('scope:aspirations.opd-admin.write')->group(function () {
    Route::post('/opds/{code}/admins/{nip}', [OpdAdminController::class, 'assign'])
        ->where('nip', '[0-9]{18}')
        ->name('opds.admins.store');
    Route::delete('/opds/{code}/admins/{nip}', [OpdAdminController::class, 'revoke'])
        ->where('nip', '[0-9]{18}')
        ->name('opds.admins.destroy');
});
