#!/bin/bash
# Mutation check of the converter sandbox's guarantees (docs/operations.md › Converter isolation › Sandbox): every
# mutation below breaks one guarantee in a copy of this checkout, and the suite named beside it must fail. Prints one
# line per mutation (CAUGHT / SURVIVED) and exits 1 when one survived.
#
#   tests/Sandbox/run-mutations.sh            # every mutation
#   tests/Sandbox/run-mutations.sh S2 U4      # only these
#
# Not mutated, tested for their behaviour only: the profile's macro switches (MacroSecurityLevel, DisableMacrosExecution)
# and Writer's link update. With all of them relaxed, the image's LibreOffice (--convert-to) still neither ran the
# fixture's load macro nor updated its linked section, so a mutation of one switch shows nothing; tests/Sandbox keeps
# the behaviour (the load macro and linked sections stay inert) against a LibreOffice update. The spreadsheet's
# recalculation switch does change the output and is mutated (S13).
#
# "sandbox" runs tests/Sandbox/run-in-image.sh in the copy (the image's base stage; see that script for what the
# container needs); "unit" runs the named unit tests on this host. `composer install` before (the copy takes vendor/).
set -uo pipefail
cd "$(dirname "$0")/../.."
checkout="$PWD"
copy="$(mktemp -d "${TMPDIR:-/tmp}/clouddrive-mutations.XXXXXX")"
trap 'rm -rf "$copy"' EXIT
rsync -a --exclude .git --exclude var "$checkout"/ "$copy"/

isolation=src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php
renditions=src/Domain/CloudDrive/Services/Server/DriveOfficeRenditionsService.php
settings=src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php
merges=src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php
tenants=src/Domain/CloudDrive/Services/Server/DriveTenantContextService.php
coreProcess=vendor/mgamadeus/ddd/src/Infrastructure/Untrusted/IsolatedProcess.php
sandboxUnitTests='DriveConverterSandboxSettingsTest|DriveTenantLimitsTest|DriveConverterScratchReservationTest|DriveConverterIsolationTest'

# id | guarantee | file | text | replacement | suite ("sandbox" or "unit"); a text holds no "|" (the separator)
mutations=(
    "S1|a job runs in the sandbox|$isolation|        if (\$isolationLevel === DriveConverterRun::ISOLATION_LEVEL_SANDBOX) {|        if (false) {|sandbox"
    "S2|the job directory is read-only|$isolation|        \$isolatedSandboxSettings->readOnlyBindPaths = [rtrim(\$workingDirectory, '/')];|        \$isolatedSandboxSettings->readOnlyBindPaths = [];|sandbox"
    "S3|another tenant's files are not there|$isolation|        \$isolatedSandboxSettings->readOnlyBindPaths = [rtrim(\$workingDirectory, '/')];|        \$isolatedSandboxSettings->readOnlyBindPaths = [rtrim(\$workingDirectory, '/'), sys_get_temp_dir()];|sandbox"
    "S4|the tmpfs has the job's scratch size|$isolation|        \$isolatedSandboxSettings->tmpfsSizeBytes = \$driveConverterSandboxRequest->scratchBytes;|        \$isolatedSandboxSettings->tmpfsSizeBytes = 1073741824;|sandbox"
    "S5|limits are set inside the sandbox|$settings|        return ['--fsize=' . \$this->maxFileBytes, '--nofile=' . \$this->maxOpenFiles, '--nproc=' . \$this->maxProcesses];|        return [];|sandbox"
    "S6|the process limit|$settings|, '--nproc=' . \$this->maxProcesses];|];|sandbox"
    "S7|the file size limit|$settings|        return ['--fsize=' . \$this->maxFileBytes, |        return [|sandbox"
    "S8|the time limit|$isolation|            \$isolatedSandboxSettings,
            \$timeoutSeconds ?? \$driveOfficeRenditionSettings->timeoutSeconds,|            \$isolatedSandboxSettings,
            600,|sandbox"
    "S9|the address space|$isolation|            \$isolatedSandboxSettings,
            \$timeoutSeconds ?? \$driveOfficeRenditionSettings->timeoutSeconds,
            \$isAddressSpaceCapped ? \$driveOfficeRenditionSettings->addressSpaceBytes : null|            \$isolatedSandboxSettings,
            \$timeoutSeconds ?? \$driveOfficeRenditionSettings->timeoutSeconds,
            null|sandbox"
    "S10|a merge's address space|$merges|                static::MERGE_TIMEOUT_SECONDS,
                true,|                static::MERGE_TIMEOUT_SECONDS,
                false,|sandbox"
    "S11|the output cap|$isolation|                if (\$writtenBytes + strlen(\$outputChunk) > \$maxOutputBytes) {|                if (false) {|sandbox"
    "S12|no writable mount beside /tmp (Core's remount, the drive's check)|$coreProcess|'--remount-ro', '/dev', '--remount-ro', '/', |@@|sandbox"
    "S13|a spreadsheet is not recalculated on load (no external reference read)|$renditions|        ['/org.openoffice.Office.Calc/Formula/Load', 'ODFRecalcMode', '1'],|        ['/org.openoffice.Office.Calc/Formula/Load', 'ODFRecalcMode', '0'],|sandbox"
    "U1|without the sandbox renditions and merges are off|$renditions|            if (\$converterSandboxProblem !== null) {
                \$driveOfficeRenditionSettings->enabled = false;|            if (false) {
                \$driveOfficeRenditionSettings->enabled = false;|unit"
    "U2|multi-tenant mode forces the sandbox|$settings|            \$driveOfficeRenditionSettings->isolation = self::ISOLATION_SANDBOX;|            // no forcing|unit"
    "U3|no converter command outside the sandbox in multi-tenant mode|$isolation|DriveTenantRegistryLoader::isMultiTenantMode()
        ) {|DriveTenantRegistryLoader::isMultiTenantMode() && false
        ) {|unit"
    "U4|a Core without the remount keeps the sandbox off|$isolation|            if ((\$remountIndexesByPath[\$readOnlyPath] ?? -1) < \$lastMountIndex) {|            if (false) {|unit"
    "U5|a tenant's budget counts only its own reservations|$tenants|                if ((\$reservation[1] ?? null) === \$tenantId) {|                if (true) {|unit"
    "U6|the tenant's budget is checked|$tenants|            if (\$tenantScratchRoomBytes !== null && \$tenantReservedBytes + \$bytes > \$tenantScratchRoomBytes) {|            if (false) {|unit"
    "U7|a refused reservation never reaches the converter|$renditions|            if (!DriveTenantContextService::instance()->reserveScratchBytes(|            if (false && !DriveTenantContextService::instance()->reserveScratchBytes(|unit"
    "U8|the reservation is given back|$renditions|            if (\$isScratchReserved) {
                DriveTenantContextService::instance()->releaseScratchBytes();|            if (\$isScratchReserved) {
                // not released|unit"
    "U9|the source is read up to its recorded size|$renditions|copyObjectToFileUpTo(\$objectStorage, \$storageKey, \$sourceFilePath, \$recordedBytes)|copyObjectToFileUpTo(\$objectStorage, \$storageKey, \$sourceFilePath, PHP_INT_MAX - 1)|unit"
    "U10|a size that differs from the record is refused|$renditions|        if (\$sourceBytes !== \$recordedBytes) {|        if (false) {|unit"
    "U11|a merge runs only with its reservation|$merges|        if (!\$driveTenantContextService->reserveScratchBytes(|        if (false && !\$driveTenantContextService->reserveScratchBytes(|unit"
    "U12|merges get their own address space and process cap|$merges|        \$mergeSettings->addressSpaceBytes = static::MERGE_ADDRESS_SPACE_BYTES;|        // no merge cap|unit"
)

survived=0
for mutation in "${mutations[@]}"; do
    IFS='|' read -r mutationId guarantee file text replacement suite <<< "$(printf '%s' "$mutation" | tr '\n' '\036')"
    text="$(printf '%s' "$text" | tr '\036' '\n')"
    replacement="$(printf '%s' "$replacement" | tr '\036' '\n')"
    [[ "$replacement" == "@@" ]] && replacement=""
    if [[ $# -gt 0 && ! " $* " =~ " $mutationId " ]]; then
        continue
    fi
    cp "$copy/$file" "$copy/$file.original"
    if ! MUTATION_TEXT="$text" MUTATION_REPLACEMENT="$replacement" perl -0pi -e '$count = s/\Q$ENV{MUTATION_TEXT}\E/$ENV{MUTATION_REPLACEMENT}/g; END { exit($count == 1 ? 0 : 3) }' "$copy/$file"; then
        echo "$mutationId NOT APPLIED  $guarantee (the text is not found exactly once in $file)"
        survived=1
        mv "$copy/$file.original" "$copy/$file"
        continue
    fi
    if [[ "$suite" == sandbox ]]; then
        (cd "$copy" && DDD_CLOUDDRIVE_SERVER_SANDBOX_BUILD=0 tests/Sandbox/run-in-image.sh > "$copy/$mutationId.log" 2>&1)
    else
        (cd "$copy" && php vendor/bin/phpunit --testsuite unit --filter "$sandboxUnitTests" --do-not-cache-result > "$copy/$mutationId.log" 2>&1)
    fi
    if [[ $? -ne 0 ]]; then
        echo "$mutationId CAUGHT    $guarantee ($suite)"
    else
        echo "$mutationId SURVIVED  $guarantee ($suite)"
        survived=1
    fi
    mv "$copy/$file.original" "$copy/$file"
done
exit $survived
