<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\S3\S3Client;
use DDD\Domain\CloudDrive\Entities\Server\StoreProbes\DriveStoreProbeResult;
use DDD\Domain\CloudDrive\Entities\Server\StoreProbes\DriveStoreProbeResults;
use DDD\Domain\CloudDrive\Entities\Server\StoreProbes\DriveStoreVersionCount;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Infrastructure\ObjectStorage\StreamingObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\ObjectStorageService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * `app:drive:store-probe` (docs/operations.md › Store probe): checks a bucket for the guarantees the service builds
 * on, before a provider is chosen. Everything runs below a key prefix of its own (`_probe/<random>/`, inside the store's
 * `PREFIX`) and is removed at the end, old versions and delete markers included.
 *
 * Through the store adapter (every driver): conditional PUT (`If-None-Match: *`, a second PUT is refused), conditional
 * copy, conditional multipart completion (the adapter's look-first must refuse it even where the store ignores the
 * condition), HEAD, ranged GET, delete. Against the bucket itself (s3 driver only): whether the store honours the
 * condition on a copy and on a multipart completion, versioning with its old versions and delete markers and a
 * `NoncurrentVersionExpiration` rule, object lock or retention on a new object.
 */
class DriveStoreProbeService extends Service
{
    public const string PROBE_PREFIX = '_probe/';

    public const string CHECK_CONDITIONAL_PUT = 'conditional PUT (If-None-Match: *)';
    public const string CHECK_CONDITIONAL_COPY = 'conditional copy (copyObject createOnly)';
    public const string CHECK_CONDITIONAL_COPY_STORE = 'store honours If-None-Match on CopyObject';
    public const string CHECK_CONDITIONAL_COMPLETE = 'conditional multipart completion (service)';
    public const string CHECK_CONDITIONAL_COMPLETE_STORE = 'store honours If-None-Match on CompleteMultipartUpload';
    public const string CHECK_HEAD = 'HEAD';
    public const string CHECK_RANGE = 'GET with Range';
    public const string CHECK_DELETE = 'delete';
    public const string CHECK_VERSIONING = 'versioning: old versions expire';
    public const string CHECK_OBJECT_LOCK = 'no object lock or retention';
    public const string CHECK_CLEANUP = 'cleanup of the probe prefix';

    /** The configured drive store */
    public function probeConfiguredStore(): DriveStoreProbeResults
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        /** @var ObjectStorageService $objectStorageService */
        $objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
        $objectStorageSettings = $objectStorageService->getObjectStorageSettings($driveBlobsService->getObjectStorageName());
        $s3Client = $objectStorageSettings->driver === ObjectStorageSettings::DRIVER_S3 ? static::createS3Client($objectStorageSettings) : null;
        return $this->probeStore($driveBlobsService->getObjectStorage(), $s3Client, $objectStorageSettings);
    }

    /**
     * @param S3Client|null $s3Client the bucket itself (s3 driver); null: the bucket-level checks are unsupported
     */
    public function probeStore(ObjectStorage $objectStorage, ?S3Client $s3Client = null, ?ObjectStorageSettings $objectStorageSettings = null): DriveStoreProbeResults
    {
        $probePrefix = self::PROBE_PREFIX . bin2hex(random_bytes(6)) . '/';
        $driveStoreProbeResults = new DriveStoreProbeResults();
        $checkNames = [
            self::CHECK_CONDITIONAL_PUT, self::CHECK_CONDITIONAL_COPY, self::CHECK_CONDITIONAL_COPY_STORE, self::CHECK_CONDITIONAL_COMPLETE,
            self::CHECK_CONDITIONAL_COMPLETE_STORE, self::CHECK_HEAD, self::CHECK_RANGE, self::CHECK_DELETE, self::CHECK_VERSIONING,
            self::CHECK_OBJECT_LOCK,
        ];
        foreach ($checkNames as $checkName) {
            try {
                $driveStoreProbeResult = $this->runCheck($checkName, $objectStorage, $s3Client, $objectStorageSettings, $probePrefix);
            } catch (Throwable $throwable) {
                // one failing check never stops the others; the table shows why (status and code, never a credential)
                $driveStoreProbeResult = DriveStoreProbeResult::create($checkName, DriveStoreProbeResult::OUTCOME_FAIL, true, 'error: ' . static::describeThrowable($throwable));
            }
            $driveStoreProbeResults->add($driveStoreProbeResult);
        }
        $cleanupResult = $this->cleanUp($objectStorage, $s3Client, $objectStorageSettings, $probePrefix);
        $driveStoreProbeResults->add($cleanupResult);
        return $driveStoreProbeResults;
    }

    /** One check of {@see probeStore()} by its name */
    protected function runCheck(string $checkName, ObjectStorage $objectStorage, ?S3Client $s3Client, ?ObjectStorageSettings $objectStorageSettings, string $probePrefix): DriveStoreProbeResult
    {
        return match ($checkName) {
            self::CHECK_CONDITIONAL_PUT => $this->checkConditionalPut($objectStorage, $probePrefix),
            self::CHECK_CONDITIONAL_COPY => $this->checkConditionalCopy($objectStorage, $probePrefix),
            self::CHECK_CONDITIONAL_COPY_STORE => $this->checkConditionalCopyInStore($s3Client, $objectStorageSettings, $probePrefix),
            self::CHECK_CONDITIONAL_COMPLETE => $this->checkConditionalComplete($objectStorage, $probePrefix),
            self::CHECK_CONDITIONAL_COMPLETE_STORE => $this->checkConditionalCompleteInStore($s3Client, $objectStorageSettings, $probePrefix),
            self::CHECK_HEAD => $this->checkHead($objectStorage, $probePrefix),
            self::CHECK_RANGE => $this->checkRange($objectStorage, $probePrefix),
            self::CHECK_DELETE => $this->checkDelete($objectStorage, $probePrefix),
            self::CHECK_VERSIONING => $this->checkVersioning($s3Client, $objectStorageSettings, $probePrefix),
            self::CHECK_OBJECT_LOCK => $this->checkObjectLock($s3Client, $objectStorageSettings, $probePrefix),
        };
    }

    protected function checkConditionalPut(ObjectStorage $objectStorage, string $probePrefix): DriveStoreProbeResult
    {
        $key = $probePrefix . 'conditional-put';
        if (!$objectStorage->putObjectIfAbsent($key, 'first', 'text/plain')) {
            return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_PUT, DriveStoreProbeResult::OUTCOME_FAIL, true, 'the first PUT on a free key was refused');
        }
        $isSecondWritten = $objectStorage->putObjectIfAbsent($key, 'second', 'text/plain');
        $content = $objectStorage->getObjectContent($key);
        if ($isSecondWritten || $content !== 'first') {
            return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_PUT, DriveStoreProbeResult::OUTCOME_FAIL, true, 'a second PUT replaced the object (the store ignores If-None-Match)');
        }
        return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_PUT, DriveStoreProbeResult::OUTCOME_PASS, true, 'second PUT refused, object kept');
    }

    protected function checkConditionalCopy(ObjectStorage $objectStorage, string $probePrefix): DriveStoreProbeResult
    {
        $sourceKey = $probePrefix . 'copy-source';
        $targetKey = $probePrefix . 'copy-target';
        $objectStorage->putObject($sourceKey, 'source', 'text/plain');
        if (!$objectStorage->copyObject($sourceKey, $targetKey, true)) {
            return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COPY, DriveStoreProbeResult::OUTCOME_FAIL, true, 'the copy to a free key was refused');
        }
        $objectStorage->putObject($sourceKey, 'changed', 'text/plain');
        $isSecondCopied = $objectStorage->copyObject($sourceKey, $targetKey, true);
        if ($isSecondCopied || $objectStorage->getObjectContent($targetKey) !== 'source') {
            return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COPY, DriveStoreProbeResult::OUTCOME_FAIL, true, 'a second create-only copy replaced the target');
        }
        return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COPY, DriveStoreProbeResult::OUTCOME_PASS, true, 'second copy refused, target kept');
    }

    /** Not required: the adapter looks first (a race between look and copy stays open on such a store) */
    protected function checkConditionalCopyInStore(?S3Client $s3Client, ?ObjectStorageSettings $objectStorageSettings, string $probePrefix): DriveStoreProbeResult
    {
        if ($s3Client === null || $objectStorageSettings === null) {
            return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COPY_STORE, DriveStoreProbeResult::OUTCOME_UNSUPPORTED, false, 'no S3 bucket (driver ' . ($objectStorageSettings->driver ?? 'unknown') . ')');
        }
        $sourceKey = $objectStorageSettings->prefix . $probePrefix . 'store-copy-source';
        $targetKey = $objectStorageSettings->prefix . $probePrefix . 'store-copy-target';
        $s3Client->putObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $sourceKey, 'Body' => 'source'])->resolve();
        $s3Client->putObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $targetKey, 'Body' => 'target'])->resolve();
        return $this->classifyConditionalAnswer(
            self::CHECK_CONDITIONAL_COPY_STORE,
            'the adapter looks first, so the service still refuses; a race between look and copy stays open',
            static::sendConditionalCopy(...),
            $s3Client,
            $objectStorageSettings,
            $sourceKey,
            $targetKey
        );
    }

    /** CopyObject onto `$targetKey` with `If-None-Match: *` */
    protected static function sendConditionalCopy(S3Client $s3Client, ObjectStorageSettings $objectStorageSettings, string $sourceKey, string $targetKey): void
    {
        $s3Client->copyObject([
            'Bucket' => $objectStorageSettings->bucket,
            'Key' => $targetKey,
            'CopySource' => $objectStorageSettings->bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $sourceKey))),
            'IfNoneMatch' => '*',
        ])->resolve();
    }

    protected function checkConditionalComplete(ObjectStorage $objectStorage, string $probePrefix): DriveStoreProbeResult
    {
        $key = $probePrefix . 'complete-existing';
        $objectStorage->putObject($key, 'existing', 'text/plain');
        $uploadId = $objectStorage->createMultipartUpload($key, 'text/plain');
        try {
            if (!$objectStorage instanceof StreamingObjectStorage) {
                return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COMPLETE, DriveStoreProbeResult::OUTCOME_UNSUPPORTED, true, 'the store adapter streams no parts');
            }
            $partStream = fopen('php://memory', 'r+b');
            fwrite($partStream, 'replacement');
            rewind($partStream);
            $objectStorage->uploadPartFromStream($key, $uploadId, 1, $partStream, strlen('replacement'));
            fclose($partStream);
            $isCompleted = $objectStorage->completeMultipartUpload($key, $uploadId, null, true);
        } finally {
            $objectStorage->abortMultipartUpload($key, $uploadId);
        }
        if ($isCompleted || $objectStorage->getObjectContent($key) !== 'existing') {
            return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COMPLETE, DriveStoreProbeResult::OUTCOME_FAIL, true, 'a create-only completion replaced an existing object');
        }
        return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COMPLETE, DriveStoreProbeResult::OUTCOME_PASS, true, 'completion onto an existing key refused, object kept');
    }

    /** Not required: the adapter looks first; reported so a provider that ignores the condition is known */
    protected function checkConditionalCompleteInStore(?S3Client $s3Client, ?ObjectStorageSettings $objectStorageSettings, string $probePrefix): DriveStoreProbeResult
    {
        if ($s3Client === null || $objectStorageSettings === null) {
            return DriveStoreProbeResult::create(self::CHECK_CONDITIONAL_COMPLETE_STORE, DriveStoreProbeResult::OUTCOME_UNSUPPORTED, false, 'no S3 bucket (driver ' . ($objectStorageSettings->driver ?? 'unknown') . ')');
        }
        $key = $objectStorageSettings->prefix . $probePrefix . 'store-complete-existing';
        $s3Client->putObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key, 'Body' => 'existing'])->resolve();
        $uploadId = (string)$s3Client->createMultipartUpload(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key])->getUploadId();
        try {
            $etag = (string)$s3Client->uploadPart(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => 1, 'Body' => 'replacement'])->getEtag();
            return $this->classifyConditionalAnswer(
                self::CHECK_CONDITIONAL_COMPLETE_STORE,
                'the adapter looks first (see the service row); a race between look and completion stays open',
                static::sendConditionalComplete(...),
                $s3Client,
                $objectStorageSettings,
                $key,
                $uploadId,
                $etag
            );
        } finally {
            try {
                $s3Client->abortMultipartUpload(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key, 'UploadId' => $uploadId])->resolve();
            } catch (Throwable) {
                // completed (the store ignored the condition) or already gone: nothing to abort
            }
        }
    }

    /** CompleteMultipartUpload of the single part `$etag` onto `$key` with `If-None-Match: *` */
    protected static function sendConditionalComplete(S3Client $s3Client, ObjectStorageSettings $objectStorageSettings, string $key, string $uploadId, string $etag): void
    {
        $s3Client->completeMultipartUpload([
            'Bucket' => $objectStorageSettings->bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => [['PartNumber' => 1, 'ETag' => $etag]]],
            'IfNoneMatch' => '*',
        ])->resolve();
    }

    protected function checkHead(ObjectStorage $objectStorage, string $probePrefix): DriveStoreProbeResult
    {
        $key = $probePrefix . 'head';
        $objectStorage->putObject($key, 'head-bytes', 'text/plain');
        $objectStorageObject = $objectStorage->headObject($key);
        if ($objectStorageObject === null || $objectStorageObject->size !== strlen('head-bytes')) {
            return DriveStoreProbeResult::create(self::CHECK_HEAD, DriveStoreProbeResult::OUTCOME_FAIL, true, 'HEAD did not answer the size');
        }
        if ($objectStorage->headObject($probePrefix . 'missing') !== null) {
            return DriveStoreProbeResult::create(self::CHECK_HEAD, DriveStoreProbeResult::OUTCOME_FAIL, true, 'HEAD of a missing key answered an object');
        }
        return DriveStoreProbeResult::create(self::CHECK_HEAD, DriveStoreProbeResult::OUTCOME_PASS, true, 'size ' . $objectStorageObject->size . ', etag ' . ($objectStorageObject->etag !== null ? 'present' : 'absent') . '; missing key = 404');
    }

    protected function checkRange(ObjectStorage $objectStorage, string $probePrefix): DriveStoreProbeResult
    {
        $key = $probePrefix . 'range';
        $objectStorage->putObject($key, '0123456789', 'text/plain');
        $rangeContent = $objectStorage->getObjectContentRange($key, 3, 4);
        if ($rangeContent !== '3456') {
            return DriveStoreProbeResult::create(self::CHECK_RANGE, DriveStoreProbeResult::OUTCOME_FAIL, true, 'bytes 3-6 answered ' . var_export($rangeContent, true));
        }
        return DriveStoreProbeResult::create(self::CHECK_RANGE, DriveStoreProbeResult::OUTCOME_PASS, true, 'bytes 3-6 exact');
    }

    protected function checkDelete(ObjectStorage $objectStorage, string $probePrefix): DriveStoreProbeResult
    {
        $key = $probePrefix . 'delete';
        $objectStorage->putObject($key, 'gone', 'text/plain');
        $objectStorage->deleteObject($key);
        if ($objectStorage->objectExists($key)) {
            return DriveStoreProbeResult::create(self::CHECK_DELETE, DriveStoreProbeResult::OUTCOME_FAIL, true, 'the object is still there after its delete');
        }
        return DriveStoreProbeResult::create(self::CHECK_DELETE, DriveStoreProbeResult::OUTCOME_PASS, true, 'deleted, HEAD answers 404');
    }

    /**
     * A versioned bucket keeps a deleted object as an old version behind a delete marker: an erase or purge of the
     * service frees nothing unless a lifecycle rule expires old versions (`NoncurrentVersionExpiration`)
     */
    protected function checkVersioning(?S3Client $s3Client, ?ObjectStorageSettings $objectStorageSettings, string $probePrefix): DriveStoreProbeResult
    {
        if ($s3Client === null || $objectStorageSettings === null) {
            return DriveStoreProbeResult::create(self::CHECK_VERSIONING, DriveStoreProbeResult::OUTCOME_UNSUPPORTED, false, 'no S3 bucket (driver ' . ($objectStorageSettings->driver ?? 'unknown') . ')');
        }
        try {
            $versioningStatus = (string)$s3Client->getBucketVersioning(['Bucket' => $objectStorageSettings->bucket])->getStatus();
        } catch (HttpException $httpException) {
            return DriveStoreProbeResult::create(self::CHECK_VERSIONING, DriveStoreProbeResult::OUTCOME_UNSUPPORTED, false, 'GetBucketVersioning: ' . static::describeThrowable($httpException));
        }
        $versionedKey = $objectStorageSettings->prefix . $probePrefix . 'versioned';
        $s3Client->putObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $versionedKey, 'Body' => 'one'])->resolve();
        $s3Client->putObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $versionedKey, 'Body' => 'two'])->resolve();
        $s3Client->deleteObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $versionedKey])->resolve();
        $driveStoreVersionCount = $this->countVersions($s3Client, $objectStorageSettings, $objectStorageSettings->prefix . $probePrefix . 'versioned');
        $listingProblem = $driveStoreVersionCount->listingProblem;
        if ($versioningStatus !== 'Enabled' && $versioningStatus !== 'Suspended') {
            $outcome = $driveStoreVersionCount->oldVersions === 0 && $driveStoreVersionCount->deleteMarkers === 0 ? DriveStoreProbeResult::OUTCOME_PASS : DriveStoreProbeResult::OUTCOME_FAIL;
            return DriveStoreProbeResult::create(self::CHECK_VERSIONING, $outcome, true, 'versioning off' . ($listingProblem !== null ? ' (ListObjectVersions: ' . $listingProblem . ')' : '; a delete leaves nothing behind'));
        }
        $expiryRule = $this->findNoncurrentVersionExpiryRule($s3Client, $objectStorageSettings);
        $seen = sprintf('versioning %s; after a delete %s old version(s), %s delete marker(s)', $versioningStatus, $listingProblem === null ? (string)$driveStoreVersionCount->oldVersions : '?', $listingProblem === null ? (string)$driveStoreVersionCount->deleteMarkers : '?');
        if ($expiryRule === null) {
            return DriveStoreProbeResult::create(self::CHECK_VERSIONING, DriveStoreProbeResult::OUTCOME_FAIL, true, $seen . '; no lifecycle rule with NoncurrentVersionExpiration over the store prefix: deleted bytes stay forever. Add one (e.g. NoncurrentDays 1) or turn versioning off');
        }
        return DriveStoreProbeResult::create(self::CHECK_VERSIONING, DriveStoreProbeResult::OUTCOME_PASS, true, $seen . '; old versions expire by rule ' . $expiryRule);
    }

    /** A retained or locked object cannot be deleted: purges and erases of the service would fail */
    protected function checkObjectLock(?S3Client $s3Client, ?ObjectStorageSettings $objectStorageSettings, string $probePrefix): DriveStoreProbeResult
    {
        if ($s3Client === null || $objectStorageSettings === null) {
            return DriveStoreProbeResult::create(self::CHECK_OBJECT_LOCK, DriveStoreProbeResult::OUTCOME_UNSUPPORTED, false, 'no S3 bucket (driver ' . ($objectStorageSettings->driver ?? 'unknown') . ')');
        }
        $key = $objectStorageSettings->prefix . $probePrefix . 'lock';
        $s3Client->putObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key, 'Body' => 'lock'])->resolve();
        $headObjectOutput = $s3Client->headObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key]);
        $lockMode = $headObjectOutput->getObjectLockMode();
        $legalHold = $headObjectOutput->getObjectLockLegalHoldStatus();
        $retainUntil = $headObjectOutput->getObjectLockRetainUntilDate();
        if ($lockMode !== null || $legalHold === 'ON' || $retainUntil !== null) {
            return DriveStoreProbeResult::create(self::CHECK_OBJECT_LOCK, DriveStoreProbeResult::OUTCOME_FAIL, true, sprintf('a new object is locked (mode %s, legal hold %s, until %s): deletes of the service fail', $lockMode ?? '-', $legalHold ?? '-', $retainUntil?->format('c') ?? '-'));
        }
        $s3Client->deleteObject(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key])->resolve();
        return DriveStoreProbeResult::create(self::CHECK_OBJECT_LOCK, DriveStoreProbeResult::OUTCOME_PASS, true, 'no default retention, no legal hold; delete allowed');
    }

    /**
     * Removes everything below the probe prefix: open multipart uploads, objects and, on a versioned bucket, every
     * version and delete marker
     */
    protected function cleanUp(ObjectStorage $objectStorage, ?S3Client $s3Client, ?ObjectStorageSettings $objectStorageSettings, string $probePrefix): DriveStoreProbeResult
    {
        try {
            if ($objectStorage instanceof StreamingObjectStorage) {
                foreach ($objectStorage->listMultipartUploads($probePrefix)->getElements() as $objectStorageMultipartUpload) {
                    $objectStorage->abortMultipartUpload($objectStorageMultipartUpload->key, $objectStorageMultipartUpload->uploadId);
                }
            }
            $keys = [];
            foreach ($objectStorage->listObjects($probePrefix)->getElements() as $objectStorageObject) {
                $keys[] = $objectStorageObject->key;
            }
            if ($keys !== []) {
                $objectStorage->deleteObjects($keys);
            }
            $leftVersions = 0;
            if ($s3Client !== null && $objectStorageSettings !== null) {
                $leftVersions = $this->deleteAllVersions($s3Client, $objectStorageSettings, $objectStorageSettings->prefix . $probePrefix);
            }
            $leftObjects = $objectStorage->listObjects($probePrefix)->count();
            if ($leftObjects > 0 || $leftVersions > 0) {
                return DriveStoreProbeResult::create(self::CHECK_CLEANUP, DriveStoreProbeResult::OUTCOME_FAIL, true, sprintf('%d object(s) and %d version(s) left below %s', $leftObjects, $leftVersions, $probePrefix));
            }
            return DriveStoreProbeResult::create(self::CHECK_CLEANUP, DriveStoreProbeResult::OUTCOME_PASS, true, 'nothing left below ' . $probePrefix);
        } catch (Throwable $throwable) {
            return DriveStoreProbeResult::create(self::CHECK_CLEANUP, DriveStoreProbeResult::OUTCOME_FAIL, true, 'error: ' . static::describeThrowable($throwable) . '; remove ' . $probePrefix . ' by hand');
        }
    }

    /**
     * The answer to a request sent with `If-None-Match: *` onto an existing key: 412 (or 409) = honoured, success =
     * ignored, 501 / NotImplemented = unsupported. `$conditionalRequest` is called with `$arguments`.
     */
    protected function classifyConditionalAnswer(string $check, string $ignoredNote, callable $conditionalRequest, mixed ...$arguments): DriveStoreProbeResult
    {
        try {
            $conditionalRequest(...$arguments);
        } catch (HttpException $httpException) {
            $status = $httpException->getResponse()->getStatusCode();
            if ($status === 412 || $status === 409) {
                return DriveStoreProbeResult::create($check, DriveStoreProbeResult::OUTCOME_PASS, false, 'answered ' . $status);
            }
            if ($status === 501 || $httpException->getAwsCode() === 'NotImplemented') {
                return DriveStoreProbeResult::create($check, DriveStoreProbeResult::OUTCOME_UNSUPPORTED, false, 'answered ' . $status . ' NotImplemented; ' . $ignoredNote);
            }
            return DriveStoreProbeResult::create($check, DriveStoreProbeResult::OUTCOME_FAIL, false, 'answered ' . static::describeThrowable($httpException));
        }
        return DriveStoreProbeResult::create($check, DriveStoreProbeResult::OUTCOME_FAIL, false, 'ignored (the object was replaced); ' . $ignoredNote);
    }

    /** Old versions and delete markers below `$keyPrefix` */
    protected function countVersions(S3Client $s3Client, ObjectStorageSettings $objectStorageSettings, string $keyPrefix): DriveStoreVersionCount
    {
        try {
            $listObjectVersionsOutput = $s3Client->listObjectVersions(['Bucket' => $objectStorageSettings->bucket, 'Prefix' => $keyPrefix]);
            $oldVersions = 0;
            foreach ($listObjectVersionsOutput->getVersions() as $objectVersion) {
                $oldVersions += $objectVersion->getIsLatest() ? 0 : 1;
            }
            $deleteMarkers = 0;
            foreach ($listObjectVersionsOutput->getDeleteMarkers() as $deleteMarkerEntry) {
                $deleteMarkers++;
            }
            return DriveStoreVersionCount::create($oldVersions, $deleteMarkers);
        } catch (HttpException $httpException) {
            return DriveStoreVersionCount::create(0, 0, static::describeThrowable($httpException));
        }
    }

    /** The id of an enabled lifecycle rule that expires old versions and covers the store's prefix; null without one */
    protected function findNoncurrentVersionExpiryRule(S3Client $s3Client, ObjectStorageSettings $objectStorageSettings): ?string
    {
        try {
            $rules = $s3Client->getBucketLifecycleConfiguration(['Bucket' => $objectStorageSettings->bucket])->getRules();
        } catch (HttpException) {
            // NoSuchLifecycleConfiguration (404) or not supported: no rule
            return null;
        }
        foreach ($rules as $lifecycleRule) {
            if ($lifecycleRule->getStatus() !== 'Enabled' || $lifecycleRule->getNoncurrentVersionExpiration() === null) {
                continue;
            }
            $rulePrefix = (string)($lifecycleRule->getFilter()?->getPrefix() ?? $lifecycleRule->getFilter()?->getAnd()?->getPrefix() ?? $lifecycleRule->getPrefix() ?? '');
            if ($rulePrefix === '' || str_starts_with($objectStorageSettings->prefix, $rulePrefix)) {
                return (string)($lifecycleRule->getId() ?? 'without id') . ' (NoncurrentDays ' . ($lifecycleRule->getNoncurrentVersionExpiration()->getNoncurrentDays() ?? '-') . ')';
            }
        }
        return null;
    }

    /** Deletes every version and delete marker below the prefix; answers how many are left */
    protected function deleteAllVersions(S3Client $s3Client, ObjectStorageSettings $objectStorageSettings, string $keyPrefix): int
    {
        try {
            $listObjectVersionsOutput = $s3Client->listObjectVersions(['Bucket' => $objectStorageSettings->bucket, 'Prefix' => $keyPrefix]);
            $versionedKeys = [];
            foreach ($listObjectVersionsOutput->getVersions() as $objectVersion) {
                $versionedKeys[] = [(string)$objectVersion->getKey(), $objectVersion->getVersionId()];
            }
            foreach ($listObjectVersionsOutput->getDeleteMarkers() as $deleteMarkerEntry) {
                $versionedKeys[] = [(string)$deleteMarkerEntry->getKey(), $deleteMarkerEntry->getVersionId()];
            }
        } catch (HttpException) {
            // a store without ListObjectVersions keeps no versions
            return 0;
        }
        foreach ($versionedKeys as [$key, $versionId]) {
            $s3Client->deleteObject(array_filter(['Bucket' => $objectStorageSettings->bucket, 'Key' => $key, 'VersionId' => $versionId], static fn(mixed $value): bool => $value !== null && $value !== 'null'))->resolve();
        }
        $left = 0;
        foreach ($s3Client->listObjectVersions(['Bucket' => $objectStorageSettings->bucket, 'Prefix' => $keyPrefix])->getVersions() as $objectVersion) {
            $left++;
        }
        return $left;
    }

    /** The S3 client of the store's settings (the store adapter's own is not reachable from outside) */
    public static function createS3Client(ObjectStorageSettings $objectStorageSettings): S3Client
    {
        return new S3Client(array_filter([
            'region' => $objectStorageSettings->region,
            'endpoint' => $objectStorageSettings->endpoint,
            'accessKeyId' => $objectStorageSettings->accessKey,
            'accessKeySecret' => $objectStorageSettings->secretKey,
            'pathStyleEndpoint' => $objectStorageSettings->pathStyle ? 'true' : 'false',
        ], static fn(mixed $value): bool => $value !== null));
    }

    /** Status, S3 code and message of a failure; never a request with its signature */
    public static function describeThrowable(Throwable $throwable): string
    {
        if ($throwable instanceof HttpException) {
            try {
                $status = (string)$throwable->getResponse()->getStatusCode();
            } catch (Throwable) {
                $status = '?';
            }
            return trim($status . ' ' . ($throwable->getAwsCode() ?? '') . ' ' . ($throwable->getAwsMessage() ?? ''));
        }
        return $throwable::class . ': ' . mb_substr($throwable->getMessage(), 0, 200);
    }
}
