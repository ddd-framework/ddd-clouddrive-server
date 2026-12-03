<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

/**
 * A file with three versions in a space of its own, as the API answered them (`VersionTrashTest`)
 */
class VersionTrashFileFixture
{
    /**
     * @param array<string, mixed> $space the space (B-route answer)
     * @param array<string, mixed> $claims the writer's claims
     * @param array<string, mixed> $file the file node after its third upload
     * @param array<int, array<string, mixed>> $versions the file's history, newest first
     */
    public function __construct(
        public array $space,
        public array $claims,
        public array $file,
        public array $versions,
    ) {
    }
}
