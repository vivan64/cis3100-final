<?php
// Loaded first by every page, every API endpoint, the AI worker and the tests.
// Both containers (app-processor and ai-worker) share this folder.
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

// Composer libraries (Google Cloud Storage + Vertex AI SDK). Only CLOUD mode actually uses them.
if (is_file(APP_ROOT . '/vendor/autoload.php')) {
    require_once APP_ROOT . '/vendor/autoload.php';
}

require_once __DIR__ . '/config.php';

if (cfg('APP_ENV', 'production') === 'development') {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    // Never show errors to visitors. They still go to the container log (and Cloud Logging).
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
date_default_timezone_set('UTC');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/migrate.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/assets.php';
require_once __DIR__ . '/worker.php';
require_once __DIR__ . '/lib/GoogleAuthenticator.php';
require_once __DIR__ . '/views/layout.php';

if (PHP_SAPI !== 'cli' && !defined('APP_NO_SESSION') && session_status() === PHP_SESSION_NONE) {
    start_app_session();
}
