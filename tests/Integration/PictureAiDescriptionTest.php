<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaption;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobCaptionsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Libs\Config;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\DriveServerResponses;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/**
 * The picture's AI description on the single-node read (docs/api.md 4.17, C7): a captioned picture answers its caption
 * as `aiDescription` (text, date, model, language, `isAiGenerated`), read from the stored caption row; a picture without
 * caption, a file that is no picture, captions switched off and list answers carry none; a reader without rights on the
 * space gets no node (404) and so no description.
 */
class PictureAiDescriptionTest extends ServerApiTestCase
{
    protected function tearDown(): void
    {
        try {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
        } finally {
            parent::tearDown();
        }
    }

    public function testTheNodeReadAnswersThePicturesAiDescriptionUnderTheReadersRights(): void
    {
        if (!property_exists(DriveNodeGetResponseDto::class, 'aiDescription') || !class_exists(DriveServerResponses::AI_DESCRIPTION_CLASS)) {
            $this->markTestSkipped('Needs mgamadeus/ddd-clouddrive 2.22.0 (DriveNodeGetResponseDto::$aiDescription).');
        }
        $space = $this->createSpace('ai-description', ['ai-description']);
        $claims = static::writerClaims('account:5', ['ai-description']);
        $captioned = $this->uploadFile((int)$space['id'], 'IMG_0042.png', DrivePictureFixtures::buildPng(24, 16), $claims, [], 'ai-captioned')['driveNode'];
        $uncaptioned = $this->uploadFile((int)$space['id'], 'IMG_0043.png', DrivePictureFixtures::buildPng(20, 12), $claims, [], 'ai-uncaptioned')['driveNode'];
        $text = $this->uploadFile((int)$space['id'], 'notes.txt', 'no picture', $claims, [], 'ai-text')['driveNode'];
        $this->writeCaptionRow((int)$space['id'], (int)$captioned['id'], "A realistic watercolour shows a face in close-up.\u{202E} Soft light falls from the left.");
        $this->writeCaptionRow((int)$space['id'], (int)$text['id'], 'A caption row of a file that is no picture.');

        $answer = static::json($this->callApi('GET', '/api/drive/nodes/' . $captioned['id'], null, $claims));
        $aiDescription = $answer['aiDescription'] ?? null;
        unset($aiDescription['objectType']);
        $this->assertSame([
            'text' => 'A realistic watercolour shows a face in close-up. Soft light falls from the left.',
            'generatedAt' => '2026-12-14 09:30:00',
            'model' => 'TEST.VISION_MODEL',
            'isAiGenerated' => true,
            'languageCode' => 'en',
        ], $aiDescription, 'the cleaned caption of the picture');

        $this->assertNull(static::json($this->callApi('GET', '/api/drive/nodes/' . $uncaptioned['id'], null, $claims))['aiDescription'] ?? null, 'a picture without caption');
        $this->assertNull(static::json($this->callApi('GET', '/api/drive/nodes/' . $text['id'], null, $claims))['aiDescription'] ?? null, 'a file that is no picture');

        // a reader without rights on the space: no node, so no description
        $foreign = $this->callApi('GET', '/api/drive/nodes/' . $captioned['id'], null, static::writerClaims('account:6', ['elsewhere']));
        $this->assertSame(404, $foreign->getStatusCode());
        $this->assertStringNotContainsString('watercolour', (string)$foreign->getContent());

        // list answers never carry it
        $this->assertStringNotContainsString('aiDescription', (string)$this->callApi('GET', '/api/drive/spaces/' . $space['id'] . '/children', null, $claims)->getContent());

        // captions switched off for the tenant: the rows stay, the read leaves them out
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.captions.enabled', false);
        $this->assertNull(static::json($this->callApi('GET', '/api/drive/nodes/' . $captioned['id'], null, $claims))['aiDescription'] ?? null, 'captions off');
    }

    public function testANewVersionWithoutCaptionAnswersNone(): void
    {
        if (!property_exists(DriveNodeGetResponseDto::class, 'aiDescription') || !class_exists(DriveServerResponses::AI_DESCRIPTION_CLASS)) {
            $this->markTestSkipped('Needs mgamadeus/ddd-clouddrive 2.22.0 (DriveNodeGetResponseDto::$aiDescription).');
        }
        $space = $this->createSpace('ai-description-versions', ['ai-description-versions']);
        $claims = static::writerClaims('account:7', ['ai-description-versions']);
        $first = $this->uploadFile((int)$space['id'], 'cover.png', DrivePictureFixtures::buildPng(12, 7), $claims, [], 'ai-first')['driveNode'];
        $this->writeCaptionRow((int)$space['id'], (int)$first['id'], 'A red bicycle leans against a garden fence.');
        $this->assertSame('A red bicycle leans against a garden fence.', static::json($this->callApi('GET', '/api/drive/nodes/' . $first['id'], null, $claims))['aiDescription']['text'] ?? null);

        // the caption belongs to the blob: the new version shows another picture, without caption
        $this->uploadFile((int)$space['id'], 'cover.png', DrivePictureFixtures::buildPng(30, 20), $claims, ['expectedLatestVersionId' => $first['latestVersionId']], 'ai-second');
        $this->assertNull(static::json($this->callApi('GET', '/api/drive/nodes/' . $first['id'], null, $claims))['aiDescription'] ?? null);
    }

    /** A CAPTION row for the blob of the node's newest version, as K20 keeps it (the row only: no tile needed) */
    protected function writeCaptionRow(int $driveSpaceId, int $driveNodeId, string $captionText): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $driveBlobId = (int)$connection->fetchOne('SELECT "driveBlobId" FROM "DriveFileVersions" WHERE "driveNodeId" = ? ORDER BY "id" DESC LIMIT 1', [$driveNodeId]);
        $storedJson = DriveBlobCaption::sanitize($driveBlobId, $captionText, ['face'], null, false, 'en', 'TEST.VISION_MODEL', 'TILE', DateTime::fromString('2026-12-14 09:30:00'))->toStoredJson();
        $connection->executeStatement(
            'INSERT INTO "' . DBDriveBlobDerivativeModel::getTableName() . '" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "contentType", "byteSize", "placeholder", "sha256", "generatorVersion", "priority", "attempts", "created", "updated")
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, NOW(), NOW())',
            [
                $driveSpaceId, $driveBlobId, DriveBlobDerivative::KIND_CAPTION, DriveBlobDerivative::VARIANT_CAPTION, DriveBlobDerivative::STATE_READY,
                DriveBlobCaptionsService::CAPTION_CONTENT_TYPE, strlen($storedJson), $storedJson, hash('sha256', $storedJson), DriveBlobCaptionsService::GENERATOR_VERSION,
            ]
        );
    }
}
