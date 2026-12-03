<?php

/**
 * Connection to the Supabase database for the backup HISTORY tables
 * (backup_history, restore_history). Separate from config/config.php on purpose:
 * the backup system must not depend on the website's own connection.
 */
final class BackupDb
{
    /** Tables that hold history. They are never dumped and never touched by a restore. */
    public const HISTORY_TABLES = ['backup_history', 'restore_history'];

    private static ?PDO $pdo = null;
    private static bool $ready = false;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $creds = BackupConfig::creds('backup');
            self::$pdo = new PDO(
                BackupConfig::dsn(BackupConfig::dbName()),
                $creds['user'],
                $creds['pass'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => 10,
                ]
            );
        }

        if (!self::$ready) {
            self::ensureSchema(self::$pdo);
            self::$ready = true;
        }

        return self::$pdo;
    }

    /** Create the history tables when they do not exist yet (same SQL as migration 012). */
    private static function ensureSchema(PDO $pdo): void
    {
        $exists = $pdo->query("SELECT to_regclass('public.backup_history') IS NOT NULL AND to_regclass('public.restore_history') IS NOT NULL")->fetchColumn();
        if ($exists) {
            return;
        }

        $sql = (string) @file_get_contents(dirname(__DIR__, 2) . '/database/migrations/012_backup_history.sql');
        if ($sql === '') {
            throw new RuntimeException('database my sql is missing.');
        }

        // Only the statements; the file's comments are removed first.
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $pdo->exec($statement);
        }
    }

    /** Timestamp text from PostgreSQL -> ISO-8601 (what the rest of the code expects). */
    public static function iso(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $t = strtotime($value);
        return $t === false ? $value : date('c', $t);
    }
}
