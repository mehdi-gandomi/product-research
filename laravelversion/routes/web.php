<?php

use App\Http\Controllers\IntakeController;
use App\Http\Controllers\OrderDraftController;
use App\Http\Controllers\SocialController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'start')->name('home');
Route::redirect('/login', '/admin/login')->name('login');
Route::middleware('auth')->controller(WorkspaceController::class)->group(function () {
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

Route::match(['get', 'post'], '/hooks/{channel}/{shop?}', SocialController::class)->whereNumber('shop')->whereIn('channel', ['instagram', 'telegram', 'bale', 'whatsapp'])->middleware('throttle:180,1');

Route::post('/imports', [IntakeController::class, 'upload'])->middleware('auth');
Route::middleware(['signed', 'throttle:15,1'])->controller(IntakeController::class)->group(function () {
    Route::match(['get', 'post'], '/confirm/{shop}/{order}/{version}', 'approval')->name('approval');
    Route::get('/buy/{shop}', 'form')->name('buy');
    Route::post('/buy/{shop}', 'submit');
});

Route::post('/api/orders/analyze', OrderDraftController::class)->middleware(['auth', 'throttle:10,1']);
