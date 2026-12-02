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
