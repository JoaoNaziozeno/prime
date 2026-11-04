<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Desativa a validação de CSRF para todas as rotas que começam com /api/
        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);

        // Tenant middleware
        $middleware->group('tenant', [
            'App\Http\Middleware\ResolveTenantBySlug',
            'App\Http\Middleware\EnsureTenantIsActive',
            Stancl\Tenancy\Middleware\InitializeTenancy::class,
        ]);

        // Tenant API middleware
        $middleware->group('tenant.api', [
            'App\Http\Middleware\ResolveTenantBySlug',
            'App\Http\Middleware\EnsureTenantIsActive',
            Stancl\Tenancy\Middleware\InitializeTenancy::class,
            'throttle:60,1',
            \App\Http\Middleware\SecurityHeadersMiddleware::class,
        ]);

        $middleware->priority([
            Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains::class,
            Stancl\Tenancy\Middleware\InitializeTenancyByDomain::class,
            Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain::class,
            Stancl\Tenancy\Middleware\InitializeTenancyByDomainOrSubdomain::class,
            Stancl\Tenancy\Middleware\InitializeTenancyByPath::class,
            Stancl\Tenancy\Middleware\InitializeTenancyByRequestData::class,
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\InitializeTenancyByHeader::class,
            \App\Http\Middleware\InitializeTenancyByAuth::class,
            \App\Http\Middleware\EnsureTenantIsActive::class,
            \App\Http\Middleware\ConfigureTenantIntegrations::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
