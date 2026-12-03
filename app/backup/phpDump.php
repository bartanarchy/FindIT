<?php

/**
 * Backup and restore WITHOUT pg_dump / pg_restore (pure PHP + PDO).
 *
 * Why it exists: shared hosting (and managed databases such as Supabase) do not give you
 * pg_dump, shell access or the right to create databases. This engine only needs PHP's
 * pdo_pgsql extension, the same thing the website itself uses.
 *
 * A backup file (.dump, starts with the text FIDUMP1) holds:
 *   - the structure of every table in the "public" schema (columns, keys, indexes, sequences),
 *     so the tables can be recreated if they were deleted;
 *   - every row, copied from ONE consistent snapshot of the database;
 *   - the current value of every sequence (so new ids continue where they stopped);
 *   - an end marker with the row counts, so a half-written file can never pass as a backup.
 *
 * The file is compressed and encrypted (AES-256-GCM) in frames, with a key derived from
 * APP_ENC_KEY. The encrypted columns inside the database stay encrypted twice over.
 * Without the same APP_ENC_KEY a backup file cannot be read, so keep that key safe offline.
 *
 * File layout:  "FIDUMP1\n"  then repeated frames:  uint32 length | iv(12) | tag(16) | ciphertext
 * Each frame is gzcompress()ed JSON lines. The frame number is bound into the
 * authentication tag, so frames cannot be removed, repeated or reordered unnoticed.
 */
final class PhpDump
{
    public const MAGIC = "FIDUMP1\n";

    private const AAD = 'FIDUMP1|';
    private const FRAME_BYTES = 262144;
    private const MAX_FRAME = 536870912;
    private const ROWS_PER_FETCH = 300;
    private const ROWS_PER_FETCH_BINARY = 5;
    /** A single "rows" record is kept around this size, so reading a backup needs little memory. */
    private const RECORD_BYTES = 1048576;

    // ======================================================================
    //  Small helpers
    // ======================================================================

    public static function isPhpFormat(string $file): bool
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = (string) fread($handle, strlen(self::MAGIC));
        fclose($handle);
        return $head === self::MAGIC;
    }

    private static function q(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private static function key(): string
    {
        $raw = BackupConfig::env('APP_ENC_KEY');
        if (strpos($raw, 'base64:') === 0) {
            $raw = substr($raw, 7);
        }

        $key = $raw === '' ? false : base64_decode($raw, true);
        if ($key === false || strlen($key) !== 32) {
            throw new BackupFailure('APP_ENC_KEY is missing or invalid in .env, so the backup file cannot be encrypted or read.', 'NO_KEY');
        }

        return hash_hkdf('sha256', $key, 32, 'findit:backup-file:v1');
    }

    public static function connect(?string $database = null, string $role = 'backup'): PDO
    {
        $creds = BackupConfig::creds($role);

        return new PDO(
            BackupConfig::dsn($database ?? BackupConfig::dbName()),
            $creds['user'],
            $creds['pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 15,
            ]
        );
    }

    /** A database error without its DETAIL line (that line can contain row values). */
    public static function safeError(Throwable $e): string
    {
        $text = $e->getMessage();
        $text = preg_replace('/\s*(DETAIL|CONTEXT|HINT):.*$/s', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        return strlen($text) > 300 ? substr($text, 0, 300) . '...' : $text;
    }

    // ======================================================================
    //  Reading the structure of the database
    // ======================================================================

    /** @return array{server:string,tables:array<int,array>,sequences:array<int,array>} */
    private static function readSchema(PDO $pdo): array
    {
        $server = (string) $pdo->query('SHOW server_version')->fetchColumn();

        $tables = [];
        $list = $pdo->query(
            "SELECT c.oid::bigint AS oid, c.relname FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relname NOT IN ('backup_history', 'restore_history') ORDER BY c.relname"
        )->fetchAll();

        $colStmt = $pdo->prepare(
            "SELECT a.attname AS n, format_type(a.atttypid, a.atttypmod) AS t, a.attnotnull AS nn,
                    pg_get_expr(d.adbin, d.adrelid) AS def, a.attidentity AS idn, a.attgenerated AS gen,
                    (a.atttypid = 'bytea'::regtype) AS b
             FROM pg_attribute a
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             WHERE a.attrelid = CAST(:oid AS oid) AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum"
        );
        $conStmt = $pdo->prepare(
            "SELECT k.conname AS name, k.contype AS kind, pg_get_constraintdef(k.oid) AS def,
                    (SELECT r.relname FROM pg_class r WHERE r.oid = k.confrelid) AS ref
             FROM pg_constraint k
             WHERE k.conrelid = CAST(:oid AS oid) AND k.contype IN ('p', 'u', 'c', 'f', 'x')
             ORDER BY k.conname"
        );
        $idxStmt = $pdo->prepare(
            "SELECT i.indexname AS name, i.indexdef AS def FROM pg_indexes i
             WHERE i.schemaname = 'public' AND i.tablename = :tbl
               AND NOT EXISTS (
                   SELECT 1 FROM pg_constraint k
                   WHERE k.conrelid = CAST(:oid AS oid) AND k.conname = i.indexname AND k.contype IN ('p', 'u', 'x'))
             ORDER BY i.indexname"
        );

        foreach ($list as $row) {
            $oid = (string) $row['oid'];

            $colStmt->execute(['oid' => $oid]);
            $columns = [];
            foreach ($colStmt->fetchAll() as $c) {
                $columns[] = [
                    'n' => (string) $c['n'],
                    't' => (string) $c['t'],
                    'nn' => (bool) $c['nn'],
                    'def' => $c['def'] === null ? null : (string) $c['def'],
                    'idn' => (string) $c['idn'],
                    'gen' => (string) $c['gen'],
                    'b' => (bool) $c['b'],
                ];
            }

            $conStmt->execute(['oid' => $oid]);
            $constraints = [];
            foreach ($conStmt->fetchAll() as $k) {
                $constraints[] = ['name' => (string) $k['name'], 'kind' => (string) $k['kind'], 'def' => (string) $k['def'], 'ref' => $k['ref'] === null ? null : (string) $k['ref']];
            }

            $idxStmt->execute(['tbl' => (string) $row['relname'], 'oid' => $oid]);
            $indexes = [];
            foreach ($idxStmt->fetchAll() as $i) {
                $indexes[] = ['name' => (string) $i['name'], 'def' => (string) $i['def']];
            }

            $tables[] = ['name' => (string) $row['relname'], 'columns' => $columns, 'constraints' => $constraints, 'indexes' => $indexes];
        }

        $owners = [];
        $own = $pdo->query(
            "SELECT sc.relname AS seq, d.deptype AS dep, tc.relname AS tbl, a.attname AS col
             FROM pg_depend d
             JOIN pg_class sc ON sc.oid = d.objid AND sc.relkind = 'S'
             JOIN pg_namespace sn ON sn.oid = sc.relnamespace AND sn.nspname = 'public'
             JOIN pg_class tc ON tc.oid = d.refobjid
             JOIN pg_attribute a ON a.attrelid = d.refobjid AND a.attnum = d.refobjsubid
             WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')"
        )->fetchAll();
        foreach ($own as $o) {
            $owners[(string) $o['seq']] = ['kind' => (string) $o['dep'], 'tbl' => (string) $o['tbl'], 'col' => (string) $o['col']];
        }

        $sequences = [];
        $seqRows = $pdo->query(
            "SELECT sequencename AS name, data_type::text AS type, start_value::text AS start, min_value::text AS min,
                    max_value::text AS max, increment_by::text AS inc, cycle, cache_size::text AS cache
             FROM pg_sequences WHERE schemaname = 'public' ORDER BY sequencename"
        )->fetchAll();
        foreach ($seqRows as $s) {
            $owner = $owners[(string) $s['name']] ?? null;
            $sequences[] = [
                'name' => (string) $s['name'],
                'type' => (string) $s['type'],
                'start' => (string) $s['start'],
                'min' => (string) $s['min'],
                'max' => (string) $s['max'],
                'inc' => (string) $s['inc'],
                'cycle' => (bool) $s['cycle'],
                'cache' => (string) $s['cache'],
                'kind' => $owner['kind'] ?? '',
                'tbl' => $owner['tbl'] ?? null,
                'col' => $owner['col'] ?? null,
            ];
        }

        return ['server' => $server, 'tables' => self::sortByDependency($tables), 'sequences' => $sequences];
    }

    /** Tables that others point to (foreign keys) come first, so rows can be inserted in file order. */
    private static function sortByDependency(array $tables): array
    {
        $byName = [];
        $needs = [];
        foreach ($tables as $t) {
            $byName[$t['name']] = $t;
            $needs[$t['name']] = [];
        }
        foreach ($tables as $t) {
            foreach ($t['constraints'] as $k) {
                if ($k['kind'] === 'f' && $k['ref'] !== null && $k['ref'] !== $t['name'] && isset($byName[$k['ref']])) {
                    $needs[$t['name']][$k['ref']] = true;
                }
            }
        }

        $sorted = [];
        $done = [];
        while (count($sorted) < count($tables)) {
            $progress = false;
            foreach ($byName as $name => $t) {
                if (isset($done[$name])) {
                    continue;
                }
                if (array_diff_key($needs[$name], $done) === []) {
                    $sorted[] = $t;
                    $done[$name] = true;
                    $progress = true;
                }
            }
            if (!$progress) {
                // Circular references: keep the rest in name order (restore reports a clear error if it matters).
                foreach ($byName as $name => $t) {
                    if (!isset($done[$name])) {
                        $sorted[] = $t;
                        $done[$name] = true;
                    }
                }
            }
        }

        return $sorted;
    }

    /** Columns whose values are stored in the file (generated columns are recalculated by PostgreSQL). */
    private static function dataColumns(array $table): array
    {
        return array_values(array_filter($table['columns'], static fn($c) => ($c['gen'] ?? '') !== 's'));
    }

    // ======================================================================
    //  Writing a backup
    // ======================================================================

    /**
     * Write a backup of the "public" schema into $target.
     *
     * @return array{tables:int,counts:array<string,int>}
     */
    public static function write(PDO $pdo, string $target): array
    {
        $key = self::key();
        $handle = @fopen($target, 'wb');
        if ($handle === false) {
            throw new BackupFailure('The backup file could not be created.', 'FILESYSTEM');
        }

        $writer = new PhpDumpWriter($handle, $key, self::AAD, self::FRAME_BYTES);
        $started = false;

        try {
            fwrite($handle, self::MAGIC);

            // One snapshot for everything: all tables are copied as they were at the same moment.
            $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $started = true;
            $pdo->exec("SET LOCAL datestyle = 'ISO, YMD'");
            $pdo->exec("SET LOCAL intervalstyle = 'postgres'");
            $pdo->exec('SET LOCAL extra_float_digits = 3');
            $pdo->exec("SET LOCAL timezone = 'UTC'");

            $schema = self::readSchema($pdo);
            if (!$schema['tables']) {
                throw new BackupFailure('The database has no tables to back up.', 'EMPTY');
            }

            $writer->line([
                'k' => 'header',
                'format' => 'findit-php',
                'version' => 1,
                'created_at' => date('c'),
                'database' => BackupConfig::dbName(),
                'server' => $schema['server'],
                'tables' => $schema['tables'],
                'sequences' => $schema['sequences'],
            ]);

            $counts = [];
            foreach ($schema['tables'] as $table) {
                $counts[$table['name']] = self::dumpTable($pdo, $writer, $table);
            }

            $seqValues = [];
            $values = $pdo->query("SELECT sequencename AS name, last_value::text AS last FROM pg_sequences WHERE schemaname = 'public'")->fetchAll();
            foreach ($values as $v) {
                $seqValues[(string) $v['name']] = $v['last'] === null ? null : (string) $v['last'];
            }
            $writer->line(['k' => 'seqvals', 'v' => $seqValues]);

            $writer->line(['k' => 'end', 'counts' => $counts, 'rows' => array_sum($counts)]);
            $writer->flush();

            $pdo->exec('COMMIT');
            $started = false;
        } catch (Throwable $e) {
            if ($started) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable $ignored) {
                }
            }
            fclose($handle);
            @unlink($target);
            throw $e;
        }

        if (!fclose($handle)) {
            @unlink($target);
            throw new BackupFailure('The backup file could not be written completely (is the disk full?).', 'FILESYSTEM');
        }

        return ['tables' => count($schema['tables']), 'counts' => $counts];
    }

    private static function dumpTable(PDO $pdo, PhpDumpWriter $writer, array $table): int
    {
        $select = [];
        $binary = false;
        foreach (self::dataColumns($table) as $c) {
            $name = self::q($c['n']);
            if ($c['b']) {
                $binary = true;
                $select[] = "replace(encode($name, 'base64'), chr(10), '')";
            } else {
                $select[] = "$name::text";
            }
        }

        $batch = $binary ? self::ROWS_PER_FETCH_BINARY : self::ROWS_PER_FETCH;
        $count = 0;

        $pdo->exec('DECLARE fidump_cursor NO SCROLL CURSOR FOR SELECT ' . implode(', ', $select) . ' FROM public.' . self::q($table['name']));
        try {
            while (true) {
                $rows = $pdo->query('FETCH FORWARD ' . $batch . ' FROM fidump_cursor')->fetchAll(PDO::FETCH_NUM);
                if (!$rows) {
                    break;
                }
                // Keep every record small: a few photos can add up to many megabytes.
                $group = [];
                $size = 0;
                foreach ($rows as $row) {
                    $group[] = $row;
                    foreach ($row as $value) {
                        $size += $value === null ? 1 : strlen($value);
                    }
                    if ($size >= self::RECORD_BYTES) {
                        $writer->line(['k' => 'rows', 't' => $table['name'], 'r' => $group]);
                        $group = [];
                        $size = 0;
                    }
                }
                if ($group) {
                    $writer->line(['k' => 'rows', 't' => $table['name'], 'r' => $group]);
                }
                $count += count($rows);
            }
        } finally {
            $pdo->exec('CLOSE fidump_cursor');
        }

        return $count;
    }

    // ======================================================================
    //  Reading and checking a backup
    // ======================================================================

    /** Yields every record of the file, decrypting frame by frame. */
    private static function records(string $file): Generator
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new BackupFailure('The backup file could not be opened.', 'FILESYSTEM');
        }

        try {
            if (fread($handle, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new BackupFailure('The file is not a FindIT backup.', 'FORMAT');
            }

            $key = self::key();
            $index = 0;

            while (true) {
                $lenBytes = fread($handle, 4);
                if ($lenBytes === '' || $lenBytes === false) {
                    break;
                }
                if (strlen($lenBytes) !== 4) {
                    throw new BackupFailure('The backup file is cut off (incomplete).', 'TRUNCATED');
                }

                $length = (int) unpack('N', $lenBytes)[1];
                if ($length < 29 || $length > self::MAX_FRAME) {
                    throw new BackupFailure('The backup file is damaged.', 'CORRUPT');
                }

                $body = '';
                while (strlen($body) < $length) {
                    $chunk = fread($handle, $length - strlen($body));
                    if ($chunk === '' || $chunk === false) {
                        throw new BackupFailure('The backup file is cut off (incomplete).', 'TRUNCATED');
                    }
                    $body .= $chunk;
                }

                $plain = openssl_decrypt(
                    substr($body, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                    substr($body, 0, 12), substr($body, 12, 16), self::AAD . $index
                );
                if ($plain === false) {
                    throw new BackupFailure('The backup could not be decrypted. Either APP_ENC_KEY is not the key used for this backup, or the file is damaged.', 'DECRYPT');
                }

                $raw = @gzuncompress($plain);
                if ($raw === false) {
                    throw new BackupFailure('The backup file is damaged (cannot be decompressed).', 'CORRUPT');
                }

                unset($body, $plain);

                // Walk through the lines without making a second copy of the whole frame.
                $offset = 0;
                $total = strlen($raw);
                while ($offset < $total) {
                    $eol = strpos($raw, "\n", $offset);
                    if ($eol === false) {
                        $eol = $total;
                    }
                    $line = substr($raw, $offset, $eol - $offset);
                    $offset = $eol + 1;
                    if ($line === '') {
                        continue;
                    }
                    try {
                        $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException $e) {
                        throw new BackupFailure('The backup file is damaged (unreadable record).', 'CORRUPT');
                    }
                    unset($line);
                    yield $record;
                }
                unset($raw);

                $index++;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read the whole file once (decrypting everything) and check it is complete.
     *
     * @return array{header:array,seqvals:array,counts:array<string,int>}
     * @throws BackupFailure
     */
    public static function inspect(string $file): array
    {
        $header = null;
        $seqvals = [];
        $end = null;
        $counts = [];
        $tables = [];

        foreach (self::records($file) as $rec) {
            if ($end !== null) {
                throw new BackupFailure('The backup file has extra data after its end marker.', 'CORRUPT');
            }

            switch ($rec['k'] ?? '') {
                case 'header':
                    if ($header !== null) {
                        throw new BackupFailure('The backup file is damaged (two headers).', 'CORRUPT');
                    }
                    $header = $rec;
                    foreach ($rec['tables'] ?? [] as $t) {
                        $tables[$t['name']] = count(self::dataColumns($t));
                        $counts[$t['name']] = 0;
                    }
                    break;

                case 'rows':
                    if ($header === null || !isset($tables[$rec['t'] ?? ''])) {
                        throw new BackupFailure('The backup file is damaged (rows without a table).', 'CORRUPT');
                    }
                    foreach ($rec['r'] as $row) {
                        if (!is_array($row) || count($row) !== $tables[$rec['t']]) {
                            throw new BackupFailure('The backup file is damaged (a row has the wrong number of columns).', 'CORRUPT');
                        }
                    }
                    $counts[$rec['t']] += count($rec['r']);
                    break;

                case 'seqvals':
                    $seqvals = is_array($rec['v'] ?? null) ? $rec['v'] : [];
                    break;

                case 'end':
                    $end = $rec;
                    break;

                default:
                    throw new BackupFailure('The backup file contains an unknown record.', 'CORRUPT');
            }
        }

        if ($header === null) {
            throw new BackupFailure('The backup file is empty.', 'CORRUPT');
        }
        if ($end === null) {
            throw new BackupFailure('The backup file is incomplete: its end marker is missing.', 'TRUNCATED');
        }
        foreach ($counts as $name => $n) {
            if ((int) ($end['counts'][$name] ?? -1) !== $n) {
                throw new BackupFailure('The row count of table "' . $name . '" does not match the end marker.', 'CORRUPT');
            }
        }

        return ['header' => $header, 'seqvals' => $seqvals, 'counts' => $counts];
    }

    /**
     * Same answer shape as BackupManager::validateDump().
     *
     * @return array{ok:bool,message:string,tables:string[],missing:string[]}
     */
    public static function validate(string $file): array
    {
        try {
            $info = self::inspect($file);
        } catch (BackupFailure $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'tables' => [], 'missing' => []];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'The backup file could not be read.', 'tables' => [], 'missing' => []];
        }

        $tables = array_keys($info['counts']);
        $missing = array_values(array_diff(BackupManager::EXPECTED_TABLES, $tables));
        if ($missing) {
            return ['ok' => false, 'message' => 'Missing tables: ' . implode(', ', $missing), 'tables' => $tables, 'missing' => $missing];
        }

        return [
            'ok' => true,
            'message' => count($tables) . ' tables, ' . array_sum($info['counts']) . ' rows, decrypted and complete.',
            'tables' => $tables,
            'missing' => [],
        ];
    }

    // ======================================================================
    //  Restoring a backup
    // ======================================================================

    /**
     * Put the contents of a backup back into the database, all in ONE transaction:
     * if anything goes wrong nothing at all is changed.
     *
     * Tables that still exist keep their structure and get their rows replaced.
     * Tables that were deleted are created again from the structure saved in the backup.
     *
     * @param callable(string,string,string):void $step progress callback (name, status, detail)
     * @return array<string,int> rows per table after the restore
     * @throws BackupFailure
     */
    public static function restore(PDO $pdo, string $file, callable $step): array
    {
        $info = self::inspect($file);
        $header = $info['header'];
        $tables = [];
        foreach ($header['tables'] as $t) {
            $tables[$t['name']] = $t;
        }
        $step('Read the backup file', 'OK', count($tables) . ' tables, ' . array_sum($info['counts']) . ' rows');

        $started = false;

        try {
            $pdo->beginTransaction();
            $started = true;
            $pdo->exec("SET LOCAL lock_timeout = '30s'");
            $pdo->exec("SET LOCAL datestyle = 'ISO, YMD'");
            $pdo->exec("SET LOCAL intervalstyle = 'postgres'");
            $pdo->exec("SET LOCAL timezone = 'UTC'");

            $liveTables = self::liveNames($pdo, 'r');
            $liveSeqs = self::liveNames($pdo, 'S');

            // 1. sequences that belong to a "serial" column, and the tables that are gone
            foreach ($header['sequences'] as $s) {
                if ($s['kind'] !== 'i' && !isset($liveSeqs[$s['name']])) {
                    $pdo->exec(self::createSequenceSql($s));
                }
            }

            $created = [];
            foreach ($tables as $name => $t) {
                if (isset($liveTables[$name])) {
                    self::assertColumnsExist($pdo, $t);
                    continue;
                }
                $pdo->exec(self::createTableSql($t));
                foreach ($t['constraints'] as $k) {
                    if ($k['kind'] !== 'f') {
                        $pdo->exec('ALTER TABLE public.' . self::q($name) . ' ADD CONSTRAINT ' . self::q($k['name']) . ' ' . $k['def']);
                    }
                }
                foreach ($t['indexes'] as $i) {
                    $pdo->exec($i['def']);
                }
                $created[$name] = true;
            }
            foreach ($header['sequences'] as $s) {
                if ($s['kind'] === 'a' && isset($created[(string) $s['tbl']])) {
                    $pdo->exec('ALTER SEQUENCE public.' . self::q($s['name']) . ' OWNED BY public.' . self::q((string) $s['tbl']) . '.' . self::q((string) $s['col']));
                }
            }
            $step(
                'Check the table structure',
                'OK',
                $created ? 'Recreated: ' . implode(', ', array_keys($created)) : 'All tables exist'
            );

            // 2. empty the tables (in one statement, so the links between them are not a problem)
            $pdo->exec('TRUNCATE TABLE ' . implode(', ', array_map(static fn($n) => 'public.' . self::q($n), array_keys($tables))));

            // 3. rows, in the order saved in the file (tables that others point to come first)
            $inserted = 0;
            foreach (self::records($file) as $rec) {
                if (($rec['k'] ?? '') === 'rows') {
                    $inserted += self::insertRows($pdo, $tables[$rec['t']], $rec['r']);
                }
            }
            $step('Copy the rows back', 'OK', $inserted . ' rows');

            // 4. links between tables for tables that were recreated
            foreach ($created as $name => $unused) {
                foreach ($tables[$name]['constraints'] as $k) {
                    if ($k['kind'] === 'f') {
                        $pdo->exec('ALTER TABLE public.' . self::q($name) . ' ADD CONSTRAINT ' . self::q($k['name']) . ' ' . $k['def']);
                    }
                }
            }

            // 5. sequences continue where they stopped
            $seqStmt = $pdo->prepare('SELECT setval(CAST(:seq AS regclass), CAST(:val AS bigint), CAST(:called AS boolean))');
            foreach ($header['sequences'] as $s) {
                $last = $info['seqvals'][$s['name']] ?? null;
                $seqStmt->bindValue('seq', 'public.' . self::q($s['name']));
                $seqStmt->bindValue('val', $last === null ? $s['start'] : $last);
                $seqStmt->bindValue('called', $last === null ? 'false' : 'true');
                $seqStmt->execute();
            }

            // 6. the restored tables must contain exactly what the backup says
            $counts = [];
            foreach ($tables as $name => $unused) {
                $counts[$name] = (int) $pdo->query('SELECT COUNT(*) FROM public.' . self::q($name))->fetchColumn();
                if ($counts[$name] !== (int) $info['counts'][$name]) {
                    throw new BackupFailure('After restoring, table "' . $name . '" has ' . $counts[$name] . ' rows but the backup has ' . $info['counts'][$name] . '. Nothing was changed.', 'COUNT');
                }
            }
            $step('Check the row counts', 'OK', 'Every table matches the backup');

            $pdo->commit();
            $started = false;

            return $counts;
        } catch (BackupFailure $e) {
            if ($started) {
                self::rollback($pdo);
            }
            throw $e;
        } catch (Throwable $e) {
            if ($started) {
                self::rollback($pdo);
            }
            BackupStore::log('restore', 'error', 'php_restore_failed', ['detail' => ProcessRunner::redact(self::safeError($e), BackupManager::secrets())]);
            throw new BackupFailure(
                'The database refused the restore (' . self::safeError($e) . '). Nothing was changed.',
                'RESTORE'
            );
        }
    }

    private static function rollback(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable $ignored) {
        }
    }

    /** @return array<string,true> names of tables ('r') or sequences ('S') in schema public */
    private static function liveNames(PDO $pdo, string $kind): array
    {
        $stmt = $pdo->prepare(
            "SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relkind = :kind"
        );
        $stmt->execute(['kind' => $kind]);
        return array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    private static function assertColumnsExist(PDO $pdo, array $table): void
    {
        $stmt = $pdo->prepare(
            "SELECT a.attname FROM pg_attribute a
             WHERE a.attrelid = CAST(:rel AS regclass) AND a.attnum > 0 AND NOT a.attisdropped"
        );
        $stmt->execute(['rel' => 'public.' . self::q($table['name'])]);
        $live = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);

        foreach (self::dataColumns($table) as $c) {
            if (!isset($live[$c['n']])) {
                throw new BackupFailure(
                    'Table "' . $table['name'] . '" no longer has the column "' . $c['n'] . '" that exists in this backup. '
                    . 'The structure changed after the backup was made. Nothing was changed.',
                    'STRUCTURE'
                );
            }
        }
    }

    private static function number(string $value): string
    {
        if (!preg_match('/\A-?\d{1,20}\z/', $value)) {
            throw new BackupFailure('The backup file is damaged (invalid number).', 'CORRUPT');
        }
        return $value;
    }

    private static function createSequenceSql(array $s): string
    {
        if (!in_array($s['type'], ['smallint', 'integer', 'bigint'], true)) {
            throw new BackupFailure('The backup file is damaged (invalid sequence type).', 'CORRUPT');
        }

        return 'CREATE SEQUENCE public.' . self::q($s['name'])
            . ' AS ' . $s['type']
            . ' INCREMENT BY ' . self::number($s['inc'])
            . ' MINVALUE ' . self::number($s['min'])
            . ' MAXVALUE ' . self::number($s['max'])
            . ' START WITH ' . self::number($s['start'])
            . ' CACHE ' . self::number($s['cache'])
            . ($s['cycle'] ? ' CYCLE' : ' NO CYCLE');
    }

    private static function createTableSql(array $table): string
    {
        $parts = [];
        foreach ($table['columns'] as $c) {
            $sql = self::q($c['n']) . ' ' . $c['t'];
            if ($c['idn'] === 'a') {
                $sql .= ' GENERATED ALWAYS AS IDENTITY';
            } elseif ($c['idn'] === 'd') {
                $sql .= ' GENERATED BY DEFAULT AS IDENTITY';
            } elseif ($c['gen'] === 's') {
                $sql .= ' GENERATED ALWAYS AS (' . $c['def'] . ') STORED';
            } elseif ($c['def'] !== null) {
                $sql .= ' DEFAULT ' . $c['def'];
            }
            if ($c['nn']) {
                $sql .= ' NOT NULL';
            }
            $parts[] = $sql;
        }

        return 'CREATE TABLE public.' . self::q($table['name']) . " (\n  " . implode(",\n  ", $parts) . "\n)";
    }

    private static function insertRows(PDO $pdo, array $table, array $rows): int
    {
        $columns = self::dataColumns($table);
        $names = implode(', ', array_map(static fn($c) => self::q($c['n']), $columns));

        $slots = [];
        $overriding = false;
        foreach ($columns as $c) {
            $slots[] = $c['b'] ? "decode(?, 'base64')" : 'CAST(? AS ' . $c['t'] . ')';
            if ($c['idn'] === 'a') {
                $overriding = true;
            }
        }
        $oneRow = '(' . implode(', ', $slots) . ')';
        $perStatement = max(1, intdiv(30000, max(1, count($columns))));

        $total = 0;
        foreach (array_chunk($rows, $perStatement) as $chunk) {
            $sql = 'INSERT INTO public.' . self::q($table['name']) . ' (' . $names . ')'
                . ($overriding ? ' OVERRIDING SYSTEM VALUE' : '')
                . ' VALUES ' . implode(', ', array_fill(0, count($chunk), $oneRow));

            $params = [];
            foreach ($chunk as $row) {
                foreach ($row as $value) {
                    $params[] = $value;
                }
            }

            $pdo->prepare($sql)->execute($params);
            $total += count($chunk);
        }

        return $total;
    }
}

/** Collects JSON lines, then compresses, encrypts and writes them as numbered frames. */
final class PhpDumpWriter
{
    /** @var resource */
    private $handle;
    private string $key;
    private string $aad;
    private int $limit;
    private int $index = 0;
    private string $buffer = '';

    public function __construct($handle, string $key, string $aad, int $limit)
    {
        $this->handle = $handle;
        $this->key = $key;
        $this->aad = $aad;
        $this->limit = $limit;
    }

    public function line(array $record): void
    {
        $this->buffer .= json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (strlen($this->buffer) >= $this->limit) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffer === '') {
            return;
        }

        $plain = gzcompress($this->buffer, 6);
        $this->buffer = '';
        if ($plain === false) {
            throw new RuntimeException('Compression failed.');
        }

        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, $this->aad . $this->index, 16);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Encryption failed.');
        }

        $body = $iv . $tag . $cipher;
        $frame = pack('N', strlen($body)) . $body;
        if (fwrite($this->handle, $frame) !== strlen($frame)) {
            throw new BackupFailure('The backup file could not be written completely (is the disk full?).', 'FILESYSTEM');
        }

        $this->index++;
    }
}
