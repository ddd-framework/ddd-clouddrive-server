<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use DDD\Infrastructure\Base\DateTime\Date;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Server\CloudDrive\DriveNodesController;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveListCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveListSearchGetRequestDto;
use PHPUnit\Framework\TestCase;

/**
 * The creation window, the creator and the origin reach every search path: C4 parses them into the server's search
 * request, a C3 content search takes them from its list query, the search builds them into the list query its name
 * hits and its content candidates are accepted by, and the answer names them as supported.
 */
class DriveSearchCreationAndCreatorFiltersTest extends TestCase
{
    protected function tearDown(): void
    {
        DriveCallContextService::instance()->restoreClaims(null);
    }

    protected static function getDriveSearchService(): DriveSearchService
    {
        /** @var DriveSearchService $driveSearchService */
        $driveSearchService = DDDService::instance()->getService(DriveSearchService::class);
        return $driveSearchService;
    }

    public function testTheSearchOverSpacesParsesTheNewFilters(): void
    {
        $requestDto = new DriveListCrossSpaceSearchGetRequestDto();
        $requestDto->createdFrom = '2026-11-01';
        $requestDto->createdTo = ' 2026-11-30 ';
        $requestDto->uploadedBy = ' account:9 ';
        $requestDto->createdByMe = true;
        $requestDto->origin = 'agent,upload';
        $driveSearchRequest = $requestDto->buildSearchRequest();
        $this->assertSame('2026-11-01', $driveSearchRequest->createdFrom?->format('Y-m-d'));
        $this->assertSame('2026-11-30', $driveSearchRequest->createdTo?->format('Y-m-d'));
        $this->assertSame('account:9', $driveSearchRequest->uploadedByPrincipalKey);
        $this->assertTrue($driveSearchRequest->createdByMe);
        $this->assertSame(['AGENT', 'UPLOAD'], $driveSearchRequest->origins);

        $plainRequest = (new DriveListCrossSpaceSearchGetRequestDto())->buildSearchRequest();
        $this->assertNull($plainRequest->createdFrom);
        $this->assertNull($plainRequest->uploadedByPrincipalKey);
        $this->assertFalse($plainRequest->createdByMe);
        $this->assertFalse($plainRequest->hasServerFilters());
    }

    public function testABadDayOnTheSearchOverSpacesIsRefused(): void
    {
        foreach (['createdFrom' => 'yesterday', 'createdTo' => '14.12.2026'] as $propertyName => $badDay) {
            $requestDto = new DriveListCrossSpaceSearchGetRequestDto();
            $requestDto->$propertyName = $badDay;
            try {
                $requestDto->buildSearchRequest();
                $this->fail($propertyName . ' ' . $badDay . ' must be refused');
            } catch (BadRequestException $badRequestException) {
                $this->assertStringContainsString($propertyName, $badRequestException->getMessage());
            }
        }
    }

    public function testEachNewFilterAloneMakesASearchWithoutWords(): void
    {
        $setters = [
            static fn (DriveSearchRequest $driveSearchRequest) => $driveSearchRequest->createdFrom = Date::fromString('2026-11-01'),
            static fn (DriveSearchRequest $driveSearchRequest) => $driveSearchRequest->createdTo = Date::fromString('2026-11-01'),
            static fn (DriveSearchRequest $driveSearchRequest) => $driveSearchRequest->uploadedByPrincipalKey = 'account:1',
            static fn (DriveSearchRequest $driveSearchRequest) => $driveSearchRequest->createdByMe = true,
            static fn (DriveSearchRequest $driveSearchRequest) => $driveSearchRequest->origins = ['AGENT'],
        ];
        $this->assertFalse((new DriveSearchRequest())->hasFilters());
        foreach ($setters as $setterIndex => $setter) {
            $driveSearchRequest = new DriveSearchRequest();
            $setter($driveSearchRequest);
            $this->assertTrue($driveSearchRequest->hasFilters(), 'filter ' . $setterIndex);
        }
    }

    public function testTheListQueryOfTheSearchCarriesTheNewFilters(): void
    {
        $driveCallClaims = DriveCallClaims::forSystem('search-filters');
        DriveCallContextService::instance()->setClaims($driveCallClaims);
        $driveSearchRequest = new DriveSearchRequest();
        $driveSearchRequest->query = 'report';
        $driveSearchRequest->timeZone = 'Europe/Berlin';
        $driveSearchRequest->createdFrom = Date::fromString('2026-11-01');
        $driveSearchRequest->createdTo = Date::fromString('2026-11-30');
        $driveSearchRequest->uploadedByPrincipalKey = 'account:9';
        $driveSearchRequest->origins = ['AGENT'];
        $driveNodeListQuery = static::getDriveSearchService()->buildListQuery($driveSearchRequest);
        $this->assertSame('2026-11-01', $driveNodeListQuery->createdFrom?->format('Y-m-d'));
        $this->assertSame('2026-11-30', $driveNodeListQuery->createdTo?->format('Y-m-d'));
        $this->assertSame('Europe/Berlin', $driveNodeListQuery->timeZone, 'the creation days are whole days of the caller');
        $this->assertSame('account:9', $driveNodeListQuery->uploadedByPrincipalKey);
        $this->assertSame(['AGENT'], $driveNodeListQuery->origins);
        $this->assertNull($driveNodeListQuery->createdByPrincipalKey, 'createdByMe not asked');

        $driveSearchRequest->createdByMe = true;
        $this->assertSame($driveCallClaims->principalKey, static::getDriveSearchService()->buildListQuery($driveSearchRequest)->createdByPrincipalKey, 'createdByMe = the principal of the call');
        // the facets of a type or time filtered search rank without type and change time, never without the creation filters
        $unfilteredListQuery = DriveSearchService::buildListQueryWithoutTypeAndTime(static::getDriveSearchService()->buildListQuery($driveSearchRequest));
        $this->assertSame('2026-11-01', $unfilteredListQuery->createdFrom?->format('Y-m-d'));
        $this->assertSame('account:9', $unfilteredListQuery->uploadedByPrincipalKey);
    }

    public function testTheAnswerNamesTheNewFiltersAsSupported(): void
    {
        $supportedSearchFilters = DriveSearchService::findSupportedSearchFilters();
        foreach (['createdFrom', 'createdTo', 'uploadedBy', 'createdByMe', 'origin', 'kinds', 'changedSince'] as $filterName) {
            $this->assertContains($filterName, $supportedSearchFilters);
        }
    }

    public function testTheContentSearchOfOneSpaceTakesTheFiltersOfItsListQuery(): void
    {
        $requestDto = new DriveListSearchGetRequestDto();
        $requestDto->createdByMe = true;
        $requestDto->inFolderId = 12;
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->createdFrom = Date::fromString('2026-11-01');
        $driveNodeListQuery->createdTo = Date::fromString('2026-11-30');
        $driveNodeListQuery->modifiedFrom = Date::fromString('2026-12-01');
        $driveNodeListQuery->uploadedByPrincipalKey = 'account:9';
        $driveNodeListQuery->origins = ['AGENT'];
        $clientSearchRequest = new DriveSearchRequest();
        $clientSearchRequest->query = 'report';
        $clientSearchRequest->inContent = true;
        $spaceDriveSearchRequest = DriveNodesController::buildSpaceContentSearchRequest($requestDto, $clientSearchRequest, $driveNodeListQuery);
        $this->assertSame('report', $spaceDriveSearchRequest->query);
        $this->assertTrue($spaceDriveSearchRequest->inContent);
        $this->assertSame(12, $spaceDriveSearchRequest->belowFolderNodeId);
        $this->assertSame('2026-11-01', $spaceDriveSearchRequest->createdFrom?->format('Y-m-d'));
        $this->assertSame('2026-11-30', $spaceDriveSearchRequest->createdTo?->format('Y-m-d'));
        $this->assertSame('2026-12-01', $spaceDriveSearchRequest->changedSince?->format('Y-m-d'), 'updatedFrom / modifiedFrom too');
        $this->assertSame('account:9', $spaceDriveSearchRequest->uploadedByPrincipalKey);
        $this->assertTrue($spaceDriveSearchRequest->createdByMe);
        $this->assertSame(['AGENT'], $spaceDriveSearchRequest->origins);
    }
}
