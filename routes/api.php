<?php

use App\Http\Controllers\Api\V1\ApiAuthController;
use App\Http\Controllers\Api\V1\ApiChatController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::post('/auth/token', [ApiAuthController::class, 'issueToken'])
        ->middleware('throttle:login-attempt')
        ->name('auth.token');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/auth/logout', [ApiAuthController::class, 'logout'])
            ->name('auth.logout');

        Route::get('/me', [ApiAuthController::class, 'me'])
            ->name('me');

        Route::get('/contacts', [ApiChatController::class, 'contacts'])
            ->middleware('throttle:chat-search')
            ->name('contacts');

        Route::get('/messages/{receiver_id}', [ApiChatController::class, 'messages'])
            ->name('messages.index');

        Route::post('/messages/{receiver_id}', [ApiChatController::class, 'sendMessage'])
            ->middleware('throttle:chat-send')
            ->name('messages.store');
    });
});
