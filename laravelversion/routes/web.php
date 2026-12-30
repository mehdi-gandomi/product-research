<?php

use App\Http\Controllers\DirectController;
use App\Http\Controllers\EstelamController;
use App\Http\Controllers\IntakeController;
use App\Http\Controllers\OrderDraftController;
use App\Http\Controllers\SocialController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'start')->name('home');
Route::redirect('/login', '/admin/login')->name('login');
Route::middleware('auth')->group(function () {
    // Estelam Yar panel actions (before the generic /workspace/{action}).
    Route::controller(EstelamController::class)->group(function () {
        Route::post('/workspace/estelam/toggle', 'toggle')->name('estelam.toggle');
        Route::post('/workspace/estelam/lists', 'storeList')->name('estelam.lists.store');
        Route::post('/workspace/estelam/lists/{id}/toggle', 'toggleList')->whereNumber('id')->name('estelam.lists.toggle');
        Route::post('/workspace/estelam/items', 'storeItem')->name('estelam.items.store');
        Route::post('/workspace/estelam/items/{id}/toggle', 'toggleItem')->whereNumber('id')->name('estelam.items.toggle');
        Route::post('/workspace/estelam/import/preview', 'previewImport')->name('estelam.import.preview');
        Route::post('/workspace/estelam/import/apply', 'applyImport')->name('estelam.import.apply');
        Route::post('/workspace/estelam/import/cancel', 'cancelImport')->name('estelam.import.cancel');
        Route::post('/workspace/estelam/convert', 'convert')->name('estelam.convert');
        Route::post('/workspace/estelam/inquiries/{id}/resolve', 'resolveInquiry')->whereNumber('id')->name('estelam.inquiries.resolve');
        Route::post('/api/inquiry/analyze', 'analyze')->middleware('throttle:10,1')->name('estelam.analyze');
    });
    // Direct Yar panel actions (before the generic /workspace/{action}).
    Route::controller(DirectController::class)->group(function () {
        Route::post('/workspace/direct/toggle', 'toggle')->name('direct.toggle');
        Route::post('/workspace/direct/settings', 'settings')->name('direct.settings');
        Route::post('/workspace/direct/rules', 'storeRule')->name('direct.rules.store');
        Route::post('/workspace/direct/rules/{id}/toggle', 'toggleRule')->whereNumber('id')->name('direct.rules.toggle');
        Route::post('/workspace/direct/simulate', 'simulate')->name('direct.simulate');
    });
    Route::controller(WorkspaceController::class)->group(function () {
        Route::get('/workspace', 'index')->name('store');
        Route::post('/workspace/{action}', 'change')->name('change');
        Route::get('/api/dashboard', 'dashboard');
        Route::get('/messages/{id}/photo', 'photo')->whereNumber('id');
        Route::get('/receipts/{id}', 'receipt')->whereNumber('id');
        Route::get('/orders/{id}/label', 'label')->whereNumber('id')->name('order.label');
        Route::get('/api/export.csv', 'export');
        Route::get('/api/reports/daily.csv', 'dailyCsv')->name('reports.daily.csv');
        Route::get('/api/reports/daily.xlsx', 'dailyExcel')->name('reports.daily.xlsx');
    });
});

Route::match(['get', 'post'], '/hooks/{channel}/{shop?}', SocialController::class)->whereNumber('shop')->whereIn('channel', ['instagram', 'telegram', 'bale', 'whatsapp'])->middleware('throttle:180,1');

Route::post('/imports', [IntakeController::class, 'upload'])->middleware('auth');
Route::middleware(['signed', 'throttle:15,1'])->group(function () {
    Route::controller(IntakeController::class)->group(function () {
        Route::match(['get', 'post'], '/confirm/{shop}/{order}/{version}', 'approval')->name('approval');
        Route::get('/buy/{shop}', 'form')->name('buy');
        Route::post('/buy/{shop}', 'submit');
    });
    Route::controller(EstelamController::class)->group(function () {
        Route::get('/inquiry/{shop}', 'webForm')->whereNumber('shop')->name('inquiry');
        Route::post('/inquiry/{shop}/search', 'webSearch')->whereNumber('shop')->name('inquiry.search');
        Route::post('/inquiry/{shop}/order', 'webOrder')->whereNumber('shop')->name('inquiry.order');
    });
});

Route::post('/api/orders/analyze', OrderDraftController::class)->middleware(['auth', 'throttle:10,1']);
