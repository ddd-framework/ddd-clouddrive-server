<?php

declare(strict_types=1);

/**
 * The stage `test` of the reference kernel (APP_STAGE=test): the package's suites and the client's integration suite.
 * Ingest and transfers inside the request, no malware scanner (`none` releases unscanned). Never in the image
 * (.dockerignore): no deployment can run with these values.
 */
return [
    'asyncIngest' => false,
    'asyncTransfer' => false,
    'malwareScanner' => 'none',
];
