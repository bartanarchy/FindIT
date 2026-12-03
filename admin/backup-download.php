<?php
// Manual extra: an admin downloads a backup file from Supabase Storage to their own computer.
// Nothing is stored locally by the system itself; the file is streamed and the temp copy removed.
require_once dirname(__DIR__) . '/app/helpers/auth.php';
require_once dirname(__DIR__) . '/app/helpers/ui.php';
require_once dirname(__DIR__) . '/app/helpers/backup_ui.php';

requireRole('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
    fiFlash('danger', 'The form expired. Please try again.');
    header('Location: backups.php#restore');
    exit;
}

$kind = (string) ($_POST['kind'] ?? '');
$name = (string) ($_POST['name'] ?? '');
$tmp = null;

try {
    // Only a file that really is in our own list can be downloaded.
    $found = null;
    foreach (RestoreManager::candidates() as $c) {
        if ($c['kind'] === $kind && $c['name'] === $name && $c['source'] === 'remote') {
            $found = $c;
            break;
        }
    }
    if ($found === null) {
        throw new RuntimeException('That backup file is not in Supabase Storage any more.');
    }

    @set_time_limit(0);
    $driver = RemoteFactory::create();
    $tmp = BackupConfig::dir('tmp') . '/download_' . bin2hex(random_bytes(6)) . '.dump';
    $driver->download($name, $kind, $tmp);

    BackupStore::log('backup', 'info', 'backup_downloaded', ['file' => $kind . '/' . $name, 'by' => fiAdminLabel()]);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($tmp));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($tmp);
} catch (Throwable $e) {
    error_log('[FindIT] Backup download failed: ' . $e->getMessage());
    if ($tmp === null) {
        fiFlash('danger', $e->getMessage());
        header('Location: backups.php#restore');
    }
} finally {
    if ($tmp !== null) {
        @unlink($tmp);
    }
}
exit;
