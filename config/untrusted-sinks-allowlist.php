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
    [
        'file' => 'src/Modules/CloudDriveServer/Tenants/DriveTenantRegistryLoader.php',
        'sink' => 'yaml-parse',
        'reason' => 'the platform\'s own tenant file (a mounted config map, never input of a request or a tenant), parsed '
            . 'with PARSE_EXCEPTION_ON_INVALID_TYPE only: no PHP objects, no custom tags, no constants',
    ],
    [
        'file' => 'src/Symfony/Commands/CloudDrive/DriveTenantCommandSubscriber.php',
        'sink' => 'process',
        'reason' => 'a command run with --all-tenants starts this console again per tenant as an argument array (no shell): '
            . 'the operator\'s own arguments and --tenant=<id> of a tenant id the registry validated',
    ],
    [
        'file' => 'src/Symfony/Commands/CloudDrive/DriveTenantsProbe.php',
        'sink' => 'process',
        'reason' => 'the prober starts this console again per tenant as an argument array (no shell) with --probeTenant=<id> '
            . 'of a tenant id the registry validated, under a hard deadline',
    ],
    [
        'file' => 'src/Domain/CloudDrive/Services/Server/ContentIndex/DriveQdrantContentIndex.php',
        'sink' => 'http-client',
        'reason' => 'the content index\'s search service of the platform (PLATFORM_CLOUDDRIVE_QDRANT_URL, a platform value, '
            . 'never a URL from a request); fixed REST paths, JSON bodies the service builds, a timeout per call',
    ],
    [
        'file' => 'src/Domain/CloudDrive/Services/Server/ContentIndex/DriveOpenAiCompatibleTextEmbedder.php',
        'sink' => 'http-client',
        'reason' => 'the embedder of the platform inside the cluster (PLATFORM_CLOUDDRIVE_EMBEDDER_URL, a platform value, '
            . 'never a URL from a request); one fixed path /v1/embeddings, the answer read as numbers only',
    ],
    [
        'file' => 'src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php',
        'sink' => 'http-client',
        'reason' => 'the search reads the service\'s own stored texts (`<storageKey>.index-text.json`) from its own bucket '
            . 'through presigned URLs the store signs (never a URL from a request), ranged to search.passageTextMaxBytes, '
            . 'no redirect, cancelled at the passages deadline; the bytes are decoded as the stored JSON only',
    ],
];
