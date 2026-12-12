<?php

use App\Domains\Field\Http\Controllers\FieldSyncController;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Sinkronisasi offline lapangan (Task 6 Tahap 5): grup web
// existing (sesi + SetCompanyContext) dengan auth Filament
// (ruling K5 — middleware auth polos akan me-redirect ke
// route login bernama `login` yang tidak ada).
Route::middleware(Authenticate::class)
    ->post('/field-sync/batch', [FieldSyncController::class, 'store'])
    ->name('field-sync.batch');
