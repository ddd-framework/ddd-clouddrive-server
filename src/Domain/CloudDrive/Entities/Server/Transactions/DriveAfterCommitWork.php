<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Transactions;

use Closure;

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
}
