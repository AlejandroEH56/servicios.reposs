<?php

use App\Http\Middleware\RequireActiveIdentity;
use App\Modules\Inventories\Presentation\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', RequireActiveIdentity::class, 'throttle:120,1'])->prefix('api/v1/inventories')->name('inventories.')->group(function (): void {
    foreach ([
        ['get', '/', 'index'], ['post', '/', 'initialize'],
        ['get', '{inventory}/dashboard', 'dashboard'],
        ['get', '{inventory}/locations', 'locations'], ['post', '{inventory}/locations', 'create-location'],
        ['patch', '{inventory}/locations/{record}', 'edit-location'],
        ['get', '{inventory}/items', 'items'], ['post', '{inventory}/items', 'register'],
        ['get', '{inventory}/items/{record}', 'item'], ['patch', '{inventory}/items/{record}', 'edit'],
        ['post', '{inventory}/items/{record}/retire', 'retire'],
        ['get', '{inventory}/access', 'access'], ['put', '{inventory}/access/{record}', 'assign'],
    ] as [$method,$path,$action]) {
        Route::match([$method], $path, InventoryController::class)->whereUlid(['inventory', 'record'])->name($action);
    }
});
