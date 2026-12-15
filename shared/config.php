<?php
// Every setting comes from environment variables (12-factor style), so nothing secret is in the code.
// Locally they come from .env through docker-compose. On Cloud Run they come from --env-vars-file
// and Secret Manager (--set-secrets).
declare(strict_types=1);

/** Read a setting, falling back to $default when it's missing or empty. */
function cfg(string $key, string $default = ''): string
{
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : $value;
}

/** LOCAL = Docker Compose on your laptop. CLOUD = Google Cloud Run. */
function env_mode(): string
{
    return strtoupper(cfg('ENV_MODE', 'LOCAL')) === 'CLOUD' ? 'CLOUD' : 'LOCAL';
}

function is_cloud(): bool
{
    return env_mode() === 'CLOUD';
}

/** "simulate" fakes the AI (free, offline, used locally and in tests). "vertex" calls Google Vertex AI. */
function ai_mode(): string
{
    return strtolower(cfg('AI_MODE', is_cloud() ? 'vertex' : 'simulate')) === 'vertex' ? 'vertex' : 'simulate';
}

function max_upload_bytes(): int
{
    return max(1, (int) cfg('MAX_UPLOAD_MB', '15')) * 1024 * 1024;
}

/** Splits "a, b|c" into ['a', 'b', 'c']. Used for model fallback lists. */
function cfg_list(string $key, string $default = ''): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[\s,|]+/', cfg($key, $default)) ?: [])));
}
