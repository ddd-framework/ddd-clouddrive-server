<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Throwable;

/**
 * Symfony's Doctrine connection of the drive's queue, with a delivery counter per queue row: every fetch writes the
 * row's count + 1 into its headers (`X-Drive-Delivery-Count`) in the same transaction that marks it delivered, so a
 * delivery is counted before its handler runs, also when the handler then takes the worker down (out of memory, a
 * segfault) and the row comes back after `redeliver_timeout`. No schema change: the headers column holds JSON, and a
 * row written before the counter (no header) counts from 0. Symfony's serializers read only their own headers.
 */
#[Exclude]
class DriveDoctrineConnection extends Connection
{
    public const string DELIVERY_COUNT_HEADER = 'X-Drive-Delivery-Count';

    /** @var array<string, int> The delivery count of the rows this connection fetched, by row id */
    protected array $deliveryCountsByMessageId = [];

    /**
     * The next available row, counted: its headers carry the new delivery count.
     *
     * @return array<string, mixed>|null
     * @throws Throwable
     */
    public function get(): ?array
    {
        // the parent's own transaction nests into this one: fetch, delivered_at and the count commit together
        $this->driverConnection->beginTransaction();
        try {
            $doctrineEnvelope = parent::get();
            if ($doctrineEnvelope !== null) {
                $headers = is_array($doctrineEnvelope['headers'] ?? null) ? $doctrineEnvelope['headers'] : [];
                $deliveryCount = static::findDeliveryCountInHeaders($headers) + 1;
                $headers[self::DELIVERY_COUNT_HEADER] = (string)$deliveryCount;
                $this->driverConnection->executeStatement(
                    sprintf('UPDATE %s SET headers = ? WHERE id = ?', $this->configuration['table_name']),
                    [json_encode($headers, JSON_THROW_ON_ERROR), $doctrineEnvelope['id']]
                );
                $doctrineEnvelope['headers'] = $headers;
                $this->deliveryCountsByMessageId[(string)$doctrineEnvelope['id']] = $deliveryCount;
            }
            $this->driverConnection->commit();
            return $doctrineEnvelope;
        } catch (Throwable $throwable) {
            if ($this->driverConnection->isTransactionActive()) {
                $this->driverConnection->rollBack();
            }
            throw $throwable;
        }
    }

    /**
     * The delivery count a fetch of this connection wrote for a row (taken: asked once per delivery); 0 for a row it
     * did not fetch.
     */
    public function takeDeliveryCountOfFetchedMessage(string $messageId): int
    {
        $deliveryCount = $this->deliveryCountsByMessageId[$messageId] ?? 0;
        unset($this->deliveryCountsByMessageId[$messageId]);
        return $deliveryCount;
    }

    /**
     * @param array<string, mixed> $headers the row's decoded headers
     * @return int the count stored in them; 0 for a row without one (written before the counter) or a broken value
     */
    public static function findDeliveryCountInHeaders(array $headers): int
    {
        $storedCount = $headers[self::DELIVERY_COUNT_HEADER] ?? null;
        if (is_int($storedCount)) {
            return max(0, $storedCount);
        }
        return is_string($storedCount) && ctype_digit($storedCount) ? (int)$storedCount : 0;
    }

    /** The queue this connection reads and writes */
    public function getQueueName(): string
    {
        return (string)$this->configuration['queue_name'];
    }

    /**
     * Sends an encoded job into another queue of the same table and removes the received row, in one transaction.
     *
     * @param array<string, mixed> $encodedEnvelope the serializer's `body` and `headers`
     * @throws Throwable
     */
    public function moveToQueue(string $messageId, array $encodedEnvelope, string $targetQueueName): string
    {
        $targetConnection = new static(['queue_name' => $targetQueueName] + $this->configuration, $this->driverConnection);
        $this->driverConnection->beginTransaction();
        try {
            $targetMessageId = $targetConnection->send((string)$encodedEnvelope['body'], is_array($encodedEnvelope['headers'] ?? null) ? $encodedEnvelope['headers'] : []);
            $this->ack($messageId);
            $this->driverConnection->commit();
            return $targetMessageId;
        } catch (Throwable $throwable) {
            if ($this->driverConnection->isTransactionActive()) {
                $this->driverConnection->rollBack();
            }
            throw $throwable;
        }
    }
}
