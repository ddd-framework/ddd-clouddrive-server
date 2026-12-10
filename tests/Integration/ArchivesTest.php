<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchivePaths;
use DDD\Domain\CloudDrive\Services\Server\DriveArchivesService;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * E5–E7 and K18: ZIP downloads. Folders with their subtree, paths and name collisions, Unicode names, files without
 * released content left out and listed, the limits, the rights of preparing and of the delivery, the exact length.
 */
class ArchivesTest extends ServerApiTestCase
{
    protected int $driveSpaceId;

    /** @var array<string, mixed> */
    protected array $claims;

    /** @var array<string, int> label => node id */
    protected array $nodeIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $space = $this->createSpace('archives', ['archives']);
        $this->driveSpaceId = (int)$space['id'];
        $this->claims = static::writerClaims('account:1', ['archives']);
        $this->nodeIds['Berichte'] = $this->createFolder('Berichte', null);
        $this->nodeIds['Berichte/2026'] = $this->createFolder('2026', $this->nodeIds['Berichte']);
        $this->nodeIds['Berichte/leer'] = $this->createFolder('leer', $this->nodeIds['Berichte']);
        $this->nodeIds['Berichte/plan.txt'] = $this->upload('plan.txt', 'plan in Berichte', $this->nodeIds['Berichte']);
        $this->nodeIds['Berichte/2026/q1.txt'] = $this->upload('q1.txt', 'erstes Quartal', $this->nodeIds['Berichte/2026']);
        $this->nodeIds['Berichte/2026/blocked.txt'] = $this->upload('blocked.txt', 'blockiert', $this->nodeIds['Berichte/2026']);
        $this->nodeIds['plan.txt'] = $this->upload('plan.txt', 'plan at the root', null);
        $this->nodeIds['Plan.TXT'] = $this->upload('upper.txt', 'upper case plan', null);
        $this->rename($this->nodeIds['Plan.TXT'], 'Plan.TXT');
        $this->nodeIds['unicode'] = $this->upload('unicode.txt', 'Grüße', null);
        // decomposed (NFD) on purpose: the ZIP holds the composed form
        $this->rename($this->nodeIds['unicode'], "Gru\u{0308}ße 📁.txt");
        $this->setBlobState($this->nodeIds['Berichte/2026/blocked.txt'], 'BLOCKED', 'SCAN_INFECTED');
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        ServerTestEnvironment::overrideSettings();
        parent::tearDown();
    }

    public function testAFolderAndFilesBecomeOneZipWithUniquePathsAndTheSkippedList(): void
    {
        $prepared = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', [
            'driveNodeIds' => [$this->nodeIds['Berichte'], $this->nodeIds['plan.txt'], $this->nodeIds['Plan.TXT'], $this->nodeIds['unicode'], $this->nodeIds['Berichte/2026/q1.txt']],
            'fileName' => 'Auswahl',
        ], $this->claims);
        $this->assertSame(200, $prepared->getStatusCode(), (string)$prepared->getContent());
        $summary = static::json($prepared);
        $this->assertSame('Auswahl.zip', $summary['fileName']);
        $this->assertSame(5, $summary['fileCount'], 'plan.txt twice, q1 once (inside its selected folder), Plan.TXT, the Unicode file');
        $this->assertSame(3, $summary['folderCount']);
        $skipped = static::elements($summary['skippedItems']);
        $this->assertCount(1, $skipped);
        $this->assertSame('Berichte/2026/blocked.txt', $skipped[0]['path']);
        $this->assertSame(DriveArchivesService::REASON_INFECTED, $skipped[0]['reasonCode']);

        $stream = $this->requestZip((int)$summary['driveArchiveId'], $this->claims);
        $zipBytes = static::body($stream);
        $entries = $this->readZipEntries($zipBytes);
        $this->assertSame(strlen($zipBytes), (int)$stream->headers->get('content-length'), 'Content-Length is exact');
        $this->assertSame('application/zip', (string)$stream->headers->get('content-type'));
        $this->assertSame('attachment; filename=Auswahl.zip', (string)$stream->headers->get('content-disposition'));
        $nfcUnicodeName = \Normalizer::normalize("Gru\u{0308}ße 📁.txt", \Normalizer::FORM_C);
        $this->assertSame([
            'Berichte/' => '',
            'Berichte/2026/' => '',
            'Berichte/leer/' => '',
            'plan.txt' => 'plan at the root',
            'Plan (2).TXT' => 'upper case plan',
            $nfcUnicodeName => 'Grüße',
            'Berichte/plan.txt' => 'plan in Berichte',
            'Berichte/2026/q1.txt' => 'erstes Quartal',
            '_not-included.txt' => "1 selected files are not in this archive:\r\n\r\nBerichte/2026/blocked.txt: " . DriveArchivesService::REASON_TEXTS[DriveArchivesService::REASON_INFECTED] . "\r\n",
        ], $entries);
    }

    public function testTheLimitsAndAnEmptySelectionAreRefusedWithTheirReason(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.archives.maxFiles', 2);
        $refused = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => [$this->nodeIds['Berichte'], $this->nodeIds['plan.txt']]], $this->claims);
        $this->assertSame(400, $refused->getStatusCode());
        $this->assertSame('ARCHIVE_LIMIT_EXCEEDED', static::json($refused)['reasonCode'] ?? null, (string)$refused->getContent());
        $this->assertStringContainsString('at most 2', (string)$refused->getContent());
        Config::overrideSettingForTest('CloudDrive.Server.settings.archives.maxFiles', null);

        Config::overrideSettingForTest('CloudDrive.Server.settings.archives.maxTotalBytes', 20);
        $refused = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => [$this->nodeIds['Berichte']]], $this->claims);
        $this->assertSame('ARCHIVE_LIMIT_EXCEEDED', static::json($refused)['reasonCode'] ?? null, (string)$refused->getContent());
        Config::overrideSettingForTest('CloudDrive.Server.settings.archives.maxTotalBytes', null);

        $empty = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => [$this->nodeIds['Berichte/2026/blocked.txt']]], $this->claims);
        $this->assertSame(400, $empty->getStatusCode());
        $this->assertSame('ARCHIVE_EMPTY', static::json($empty)['reasonCode'] ?? null, (string)$empty->getContent());
        $this->assertSame(400, $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => []], $this->claims)->getStatusCode());
    }

    public function testRightsTokensAndExpiry(): void
    {
        $this->assertSame(404, $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => [$this->nodeIds['plan.txt']]], static::userClaims('account:8'))->getStatusCode(), 'no right on the space');
        $readerClaims = static::writerClaims('account:3', ['archives'], ['READ']);
        $prepared = static::json($this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => [$this->nodeIds['plan.txt']]], $readerClaims));
        $this->assertSame('plan.txt.zip', $prepared['fileName'], 'one node: its name');
        $driveArchiveId = (int)$prepared['driveArchiveId'];
        $this->assertSame(404, $this->callApi('POST', '/api/drive/archives/' . $driveArchiveId . '/deliveries', null, $this->claims)->getStatusCode(), 'another principal');
        $this->assertSame(['plan.txt' => 'plan at the root'], $this->downloadZip($driveArchiveId, $readerClaims));
        $readOnly = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/archives', ['driveNodeIds' => [$this->nodeIds['plan.txt']]], $readerClaims, null, [], \DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $this->assertSame(403, $readOnly->getStatusCode(), 'a READ_ONLY credential prepares nothing');
        $this->assertSame(403, $this->callBytes('GET', '/drive-content/archives?token=forged.token')->getStatusCode());

        $delivery = static::json($this->callApi('POST', '/api/drive/archives/' . $driveArchiveId . '/deliveries', null, $readerClaims));
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "DriveArchives" SET "expiresAt" = NOW() - INTERVAL \'1 minute\' WHERE "id" = ?', [$driveArchiveId]);
        $this->assertSame(404, $this->callBytes('GET', $delivery['url'])->getStatusCode(), 'an expired archive');
        $this->assertSame(404, $this->callApi('POST', '/api/drive/archives/' . $driveArchiveId . '/deliveries', null, $readerClaims)->getStatusCode());
        $this->assertSame(1, $this->getDriveArchivesService()->deleteExpiredArchives());
    }

    public function testK18BuildsAnArchiveOfBlobsWithTheHostsPaths(): void
    {
        $systemClaims = static::systemClaims('archive-test');
        $this->assertSame(403, $this->callApi('POST', '/api/drive/system/spaces/' . $this->driveSpaceId . '/archives', ['entries' => []], $this->claims)->getStatusCode(), 'SYSTEM only');
        $prepared = $this->callApi('POST', '/api/drive/system/spaces/' . $this->driveSpaceId . '/archives', [
            'entries' => [
                ['driveBlobId' => $this->findCurrentBlobId($this->nodeIds['plan.txt']), 'path' => 'Drive/Ordner/plan.txt'],
                ['driveBlobId' => $this->findCurrentBlobId($this->nodeIds['Berichte/plan.txt']), 'path' => 'Drive/Ordner/plan.txt'],
                ['driveBlobId' => $this->findCurrentBlobId($this->nodeIds['Berichte/2026/blocked.txt']), 'path' => '../Drive/blocked.txt'],
            ],
            'skippedItems' => [['path' => 'Drive/Präsentation', 'reasonCode' => 'EXPORT_FAILED', 'reason' => 'the provider refused the export']],
            'fileName' => 'Google Drive',
        ], $systemClaims);
        $this->assertSame(200, $prepared->getStatusCode(), (string)$prepared->getContent());
        $summary = static::json($prepared);
        $this->assertSame(2, $summary['fileCount']);
        $entries = $this->downloadZip((int)$summary['driveArchiveId'], $systemClaims);
        $this->assertSame('plan at the root', $entries['Drive/Ordner/plan.txt']);
        $this->assertSame('plan in Berichte', $entries['Drive/Ordner/plan (2).txt']);
        $this->assertStringContainsString('Drive/Präsentation: the provider refused the export', $entries['_not-included.txt']);
        $this->assertStringContainsString('Drive/blocked.txt: ', $entries['_not-included.txt']);
        $this->assertCount(3, $entries);
    }

    public function testNamesArePathSegmentsAFileSystemTakes(): void
    {
        $this->assertSame('a_b_c_.txt', DriveArchivesService::sanitizeName('a/b:c?.txt'));
        $this->assertSame('_', DriveArchivesService::sanitizeName('..'));
        $this->assertSame('name', DriveArchivesService::sanitizeName(' name. '));
        $driveArchivePaths = new DriveArchivePaths();
        $this->assertSame('a.txt', $driveArchivePaths->claimUniquePath('a.txt'));
        $this->assertSame('A (2).txt', $driveArchivePaths->claimUniquePath('A.txt'));
        $this->assertSame('a (3).txt', $driveArchivePaths->claimUniquePath('a.txt'));
        $this->assertSame('.env', $driveArchivePaths->claimUniquePath('.env'));
        $this->assertSame('.env (2)', $driveArchivePaths->claimUniquePath('.env'), 'a leading dot is no extension');
        $this->assertSame('Bericht.zip', DriveArchivesService::buildArchiveFileName('Bericht'));
        $this->assertSame('Grusse 2026.zip', DriveArchivesService::buildAsciiFallbackName('Grüsse 2026.zip'));
    }

    /**
     * E6 then E7: the ZIP's entries, name => content (folders '')
     *
     * @param array<string, mixed> $claims
     * @return array<string, string>
     */
    protected function downloadZip(int $driveArchiveId, array $claims): array
    {
        return $this->readZipEntries(static::body($this->requestZip($driveArchiveId, $claims)));
    }

    /**
     * E6 then E7: the answer of the byte route
     *
     * @param array<string, mixed> $claims
     */
    protected function requestZip(int $driveArchiveId, array $claims): Response
    {
        $delivery = $this->callApi('POST', '/api/drive/archives/' . $driveArchiveId . '/deliveries', null, $claims);
        $this->assertSame(200, $delivery->getStatusCode(), (string)$delivery->getContent());
        $url = (string)static::json($delivery)['url'];
        $this->assertStringStartsWith('/drive-content/archives?token=', $url);
        $stream = $this->callBytes('GET', $url);
        $this->assertSame(200, $stream->getStatusCode(), (string)$stream->getContent());
        return $stream;
    }

    /**
     * The entries of a ZIP, name => content (folders '')
     *
     * @return array<string, string>
     */
    protected function readZipEntries(string $zipBytes): array
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'archive-test');
        file_put_contents($zipPath, $zipBytes);
        $zipArchive = new ZipArchive();
        $this->assertTrue($zipArchive->open($zipPath) === true, 'a readable ZIP');
        $entries = [];
        for ($index = 0; $index < $zipArchive->numFiles; $index++) {
            $name = (string)$zipArchive->getNameIndex($index);
            $entries[$name] = str_ends_with($name, '/') ? '' : (string)$zipArchive->getFromIndex($index);
        }
        $zipArchive->close();
        unlink($zipPath);
        return $entries;
    }

    protected function findCurrentBlobId(int $nodeId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = (SELECT "currentVersionId" FROM "DriveNodes" WHERE "id" = ?)',
            [$nodeId]
        );
    }

    protected function createFolder(string $name, ?int $parentNodeId): int
    {
        $body = ['name' => $name] + ($parentNodeId !== null ? ['parentNodeId' => $parentNodeId] : []);
        $folder = $this->callApi('POST', '/api/drive/spaces/' . $this->driveSpaceId . '/folders', $body, $this->claims, 'folder-' . md5($name . $parentNodeId));
        $this->assertSame(200, $folder->getStatusCode(), (string)$folder->getContent());
        return (int)static::json($folder)['driveNode']['id'];
    }

    protected function upload(string $name, string $content, ?int $folderNodeId): int
    {
        $uploaded = $this->uploadFile($this->driveSpaceId, $name, $content, $this->claims, $folderNodeId !== null ? ['folderNodeId' => $folderNodeId] : [], 'zip-' . md5($name . $folderNodeId));
        return (int)$uploaded['driveNode']['id'];
    }

    protected function rename(int $nodeId, string $name): void
    {
        $renamed = $this->callApi('POST', '/api/drive/nodes/' . $nodeId . '/move', ['name' => $name], $this->claims, 'rename-' . md5($name));
        $this->assertSame(200, $renamed->getStatusCode(), (string)$renamed->getContent());
    }

    protected function setBlobState(int $nodeId, string $state, ?string $reasonCode): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "DriveBlobs" SET "state" = ?, "stateReasonCode" = ? WHERE "id" = (SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "id" = (SELECT COALESCE("currentVersionId", "latestVersionId") FROM "DriveNodes" WHERE "id" = ?))',
            [$state, $reasonCode, $nodeId]
        );
    }

    protected function getDriveArchivesService(): DriveArchivesService
    {
        /** @var DriveArchivesService $driveArchivesService */
        $driveArchivesService = \DDD\Infrastructure\Services\DDDService::instance()->getService(DriveArchivesService::class);
        return $driveArchivesService;
    }
}
