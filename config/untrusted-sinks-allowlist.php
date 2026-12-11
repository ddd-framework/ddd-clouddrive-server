<?php

declare(strict_types=1);

/**
 * Raw sink calls of the drive service outside the helpers of DDD\Infrastructure\Untrusted, each with its reason
 * (tests/UntrustedSinkScanTest.php; skill ddd-untrusted-input-specialist).
 */
return [
    [
        'file' => 'src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php',
        'sink' => 'shell',
        'reason' => 'the queue supervisor starts this console\'s own messenger:consume as an argument array (no shell); '
            . 'the only values are the transport name (checked against the drive queues) and numeric options',
    ],
];
