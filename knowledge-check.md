# Knowledge check 0.5.2

Version: 0.5.2
Since: v0.5.1

## Changelog entries

- **Fixed: completed uploads whose file was never written are swept (abandoned PENDING blobs).** — `docs/operations.md` › Rollout / Upgrade "0.5.2", Commands (`app:drive:maintain`), Limits (`unfinishedUploadExpiryHours`); `docs/api.md` F5 and K11 rows (`BLOB_PURGED`); SKILL.md task row "Maintenance" and troubleshooting "PENDING blobs without a version pile up"; `references/code-map.md` (`DriveMaintenanceService::sweepAbandonedPendingBlobs()`, `DriveBlobsService::purgeBlob()`, `buildAbandonedPendingCondition()`, `findAbandonedPendingBlobs()`); `config/app/CloudDrive/Server/settings.php` comment of `unfinishedUploadExpiryHours`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveMaintenanceService::sweepAbandonedPendingBlobs()` | src/Domain/CloudDrive/Services/Server/DriveMaintenanceService.php | docs/operations.md › Rollout / Upgrade "0.5.2"; references/code-map.md (services, `DriveMaintenanceService`); SKILL.md task row "Maintenance"; CHANGELOG |
| `DriveBlobsService::buildAbandonedPendingCondition()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | references/code-map.md (services, `DriveBlobsService`); CHANGELOG |
| `DriveBlobsService::findAbandonedPendingBlobs()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | references/code-map.md (services, `DriveBlobsService`); CHANGELOG |

## Knowledge pass (a fresh session, not the one that built the change)

Pending.
