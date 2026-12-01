<?php

declare(strict_types=1);

use Skik\AuditAnalytics\AuditServiceApp;
use Skik\AuditAnalytics\Database;

require_once dirname(__DIR__).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'Database.php';
require_once dirname(__DIR__).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'AuditServiceApp.php';

/**
 * Baca variabel environment dari OS atau fallback ke file `.env` proyek saat dijalankan via `php -S`.
 */
function resolveServiceEnv(string $key, string $default = ''): string
{
    $envVal = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    if (is_string($envVal) && trim($envVal) !== '') {
        return trim($envVal);
    }

    $candidateEnvFiles = [
        dirname(__DIR__).DIRECTORY_SEPARATOR.'.env',
        dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'.env',
    ];

    foreach ($candidateEnvFiles as $envFile) {
        if (! is_file($envFile)) {
            continue;
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }

            [$name, $rawValue] = explode('=', $trimmed, 2);
            if (trim($name) === $key) {
                return trim($rawValue, " \t\n\r\0\x0B\"'");
            }
        }
    }

    return $default;
}

/**
 * Ekstrak seluruh HTTP request headers secara portabel pada PHP built-in server.
 *
 * @return array<string, string>
 */
function collectRequestHeaders(): array
{
    $headers = [];

    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }
    }

    foreach ($_SERVER as $key => $value) {
        if (str_starts_with($key, 'HTTP_')) {
            $headerName = str_replace('_', '-', substr($key, 5));
            $headers[$headerName] = (string) $value;
        }
    }

    return $headers;
}

$apiKey = resolveServiceEnv('AUDIT_SERVICE_API_KEY');
$dbPath = resolveServiceEnv('AUDIT_SERVICE_DB_PATH');

$database = new Database($dbPath !== '' ? $dbPath : null);
$app = new AuditServiceApp($database, $apiKey);

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawBody = file_get_contents('php://input');
$decodedBody = [];

if (is_string($rawBody) && trim($rawBody) !== '') {
    $parsed = json_decode($rawBody, true);
    if (is_array($parsed)) {
        $decodedBody = $parsed;
    }
}

$clientIp = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;
$response = $app->handle($method, $requestUri, $_GET, $decodedBody, collectRequestHeaders(), $clientIp);

http_response_code($response['status']);
header('Content-Type: application/json; charset=utf-8');

echo json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
