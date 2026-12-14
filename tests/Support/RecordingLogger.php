<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A log that keeps its lines as `<level>: <message>` for the test to read */
#[Exclude]
class RecordingLogger extends AbstractLogger
{
    /** @var string[] */
    public array $lines = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = $level . ': ' . $message;
    }

    /** @return string[] the lines of one level */
    public function findLinesOfLevel(string $level): array
    {
        return array_values(array_filter($this->lines, static fn(string $line): bool => str_starts_with($line, $level . ': ')));
    }
}
