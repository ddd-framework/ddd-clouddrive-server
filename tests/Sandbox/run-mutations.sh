#!/bin/bash
# Mutation check of the converter sandbox's guarantees (docs/operations.md › Converter isolation › Sandbox): every
# mutation below breaks one guarantee in a copy of this checkout, and the suite named beside it must fail. First the
# suites run unmutated (the baseline must pass, else nothing is reported: exit 2). Then one line per mutation:
#   CAUGHT (assertion)  a test's assertion failed;
#   CAUGHT (error)      a test ended in an exception of the code under test (PHPUnit "Errors"), no assertion failed;
#   SURVIVED            every test passed;
#   EXECUTION ERROR     a suite did not run to its summary (Docker, the image, PHP itself): nothing is known.
# Exits 1 when a mutation survived, was not applied or ended in an execution error.
#
#   tests/Sandbox/run-mutations.sh            # every mutation
#   tests/Sandbox/run-mutations.sh S2 U4      # only these
#
# Not mutated, tested for their behaviour only: the profile's macro switches (MacroSecurityLevel, DisableMacrosExecution)
# and Writer's link update. With all of them relaxed, the image's LibreOffice (--convert-to) still neither ran the
# fixture's load macro nor updated its linked section, so a mutation of one switch shows nothing; tests/Sandbox keeps
# the behaviour (the load macro and linked sections stay inert) against a LibreOffice update. The spreadsheet's
# recalculation switch does change the output and is mutated (S13). The clone3 rule is mutated to EPERM, not removed: the
# container profile of the suite (Docker's default plus bubblewrap's calls) answers clone3 with ENOSYS itself, so a
# missing rule shows nothing there; under gVisor or another runtime the program's rule is what answers.
#
# "sandbox" runs tests/Sandbox/run-in-image.sh in the copy (the image's base stage; see that script for what the
# container needs); "seccomp" builds the seccomp program from the copy's source (Dockerfile stage
# sandbox-seccomp-program) and runs that suite with it mounted over the image's; "unit" runs the named unit tests on
# this host. `composer install` before (the copy takes vendor/).
set -uo pipefail
cd "$(dirname "$0")/../.."
checkout="$PWD"
copy="$(mktemp -d "${TMPDIR:-/tmp}/clouddrive-mutations.XXXXXX")"
trap 'rm -rf "$copy"' EXIT
# a link that leaves the checkout (vendor/ or a package linked from elsewhere) is copied as what it points to: a
# mutation of the copy never reaches the original
rsync -a --copy-unsafe-links --exclude .git --exclude var "$checkout"/ "$copy"/
copyRealPath="$(cd "$copy" && pwd -P)"
while IFS= read -r -d '' linkPath; do
    linkTarget="$(cd "$(dirname "$linkPath")" && cd "$(dirname "$(readlink "$linkPath")")" 2>/dev/null && pwd -P)"
    if [[ -z "$linkTarget" || "$linkTarget" != "$copyRealPath"* ]]; then
        echo "the copy still links outside itself: $linkPath" >&2
        exit 2
    fi
done < <(find "$copy" -type l -print0)

isolation=src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php
renditions=src/Domain/CloudDrive/Services/Server/DriveOfficeRenditionsService.php
settings=src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php
merges=src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php
tenants=src/Domain/CloudDrive/Services/Server/DriveTenantContextService.php
coreProcess=vendor/mgamadeus/ddd/src/Infrastructure/Untrusted/IsolatedProcess.php
seccompSource=docker/sandbox-seccomp/clouddrive-sandbox-seccomp.c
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
    "S14|the seccomp program holds in every job (no SysV IPC, no memfd)|$isolation|        \$isolatedSandboxSettings->seccompProgramPath = \$driveOfficeRenditionSettings->sandboxSeccompProgramPath;|        \$isolatedSandboxSettings->seccompProgramPath = null;|sandbox"
    "U1|without the sandbox renditions and merges are off|$renditions|            if (\$converterSandboxProblem !== null) {
                \$driveOfficeRenditionSettings->enabled = false;|            if (false) {
                \$driveOfficeRenditionSettings->enabled = false;|unit"
    "U2|multi-tenant mode forces the sandbox|$settings|            \$driveOfficeRenditionSettings->isolation = self::ISOLATION_SANDBOX;|            // no forcing|unit"
    "U3|no converter command outside the sandbox in multi-tenant mode|$isolation|DriveTenantRegistryLoader::isMultiTenantMode()
        ) {|DriveTenantRegistryLoader::isMultiTenantMode() && false
        ) {|unit"
    "U4|a Core without the remount keeps the sandbox off|$isolation|            if ((\$remountIndexesByPath[\$readOnlyPath] ?? -1) < \$lastMountIndex) {|            if (false) {|unit"
    "U5|a tenant's budget counts only its own reservations|$tenants|                \$tenantReservedBytes = (\$reservedTenantByProcessId[\$processId] ?? null) === \$tenantId ? \$reservedBytes : 0;|                \$tenantReservedBytes = \$reservedBytes;|unit"
    "U6|the tenant's budget is checked|$tenants|            if (\$tenantWebScratchBytes !== null && \$tenantHeldBytes + \$bytes > \$tenantWebScratchBytes) {|            if (false) {|unit"
    "U7|a refused reservation never reaches the converter|$renditions|            if (!DriveTenantContextService::instance()->reserveScratchBytes(|            if (false && !DriveTenantContextService::instance()->reserveScratchBytes(|unit"
    "U8|the reservation is given back|$renditions|            if (\$isScratchReserved) {
                DriveTenantContextService::instance()->releaseScratchBytes();|            if (\$isScratchReserved) {
                // not released|unit"
    "U9|the source is read up to its recorded size|$renditions|copyObjectToFileUpTo(\$objectStorage, \$storageKey, \$sourceFilePath, \$recordedBytes)|copyObjectToFileUpTo(\$objectStorage, \$storageKey, \$sourceFilePath, PHP_INT_MAX - 1)|unit"
    "U10|a size that differs from the record is refused|$renditions|        if (\$sourceBytes !== \$recordedBytes) {|        if (false) {|unit"
    "U11|a merge runs only with its reservation|$merges|            \$isScratchReserved = \$driveTenantContextService->reserveScratchBytes(|            \$isScratchReserved = true or \$driveTenantContextService->reserveScratchBytes(|unit"
    "U12|merges get their own address space and process cap|$merges|        \$mergeSettings->addressSpaceBytes = static::MERGE_ADDRESS_SPACE_BYTES;|        // no merge cap|unit"
    "U13|multi-tenant mode refuses the sandbox without its seccomp program|$isolation|        if (\$sandboxSeccompProgramPath === null && DriveTenantRegistryLoader::isMultiTenantMode()) {|        if (false) {|unit"
    "U14|bytes written under a reservation count once|$tenants|                \$podHeldBytes += max(\$reservedBytes, \$writtenBytes);|                \$podHeldBytes += \$reservedBytes + \$writtenBytes;|unit"
    "U15|a tenant's written bytes count once|$tenants|                \$tenantHeldBytes += max(\$tenantReservedBytes, \$tenantWrittenBytesByProcessId[\$processId] ?? 0);|                \$tenantHeldBytes += \$tenantReservedBytes + (\$tenantWrittenBytesByProcessId[\$processId] ?? 0);|unit"
    "U16|a directory removed while it is measured is no error|$tenants|            if (\$entryStat === false) {
                continue;|            if (\$entryStat === false) {
                throw new \\RuntimeException('gone');|unit"
    "B1|the program refuses SysV shared memory|$seccompSource|    \"shmget\", \"shmat\", |    \"shmat\", |seccomp"
    "B2|the program refuses a new user namespace through unshare|$seccompSource|SCMP_SYS(unshare), 1, SCMP_A0(SCMP_CMP_MASKED_EQ, CLONE_NEWUSER, CLONE_NEWUSER))|SCMP_SYS(unshare), 1, SCMP_A0(SCMP_CMP_MASKED_EQ, CLONE_NEWUSER, 1))|seccomp"
    "B3|the program refuses a new user namespace through clone|$seccompSource|SCMP_SYS(clone), 1, SCMP_A0(SCMP_CMP_MASKED_EQ, CLONE_NEWUSER, CLONE_NEWUSER))|SCMP_SYS(clone), 1, SCMP_A0(SCMP_CMP_MASKED_EQ, CLONE_NEWUSER, 1))|seccomp"
    "B4|the program answers clone3 with ENOSYS (the C library's fallback)|$seccompSource|SCMP_ACT_ERRNO(ENOSYS), clone3Number|SCMP_ACT_ERRNO(EPERM), clone3Number|seccomp"
    "U17|a failing reservation is no merge, not an exception|$merges|        } catch (Throwable \$throwable) {|        } catch (\\LogicException \$throwable) {|unit"
    "U18|no writable bind beside the allowed ones|$isolation|            if (!in_array(\$writableBindPath, \$allowedWritableBindPaths, true) && |            if (false && !in_array(\$writableBindPath, \$allowedWritableBindPaths, true) && |unit"
)

# runs a suite in the copy; its output in "$copy/$1.log"
runSuite() {
    local logName="$1" suite="$2"
    if [[ "$suite" == sandbox ]]; then
        (cd "$copy" && DDD_CLOUDDRIVE_SERVER_SANDBOX_BUILD=0 tests/Sandbox/run-in-image.sh > "$copy/$logName.log" 2>&1)
    elif [[ "$suite" == seccomp ]]; then
        rm -rf "$copy/seccomp-program"
        (cd "$copy" && docker build --quiet --target sandbox-seccomp-program --output "type=local,dest=$copy/seccomp-program" . > "$copy/$logName.log" 2>&1 \
            && DDD_CLOUDDRIVE_SERVER_SANDBOX_BUILD=0 DDD_CLOUDDRIVE_SERVER_SANDBOX_SECCOMP_PROGRAM="$copy/seccomp-program/converter-sandbox.bpf" \
                tests/Sandbox/run-in-image.sh >> "$copy/$logName.log" 2>&1)
    else
        (cd "$copy" && php vendor/bin/phpunit --testsuite unit --filter "$sandboxUnitTests" --do-not-cache-result > "$copy/$logName.log" 2>&1)
    fi
}

# the PHPUnit runs a suite makes (run-in-image.sh: two "renditions off" runs and the sandbox suite)
expectedSummaryCount() {
    [[ "$1" == sandbox || "$1" == seccomp ]] && echo 3 || echo 1
}

# CAUGHT (assertion) / CAUGHT (error) / SURVIVED / EXECUTION ERROR from a suite's exit code and log
classifyRun() {
    local exitCode="$1" logFile="$2" suite="$3" summaryCount
    summaryCount="$(grep -cE '^(OK \(|Tests: )' "$logFile")"
    if grep -qE '^Tests: .*Failures: [1-9]' "$logFile"; then
        echo "CAUGHT (assertion)"
    elif grep -qE '^Tests: .*Errors: [1-9]' "$logFile"; then
        echo "CAUGHT (error)"
    elif [[ "$exitCode" -eq 0 && "$summaryCount" -eq "$(expectedSummaryCount "$suite")" ]]; then
        echo "SURVIVED"
    else
        echo "EXECUTION ERROR"
    fi
}

selectedSuites=()
for mutation in "${mutations[@]}"; do
    IFS='|' read -r mutationId _ _ _ _ suite <<< "$(printf '%s' "$mutation" | tr '\n' '\036')"
    if [[ $# -eq 0 || " $* " =~ " $mutationId " ]]; then
        selectedSuites+=("$suite")
    fi
done
for suite in $(printf '%s\n' "${selectedSuites[@]+"${selectedSuites[@]}"}" | sort -u); do
    runSuite "baseline-$suite" "$suite"
    baselineExitCode=$?
    if [[ "$(classifyRun "$baselineExitCode" "$copy/baseline-$suite.log" "$suite")" != SURVIVED ]]; then
        echo "BASELINE FAILED  the unmutated $suite suite does not pass; no mutation is judged:" >&2
        tail -30 "$copy/baseline-$suite.log" >&2
        exit 2
    fi
    echo "BASELINE passed  ($suite)"
done

failed=0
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
        failed=1
        mv "$copy/$file.original" "$copy/$file"
        continue
    fi
    runSuite "$mutationId" "$suite"
    result="$(classifyRun $? "$copy/$mutationId.log" "$suite")"
    echo "$mutationId $result  $guarantee ($suite)"
    [[ "$result" == CAUGHT* ]] || failed=1
    mv "$copy/$file.original" "$copy/$file"
done
exit $failed
