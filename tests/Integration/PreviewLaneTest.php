<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\GatewayEmulationTestRouter;
use DDD\Tests\CloudDriveServer\Support\MultiWorkerTestServer;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/**
 * The preview lane of the web gateway (docs/operations.md › Web gateway › Preview lane) behind the emulated nginx
 * gateway ({@see GatewayEmulationTestRouter}) and several PHP workers: while every interactive slot of the main lane
 * is taken, 40 derivative reads sent at once on the lane's path E3 issued (`/drive-content/deliveries/preview`, no
 * header) all answer 200 with their picture; a URL issued before (`/drive-content/deliveries`) takes the lane with
 * `X-Drive-Call-Class: preview` and is interactive without it; a download's token is refused on the lane's path;
 * the issue of a preview (E3, `POST /api/drive/deliveries` sent as `preview`) runs on the lane too and answers while
 * the main lane is full, without the header it is refused there; `preview` on any other route is interactive; the
 * token is checked on the lane as everywhere.
 */
class PreviewLaneTest extends ServerApiTestCase
{
    public const int WORKER_COUNT = 8;

    public const int PARALLEL_READS = 40;

    protected ?MultiWorkerTestServer $multiWorkerTestServer = null;

    protected string $gatewayDirectory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->gatewayDirectory = sys_get_temp_dir() . '/drive-preview-lane-' . bin2hex(random_bytes(4));
        mkdir($this->gatewayDirectory, 0700, true);
        GatewayEmulationTestRouter::initializeSlotFiles($this->gatewayDirectory);
        putenv('DDD_CLOUDDRIVE_SERVER_TEST_GATEWAY_DIRECTORY=' . $this->gatewayDirectory);
        $this->multiWorkerTestServer = new MultiWorkerTestServer(self::WORKER_COUNT);
        $this->multiWorkerTestServer->start();
    }

    protected function tearDown(): void
    {
        $this->multiWorkerTestServer?->stop();
        putenv('DDD_CLOUDDRIVE_SERVER_TEST_GATEWAY_DIRECTORY');
        exec('rm -rf ' . escapeshellarg($this->gatewayDirectory));
        parent::tearDown();
    }

    public function testFortyPreviewReadsAnswerWhileTheInteractiveSlotsAreFull(): void
    {
        $space = $this->createSpace('preview-lane', ['preview-lane']);
        $claims = static::writerClaims('account:1', ['preview-lane']);
        $deliveryPaths = [];
        for ($pictureNumber = 1; $pictureNumber <= 4; $pictureNumber++) {
            $node = $this->uploadFile((int)$space['id'], 'photo-' . $pictureNumber . '.png', DrivePictureFixtures::buildPng(640 + $pictureNumber, 480), $claims)['driveNode'];
            $this->deriveBlobOfVersion((int)$node['currentVersionId']);
            for ($readNumber = 0; $readNumber < intdiv(self::PARALLEL_READS, 4); $readNumber++) {
                $derivativeKind = ['THUMBNAIL', 'TILE'][$readNumber % 2];
                $deliveryPaths[] = (string)static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id'], 'derivative' => $derivativeKind, 'cacheUntil' => time() + 600], $claims))['url'];
            }
        }
        $this->assertCount(self::PARALLEL_READS, $deliveryPaths);

        // every interactive slot of the main lane is taken (the background reserve stays)
        $mainSlotFile = GatewayEmulationTestRouter::createSlotFile($this->gatewayDirectory, DriveAdmissionSlotFile::LANE_MAIN);
        $interactiveAdmissionCount = 0;
        while ($mainSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE) !== null) {
            $interactiveAdmissionCount++;
        }
        $this->assertSame(GatewayEmulationTestRouter::MAIN_SLOT_COUNT - 3, $interactiveAdmissionCount);

        // the issued URLs name the lane in their path: no header needed (a host whose nginx drops it)
        foreach ($deliveryPaths as $deliveryPath) {
            $this->assertStringStartsWith('/drive-content/deliveries/preview?token=', $deliveryPath);
        }
        $previewAnswers = $this->sendReadsConcurrently($deliveryPaths, []);
        foreach ($previewAnswers as $readIndex => $previewAnswer) {
            $this->assertSame(200, $previewAnswer['status'], 'read ' . $readIndex . ': ' . substr($previewAnswer['body'], 0, 300) . "\n" . $this->multiWorkerTestServer->readLogTail(1500));
            $this->assertSame(['RIFF', 'WEBP'], [substr($previewAnswer['body'], 0, 4), substr($previewAnswer['body'], 8, 4)]);
        }
        $this->assertCount(self::PARALLEL_READS, $previewAnswers);
        $previewRecords = GatewayEmulationTestRouter::createSlotFile($this->gatewayDirectory, DriveAdmissionSlotFile::LANE_PREVIEW)->readRecords();
        $this->assertSame(0, $previewRecords->countHeldOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE), 'the preview lane holds no interactive call');

        // the issue of a preview runs on the lane too: a grid's issues are not refused while the main lane is full
        $issueBody = ['driveNodeId' => $node['id'], 'derivative' => 'TILE', 'cacheUntil' => time() + 600];
        $previewIssueAnswer = $this->sendIssue($issueBody, $claims, ['X-Drive-Call-Class: preview']);
        $this->assertSame(200, $previewIssueAnswer['status'], $previewIssueAnswer['body'] . "\n" . $this->multiWorkerTestServer->readLogTail(1500));
        $this->assertStringStartsWith('/drive-content/deliveries/preview?', (string)(json_decode($previewIssueAnswer['body'], true)['url'] ?? ''));
        $interactiveIssueAnswer = $this->sendIssue($issueBody, $claims, []);
        $this->assertSame(429, $interactiveIssueAnswer['status'], 'an issue without the header is interactive: the main lane is full');

        // a URL issued before (no lane in the path): with the header on the lane, without it interactive and refused
        $oldDeliveryPath = str_replace('/deliveries/preview?', '/deliveries?', $deliveryPaths[0]);
        $this->assertSame(200, $this->sendReadsConcurrently([$oldDeliveryPath], ['X-Drive-Call-Class: preview'])[0]['status'], 'the header stays the fallback');
        $interactiveAnswer = $this->sendReadsConcurrently([$oldDeliveryPath], [])[0];
        $this->assertSame(429, $interactiveAnswer['status'], $interactiveAnswer['body']);
        $this->assertStringContainsString('TOO_MANY_REQUESTS', $interactiveAnswer['body']);
        // the lane's path serves only a token issued for it: a download's token is refused there
        $downloadPath = (string)static::json($this->callApi('POST', '/api/drive/deliveries', ['driveNodeId' => $node['id']], $claims))['url'];
        $this->assertStringStartsWith('/drive-content/deliveries?token=', $downloadPath);
        $laneAbuseAnswer = $this->sendReadsConcurrently([str_replace('/deliveries?', '/deliveries/preview?', $downloadPath)], [])[0];
        $this->assertSame(403, $laneAbuseAnswer['status'], $laneAbuseAnswer['body']);
        $this->assertStringContainsString('TOKEN_INVALID', $laneAbuseAnswer['body']);
        // `preview` names the lane of a delivery read only: on another route it is an interactive call
        $listAnswer = $this->sendReadsConcurrently(['/api/drive/spaces/' . $space['id'] . '/nodes'], ['X-Drive-Call-Class: preview'])[0];
        $this->assertSame(429, $listAnswer['status'], $listAnswer['body']);
        // the lane checks the token as every route
        $forgedAnswer = $this->sendReadsConcurrently(['/drive-content/deliveries?token=forged.token'], ['X-Drive-Call-Class: preview'])[0];
        $this->assertSame(403, $forgedAnswer['status'], $forgedAnswer['body']);
        $this->assertSame(401, $this->sendReadsConcurrently([$deliveryPaths[0]], ['X-Drive-Call-Class: preview'], '')[0]['status'], 'no credential, no read');
    }

    /**
     * GETs `$paths` at the same moment (one connection each) with the host's credential and `$headers`
     *
     * @param string[] $paths
     * @param string[] $headers
     * @return array<int, array{status: int, body: string}> by the index of the path (test helper)
     */
    protected function sendReadsConcurrently(array $paths, array $headers, string $credential = ServerTestEnvironment::NORMAL_CREDENTIAL): array
    {
        $multiHandle = curl_multi_init();
        $curlHandles = [];
        foreach ($paths as $pathIndex => $path) {
            $curlHandle = curl_init($this->multiWorkerTestServer->baseUrl . $path);
            curl_setopt_array($curlHandle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => array_merge($credential !== '' ? ['Authorization: Bearer ' . $credential] : [], $headers),
            ]);
            curl_multi_add_handle($multiHandle, $curlHandle);
            $curlHandles[$pathIndex] = $curlHandle;
        }
        do {
            $status = curl_multi_exec($multiHandle, $stillRunning);
            if ($stillRunning > 0) {
                curl_multi_select($multiHandle, 1.0);
            }
        } while ($stillRunning > 0 && $status === CURLM_OK);
        $answers = [];
        foreach ($curlHandles as $pathIndex => $curlHandle) {
            $answers[$pathIndex] = ['status' => (int)curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE), 'body' => (string)curl_multi_getcontent($curlHandle)];
            curl_multi_remove_handle($multiHandle, $curlHandle);
        }
        curl_multi_close($multiHandle);
        return $answers;
    }

    /**
     * Sends the issue E3 (`POST /api/drive/deliveries`) through the gateway with the host's credential, a context of
     * `$claims` and `$headers`
     *
     * @param array<string, mixed> $issueBody
     * @param array<string, mixed> $claims
     * @param string[] $headers
     * @return array{status: int, body: string} (test helper)
     */
    protected function sendIssue(array $issueBody, array $claims, array $headers): array
    {
        $curlHandle = curl_init($this->multiWorkerTestServer->baseUrl . '/api/drive/deliveries');
        curl_setopt_array($curlHandle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string)json_encode($issueBody),
            CURLOPT_HTTPHEADER => array_merge([
                'Authorization: Bearer ' . ServerTestEnvironment::NORMAL_CREDENTIAL,
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Drive-Context: ' . static::signContext('POST', '/api/drive/deliveries', $claims),
            ], $headers),
        ]);
        $body = (string)curl_exec($curlHandle);
        $status = (int)curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE);
        curl_close($curlHandle);
        return ['status' => $status, 'body' => $body];
    }

    protected function deriveBlobOfVersion(int $driveFileVersionId): void
    {
        $driveBlobId = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "driveBlobId" FROM "' . DBDriveFileVersionModel::getTableName() . '" WHERE "id" = ?', [$driveFileVersionId]);
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('derive'), $driveBlobDerivativesService->deriveBlob(...), $driveBlobId);
    }
}
