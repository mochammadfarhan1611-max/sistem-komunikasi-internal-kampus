<?php

declare(strict_types=1);

namespace Skik\AuditAnalytics;

use PDO;

class Database
{
    private PDO $pdo;

    private string $resolvedPath;

    public function __construct(?string $databasePath = null)
    {
        $defaultPath = dirname(__DIR__).DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'audit.sqlite';
        $this->resolvedPath = ($databasePath !== null && trim($databasePath) !== '')
            ? trim($databasePath)
            : $defaultPath;

        if ($this->resolvedPath !== ':memory:') {
            $directory = dirname($this->resolvedPath);
            if (! is_dir($directory)) {
                mkdir($directory, 0775, true);
            }
        }

        $this->pdo = new PDO('sqlite:'.$this->resolvedPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($this->resolvedPath !== ':memory:') {
            $this->pdo->exec('PRAGMA journal_mode = WAL;');
            $this->pdo->exec('PRAGMA synchronous = NORMAL;');
        }
        $this->pdo->exec('PRAGMA busy_timeout = 5000;');

        $this->migrate();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function databasePath(): string
    {
        return $this->resolvedPath;
    }

    /**
     * Buat tabel `audit_events` dan indeks analitik secara otomatis bila belum tersedia.
     */
    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS audit_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type TEXT NOT NULL,
                actor_identifier TEXT NOT NULL,
                actor_role TEXT NULL,
                target_identifier TEXT NULL,
                channel_type TEXT NULL,
                is_reply INTEGER NOT NULL DEFAULT 0,
                ip_address TEXT NULL,
                metadata_json TEXT NULL,
                created_at TEXT NOT NULL
            );
        SQL);

        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_events_type ON audit_events(event_type);');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_events_actor ON audit_events(actor_identifier);');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_events_target ON audit_events(target_identifier);');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_events_created_at ON audit_events(created_at);');
    }
}
