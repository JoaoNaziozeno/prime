<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\Tenant\CustomerAuthController;
use App\Http\Controllers\API\Tenant\CustomerPortalController;
use App\Http\Controllers\API\Tenant\EmployeeInviteController;
use App\Http\Controllers\API\Master\AuthController;

Route::get('/', function () {
    return view('welcome');
});

// Rota de Login único (Central)
Route::post('/api/auth/login', [AuthController::class, 'login'])->middleware('throttle:5,1,login');

// Rotas autenticadas (Central)
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/api/auth/logout', [AuthController::class, 'logout']);
    Route::post('/api/auth/change-password', [AuthController::class, 'changePassword']);
});

// Customer Portal Public Routes
Route::post('/api/customer/login', [CustomerAuthController::class, 'login'])->middleware('throttle:5,1,login');
Route::post('/api/customer/authenticate', [CustomerAuthController::class, 'authenticate'])->middleware('throttle:5,1,login');

// Orçamento público (link enviado ao cliente por WhatsApp). O tenant vem no header X-Tenant.
Route::prefix('api/public/quotes')
    ->middleware([\App\Http\Middleware\InitializeTenancyByHeader::class, 'throttle:20,1'])
    ->group(function () {
        Route::get('/{token}', [CustomerPortalController::class, 'showQuote']);
        Route::post('/{token}/approve', [CustomerPortalController::class, 'approveQuote']);
        Route::post('/{token}/reject', [CustomerPortalController::class, 'rejectQuote']);
    });

// Convite público da equipe (link enviado por WhatsApp). O tenant vem no header X-Tenant.
Route::prefix('api/public/invites')
    ->middleware([\App\Http\Middleware\InitializeTenancyByHeader::class, 'throttle:20,1'])
    ->group(function () {
        Route::get('/{token}', [EmployeeInviteController::class, 'show']);
        Route::post('/{token}/accept', [EmployeeInviteController::class, 'accept']);
    });
