<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Domain\Base\Entities\ValueObject;

/** The uid and gid the converter runner switches to, as its `probe` reports them (docker/converter-runner) */
class DriveConverterIdentity extends ValueObject
{
    /** @var int The converter's uid (never 0) */
    public int $uid;

    /** @var int The converter's gid: the group of the job directory, of which the worker's uid is a member */
    public int $gid;

    public static function create(int $uid, int $gid): static
    {
        $driveConverterIdentity = new static();
        $driveConverterIdentity->uid = $uid;
        $driveConverterIdentity->gid = $gid;
        return $driveConverterIdentity;
    }

    /** The identity in the runner's `probe` line (`uid=<uid> gid=<gid>`); null for anything else or root */
    public static function fromProbeOutput(string $probeOutput): ?static
    {
        if (preg_match('/^uid=(\d+) gid=(\d+)$/', trim($probeOutput), $probeMatches) !== 1) {
            return null;
        }
        $uid = (int)$probeMatches[1];
        $gid = (int)$probeMatches[2];
        return $uid > 0 && $gid > 0 ? static::create($uid, $gid) : null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic($this->uid . ':' . $this->gid);
    }
}
