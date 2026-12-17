<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSpaceKindSettingsList;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSystemFolderSettingsList;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** L2: what a client must know of the service's settings */
class DriveServiceSettingsResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $partBytes = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $singlePartMaxBytes = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $multipartThresholdBytes = 0;

    /** @var string[] */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public array $workingCopyExcludedNames = [];

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveSystemFolderSettingsList $systemFolders;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $officeRenditionsEnabled = false;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $officeRenditionMaxSourceBytes = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveSpaceKindSettingsList $spaceKinds;

    /**
     * @var int|null The largest file the malware scan checks, in bytes; a version above it stays locked (not readable)
     *     until the limit is raised. Follows the largest file the drive accepts unless the deployment caps it. null = no
     *     limit known (no scanner, a scanner without one, a service before this field): a client warns only with a value
     */
    #[Parameter(in: Parameter::RESPONSE, required: false)]
    public ?int $maxScannableFileBytes = null;

    /** @var bool The service puts single versions in the trash (D6–D9); a client offers "Delete version" only then */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $versionTrashEnabled = true;

    /** @var bool The service answers the trash over spaces in one call (C20 `GET /trash`); a client asks space by space without it */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $trashAcrossSpacesEnabled = true;

    /** @var bool List items carry `origin` / `currentVersionOrigin` and C1 / C3 take the `origin` filter; a client offers the filter only then */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $originFilterEnabled = true;

    /** @var bool Scope grants take `canEmptyTrash` (emptying the trash with WRITE, without MANAGE); an older service needs MANAGE */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $emptyTrashGrantEnabled = true;

    /**
     * @var bool F5 takes `providerMalwareScanMaxBytes`: a copy from a connected drive whose provider checks files itself
     *     is released on the provider's verdict (D5 `scanVerdictOrigin` PROVIDER). A client claims it only then; an
     *     older service scans every copy
     */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public bool $providerScanVerdictEnabled = true;

    /** @var int The largest file a provider's verdict is accepted for, whatever a client declares, in bytes */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $providerScanVerdictMaxFileBytes = 0;
}
