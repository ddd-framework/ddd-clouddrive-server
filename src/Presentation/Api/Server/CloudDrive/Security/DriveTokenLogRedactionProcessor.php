<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * No token reaches a log line (docs/api.md 1.5): the query parameter `token=…` of a delivery URL, and the values of
 * `Authorization`, `X-Drive-Token`, `X-Drive-Context` and `X-Drive-Context-Id`, in the message and anywhere in the
 * context and extra, are replaced by `[redacted]`.
 */
#[AsMonologProcessor]
class DriveTokenLogRedactionProcessor implements ProcessorInterface
{
    public const string REDACTED = '[redacted]';

    /** @var string[] header and field names whose values are secrets (lower case) */
    public const array SECRET_NAMES = ['authorization', 'x-drive-token', 'x-drive-context', 'x-drive-context-id', 'token', 'workingcopytoken', 'uploadtoken'];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: static::redactText($record->message),
            context: static::redactValue($record->context),
            extra: static::redactValue($record->extra),
        );
    }

    public static function redactText(string $text): string
    {
        $text = (string)preg_replace('/([?&]token=)[^&\s"\']+/i', '$1' . self::REDACTED, $text);
        $text = (string)preg_replace('/\b(Bearer)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 ' . self::REDACTED, $text);
        return (string)preg_replace('/\b(X-Drive-(?:Token|Context|Context-Id))(\s*[:=]\s*)[^\s,;"\']+/i', '$1$2' . self::REDACTED, $text);
    }

    public static function redactValue(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && in_array(strtolower(str_replace('_', '-', $key)), self::SECRET_NAMES, true) && (is_string($value) || is_array($value))) {
            return self::REDACTED;
        }
        if (is_string($value)) {
            return static::redactText($value);
        }
        if (is_array($value)) {
            $redacted = [];
            foreach ($value as $childKey => $childValue) {
                $redacted[$childKey] = static::redactValue($childValue, is_string($childKey) ? $childKey : null);
            }
            return $redacted;
        }
        return $value;
    }
}
