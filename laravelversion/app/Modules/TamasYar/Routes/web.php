<?php

use App\Modules\TamasYar\Http\Controllers\TamasController;
use Illuminate\Support\Facades\Route;

/*
 * Tamas Yar routes, registered by TamasYarServiceProvider. Panel actions
 * sit under the host auth session; the signed PBX webhook is public and
 * CSRF-exempt through the host's hooks/* exception.
 */
Route::middleware('auth')->controller(TamasController::class)->group(function () {
    Route::post('/workspace/tamas/toggle', 'toggle')->name('tamas.toggle');
    Route::post('/workspace/tamas/settings', 'settings')->name('tamas.settings');
    Route::post('/workspace/tamas/calls', 'storeCall')->name('tamas.calls.store');
    Route::post('/workspace/tamas/import', 'import')->name('tamas.import');
    Route::post('/workspace/tamas/simulate', 'simulate')->name('tamas.simulate');
    Route::post('/workspace/tamas/calls/{id}/assign', 'assign')->whereNumber('id')->name('tamas.calls.assign');
    Route::post('/workspace/tamas/calls/{id}/status', 'status')->whereNumber('id')->name('tamas.calls.status');
    Route::post('/workspace/tamas/calls/{id}/attempt', 'attempt')->whereNumber('id')->name('tamas.calls.attempt');
    Route::post('/workspace/tamas/templates', 'storeTemplate')->name('tamas.templates.store');
    Route::post('/workspace/tamas/templates/{id}/toggle', 'toggleTemplate')->whereNumber('id')->name('tamas.templates.toggle');
    Route::post('/workspace/tamas/templates/{id}', 'updateTemplate')->whereNumber('id')->name('tamas.templates.update');
    Route::post('/workspace/tamas/messaging', 'messaging')->name('tamas.messaging');
    Route::post('/workspace/tamas/auto-send', 'autoSend')->name('tamas.auto_send');
    Route::post('/workspace/tamas/calls/{id}/send', 'send')->whereNumber('id')->name('tamas.calls.send');
    Route::post('/workspace/tamas/calls/{id}/reply', 'reply')->whereNumber('id')->name('tamas.calls.reply');
    Route::post('/workspace/tamas/calls/{id}/callback', 'callback')->whereNumber('id')->name('tamas.calls.callback');
    Route::post('/workspace/tamas/calls/{id}/convert', 'convert')->whereNumber('id')->name('tamas.calls.convert');
});

Route::post('/hooks/calls/{shop}', [TamasController::class, 'webhook'])
    ->whereNumber('shop')->middleware('throttle:180,1')->name('tamas.webhook');
