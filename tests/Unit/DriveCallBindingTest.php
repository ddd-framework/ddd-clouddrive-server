<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Presentation\Api\Server\CloudDrive\Security\DriveCallBinding;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** docs/api.md 1.3: the call binding `cb` and the request hash of an operation key */
class DriveCallBindingTest extends TestCase
{
    public function testCanonicalCallIsMethodAndDecodedPath(): void
    {
        $this->assertSame('GET /api/drive/system/spaces/keys/world:4', DriveCallBinding::canonicalCall('get', '/api/drive/system/spaces/keys/world%3A4'));
        $this->assertSame(hash('sha256', 'POST /api/drive/contexts'), DriveCallBinding::hashOfCall('POST', '/api/drive/contexts'));
    }

    public function testRequestHashFollowsTheRequestPathNotTheQuery(): void
    {
        $request = Request::create('/api/drive/spaces/list?x=1', 'GET');
        $this->assertSame(DriveCallBinding::hashOfCall('GET', '/api/drive/spaces/list'), DriveCallBinding::hashOfRequest($request));
    }

    public function testCanonicalJsonSortsKeysRecursively(): void
    {
        $this->assertSame(DriveCallBinding::canonicalJson('{"b":1,"a":{"d":2,"c":[3,{"f":1,"e":0}]}}'), DriveCallBinding::canonicalJson('{"a":{"c":[3,{"e":0,"f":1}],"d":2},"b":1}'));
        $this->assertNotSame(DriveCallBinding::canonicalJson('{"a":[1,2]}'), DriveCallBinding::canonicalJson('{"a":[2,1]}'), 'list order counts');
    }

    public function testOperationHashCoversBodyPrincipalAndMode(): void
    {
        $request = Request::create('/api/drive/spaces/1/folders', 'POST', [], [], [], [], '{"name":"a"}');
        $hash = DriveCallBinding::hashOfOperation($request, 'account:1', 'USER');
        $this->assertSame($hash, DriveCallBinding::hashOfOperation(Request::create('/api/drive/spaces/1/folders', 'POST', [], [], [], [], '{ "name" : "a" }'), 'account:1', 'USER'), 'whitespace does not count');
        $this->assertNotSame($hash, DriveCallBinding::hashOfOperation(Request::create('/api/drive/spaces/1/folders', 'POST', [], [], [], [], '{"name":"b"}'), 'account:1', 'USER'));
        $this->assertNotSame($hash, DriveCallBinding::hashOfOperation($request, 'account:2', 'USER'));
        $this->assertNotSame($hash, DriveCallBinding::hashOfOperation($request, 'account:1', 'SYSTEM'));
    }
}
