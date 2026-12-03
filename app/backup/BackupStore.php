<?php

/**
 * Records of every backup / restore run. They are stored in the Supabase database
 * (tables backup_history and restore_history), so what the admin page shows is exactly
 * what is in Supabase. Plain text logs (logs/backup.log, logs/restore.log) stay as files,
 * for debugging only.
 */
final class BackupStore
{
    private const LOG_MAX_BYTES = 5 * 1024 * 1024;

    public static function newRunId(): string
    {
        return date('Ymd-His') . '-' . bin2hex(random_bytes(2));
    }

    public static function validRunId(string $id): bool
    {
        return preg_match('/\A\d{8}-\d{6}-[a-f0-9]{4}\z/', $id) === 1;
    }

    public static function now(): string
    {
        return date('c');
    }

    // ------------------------------------------------------------ backup runs
    // Stored in Supabase (table backup_history). If the database cannot be reached the record
    // is parked in the outbox folder (inside BACKUP_DIR) and sent on the next successful call, so nothing is lost.

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    private static function ts($value): ?string
    {
        return is_string($value) && $value !== '' && strtotime($value) !== false ? date('c', strtotime($value)) : null;
    }

    /** Save (insert or update) a run record. */
    public static function saveRun(array $run): void
    {
        if (!self::validRunId((string) ($run['id'] ?? ''))) {
            throw new InvalidArgumentException('Invalid run id.');
        }

        try {
            self::writeRun($run);
            self::flushOutbox();
        } catch (Throwable $e) {
            self::park('run', $run, $e);
        }
    }

    private static function writeRun(array $run): void
    {
        $remote = $run['remote'] ?? [];
        $stmt = BackupDb::pdo()->prepare(
            'INSERT INTO public.backup_history
                (id, type, trigger, requested_by, status, engine, file, size_bytes, sha256, validation,
                 remote_status, remote_location, table_counts, message, started_at, finished_at, file_deleted_at, data)
             VALUES
                (:id, :type, :trigger, :by, :status, :engine, :file, :size, :sha, :validation,
                 :rstatus, :rloc, CAST(:counts AS jsonb), :message, :started, :finished, :deleted, CAST(:data AS jsonb))
             ON CONFLICT (id) DO UPDATE SET
                type = EXCLUDED.type, trigger = EXCLUDED.trigger, requested_by = EXCLUDED.requested_by,
                status = EXCLUDED.status, engine = EXCLUDED.engine, file = EXCLUDED.file,
                size_bytes = EXCLUDED.size_bytes, sha256 = EXCLUDED.sha256, validation = EXCLUDED.validation,
                remote_status = EXCLUDED.remote_status, remote_location = EXCLUDED.remote_location,
                table_counts = EXCLUDED.table_counts, message = EXCLUDED.message,
                started_at = EXCLUDED.started_at, finished_at = EXCLUDED.finished_at,
                file_deleted_at = EXCLUDED.file_deleted_at, data = EXCLUDED.data'
        );

        $stmt->execute([
            'id' => (string) $run['id'],
            'type' => (string) ($run['type'] ?? 'manual'),
            'trigger' => isset($run['trigger']) ? (string) $run['trigger'] : null,
            'by' => $run['requested_by'] ?? null,
            'status' => (string) ($run['status'] ?? 'RUNNING'),
            'engine' => $run['engine'] ?? null,
            'file' => $run['file'] ?? null,
            'size' => isset($run['size']) ? (int) $run['size'] : null,
            'sha' => $run['sha256'] ?? null,
            'validation' => $run['validation']['status'] ?? null,
            'rstatus' => $remote['status'] ?? null,
            'rloc' => $remote['location'] ?? null,
            'counts' => isset($run['table_counts']) ? json_encode($run['table_counts']) : null,
            'message' => $run['error'] ?? ($run['validation']['message'] ?? null),
            'started' => self::ts($run['started_at'] ?? null) ?? date('c'),
            'finished' => self::ts($run['finished_at'] ?? null),
            'deleted' => self::ts($run['file_deleted_at'] ?? null),
            'data' => json_encode($run, self::JSON_FLAGS),
        ]);
    }

    public static function loadRun(string $id): ?array
    {
        if (!self::validRunId($id)) {
            return null;
        }
        $stmt = BackupDb::pdo()->prepare('SELECT data FROM public.backup_history WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $data = json_decode((string) $stmt->fetchColumn(), true);
        return is_array($data) ? $data : null;
    }

    /** Newest first. */
    public static function listRuns(int $limit = 300): array
    {
        try {
            self::flushOutboxQuietly();
            $stmt = BackupDb::pdo()->prepare('SELECT data FROM public.backup_history ORDER BY started_at DESC, id DESC LIMIT :n');
            $stmt->bindValue('n', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return array_slice(self::readOutbox('run'), 0, $limit); // database unreachable
        }

        $runs = [];
        foreach ($rows as $json) {
            $data = json_decode((string) $json, true);
            if (is_array($data) && isset($data['id'])) {
                $runs[] = $data;
            }
        }
        return $runs;
    }

    /** Update one run safely (lock the row, reload, change, save). */
    public static function updateRun(string $id, callable $change): ?array
    {
        $run = self::loadRun($id);
        if ($run === null) {
            return null;
        }
        $run = $change($run) ?? $run;
        self::saveRun($run);
        return $run;
    }

    // ------------------------------------------------------ restore records

    public static function saveRestore(array $restore): void
    {
        if (!self::validRunId((string) ($restore['id'] ?? ''))) {
            throw new InvalidArgumentException('Invalid restore id.');
        }

        try {
            self::writeRestore($restore);
            self::flushOutbox();
        } catch (Throwable $e) {
            self::park('restore', $restore, $e);
        }
    }

    private static function writeRestore(array $r): void
    {
        $stmt = BackupDb::pdo()->prepare(
            'INSERT INTO public.restore_history
                (id, mode, status, file, source, requested_by, channel, run_id, old_database, safety_backup,
                 counts, error, started_at, finished_at, data)
             VALUES
                (:id, :mode, :status, :file, :source, :by, :channel, :run, :old, :safety,
                 CAST(:counts AS jsonb), :error, :started, :finished, CAST(:data AS jsonb))
             ON CONFLICT (id) DO UPDATE SET
                mode = EXCLUDED.mode, status = EXCLUDED.status, file = EXCLUDED.file, source = EXCLUDED.source,
                requested_by = EXCLUDED.requested_by, channel = EXCLUDED.channel, run_id = EXCLUDED.run_id,
                old_database = EXCLUDED.old_database, safety_backup = EXCLUDED.safety_backup,
                counts = EXCLUDED.counts, error = EXCLUDED.error,
                started_at = EXCLUDED.started_at, finished_at = EXCLUDED.finished_at, data = EXCLUDED.data'
        );

        $stmt->execute([
            'id' => (string) $r['id'],
            'mode' => (string) ($r['mode'] ?? 'main'),
            'status' => (string) ($r['status'] ?? 'RUNNING'),
            'file' => $r['file'] ?? null,
            'source' => $r['source'] ?? null,
            'by' => $r['requested_by'] ?? null,
            'channel' => $r['channel'] ?? null,
            'run' => $r['run_id'] ?? null,
            'old' => $r['old_database'] ?? null,
            'safety' => $r['safety_backup'] ?? null,
            'counts' => isset($r['counts']) ? json_encode($r['counts']) : null,
            'error' => $r['error'] ?? null,
            'started' => self::ts($r['started_at'] ?? null) ?? date('c'),
            'finished' => self::ts($r['finished_at'] ?? null),
            'data' => json_encode($r, self::JSON_FLAGS),
        ]);
    }

    /** Newest first. */
    public static function listRestores(int $limit = 50): array
    {
        try {
            self::flushOutboxQuietly();
            $stmt = BackupDb::pdo()->prepare('SELECT data FROM public.restore_history ORDER BY started_at DESC, id DESC LIMIT :n');
            $stmt->bindValue('n', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return array_slice(self::readOutbox('restore'), 0, $limit); // database unreachable
        }

        $items = [];
        foreach ($rows as $json) {
            $data = json_decode((string) $json, true);
            if (is_array($data) && isset($data['id'])) {
                $items[] = $data;
            }
        }
        return $items;
    }

    // ------------------------------------------------------------- outbox

    /** Database unreachable: keep the record in a file until it can be sent. */
    private static function park(string $kind, array $record, Throwable $e): void
    {
        error_log('[FindIT] Backup history could not be saved to the database: ' . $e->getMessage());

        try {
            $file = BackupConfig::dir('outbox') . '/' . $kind . '_' . $record['id'] . '.json';
            file_put_contents($file, json_encode($record, self::JSON_FLAGS), LOCK_EX);
            @chmod($file, 0600);
        } catch (Throwable $inner) {
            error_log('[FindIT] Backup history outbox failed: ' . $inner->getMessage());
        }
    }

    private static function flushOutbox(): void
    {
        foreach (glob(BackupConfig::dir('outbox') . '/*.json') ?: [] as $file) {
            $record = json_decode((string) @file_get_contents($file), true);
            if (!is_array($record) || !self::validRunId((string) ($record['id'] ?? ''))) {
                @unlink($file);
                continue;
            }
            // The database copy may be newer than the parked one: only add what is missing.
            $isRun = strncmp(basename($file), 'run_', 4) === 0;
            $table = $isRun ? 'backup_history' : 'restore_history';
            $has = BackupDb::pdo()->prepare('SELECT 1 FROM public.' . $table . ' WHERE id = :id');
            $has->execute(['id' => $record['id']]);
            if (!$has->fetchColumn()) {
                $isRun ? self::writeRun($record) : self::writeRestore($record);
            }
            @unlink($file);
        }
    }

    /** Records waiting in the outbox (newest first), used when the database cannot be read. */
    private static function readOutbox(string $kind): array
    {
        $files = glob(BackupConfig::dir('outbox') . '/' . $kind . '_*.json') ?: [];
        rsort($files, SORT_STRING);
        $out = [];
        foreach ($files as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (is_array($data) && isset($data['id'])) {
                $out[] = $data;
            }
        }
        return $out;
    }

    private static function flushOutboxQuietly(): void
    {
        try {
            self::flushOutbox();
        } catch (Throwable $e) {
            // reading must still work
        }
    }

    /** Append one JSON line to logs/<channel>.log. Never throws. */
    public static function log(string $channel, string $level, string $event, array $context = []): void
    {
        try {
            if (!in_array($channel, ['backup', 'restore'], true)) {
                return;
            }

            $file = BackupConfig::dir('logs') . '/' . $channel . '.log';

            clearstatcache(true, $file);
            if (is_file($file) && filesize($file) > self::LOG_MAX_BYTES) {
                @rename($file, $file . '.1');
            }

            $line = json_encode(
                ['time' => date('c'), 'pid' => getmypid(), 'level' => $level, 'event' => $event] + $context,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );

            file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (Throwable $e) {
            error_log('[FindIT] Backup log write failed: ' . $e->getMessage());
        }
    }
}
