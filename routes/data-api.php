<?php

use Illuminate\Support\Facades\Route;
use Tarandaly\DataApi\Http\Controllers\BatchController;
use Tarandaly\DataApi\Http\Controllers\ChangeController;
use Tarandaly\DataApi\Http\Controllers\DiscoveryController;
use Tarandaly\DataApi\Http\Controllers\RecordController;
use Tarandaly\DataApi\Http\Controllers\SchemaController;

Route::get('/', DiscoveryController::class)->name('discovery');
Route::get('schema', SchemaController::class)->name('schema');
Route::get('changes', ChangeController::class)->name('changes');
Route::post('batch', BatchController::class)->name('batch');

Route::get('tables/{table}/records', [RecordController::class, 'index'])->name('records.index');
Route::post('tables/{table}/records', [RecordController::class, 'store'])->name('records.store');
Route::get('tables/{table}/records/{id}', [RecordController::class, 'show'])->name('records.show');
Route::patch('tables/{table}/records/{id}', [RecordController::class, 'update'])->name('records.update');
Route::delete('tables/{table}/records/{id}', [RecordController::class, 'destroy'])->name('records.destroy');
