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

    /** @var int|null The largest file the scan checks, in bytes; null when the scanner names no limit */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $scanLimitBytes = null;

    /** @var int|null The largest file the drive accepts (the size the scan must check), in bytes */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $largestAcceptedFileBytes = null;

    /**
     * @var string|null Why the scan does not check every file the drive accepts: a size limit of the clamd settings
     *     below the largest accepted file, or a clamd whose StreamMaxLength refuses that size; null when it does
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $scanLimitProblem = null;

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

    /** @var bool OCR reads scanned PDFs without a text layer here (`contentIndex.ocr`, content index on) */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public bool $ocrEnabled = false;

    /**
     * @var string|null Why OCR cannot read although it is on: tesseract or pdftoppm missing, no sandbox in multi-tenant
     *     mode, a configured language without its data (L1 only; `/metrics` checks the tools); null otherwise
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?string $ocrProblem = null;

    /** @var int[] Transfers PREPARED for longer than `preparedTransferWarningMinutes` */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $staleTransferIds = [];
}
