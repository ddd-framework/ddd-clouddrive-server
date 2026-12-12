<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** L1: the service's health for the host's health section */
class DriveServiceStatusResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $scannerName = '';

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $isScannerReachable = false;

    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $signatureAgeHours = null;

    /** @var string|null Why the scanner refuses (old signatures, unreachable) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $scannerProblem = null;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $ingestBacklog = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $bulkIngestBacklog = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $renditionsEnabled = false;

    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $renditionRoutingProblem = null;

    /**
     * @var string|null Why renditions and text merges are off although renditions are configured on: the converter
     *     sandbox their isolation requires (forced in multi-tenant mode) cannot run in this process; null otherwise
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $converterSandboxProblem = null;

    /** @var int[] Transfers PREPARED for longer than `preparedTransferWarningMinutes` */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $staleTransferIds = [];
}
