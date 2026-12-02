<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Presentation\Api\Server\CloudDrive\Security\DriveTokenLogRedactionProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

/** docs/api.md 1.5: no token in a log line */
class DriveTokenLogRedactionTest extends TestCase
{
    public function testTokensAreRedactedInMessageAndContext(): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'request', Level::Warning, 'GET /drive-content/deliveries?token=abc.def&x=1 Bearer s3cr3t X-Drive-Token: tok.en', [
            'headers' => ['x-drive-token' => ['tok.en'], 'authorization' => 'Bearer s3cr3t', 'accept' => 'application/json'],
            'uri' => 'https://svc/drive-content/deliveries?token=abc.def',
            'X-Drive-Context' => 'eyJ.eyJ.sig',
        ]);
        $redacted = (new DriveTokenLogRedactionProcessor())($record);
        $this->assertStringNotContainsString('abc.def', $redacted->message);
        $this->assertStringNotContainsString('s3cr3t', $redacted->message);
        $this->assertStringNotContainsString('tok.en', $redacted->message);
        $encodedContext = (string)json_encode($redacted->context);
        foreach (['abc.def', 's3cr3t', 'tok.en', 'eyJ.eyJ.sig'] as $secret) {
            $this->assertStringNotContainsString($secret, $encodedContext);
        }
        $this->assertSame('application/json', $redacted->context['headers']['accept']);
    }
}
