<?php

/**
 * Remote copy in a private Supabase Storage bucket (HTTPS only, uses PHP's curl extension).
 *
 * .env:
 *   REMOTE_DRIVER=supabase
 *   SUPABASE_SERVICE_KEY=...        service_role / secret key (Project Settings > API Keys). Keep it secret.
 *   SUPABASE_BUCKET=findit-backups  optional; created as a PRIVATE bucket if it does not exist
 *   SUPABASE_URL=https://<ref>.supabase.co   optional; derived from DB_USER (postgres.<ref>) when empty
 *
 * Backup files are uploaded to  <bucket>/daily/<file>.dump  (+ its .sha256). A bucket on the free plan
 * accepts files up to 50 MB by default.
 */
final class SupabaseRemote implements RemoteStorage
{
    private string $url;
    private string $key;
    private string $bucket;

    public function __construct(string $url, string $key, string $bucket)
    {
        $url = rtrim(trim($url), '/');
        $host = (string) parse_url($url, PHP_URL_HOST);
        $scheme = (string) parse_url($url, PHP_URL_SCHEME);
        $local = in_array($host, ['localhost', '127.0.0.1'], true);

        if ($host === '' || ($scheme !== 'https' && !($local && $scheme === 'http'))) {
            throw new RuntimeException('SUPABASE_URL must be an https:// address (for example https://abcdxyz.supabase.co).');
        }
        if ($key === '') {
            throw new RuntimeException('SUPABASE_SERVICE_KEY is not set in .env.');
        }
        if (!preg_match('/\A[a-z0-9][a-z0-9._-]{2,62}\z/', $bucket)) {
            throw new RuntimeException('SUPABASE_BUCKET may only contain lowercase letters, digits, dot, dash and underscore (3-63 characters).');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP curl extension is required for the Supabase remote copy.');
        }

        $this->url = $url;
        $this->key = $key;
        $this->bucket = $bucket;
    }

    public static function fromEnv(): self
    {
        $url = BackupConfig::env('SUPABASE_URL');
        if ($url === '' && preg_match('/\Apostgres\.([a-z0-9]{10,40})\z/', BackupConfig::env('DB_USER'), $m)) {
            $url = 'https://' . $m[1] . '.supabase.co';
        }
        if ($url === '') {
            throw new RuntimeException('SUPABASE_URL is not set in .env.');
        }

        return new self($url, BackupConfig::env('SUPABASE_SERVICE_KEY'), BackupConfig::env('SUPABASE_BUCKET', 'findit-backups'));
    }

    public function name(): string
    {
        return 'supabase';
    }

    public function describe(): string
    {
        return 'Supabase Storage, bucket "' . $this->bucket . '" (' . (string) parse_url($this->url, PHP_URL_HOST) . ')';
    }

    // ------------------------------------------------------------- plumbing

    private function objectPath(string $kind, string $name): string
    {
        return rawurlencode($kind) . '/' . rawurlencode($name);
    }

    /**
     * @param array{json?:array,upload?:string,download?:string,headers?:string[]} $opt
     * @return array{code:int,body:string}
     */
    private function request(string $method, string $path, array $opt = []): array
    {
        $ch = curl_init($this->url . '/storage/v1' . $path);

        $headers = ['apikey: ' . $this->key, 'Expect:'];
        // Old-style keys are JWTs and go in the Authorization header too; new "sb_secret_" keys do not.
        if (strncmp($this->key, 'sb_', 3) !== 0) {
            $headers[] = 'Authorization: Bearer ' . $this->key;
        }
        foreach ($opt['headers'] ?? [] as $h) {
            $headers[] = $h;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);

        $upload = null;
        $out = null;

        if (isset($opt['json'])) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opt['json'], JSON_UNESCAPED_SLASHES));
        }

        if (isset($opt['upload'])) {
            $upload = fopen($opt['upload'], 'rb');
            if ($upload === false) {
                throw new RuntimeException('The local backup file could not be opened.');
            }
            $headers[] = 'Content-Type: application/octet-stream';
            // Streamed from disk (the file is never loaded into memory). curl uploads with PUT by
            // default; CURLOPT_CUSTOMREQUEST above turns it into the POST that Supabase expects.
            curl_setopt($ch, CURLOPT_UPLOAD, true);
            curl_setopt($ch, CURLOPT_INFILESIZE, (int) filesize($opt['upload']));
            curl_setopt($ch, CURLOPT_READFUNCTION, static function ($c, $fp, $len) use ($upload) {
                $data = fread($upload, $len);
                return $data === false ? '' : $data;
            });
        }

        if (isset($opt['download'])) {
            $out = fopen($opt['download'], 'wb');
            if ($out === false) {
                throw new RuntimeException('The download file could not be created.');
            }
            curl_setopt($ch, CURLOPT_FILE, $out);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($ch) !== 0 ? curl_error($ch) : null;
        curl_close($ch);

        if ($upload) {
            fclose($upload);
        }
        if ($out) {
            fclose($out);
        }

        if ($error !== null) {
            if (isset($opt['download'])) {
                @unlink($opt['download']);
            }
            throw new RuntimeException('Could not reach Supabase Storage (' . $error . ').');
        }

        return ['code' => $code, 'body' => is_string($body) ? $body : ''];
    }

    /** Safe, short reason for a failed call. The key is never part of it. */
    private function fail(string $what, array $r): RuntimeException
    {
        $reason = 'HTTP ' . $r['code'];
        if ($r['code'] === 401 || $r['code'] === 403) {
            $reason = 'the key was rejected (check SUPABASE_SERVICE_KEY: it must be the service_role / secret key)';
        } elseif ($r['code'] === 413) {
            $reason = 'the file is larger than the bucket allows (free plan: 50 MB by default)';
        } elseif ($r['code'] === 404) {
            $reason = 'not found';
        } else {
            $data = json_decode($r['body'], true);
            if (is_array($data) && isset($data['message']) && is_string($data['message'])) {
                $reason .= ': ' . substr(preg_replace('/\s+/', ' ', $data['message']) ?? '', 0, 160);
            }
        }

        return new RuntimeException($what . ' failed: ' . $reason . '.');
    }

    private function ensureBucket(): void
    {
        $r = $this->request('GET', '/bucket/' . rawurlencode($this->bucket));
        if ($r['code'] === 200) {
            return;
        }
        if ($r['code'] === 401 || $r['code'] === 403) {
            throw $this->fail('Opening the Supabase bucket', $r);
        }

        $create = $this->request('POST', '/bucket', ['json' => ['id' => $this->bucket, 'name' => $this->bucket, 'public' => false]]);
        if ($create['code'] < 200 || $create['code'] >= 300) {
            // 409 = it was created in the meantime
            if ($create['code'] !== 409) {
                throw $this->fail('Creating the Supabase bucket', $create);
            }
        }
    }

    // ------------------------------------------------------------ interface

    public function upload(string $localPath, string $remoteName, string $kind): void
    {
        RemoteFactory::assertValid($remoteName, $kind);
        $this->ensureBucket();

        $r = $this->request(
            'POST',
            '/object/' . rawurlencode($this->bucket) . '/' . $this->objectPath($kind, $remoteName),
            ['upload' => $localPath, 'headers' => ['x-upsert: true']]
        );
        if ($r['code'] < 200 || $r['code'] >= 300) {
            throw $this->fail('Uploading to Supabase Storage', $r);
        }
    }

    public function stat(string $remoteName, string $kind): ?array
    {
        RemoteFactory::assertValid($remoteName, $kind);

        // Download it again and measure what was really stored (an "uploaded" answer is not proof).
        $tmp = BackupConfig::dir('tmp') . '/remote_check_' . bin2hex(random_bytes(4));
        try {
            $r = $this->request(
                'GET',
                '/object/authenticated/' . rawurlencode($this->bucket) . '/' . $this->objectPath($kind, $remoteName),
                ['download' => $tmp]
            );
            if ($r['code'] === 404 || $r['code'] === 400) {
                return null;
            }
            if ($r['code'] !== 200) {
                throw $this->fail('Checking the copy on Supabase Storage', $r);
            }
            return ['size' => (int) filesize($tmp), 'sha256' => (string) hash_file('sha256', $tmp)];
        } finally {
            @unlink($tmp);
        }
    }

    public function listFiles(string $kind): array
    {
        if (!RemoteFactory::safeKind($kind)) {
            throw new InvalidArgumentException('Invalid backup kind.');
        }

        $r = $this->request('POST', '/object/list/' . rawurlencode($this->bucket), [
            'json' => ['prefix' => $kind, 'limit' => 1000, 'offset' => 0, 'sortBy' => ['column' => 'name', 'order' => 'asc']],
        ]);
        if ($r['code'] === 404) {
            return [];
        }
        if ($r['code'] !== 200) {
            throw $this->fail('Listing the Supabase bucket', $r);
        }

        $files = [];
        foreach ((array) json_decode($r['body'], true) as $item) {
            $name = (string) ($item['name'] ?? '');
            if (!RemoteFactory::safeName($name) || substr($name, -7) === '.sha256') {
                continue;
            }
            $when = (string) ($item['updated_at'] ?? $item['created_at'] ?? '');
            $files[] = [
                'name' => $name,
                'size' => (int) ($item['metadata']['size'] ?? 0),
                'mtime' => $when !== '' ? (int) strtotime($when) : 0,
            ];
        }
        return $files;
    }

    public function download(string $remoteName, string $kind, string $localPath): void
    {
        RemoteFactory::assertValid($remoteName, $kind);

        $tmp = $localPath . '.part';
        $r = $this->request(
            'GET',
            '/object/authenticated/' . rawurlencode($this->bucket) . '/' . $this->objectPath($kind, $remoteName),
            ['download' => $tmp]
        );
        if ($r['code'] !== 200) {
            @unlink($tmp);
            throw $this->fail('Downloading from Supabase Storage', $r);
        }
        if (!@rename($tmp, $localPath)) {
            @unlink($tmp);
            throw new RuntimeException('The downloaded file could not be saved.');
        }
    }

    public function delete(string $remoteName, string $kind): void
    {
        RemoteFactory::assertValid($remoteName, $kind);

        foreach ([$remoteName, $remoteName . '.sha256'] as $name) {
            $r = $this->request('DELETE', '/object/' . rawurlencode($this->bucket) . '/' . $this->objectPath($kind, $name));
            if (($r['code'] < 200 || $r['code'] >= 300) && $r['code'] !== 404 && $r['code'] !== 400) {
                throw $this->fail('Deleting from Supabase Storage', $r);
            }
        }
    }

    public function test(): array
    {
        try {
            $this->ensureBucket();

            $probe = BackupConfig::dir('tmp') . '/remote_probe_' . bin2hex(random_bytes(3));
            file_put_contents($probe, 'ok');
            $path = '/object/' . rawurlencode($this->bucket) . '/daily/' . rawurlencode('.write-test-' . bin2hex(random_bytes(3)));
            try {
                $r = $this->request('POST', $path, ['upload' => $probe, 'headers' => ['x-upsert: true']]);
                if ($r['code'] < 200 || $r['code'] >= 300) {
                    throw $this->fail('Writing a test file to Supabase Storage', $r);
                }
                $this->request('DELETE', $path);
            } finally {
                @unlink($probe);
            }

            return ['ok' => true, 'message' => 'The Supabase bucket "' . $this->bucket . '" is reachable and writable.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
