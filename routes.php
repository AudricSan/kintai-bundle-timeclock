<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kintai\Bundles\Timeclock\Http\TimeclockController;

// Chargé dans le groupe du noyau : préfixe /extensions/timeclock, noms bundle.timeclock.*, middlewares web, auth et bundle.
// Le middleware ne vérifie que « droit détenu quelque part » : le périmètre par magasin est revérifié dans `Pointeuse`
// (pointer : membre du magasin ; gestion : magasins du droit `view` ou `manage`, 404 hors périmètre).
Route::get('/', [TimeclockController::class, 'index'])->middleware('permission:timeclock.clock')->name('index');
Route::post('/entrer', [TimeclockController::class, 'enter'])->middleware('permission:timeclock.clock')->name('enter');
Route::post('/sortir', [TimeclockController::class, 'leave'])->middleware('permission:timeclock.clock')->name('leave');
Route::get('/gestion', [TimeclockController::class, 'manage'])->middleware('permission:timeclock.view')->name('manage');
Route::get('/pointages/{pointage}/journal', [TimeclockController::class, 'journal'])->middleware('permission:timeclock.manage')->whereNumber('pointage')->name('journal');
Route::post('/pointages/{pointage}/corriger', [TimeclockController::class, 'correct'])->middleware('permission:timeclock.manage')->whereNumber('pointage')->name('correct');
Route::post('/pointages/{pointage}/supprimer', [TimeclockController::class, 'destroy'])->middleware('permission:timeclock.manage')->whereNumber('pointage')->name('destroy');
