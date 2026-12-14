<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Transactions;

use Closure;
use ReflectionException;
use ReflectionFunction;

/**
 * One piece of work waiting for the outermost commit ({@see \DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService}):
 * a method of its caller (first-class callable) and the values it runs with, taken when it was registered.
 */
class DriveAfterCommitWork
{
    public Closure $work;

    /** @var array<int, mixed> the arguments, values as they were at the registration */
    public array $arguments = [];

    public static function create(callable $work, array $arguments): static
    {
        $driveAfterCommitWork = new static();
        $driveAfterCommitWork->work = Closure::fromCallable($work);
        $driveAfterCommitWork->arguments = array_values($arguments);
        return $driveAfterCommitWork;
    }

    public function run(): void
    {
        ($this->work)(...$this->arguments);
    }

    /**
     * Names the work for a log line: `Class::method` of a first-class callable (`DriveBlobsService::purgeBlob`), a
     * closure with its class, file and line (`DriveDoctrineTransport::{closure} (DriveDoctrineTransport.php:660)`).
     * Never the arguments (they may hold names or keys).
     */
    public function describe(): string
    {
        try {
            $reflectionFunction = new ReflectionFunction($this->work);
        } catch (ReflectionException) {
            return 'unknown work';
        }
        $scopeClass = $reflectionFunction->getClosureScopeClass();
        $className = $scopeClass !== null ? $scopeClass->getShortName() . '::' : '';
        $functionName = $reflectionFunction->getName();
        if (!str_contains($functionName, '{closure')) {
            return $className . $functionName;
        }
        $fileName = $reflectionFunction->getFileName();
        return $className . '{closure}' . ($fileName !== false ? ' (' . basename($fileName) . ':' . $reflectionFunction->getStartLine() . ')' : '');
    }
}
