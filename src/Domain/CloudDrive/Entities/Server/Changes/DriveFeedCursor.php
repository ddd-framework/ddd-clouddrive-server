<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Changes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * The cursor of the feed over every space (docs/api.md 3.4): `"<txid>:<id>"`, opaque to the client.
 */
class DriveFeedCursor extends ValueObject
{
    public string $txid = '0';

    public int $id = 0;

    /**
     * @throws BadRequestException
     */
    public static function fromString(?string $cursor): ?static
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        if (preg_match('/^(\d{1,20}):(\d{1,20})$/', $cursor, $cursorMatches) !== 1) {
            throw new BadRequestException('The cursor is "<txid>:<id>" as a previous page answered it.');
        }
        $driveFeedCursor = new static();
        $driveFeedCursor->txid = $cursorMatches[1];
        $driveFeedCursor->id = (int)$cursorMatches[2];
        return $driveFeedCursor;
    }

    public static function fromEvent(string $txid, int $id): static
    {
        $driveFeedCursor = new static();
        $driveFeedCursor->txid = $txid;
        $driveFeedCursor->id = $id;
        return $driveFeedCursor;
    }

    public function toString(): string
    {
        return $this->txid . ':' . $this->id;
    }
}
