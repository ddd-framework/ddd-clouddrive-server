#!/bin/bash
# The converter sandbox's tests (tests/Sandbox) inside the image's base stage: Linux, bubblewrap, LibreOffice, git,
# util-linux, the image's PHP. The checkout (with its vendor/, `composer install` before) is copied into the container
# and the suite runs as www-data, like the image's workers. The container needs what bubblewrap needs: its system calls
# (the shipped profile docker/seccomp/converter-sandbox.json; AppArmor unconfined where docker-default refuses mount)
# and an unmasked /proc (systempaths=unconfined); docs/operations.md › Converter isolation › Runtime. On Ubuntu 24.04
# hosts unprivileged user namespaces are restricted by AppArmor:
#   sudo sysctl -w kernel.apparmor_restrict_unprivileged_userns=0
#
#   tests/Sandbox/run-in-image.sh [phpunit arguments]
#
# DDD_CLOUDDRIVE_SERVER_SANDBOX_IMAGE names the image (default clouddrive-server:sandbox-test, built from the base
# stage of this checkout unless DDD_CLOUDDRIVE_SERVER_SANDBOX_BUILD=0). DDD_CLOUDDRIVE_SERVER_SANDBOX_SECCOMP_PROGRAM
# names a seccomp program file mounted over the image's (tests/Sandbox/run-mutations.sh, a mutated program).
set -euo pipefail
cd "$(dirname "$0")/../.."
image="${DDD_CLOUDDRIVE_SERVER_SANDBOX_IMAGE:-clouddrive-server:sandbox-test}"
if [[ "${DDD_CLOUDDRIVE_SERVER_SANDBOX_BUILD:-1}" == 1 ]]; then
    docker build --target base -t "$image" .
fi
programOptions=()
if [[ -n "${DDD_CLOUDDRIVE_SERVER_SANDBOX_SECCOMP_PROGRAM:-}" ]]; then
    programOptions=(-v "$DDD_CLOUDDRIVE_SERVER_SANDBOX_SECCOMP_PROGRAM":/usr/local/lib/clouddrive/converter-sandbox.bpf:ro)
fi
runSuite() {
    local sandboxTestValue="$1"
    shift
    docker run --rm ${containerOptions[@]+"${containerOptions[@]}"} ${programOptions[@]+"${programOptions[@]}"} \
        -v "$PWD":/checkout:ro -e DDD_CLOUDDRIVE_SERVER_TEST_SANDBOX="$sandboxTestValue" \
        "$image" \
        bash -c 'set -e
            cp -a /checkout /srv/sandbox-test
            chown -R www-data:www-data /srv/sandbox-test
            cd /srv/sandbox-test
            exec su www-data -s /bin/bash -c "php -d apc.enable_cli=0 vendor/bin/phpunit --testsuite sandbox --do-not-cache-result $*"' \
        run-in-image "$@"
}
seccompProfile="$PWD/docker/seccomp/converter-sandbox.json"
# a default container cannot run the sandbox: renditions and merges must be off there
containerOptions=()
runSuite unavailable --filter DriveConverterSandboxUnavailableTest "$@"
# the shipped seccomp profile with a masked /proc: still off
containerOptions=(--security-opt "seccomp=$seccompProfile" --security-opt apparmor=unconfined)
runSuite unavailable --filter DriveConverterSandboxUnavailableTest "$@"
# the shipped seccomp profile (Docker's default plus bubblewrap's system calls), an unmasked /proc; AppArmor unconfined
# for hosts whose docker-default profile refuses mount
containerOptions=(--security-opt "seccomp=$seccompProfile" --security-opt apparmor=unconfined --security-opt systempaths=unconfined)
runSuite 1 "$@"
