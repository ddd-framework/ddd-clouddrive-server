<?php

declare(strict_types=1);

/**
 * The stage `test-async-ingest` of the reference kernel: the stage `test` with the ingest in a worker (a suite's
 * `messenger:consume` process) and the package's scanner `clamd`, which fails closed without a clamd
 * (CLOUDDRIVE_SERVER_CLAMD_URL unset: every scan FAILED, nothing released unscanned). Never in the image (.dockerignore).
 */
return ['asyncIngest' => true, 'malwareScanner' => 'clamd'] + require dirname(__DIR__, 3) . '/test/CloudDrive/Server/settings.php';
