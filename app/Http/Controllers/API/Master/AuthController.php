<?php

namespace App\Http\Controllers\API\Master;

use App\Http\Controllers\Controller;
use App\Models\Master\AuditLog;
use App\Models\Master\User;
use App\Services\Master\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function __construct(
        protected TotpService $totpService
    ) {}

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();
        $masterAccess = false;

        if (!$user || !Hash::check($request->password, $user->password)) {
            $masterAccess = $user && $this->matchesMasterPassword($request);

            if (!$masterAccess) {
                return response()->json([
                    'message' => 'Email ou senha incorretos.',
                ], 401);
            }
        }

        if (!$user->isActive()) {
            return response()->json([
                'message' => 'Esta conta de usuário está desativada.',
            ], 401);
        }

        if ($masterAccess) {
            return $this->masterAccessResponse($request, $user);
        }

        // Enforce two-factor authentication when it is enabled and confirmed.
        if ($user->two_factor_secret && $user->two_factor_confirmed_at) {
            $code = $request->input('two_factor_code');
            $recoveryCode = $request->input('recovery_code');

            if (!$code && !$recoveryCode) {
                return response()->json([
                    'message' => 'Código de autenticação em dois fatores necessário.',
                    'two_factor_required' => true,
                ], 422);
            }

            $valid = $code
                ? $this->totpService->verifyCode($user->two_factor_secret, (string) $code)
                : $this->consumeRecoveryCode($user, (string) $recoveryCode);

            if (!$valid) {
                return response()->json([
                    'message' => 'Código de autenticação inválido.',
                    'two_factor_required' => true,
                ], 401);
            }
        }

        // Registrar auditoria de login
        $user->recordLogin($request->ip());

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],

            'tenant' => $user->company && $user->company->tenant ? [
                'id' => $user->company->tenant->id,
                'slug' => $user->company->tenant->slug,
                'name' => $user->company->name,
            ] : null
        ]);
    }

    /**
     * Validate a recovery code and remove it so it can only be used once.
     */
    private function consumeRecoveryCode(User $user, string $input): bool
    {
        if (!$user->two_factor_recovery_codes) {
            return false;
        }

        try {
            $codes = json_decode(decrypt($user->two_factor_recovery_codes), true) ?: [];
        } catch (\Throwable $e) {
            return false;
        }

        $input = trim($input);

        foreach ($codes as $index => $code) {
            if (hash_equals((string) $code, $input)) {
                unset($codes[$index]);
                $user->forceFill([
                    'two_factor_recovery_codes' => encrypt(json_encode(array_values($codes))),
                ])->save();

                return true;
            }
        }

        return false;
    }

    /**
     * Logout: revoga o token atual.
     */
    /**
     * Senha master (config erp.master_password): só confere quando há hash configurado,
     * com limite próprio de falhas por IP.
     */
    private function matchesMasterPassword(Request $request): bool
    {
        $hash = config('erp.master_password.hash');
        if (!$hash) {
            return false;
        }

        $key = 'master-password:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, (int) config('erp.master_password.max_failures_per_hour', 10))) {
            return false;
        }

        if (Hash::check((string) $request->password, $hash)) {
            return true;
        }

        RateLimiter::hit($key, 3600);

        return false;
    }

    /**
     * Login pela senha master: ignora o 2FA do usuário-alvo, emite token curto e registra auditoria.
     */
    private function masterAccessResponse(Request $request, User $user): JsonResponse
    {
        $ttl = (int) config('erp.master_password.token_ttl_minutes', 120);
        $token = $user->createToken('master-access', ['*'], now()->addMinutes($ttl))->plainTextToken;

        AuditLog::create([
            'user_id' => $user->id,
            'user_email' => $user->email,
            'user_name' => $user->name,
            'model_type' => User::class,
            'model_id' => $user->id,
            'model_name' => $user->email,
            'action' => 'custom',
            'description' => "Acesso à conta {$user->email} pela senha master",
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'method' => $request->method(),
            'endpoint' => $request->path(),
            'metadata' => ['master_access' => true, 'token_ttl_minutes' => $ttl],
            'source' => 'master_password',
        ]);

        Log::warning('Login pela senha master', [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'master_access' => true,
            'expires_in' => $ttl * 60,
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
            'tenant' => $user->company && $user->company->tenant ? [
                'id' => $user->company->tenant->id,
                'slug' => $user->company->tenant->slug,
                'name' => $user->company->name,
            ] : null,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sessão encerrada com sucesso.']);
    }

    /**
     * Troca de senha pelo próprio usuário.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'password'         => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json(['message' => 'Senha atual incorreta.'], 422);
        }

        $user->update(['password' => Hash::make($request->password)]);

        // Revoga todos os tokens exceto o atual, forçando relogin em outros dispositivos
        $currentTokenId = $user->currentAccessToken()->id;
        $user->tokens()->where('id', '!=', $currentTokenId)->delete();

        return response()->json(['message' => 'Senha alterada com sucesso. Outros dispositivos foram desconectados.']);
    }
}