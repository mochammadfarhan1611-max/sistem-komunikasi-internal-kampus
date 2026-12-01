<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Skik\AuditAnalytics\AuditServiceApp;
use Skik\AuditAnalytics\Database;

require_once dirname(__DIR__, 2).'/services/audit-analytics-service/src/Database.php';
require_once dirname(__DIR__, 2).'/services/audit-analytics-service/src/AuditServiceApp.php';

class AuditAnalyticsServiceTest extends TestCase
{
    private const SERVICE_KEY = 'unit-test-audit-secret';

    private Database $database;

    private AuditServiceApp $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = new Database(':memory:');
        $this->app = new AuditServiceApp($this->database, self::SERVICE_KEY);
    }

    public function test_health_endpoint_is_public_and_returns_200(): void
    {
        $response = $this->app->handle('GET', '/api/v1/health');

        $this->assertSame(200, $response['status']);
        $this->assertSame('skik-audit-analytics-service', $response['body']['service']);
        $this->assertSame('ok', $response['body']['status']);
        $this->assertSame('connected', $response['body']['database']);
        $this->assertNotEmpty($response['body']['timestamp']);
    }

    public function test_protected_endpoints_without_or_with_invalid_service_key_return_401(): void
    {
        $missingKeyPost = $this->app->handle('POST', '/api/v1/events', [], [
            'event_type' => 'chat.dm_sent',
            'actor_identifier' => '2421400177',
        ], []);

        $wrongKeyGetEvents = $this->app->handle('GET', '/api/v1/events', [], [], [
            'X-Service-Key' => 'kunci-palsu',
        ]);

        $wrongKeySummary = $this->app->handle('GET', '/api/v1/analytics/summary', [], [], [
            'X-Service-Key' => 'kunci-palsu',
        ]);

        $this->assertSame(401, $missingKeyPost['status']);
        $this->assertSame(401, $wrongKeyGetEvents['status']);
        $this->assertSame(401, $wrongKeySummary['status']);
    }

    public function test_post_events_returns_201_and_strips_sensitive_chat_fields(): void
    {
        $response = $this->app->handle(
            'POST',
            '/api/v1/events',
            [],
            [
                'event_type' => 'chat.dm_sent',
                'actor_identifier' => '2421400177',
                'actor_role' => 'Mahasiswa',
                'target_identifier' => '0701098506',
                'channel_type' => 'dm',
                'is_reply' => true,
                'message' => 'ISI_PESAN_RAHASIA_A',
                'body' => 'ISI_PESAN_RAHASIA_B',
                'content' => 'ISI_PESAN_RAHASIA_C',
                'password' => 'SANDI_RAHASIA_D',
                'metadata' => [
                    'client' => 'web',
                    'message' => 'BOCOR_DI_NESTED_METADATA',
                    'content' => 'BOCOR_KONTEN_NESTED',
                    'password' => 'BOCOR_PASSWORD_NESTED',
                ],
            ],
            ['X-Service-Key' => self::SERVICE_KEY],
            '127.0.0.1'
        );

        $this->assertSame(201, $response['status']);
        $this->assertSame('chat.dm_sent', $response['body']['data']['event_type']);
        $this->assertTrue($response['body']['data']['is_reply']);
        $this->assertSame(['client' => 'web'], $response['body']['data']['metadata']);

        $rawRow = $this->database->pdo()->query('SELECT * FROM audit_events LIMIT 1')->fetch();
        $serializedRow = json_encode($rawRow) ?: '';

        $this->assertStringNotContainsString('ISI_PESAN_RAHASIA', $serializedRow);
        $this->assertStringNotContainsString('SANDI_RAHASIA', $serializedRow);
        $this->assertStringNotContainsString('BOCOR_', $serializedRow);
    }

    public function test_analytics_summary_and_events_list_return_accurate_aggregates(): void
    {
        $authHeaders = ['X-Service-Key' => self::SERVICE_KEY];

        $seedEvents = [
            [
                'event_type' => 'auth.login_success',
                'actor_identifier' => '2421400177',
                'actor_role' => 'Mahasiswa',
                'channel_type' => 'auth',
                'created_at' => '2026-12-01 08:10:00',
            ],
            [
                'event_type' => 'chat.dm_sent',
                'actor_identifier' => '2421400177',
                'actor_role' => 'Mahasiswa',
                'target_identifier' => 'unit_baak',
                'channel_type' => 'dm',
                'created_at' => '2026-12-01 08:25:00',
            ],
            [
                'event_type' => 'chat.dm_sent',
                'actor_identifier' => '2421400178',
                'actor_role' => 'Mahasiswa',
                'target_identifier' => 'unit_baak',
                'channel_type' => 'dm',
                'created_at' => '2026-12-01 09:05:00',
            ],
            [
                'event_type' => 'chat.group_sent',
                'actor_identifier' => '0701098506',
                'actor_role' => 'Dosen',
                'target_identifier' => 'group_12',
                'channel_type' => 'group',
                'is_reply' => true,
                'created_at' => '2026-12-01 09:40:00',
            ],
        ];

        foreach ($seedEvents as $ev) {
            $res = $this->app->handle('POST', '/api/v1/events', [], $ev, $authHeaders, '127.0.0.1');
            $this->assertSame(201, $res['status']);
        }

        // Uji GET /api/v1/events dengan filter event_type
        $dmEventsRes = $this->app->handle('GET', '/api/v1/events', [
            'event_type' => 'chat.dm_sent',
            'limit' => 10,
        ], [], $authHeaders);

        $this->assertSame(200, $dmEventsRes['status']);
        $this->assertSame(2, $dmEventsRes['body']['count']);
        $this->assertSame('2421400178', $dmEventsRes['body']['data'][0]['actor_identifier']);

        // Uji GET /api/v1/analytics/summary
        $summaryRes = $this->app->handle('GET', '/api/v1/analytics/summary', [], [], $authHeaders);

        $this->assertSame(200, $summaryRes['status']);
        $summary = $summaryRes['body'];

        $this->assertSame(4, $summary['total_events']);
        $this->assertSame(3, $summary['unique_actors']);
        $this->assertSame(2, $summary['events_by_type']['chat.dm_sent']);
        $this->assertSame(1, $summary['events_by_type']['chat.group_sent']);
        $this->assertSame(1, $summary['events_by_type']['auth.login_success']);
        $this->assertSame(['dm' => 2, 'group' => 1, 'total' => 3], $summary['messages_vs_channel']);
        $this->assertSame('unit_baak', $summary['top_targets'][0]['target_identifier']);
        $this->assertSame(2, $summary['top_targets'][0]['total']);
        $this->assertSame(['08:00' => 2, '09:00' => 2], $summary['hourly_activity']);
    }
}
