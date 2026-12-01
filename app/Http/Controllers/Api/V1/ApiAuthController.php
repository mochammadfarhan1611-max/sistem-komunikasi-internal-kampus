<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\AuditServiceClient;
use App\Services\UnujaPortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;

class ApiAuthController extends Controller
{
    public function __construct(
        private AuditServiceClient $auditClient,
    ) {}

    /**
     * Terbitkan Bearer Token Sanctum (`POST /api/v1/auth/token`).
     */
    public function issueToken(Request $request, UnujaPortalService $portalService): JsonResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ], [
            'username.required' => 'Harap isi identitas resmi (NIM / NIDN / Kode Unit).',
            'password.required' => 'Harap isi kata sandi akun.',
        ]);

        $identifier = trim((string) $validated['username']);
        $password = (string) $validated['password'];
        $deviceName = trim((string) ($validated['device_name'] ?? 'skik-api-client')) ?: 'skik-api-client';

        $user = $this->findLocalUser($identifier);

        if (! $user && app()->isLocal()) {
            $portalService->findUserByIdentifier($identifier);
            $user = $this->findLocalUser($identifier);
        }

        if (! $user || empty($user->password) || ! Hash::check($password, (string) $user->password)) {
            $this->auditClient->recordEvent('auth.login_failed', [
                'actor_identifier' => $identifier !== '' ? $identifier : 'unknown',
                'actor_role' => $user?->roleName(),
                'channel_type' => 'api',
                'ip_address' => $request->ip(),
                'metadata' => [
                    'auth_mode' => 'sanctum_token',
                    'reason' => 'invalid_credentials',
                ],
            ]);

            return response()->json([
                'message' => 'Identitas atau kata sandi yang Anda masukkan tidak valid.',
            ], 401);
        }

        if (($user->status_akun ?? 'Aktif') !== 'Aktif') {
            $this->auditClient->recordEvent('auth.login_failed', [
                'actor_identifier' => $user->chatIdentifier(),
                'actor_role' => $user->roleName(),
                'channel_type' => 'api',
                'ip_address' => $request->ip(),
                'metadata' => [
                    'auth_mode' => 'sanctum_token',
                    'reason' => 'inactive_account',
                ],
            ]);

            return response()->json([
                'message' => 'Akun Anda berstatus nonaktif. Silakan hubungi Helpdesk IT.',
            ], 403);
        }

        $plainTextToken = $user->createToken($deviceName)->plainTextToken;

        $this->auditClient->recordEvent('auth.login_success', [
            'actor_identifier' => $user->chatIdentifier(),
            'actor_role' => $user->roleName(),
            'channel_type' => 'api',
            'ip_address' => $request->ip(),
            'metadata' => [
                'auth_mode' => 'sanctum_token',
                'device_name' => $deviceName,
            ],
        ]);

        return response()->json([
            'token_type' => 'Bearer',
            'access_token' => $plainTextToken,
            'user' => $user->toApiSummary(),
        ]);
    }

    /**
     * Ambil profil ringkas pengguna aktif berdasarkan token (`GET /api/v1/me`).
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'user' => $user->toApiSummary(),
        ]);
    }

    /**
     * Cabut token akses saat ini (`POST /api/v1/auth/logout`).
     */
    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $actorIdentifier = $user->chatIdentifier();
        $actorRole = $user->roleName();

        $currentToken = $user->currentAccessToken();
        if ($currentToken instanceof PersonalAccessToken) {
            $currentToken->delete();
        }

        Auth::guard('sanctum')->forgetUser();

        $this->auditClient->recordEvent('auth.logout', [
            'actor_identifier' => $actorIdentifier !== '' ? $actorIdentifier : 'unknown',
            'actor_role' => $actorRole,
            'channel_type' => 'api',
            'ip_address' => $request->ip(),
            'metadata' => [
                'auth_mode' => 'sanctum_token',
            ],
        ]);

        return response()->json([
            'message' => 'Token akses berhasil dicabut.',
        ]);
    }

    private function findLocalUser(string $identifier): ?User
    {
        if ($identifier === '' || ! Schema::hasTable('users')) {
            return null;
        }

        $hasIdentifierCol = Schema::hasColumn('users', 'identifier');

        return User::query()
            ->where(function ($query) use ($identifier, $hasIdentifierCol): void {
                $query->where('username', $identifier)
                    ->orWhere('nim', $identifier)
                    ->orWhere('nidn_nip', $identifier);

                if ($hasIdentifierCol) {
                    $query->orWhere('identifier', $identifier);
                }
            })
            ->first();
    }
}
