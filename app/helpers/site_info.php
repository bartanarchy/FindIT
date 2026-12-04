<?php

/**
 * Public information about the site (team, contact), read straight from .env
 * so the About and Privacy pages work even when the database is down.
 *
 * Optional .env keys:
 *   APP_TEAM_NAME      e.g. "Kelompok PBL JTI"
 *   APP_ADVISOR        e.g. "Nama Dosen Pembimbing"
 *   APP_CONTACT_EMAIL  public contact address
 *   APP_CONTACT_SOCIAL e.g. "Instagram @findit.jti"
 */
function fiSiteInfo(): array
{
    static $info = null;
    if ($info !== null) {
        return $info;
    }

    $env = [];
    $path = dirname(__DIR__, 2) . '/.env';
    if (is_file($path) && is_readable($path)) {
        $parsed = parse_ini_file($path, false, INI_SCANNER_RAW);
        if (is_array($parsed)) {
            $env = $parsed;
        }
    }

    $pick = static function (string $key) use ($env): string {
        return trim((string) ($env[$key] ?? ''), " \t\n\r\0\x0B\"'");
    };

    $contact = $pick('APP_CONTACT_EMAIL');

    $info = [
        'team'    => $pick('APP_TEAM_NAME'),
        'advisor' => $pick('APP_ADVISOR'),
        'email'   => $contact,
        'social'  => $pick('APP_CONTACT_SOCIAL'),
    ];

    return $info;
}
