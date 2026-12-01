<?php

namespace App\Services\Audit;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AuditServiceClient
{
    /**
     * Kunci sensitif yang wajib dibuang sebelum dikirim ke service audit eksternal.
     *
     * @var list<string>
     */
    private const FORBIDDEN_SENSITIVE_KEYS = [
        'message',
        'body',
        'content',
        'password',
    ];

    /**
     * Kirim metadata event ke Audit & Analytics Service secara fault-tolerant.
     * Tidak pernah melempar exception meskipun service tujuan mati atau lambat.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordEvent(string $eventType, array $payload): bool
    {
        $enabled = (bool) config('services.audit.enabled', false);
        $baseUrl = rtrim(trim((string) config('services.audit.base_url', '')), '/');

        if (! $enabled || $baseUrl === '') {
            return false;
        }

        $sanitizedPayload = $this->sanitizePayload($payload);
        $sanitizedPayload['event_type'] = trim($eventType);

        if (
            $sanitizedPayload['event_type'] === ''
            || empty($sanitizedPayload['actor_identifier'])
        ) {
            return false;
        }

        $apiKey = (string) config('services.audit.api_key', '');
        $timeout = max(0.2, (float) config('services.audit.timeout', 1.5));

        try {
            $response = Http::connectTimeout(0.5)
                ->timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'X-Service-Key' => $apiKey,
                ])
                ->post($baseUrl.'/api/v1/events', $sanitizedPayload);

            if (! $response->successful()) {
                Log::warning('Audit & Analytics Service menolak atau gagal memproses event.', [
                    'event_type' => $eventType,
                    'status' => $response->status(),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Audit & Analytics Service tidak dapat dihubungi (fault-tolerant fallback): '.$e->getMessage(), [
                'event_type' => $eventType,
            ]);

            return false;
        }
    }

    /**
     * Hapus seluruh field isi pesan/kata sandi secara rekursif (Strict Privacy Guard).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            $normalizedKey = strtolower(trim((string) $key));
            if (in_array($normalizedKey, self::FORBIDDEN_SENSITIVE_KEYS, true)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->sanitizePayload($value) : $value;
        }

        return $clean;
    }
}
