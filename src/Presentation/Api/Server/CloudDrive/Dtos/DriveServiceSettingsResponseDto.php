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
}
