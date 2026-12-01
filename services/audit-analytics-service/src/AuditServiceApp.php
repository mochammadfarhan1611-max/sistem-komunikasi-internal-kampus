<?php

declare(strict_types=1);

namespace Skik\AuditAnalytics;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

require_once __DIR__.DIRECTORY_SEPARATOR.'Database.php';

class AuditServiceApp
{
    /**
     * Daftar kunci sensitif yang dilarang keras disimpan ke database audit.
     *
     * @var list<string>
     */
    private const FORBIDDEN_KEYS = [
        'message',
        'body',
        'content',
        'password',
    ];

    public function __construct(
        private Database $database,
        private string $apiKey,
    ) {}

    /**
     * Tangani permintaan HTTP REST secara stateless (kompatibel dengan `public/index.php` maupun PHPUnit).
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    public function handle(
        string $method,
        string $uri,
        array $query = [],
        array $body = [],
        array $headers = [],
        ?string $clientIp = null
    ): array {
        $normalizedMethod = strtoupper(trim($method));
        $parsedPath = (string) parse_url($uri, PHP_URL_PATH);
        $path = '/'.trim($parsedPath, '/');

        if ($normalizedMethod === 'GET' && $path === '/api/v1/health') {
            return $this->handleHealth();
        }

        if (! in_array($path, ['/api/v1/events', '/api/v1/analytics/summary'], true)) {
            return [
                'status' => 404,
                'body' => [
                    'error' => 'Not Found',
                    'message' => 'Endpoint tidak ditemukan pada Audit & Analytics Service.',
                ],
            ];
        }

        if (! $this->isAuthorized($headers)) {
            return [
                'status' => 401,
                'body' => [
                    'error' => 'Unauthorized',
                    'message' => 'Header X-Service-Key kosong atau tidak valid.',
                ],
            ];
        }

        if ($path === '/api/v1/events' && $normalizedMethod === 'POST') {
            return $this->handleStoreEvent($body, $clientIp);
        }

        if ($path === '/api/v1/events' && $normalizedMethod === 'GET') {
            return $this->handleListEvents($query);
        }

        if ($path === '/api/v1/analytics/summary' && $normalizedMethod === 'GET') {
            return $this->handleAnalyticsSummary();
        }

        return [
            'status' => 405,
            'body' => [
                'error' => 'Method Not Allowed',
                'message' => 'Metode HTTP tidak didukung untuk endpoint ini.',
            ],
        ];
    }

    /**
     * Endpoint publik `GET /api/v1/health`.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function handleHealth(): array
    {
        $dbStatus = 'disconnected';

        try {
            $check = $this->database->pdo()->query('SELECT 1')->fetchColumn();
            if ((int) $check === 1) {
                $dbStatus = 'connected';
            }
        } catch (\Throwable) {
            $dbStatus = 'error';
        }

        return [
            'status' => $dbStatus === 'connected' ? 200 : 503,
            'body' => [
                'service' => 'skik-audit-analytics-service',
                'status' => $dbStatus === 'connected' ? 'ok' : 'degraded',
                'database' => $dbStatus,
                'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format(DATE_ATOM),
            ],
        ];
    }

    /**
     * Simpan event audit baru (`POST /api/v1/events`) dengan pembersihan ketat field privasi chat/password.
     *
     * @param  array<string, mixed>  $rawPayload
     * @return array{status: int, body: array<string, mixed>}
     */
    private function handleStoreEvent(array $rawPayload, ?string $clientIp): array
    {
        $sanitized = self::stripSensitiveFields($rawPayload);

        $eventType = trim((string) ($sanitized['event_type'] ?? ''));
        $actorIdentifier = trim((string) ($sanitized['actor_identifier'] ?? ''));

        if ($eventType === '' || $actorIdentifier === '') {
            return [
                'status' => 422,
                'body' => [
                    'error' => 'Unprocessable Entity',
                    'message' => 'Field event_type dan actor_identifier wajib diisi.',
                ],
            ];
        }

        $actorRole = $this->nullableTrimmedString($sanitized['actor_role'] ?? null);
        $targetIdentifier = $this->nullableTrimmedString($sanitized['target_identifier'] ?? null);
        $channelType = $this->nullableTrimmedString($sanitized['channel_type'] ?? null);
        $isReply = filter_var($sanitized['is_reply'] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0;
        $ipAddress = $this->nullableTrimmedString($sanitized['ip_address'] ?? $clientIp);

        $rawMetadata = is_array($sanitized['metadata'] ?? null) ? $sanitized['metadata'] : [];
        $reservedTopKeys = [
            'event_type',
            'actor_identifier',
            'actor_role',
            'target_identifier',
            'channel_type',
            'is_reply',
            'ip_address',
            'metadata',
            'created_at',
        ];

        foreach ($sanitized as $key => $value) {
            if (! in_array($key, $reservedTopKeys, true)) {
                $rawMetadata[$key] = $value;
            }
        }

        $cleanMetadata = self::stripSensitiveFields($rawMetadata);
        $metadataJson = $cleanMetadata !== []
            ? (json_encode($cleanMetadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}')
            : null;

        $createdAt = $this->resolveCreatedAt($sanitized['created_at'] ?? null);

        $stmt = $this->database->pdo()->prepare(<<<'SQL'
            INSERT INTO audit_events (
                event_type,
                actor_identifier,
                actor_role,
                target_identifier,
                channel_type,
                is_reply,
                ip_address,
                metadata_json,
                created_at
            ) VALUES (
                :event_type,
                :actor_identifier,
                :actor_role,
                :target_identifier,
                :channel_type,
                :is_reply,
                :ip_address,
                :metadata_json,
                :created_at
            )
        SQL);

        $stmt->execute([
            ':event_type' => $eventType,
            ':actor_identifier' => $actorIdentifier,
            ':actor_role' => $actorRole,
            ':target_identifier' => $targetIdentifier,
            ':channel_type' => $channelType,
            ':is_reply' => $isReply,
            ':ip_address' => $ipAddress,
            ':metadata_json' => $metadataJson,
            ':created_at' => $createdAt,
        ]);

        $insertedId = (int) $this->database->pdo()->lastInsertId();

        return [
            'status' => 201,
            'body' => [
                'message' => 'Audit event recorded.',
                'data' => [
                    'id' => $insertedId,
                    'event_type' => $eventType,
                    'actor_identifier' => $actorIdentifier,
                    'actor_role' => $actorRole,
                    'target_identifier' => $targetIdentifier,
                    'channel_type' => $channelType,
                    'is_reply' => (bool) $isReply,
                    'ip_address' => $ipAddress,
                    'metadata' => $cleanMetadata,
                    'created_at' => $createdAt,
                ],
            ],
        ];
    }

    /**
     * Ambil daftar event terbaru (`GET /api/v1/events`) dengan filter opsional.
     *
     * @param  array<string, mixed>  $query
     * @return array{status: int, body: array<string, mixed>}
     */
    private function handleListEvents(array $query): array
    {
        $eventType = $this->nullableTrimmedString($query['event_type'] ?? null);
        $actorIdentifier = $this->nullableTrimmedString($query['actor_identifier'] ?? null);
        $rawLimit = isset($query['limit']) ? (int) $query['limit'] : 20;
        $limit = max(1, min(100, $rawLimit > 0 ? $rawLimit : 20));

        $conditions = [];
        $bindings = [];

        if ($eventType !== null) {
            $conditions[] = 'event_type = :event_type';
            $bindings[':event_type'] = $eventType;
        }

        if ($actorIdentifier !== null) {
            $conditions[] = 'actor_identifier = :actor_identifier';
            $bindings[':actor_identifier'] = $actorIdentifier;
        }

        $whereSql = $conditions !== [] ? 'WHERE '.implode(' AND ', $conditions) : '';

        $sql = "SELECT id, event_type, actor_identifier, actor_role, target_identifier, channel_type, is_reply, ip_address, metadata_json, created_at
                FROM audit_events
                {$whereSql}
                ORDER BY id DESC
                LIMIT :limit";

        $stmt = $this->database->pdo()->prepare($sql);
        foreach ($bindings as $param => $val) {
            $stmt->bindValue($param, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();
        $formatted = array_map(function (array $row): array {
            $decodedMeta = [];
            if (is_string($row['metadata_json'] ?? null) && $row['metadata_json'] !== '') {
                $parsed = json_decode($row['metadata_json'], true);
                if (is_array($parsed)) {
                    $decodedMeta = $parsed;
                }
            }

            return [
                'id' => (int) $row['id'],
                'event_type' => (string) $row['event_type'],
                'actor_identifier' => (string) $row['actor_identifier'],
                'actor_role' => $row['actor_role'] !== null ? (string) $row['actor_role'] : null,
                'target_identifier' => $row['target_identifier'] !== null ? (string) $row['target_identifier'] : null,
                'channel_type' => $row['channel_type'] !== null ? (string) $row['channel_type'] : null,
                'is_reply' => ((int) $row['is_reply']) === 1,
                'ip_address' => $row['ip_address'] !== null ? (string) $row['ip_address'] : null,
                'metadata' => $decodedMeta,
                'created_at' => (string) $row['created_at'],
            ];
        }, $rows);

        return [
            'status' => 200,
            'body' => [
                'count' => count($formatted),
                'limit' => $limit,
                'data' => $formatted,
            ],
        ];
    }

    /**
     * Rekap analitik agregat (`GET /api/v1/analytics/summary`).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function handleAnalyticsSummary(): array
    {
        $pdo = $this->database->pdo();

        $totalEvents = (int) $pdo->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
        $uniqueActors = (int) $pdo->query('SELECT COUNT(DISTINCT actor_identifier) FROM audit_events')->fetchColumn();

        $byTypeRows = $pdo->query(
            'SELECT event_type, COUNT(*) AS total FROM audit_events GROUP BY event_type ORDER BY total DESC, event_type ASC'
        )->fetchAll();

        $eventsByType = [];
        foreach ($byTypeRows as $row) {
            $eventsByType[(string) $row['event_type']] = (int) $row['total'];
        }

        $dmMessagesCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM audit_events WHERE channel_type = 'dm' OR event_type = 'chat.dm_sent'"
        )->fetchColumn();

        $groupMessagesCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM audit_events WHERE channel_type = 'group' OR event_type = 'chat.group_sent'"
        )->fetchColumn();

        $topTargetRows = $pdo->query(<<<'SQL'
            SELECT target_identifier, COUNT(*) AS total
            FROM audit_events
            WHERE target_identifier IS NOT NULL AND TRIM(target_identifier) != ''
            GROUP BY target_identifier
            ORDER BY total DESC, target_identifier ASC
            LIMIT 5
        SQL)->fetchAll();

        $topTargets = array_map(static fn (array $row): array => [
            'target_identifier' => (string) $row['target_identifier'],
            'total' => (int) $row['total'],
        ], $topTargetRows);

        $hourlyRows = $pdo->query(<<<'SQL'
            SELECT SUBSTR(created_at, 12, 2) AS hour_slot, COUNT(*) AS total
            FROM audit_events
            WHERE LENGTH(created_at) >= 13
            GROUP BY hour_slot
            ORDER BY hour_slot ASC
        SQL)->fetchAll();

        $hourlyActivity = [];
        foreach ($hourlyRows as $row) {
            $slot = trim((string) ($row['hour_slot'] ?? ''));
            if ($slot !== '') {
                $hourlyActivity[$slot.':00'] = (int) $row['total'];
            }
        }

        return [
            'status' => 200,
            'body' => [
                'total_events' => $totalEvents,
                'unique_actors' => $uniqueActors,
                'events_by_type' => $eventsByType,
                'messages_vs_channel' => [
                    'dm' => $dmMessagesCount,
                    'group' => $groupMessagesCount,
                    'total' => $dmMessagesCount + $groupMessagesCount,
                ],
                'top_targets' => $topTargets,
                'hourly_activity' => $hourlyActivity,
            ],
        ];
    }

    /**
     * Hapus secara rekursif seluruh key sensitif (`message`, `body`, `content`, `password`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function stripSensitiveFields(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            $normalizedKey = strtolower(trim((string) $key));
            if (in_array($normalizedKey, self::FORBIDDEN_KEYS, true)) {
                continue;
            }

            $clean[$key] = is_array($value) ? self::stripSensitiveFields($value) : $value;
        }

        return $clean;
    }

    /**
     * Verifikasi header `X-Service-Key` secara timing-safe.
     *
     * @param  array<string, string>  $headers
     */
    private function isAuthorized(array $headers): bool
    {
        $expected = trim($this->apiKey);
        if ($expected === '') {
            return false;
        }

        $provided = '';
        foreach ($headers as $name => $value) {
            if (strtolower(trim((string) $name)) === 'x-service-key') {
                $provided = trim((string) $value);
                break;
            }
        }

        return $provided !== '' && hash_equals($expected, $provided);
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function resolveCreatedAt(mixed $rawCreatedAt): string
    {
        $tz = new DateTimeZone('Asia/Jakarta');

        if (is_string($rawCreatedAt) && trim($rawCreatedAt) !== '') {
            try {
                return (new DateTimeImmutable(trim($rawCreatedAt), $tz))->setTimezone($tz)->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                // Gunakan waktu saat ini jika format tanggal tidak valid
            }
        }

        return (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
    }
}
