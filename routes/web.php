<?php

use Illuminate\Support\Facades\Route;
use Rft\LaravelAttachment\Http\Controllers\AttachmentController;

$prefix = config('laravel-attachment.routes.prefix', 'attachments');
$middleware = config('laravel-attachment.routes.middleware', ['web']);

Route::group([
    'prefix' => $prefix,
    'middleware' => $middleware,
    'as' => 'rft.attachments.',
], function () {
    Route::get('/{file_url}/download', [AttachmentController::class, 'download'])
        ->where('file_url', '[A-Za-z0-9\-_]+')
        ->name('download');

    Route::get('/{file_url}', [AttachmentController::class, 'show'])
        ->where('file_url', '[A-Za-z0-9\-_]+')
        ->name('show');

    Route::match(['put', 'post'], '/{file_url}', [AttachmentController::class, 'update'])
        ->where('file_url', '[A-Za-z0-9\-_]+')
        ->name('update');

    Route::delete('/{file_url}', [AttachmentController::class, 'destroy'])
        ->where('file_url', '[A-Za-z0-9\-_]+')
        ->name('destroy');
});
