#!/bin/bash
# The converter sandbox's tests (tests/Sandbox) inside the image's base stage: Linux, bubblewrap, LibreOffice, git,
# util-linux, the image's PHP. The checkout (with its vendor/, `composer install` before) is copied into the container
# and the suite runs as www-data, like the image's workers. The container needs what bubblewrap needs: user namespaces
# (seccomp and AppArmor unconfined) and an unmasked /proc (systempaths=unconfined); docs/operations.md › Converter
# isolation. On Ubuntu 24.04 hosts unprivileged user namespaces are restricted by AppArmor:
#   sudo sysctl -w kernel.apparmor_restrict_unprivileged_userns=0
#
#   tests/Sandbox/run-in-image.sh [phpunit arguments]
#
# DDD_CLOUDDRIVE_SERVER_SANDBOX_IMAGE names the image (default clouddrive-server:sandbox-test, built from the base
# stage of this checkout unless DDD_CLOUDDRIVE_SERVER_SANDBOX_BUILD=0).
set -euo pipefail
cd "$(dirname "$0")/../.."
image="${DDD_CLOUDDRIVE_SERVER_SANDBOX_IMAGE:-clouddrive-server:sandbox-test}"
if [[ "${DDD_CLOUDDRIVE_SERVER_SANDBOX_BUILD:-1}" == 1 ]]; then
    docker build --target base -t "$image" .
fi
runSuite() {
    local sandboxTestValue="$1"
    shift
    docker run --rm ${containerOptions[@]+"${containerOptions[@]}"} \
        -v "$PWD":/checkout:ro -e DDD_CLOUDDRIVE_SERVER_TEST_SANDBOX="$sandboxTestValue" \
        "$image" \
        bash -c 'set -e
            cp -a /checkout /srv/sandbox-test
            chown -R www-data:www-data /srv/sandbox-test
            cd /srv/sandbox-test
            exec su www-data -s /bin/bash -c "php -d apc.enable_cli=0 vendor/bin/phpunit --testsuite sandbox --do-not-cache-result $*"' \
        run-in-image "$@"
}
# a default container cannot run the sandbox: renditions and merges must be off there
containerOptions=()
runSuite unavailable --filter DriveConverterSandboxUnavailableTest "$@"
containerOptions=(--security-opt seccomp=unconfined --security-opt apparmor=unconfined --security-opt systempaths=unconfined)
runSuite 1 "$@"
