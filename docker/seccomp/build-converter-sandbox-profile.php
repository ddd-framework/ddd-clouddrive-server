<?php

declare(strict_types=1);

/**
 * Builds docker/seccomp/converter-sandbox.json: Docker's default seccomp profile (moby/profiles, the pinned commit
 * below) plus ONE rule that allows the system calls bubblewrap needs to build the converter sandbox without
 * CAP_SYS_ADMIN: `clone` with namespace flags, `unshare`, `mount`, `umount2` and `pivot_root`. Everything else stays as
 * Docker's default has it (`clone3` answers ENOSYS, so glibc falls back to `clone`).
 *
 *   curl -fsSL -o /tmp/docker-default.json \
 *     https://raw.githubusercontent.com/moby/profiles/9ee3204f0d0cfa19ca2c6a7b0fcf5a2b353954ae/seccomp/default.json
 *   php docker/seccomp/build-converter-sandbox-profile.php /tmp/docker-default.json > docker/seccomp/converter-sandbox.json
 */

const UPSTREAM_COMMIT = '9ee3204f0d0cfa19ca2c6a7b0fcf5a2b353954ae';
const SANDBOX_SYSCALLS = ['clone', 'unshare', 'mount', 'umount2', 'pivot_root'];

$defaultProfilePath = $argv[1] ?? '';
$defaultProfile = json_decode((string)@file_get_contents($defaultProfilePath), true);
if (!is_array($defaultProfile) || !isset($defaultProfile['syscalls'])) {
    fwrite(STDERR, "usage: php build-converter-sandbox-profile.php <docker default.json of moby/profiles@" . UPSTREAM_COMMIT . ">\n");
    exit(1);
}
$defaultProfile['syscalls'][] = [
    'names' => SANDBOX_SYSCALLS,
    'action' => 'SCMP_ACT_ALLOW',
    'comment' => 'clouddrive converter sandbox: bubblewrap creates its user, mount, pid, ipc, net, uts and cgroup namespaces, mounts the sandbox and pivots into it (moby/profiles@' . UPSTREAM_COMMIT . ' plus this rule)',
];
echo json_encode($defaultProfile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
