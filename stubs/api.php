<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WarehouseController;
use App\Http\Middleware\SetCurrentTenant;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes
|--------------------------------------------------------------------------
| ملاحظة أمان: نستخدم {id} ونجيب السجل يدوياً داخل الـ controller (مش route model
| binding) عشان يتجاب بعد ما SetCurrentTenant يحدد العميل ويطبق عزل البيانات.
*/

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
});

Route::middleware(['auth:sanctum', SetCurrentTenant::class])->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);

    Route::get('permissions', [PermissionController::class, 'index'])->middleware('can:roles.manage');

    Route::middleware('can:roles.manage')->group(function () {
        Route::get('roles', [RoleController::class, 'index']);
        Route::post('roles', [RoleController::class, 'store']);
        Route::put('roles/{id}', [RoleController::class, 'update']);
        Route::delete('roles/{id}', [RoleController::class, 'destroy']);
    });

    Route::get('users', [UserController::class, 'index'])->middleware('can:users.view');
    Route::get('users/{id}', [UserController::class, 'show'])->middleware('can:users.view');
    Route::middleware('can:users.manage')->group(function () {
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{id}', [UserController::class, 'update']);
        Route::delete('users/{id}', [UserController::class, 'destroy']);
    });

    Route::get('branches', [BranchController::class, 'index'])->middleware('can:branches.view');
    Route::middleware('can:branches.manage')->group(function () {
        Route::post('branches', [BranchController::class, 'store']);
        Route::put('branches/{id}', [BranchController::class, 'update']);
        Route::delete('branches/{id}', [BranchController::class, 'destroy']);
    });

    Route::get('warehouses', [WarehouseController::class, 'index'])->middleware('can:warehouses.view');
    Route::middleware('can:warehouses.manage')->group(function () {
        Route::post('warehouses', [WarehouseController::class, 'store']);
        Route::put('warehouses/{id}', [WarehouseController::class, 'update']);
        Route::delete('warehouses/{id}', [WarehouseController::class, 'destroy']);
    });
});
