<?php
// Loaded once before the tests run.
declare(strict_types=1);

// Uploaded test files go to a throwaway folder, never the real uploads volume.
putenv('UPLOAD_DIR=' . sys_get_temp_dir() . '/listinglab-test-uploads');
ini_set('error_log', sys_get_temp_dir() . '/listinglab-tests.log');   // keep worker log lines out of the test output

require __DIR__ . '/../shared/bootstrap.php';   // run from the command line, so no session is started
require __DIR__ . '/Integration/DatabaseTestCase.php';

$_SESSION = [];
