<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Konfigurasi pembatasan laju permintaan (Anti Brute-Force & Anti-Spam).
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login-attempt', function (Request $request): Limit {
            $rawIdentity = $request->input('username') ?? $request->input('identifier') ?? '';
            $normalizedIdentity = strtolower(trim((string) $rawIdentity));
            $limiterKey = $normalizedIdentity.'|'.$request->ip();

            return Limit::perMinute(5)
                ->by($limiterKey)
                ->response(function (Request $request, array $headers): Response {
                    $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
                    $message = "Terlalu banyak percobaan masuk. Silakan tunggu {$retryAfter} detik sebelum mencoba kembali.";

                    if ($request->expectsJson()) {
                        return response()->json([
                            'message' => $message,
                            'retry_after' => $retryAfter,
                        ], 429, $headers);
                    }

                    return back()
                        ->withHeaders($headers)
                        ->withErrors(['username' => $message])
                        ->onlyInput('username');
                });
        });

        RateLimiter::for('chat-send', function (Request $request): Limit {
            return Limit::perMinute(20)
                ->by($this->resolveUserRateLimitKey($request))
                ->response(function (Request $request, array $headers): Response {
                    $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));

                    return response()->json([
                        'message' => "Anda mengirim pesan terlalu cepat. Mohon tunggu {$retryAfter} detik sebelum mengirim pesan lagi.",
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                });
        });

        RateLimiter::for('chat-search', function (Request $request): Limit {
            return Limit::perMinute(60)
                ->by($this->resolveUserRateLimitKey($request))
                ->response(function (Request $request, array $headers): Response {
                    $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));

                    return response()->json([
                        'message' => "Permintaan pencarian terlalu sering. Silakan tunggu {$retryAfter} detik.",
                        'retry_after' => $retryAfter,
                    ], 429, $headers);
                });
        });
    }

    /**
     * Ambil kunci identifikasi pengguna untuk pembatasan kuota per akun (mendukung session SSO web maupun token Sanctum).
     */
    private function resolveUserRateLimitKey(Request $request): string
    {
        $authenticatedUser = $request->user();
        $userIdentifier = $authenticatedUser instanceof \App\Models\User
            ? $authenticatedUser->chatIdentifier()
            : $authenticatedUser?->getAuthIdentifier();

        $identifier = session('sso_user.identifier')
            ?? $userIdentifier
            ?? auth()->id()
            ?? $request->ip();

        $clean = trim((string) $identifier);

        return $clean !== '' ? $clean : (string) $request->ip();
    }
}
