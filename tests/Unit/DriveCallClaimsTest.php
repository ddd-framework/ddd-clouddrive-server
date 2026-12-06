<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveScopeGrant;
use PHPUnit\Framework\TestCase;

/** docs/api.md 1.4: rights from scope keys plus unrestricted rights; MANAGE ⊃ WRITE ⊃ READ */
class DriveCallClaimsTest extends TestCase
{
    public function testRightsImplyTheLowerOnes(): void
    {
        $this->assertTrue(DriveCallClaims::rightsImply(['MANAGE'], 'READ'));
        $this->assertTrue(DriveCallClaims::rightsImply(['WRITE'], 'WRITE'));
        $this->assertFalse(DriveCallClaims::rightsImply(['READ'], 'WRITE'));
        $this->assertFalse(DriveCallClaims::rightsImply(['OWNER'], 'READ'));
    }

    public function testScopeGrantsByExactKeyAndPrefix(): void
    {
        $claims = new DriveCallClaims();
        $claims->mode = DriveCallClaims::MODE_USER;
        $ownDriveGrant = static::grant(['agentDrive:account:7'], ['WRITE']);
        $worldFilesGrant = static::grant(['worldFiles:*'], ['READ']);
        $claims->scopeGrants->add($ownDriveGrant);
        $claims->scopeGrants->add($worldFilesGrant);
        $this->assertTrue($claims->hasRightOnScopeKeys(['agentDrive:account:7'], 'READ'));
        $this->assertTrue($claims->hasRightOnScopeKeys(['agentDrive:account:7'], 'WRITE'));
        $this->assertFalse($claims->hasRightOnScopeKeys(['agentDrive:account:7'], 'MANAGE'));
        $this->assertTrue($claims->hasRightOnScopeKeys(['worldFiles:12'], 'READ'));
        $this->assertFalse($claims->hasRightOnScopeKeys(['worldFiles:12'], 'WRITE'));
        $this->assertFalse($claims->hasRightOnScopeKeys(['worldFilesX'], 'READ'), 'the prefix keeps its colon');
        $this->assertFalse($claims->hasRightOnScopeKeys([], 'READ'));
    }

    public function testUnrestrictedRightsAndSystem(): void
    {
        $claims = new DriveCallClaims();
        $claims->mode = DriveCallClaims::MODE_USER;
        $claims->unrestrictedRights = ['READ'];
        $this->assertTrue($claims->hasRightOnScopeKeys(['anything'], 'READ'));
        $this->assertFalse($claims->hasRightOnScopeKeys(['anything'], 'WRITE'));
        $this->assertTrue(DriveCallClaims::forSystem('job')->hasRightOnScopeKeys([], 'MANAGE'));
    }

    public function testTheEmptyTrashGrantGivesEmptyTrashBesideWriteAndNothingOfManage(): void
    {
        $claims = new DriveCallClaims();
        $claims->mode = DriveCallClaims::MODE_USER;
        $emptyingGrant = static::grant(['library'], ['READ', 'WRITE']);
        $emptyingGrant->canEmptyTrash = true;
        $readingGrant = static::grant(['archive'], ['READ']);
        $readingGrant->canEmptyTrash = true;
        $claims->scopeGrants->add($emptyingGrant);
        $claims->scopeGrants->add($readingGrant);
        $writingGrant = static::grant(['team'], ['WRITE']);
        $managingGrant = static::grant(['managed'], ['MANAGE']);
        $claims->scopeGrants->add($writingGrant);
        $claims->scopeGrants->add($managingGrant);
        $this->assertTrue($claims->hasRightOnScopeKeys(['library'], DriveCallClaims::RIGHT_EMPTY_TRASH));
        $this->assertFalse($claims->hasRightOnScopeKeys(['library'], 'MANAGE'), 'nothing else of MANAGE');
        $this->assertFalse($claims->hasRightOnScopeKeys(['archive'], DriveCallClaims::RIGHT_EMPTY_TRASH), 'the flag needs WRITE');
        $this->assertFalse($claims->hasRightOnScopeKeys(['team'], DriveCallClaims::RIGHT_EMPTY_TRASH), 'WRITE alone: as before');
        $this->assertTrue($claims->hasRightOnScopeKeys(['managed'], DriveCallClaims::RIGHT_EMPTY_TRASH), 'MANAGE implies it');
        $unrestrictedClaims = new DriveCallClaims();
        $unrestrictedClaims->mode = DriveCallClaims::MODE_USER;
        $unrestrictedClaims->unrestrictedRights = ['READ', 'WRITE'];
        $this->assertFalse($unrestrictedClaims->hasRightOnScopeKeys(['any'], DriveCallClaims::RIGHT_EMPTY_TRASH));
        $unrestrictedClaims->unrestrictedRights = ['MANAGE'];
        $this->assertTrue($unrestrictedClaims->hasRightOnScopeKeys(['any'], DriveCallClaims::RIGHT_EMPTY_TRASH));
    }

    /**
     * @param string[] $scopeKeys
     * @param string[] $rights
     */
    protected static function grant(array $scopeKeys, array $rights): DriveScopeGrant
    {
        $driveScopeGrant = new DriveScopeGrant();
        $driveScopeGrant->scopeKeys = $scopeKeys;
        $driveScopeGrant->rights = $rights;
        return $driveScopeGrant;
    }
}
