<?php
// Small helpers used by many pages.
declare(strict_types=1);

/** Escape text before printing it into HTML (stops XSS). */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Send the browser to another page and stop. */
function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

/** Save a one-time message to show on the next page. Types: success, danger, warning, info. */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** Get and clear the waiting flash messages. */
function take_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/** Send a JSON answer (used by the AJAX endpoints and the worker) and stop. */
function json_response(int $status, array $data, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Random version-4 UUID, made in PHP so we know the asset's storage path before we upload it. */
function uuid_v4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function is_uuid(string $value): bool
{
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
}

/** Make an uploaded file name safe to store: no folders, no odd characters, sensible length. */
function safe_filename(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name) ?? 'file';
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? '', ' ._-');
    if ($name === '') {
        $name = 'file';
    }
    if (strlen($name) > 120) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $name = substr($name, 0, 110) . ($ext !== '' ? '.' . substr($ext, 0, 8) : '');
    }
    return $name;
}

function human_size(int $bytes): string
{
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 1) . ' MB';
    }
    return $bytes >= 1024 ? round($bytes / 1024) . ' KB' : $bytes . ' B';
}

/** Short readable date for tables, e.g. "Dec 13, 3:04 PM" (UTC). */
function short_time(?string $timestamp): string
{
    if (!$timestamp) {
        return '';
    }
    return date('M j, g:i A', strtotime($timestamp));
}
