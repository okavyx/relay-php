<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

function getDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    ensureDataDirs();

    $pdo = new PDO('sqlite:' . RELAY_DB_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);

    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    migrateDb($pdo);
    return $pdo;
}

function migrateDb(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS relay_owner_sessions (
            id            TEXT PRIMARY KEY,
            csrf_token    TEXT NOT NULL,
            created_at    INTEGER NOT NULL,
            last_seen_at  INTEGER NOT NULL,
            expires_at    INTEGER NOT NULL
        );

        CREATE TABLE IF NOT EXISTS relay_auth_lockouts (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            ip         TEXT NOT NULL,
            failed_at  INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_auth_lockouts_ip ON relay_auth_lockouts(ip, failed_at);
        CREATE INDEX IF NOT EXISTS idx_auth_lockouts_time ON relay_auth_lockouts(failed_at);

        CREATE TABLE IF NOT EXISTS relay_sessions (
            id              TEXT PRIMARY KEY,
            pin             TEXT NOT NULL,
            token           TEXT NOT NULL,
            created_at      INTEGER NOT NULL,
            expires_at      INTEGER NOT NULL,
            archive_enabled INTEGER NOT NULL DEFAULT 0,
            archive_id      TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_relay_sessions_exp ON relay_sessions(expires_at);

        CREATE TABLE IF NOT EXISTS relay_snippets (
            id          TEXT PRIMARY KEY,
            session_id  TEXT NOT NULL REFERENCES relay_sessions(id) ON DELETE CASCADE,
            text        TEXT,
            type        TEXT NOT NULL DEFAULT 'text',
            sender      TEXT NOT NULL DEFAULT 'guest',
            burn        INTEGER NOT NULL DEFAULT 0,
            burned_at   INTEGER,
            orig_length INTEGER NOT NULL DEFAULT 0,
            send_hidden INTEGER NOT NULL DEFAULT 0,
            created_at  INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_relay_snippets_session ON relay_snippets(session_id, created_at);

        CREATE TABLE IF NOT EXISTS relay_files (
            id          TEXT PRIMARY KEY,
            session_id  TEXT NOT NULL REFERENCES relay_sessions(id) ON DELETE CASCADE,
            name        TEXT NOT NULL,
            size        INTEGER NOT NULL,
            mime_type   TEXT NOT NULL,
            disk_name   TEXT NOT NULL,
            created_at  INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_relay_files_session ON relay_files(session_id, created_at);

        CREATE TABLE IF NOT EXISTS relay_archives (
            id          TEXT PRIMARY KEY,
            label       TEXT,
            pin         TEXT NOT NULL,
            created_at  INTEGER NOT NULL,
            ended_at    INTEGER
        );
        CREATE INDEX IF NOT EXISTS idx_relay_archives_created ON relay_archives(created_at DESC);

        CREATE TABLE IF NOT EXISTS relay_archive_snippets (
            id          TEXT PRIMARY KEY,
            archive_id  TEXT NOT NULL REFERENCES relay_archives(id) ON DELETE CASCADE,
            text        TEXT NOT NULL,
            type        TEXT NOT NULL DEFAULT 'text',
            created_at  INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_relay_archive_snippets_arc ON relay_archive_snippets(archive_id, created_at);

        CREATE TABLE IF NOT EXISTS relay_pin_attempts (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            ip         TEXT NOT NULL,
            ts         INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_relay_pin_attempts ON relay_pin_attempts(ip, ts);
    ");
}

function unlinkStoredFile(string $diskName): void
{
    $safe = basename($diskName);
    if ($safe === '' || $safe === '.' || $safe === '..') {
        return;
    }
    $path = RELAY_FILES_DIR . '/' . $safe;
    if (is_file($path)) {
        @unlink($path);
    }
}

function pruneExpired(PDO $pdo): void
{
    $now = nowMs();
    $nowSec = time();

    // Find expired share sessions
    $stmt = $pdo->prepare('SELECT id, archive_id FROM relay_sessions WHERE expires_at <= ?');
    $stmt->execute([$now]);
    $expired = $stmt->fetchAll();

    if ($expired) {
        $fileStmt = $pdo->prepare('SELECT disk_name FROM relay_files WHERE session_id = ?');
        $sealStmt = $pdo->prepare('UPDATE relay_archives SET ended_at = ? WHERE id = ? AND ended_at IS NULL');
        $delStmt = $pdo->prepare('DELETE FROM relay_sessions WHERE id = ?');

        foreach ($expired as $row) {
            $fileStmt->execute([$row['id']]);
            foreach ($fileStmt->fetchAll() as $f) {
                unlinkStoredFile((string) $f['disk_name']);
            }
            if (!empty($row['archive_id'])) {
                $sealStmt->execute([$now, $row['archive_id']]);
            }
            $delStmt->execute([$row['id']]);
        }
    }

    // Prune old PIN rate-limit rows (> 2 minutes old)
    $pdo->prepare('DELETE FROM relay_pin_attempts WHERE ts < ?')->execute([$now - 120000]);

    // Prune expired owner sessions & old auth lockout entries
    $pdo->prepare('DELETE FROM relay_owner_sessions WHERE expires_at <= ? OR last_seen_at <= ?')
        ->execute([$nowSec, $nowSec - AUTH_SESSION_IDLE_SEC]);
    $pdo->prepare('DELETE FROM relay_auth_lockouts WHERE failed_at < ?')
        ->execute([$nowSec - AUTH_GLOBAL_WINDOW_SEC]);
}
