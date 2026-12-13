<?php

namespace App\Http\Middleware;

use App\Models\Master\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restringe as rotas do módulo Plataforma (gestão de oficinas e super administradores)
 * a usuários do master com role super_admin e conta ativa.
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user instanceof User || !$user->isSuperAdmin() || !$user->isActive()) {
            return response()->json(['error' => 'Acesso restrito a super administradores.'], 403);
        }

        return $next($request);
    }
}
