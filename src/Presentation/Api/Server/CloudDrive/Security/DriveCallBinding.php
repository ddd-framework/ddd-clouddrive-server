<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use Symfony\Component\HttpFoundation\Request;

/**
 * The canonical call of docs/api.md 1.3 (`cb`) and 4.2 (request hash): the method in upper case, a space, the
 * percent-decoded path from the service's root (`/api/drive/…`, `/drive-content/…`), no query.
 */
class DriveCallBinding
{
    public static function canonicalCall(string $method, string $path): string
    {
        return strtoupper($method) . ' ' . rawurldecode($path);
    }

    /** The lowercase hex SHA-256 the context's `cb` must equal */
    public static function hashOfCall(string $method, string $path): string
    {
        return hash('sha256', static::canonicalCall($method, $path));
    }

    public static function hashOfRequest(Request $request): string
    {
        return static::hashOfCall($request->getMethod(), $request->getPathInfo());
    }

    /**
     * The request hash of an operation key (4.2): the canonical call, the canonical JSON body (keys sorted at every
     * level, no insignificant whitespace), the context's principal and mode.
     */
    public static function hashOfOperation(Request $request, string $principalKey, string $mode): string
    {
        return hash('sha256', implode("\n", [
            static::canonicalCall($request->getMethod(), $request->getPathInfo()),
            static::canonicalJson((string)$request->getContent()),
            $principalKey,
            $mode,
        ]));
    }

    public static function canonicalJson(string $body): string
    {
        if (trim($body) === '') {
            return '';
        }
        $decodedBody = json_decode($body, true);
        if (!is_array($decodedBody)) {
            // not a JSON object: the bytes themselves
            return $body;
        }
        return (string)json_encode(static::sortKeys($decodedBody), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @param array<mixed> $value */
    protected static function sortKeys(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = static::sortKeys($item);
            }
        }
        return $value;
    }
}
