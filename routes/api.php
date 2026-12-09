<?php

use App\Http\Controllers\DeployController;
use App\Http\Controllers\DownloadController;
use Illuminate\Support\Facades\Route;

Route::post('deploy/{token}', [DeployController::class, 'upload'])
    ->name('easyhost.api.deploy')
    ->where('token', '[a-f0-9]{64}')
    ->middleware('throttle:30,1');

Route::get('sites/{site}/download', [DownloadController::class, 'signed'])
    ->name('easyhost.sites.signed-download')
    ->whereNumber('site')
    ->middleware('signed');
