<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The seccomp profile shipped for containers that run the converter sandbox (docker/seccomp/converter-sandbox.json,
 * docs/operations.md › Converter isolation › Runtime): Docker's default profile plus one rule for bubblewrap. Its
 * behaviour is tested in the image (tests/Sandbox/run-in-image.sh runs the sandbox suite under it).
 */
class ConverterSandboxSeccompProfileTest extends TestCase
{
    protected const string PROFILE_PATH = __DIR__ . '/../../docker/seccomp/converter-sandbox.json';

    /** The system calls the profile adds for bubblewrap, and nothing else */
    protected const array SANDBOX_SYSCALLS = ['clone', 'unshare', 'mount', 'umount2', 'pivot_root'];

    /** System calls Docker's default allows only with a capability: never unconditionally here */
    protected const array CAPABILITY_ONLY_SYSCALLS = [
        'bpf', 'perf_event_open', 'setns', 'fsopen', 'fsmount', 'move_mount', 'open_tree', 'mount_setattr', 'kexec_load',
        'kexec_file_load', 'init_module', 'finit_module', 'delete_module', 'open_by_handle_at', 'reboot', 'swapon',
        'swapoff', 'syslog', 'sethostname', 'setdomainname', 'clone3', 'iopl', 'ioperm', 'quotactl', 'acct', 'settimeofday',
    ];

    public function testTheProfileDeniesByDefaultAndAddsOnlyTheSandboxRule(): void
    {
        $profile = json_decode((string)file_get_contents(static::PROFILE_PATH), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('SCMP_ACT_ERRNO', $profile['defaultAction']);
        $sandboxRules = array_values(array_filter($profile['syscalls'], static fn(array $rule): bool => str_starts_with((string)($rule['comment'] ?? ''), 'clouddrive converter sandbox')));
        $this->assertCount(1, $sandboxRules);
        $this->assertSame(static::SANDBOX_SYSCALLS, $sandboxRules[0]['names']);
        $this->assertSame('SCMP_ACT_ALLOW', $sandboxRules[0]['action']);
        $this->assertArrayNotHasKey('args', $sandboxRules[0]);

        $unconditionallyAllowed = [];
        foreach ($profile['syscalls'] as $rule) {
            if ($rule['action'] === 'SCMP_ACT_ALLOW' && !isset($rule['includes']['caps']) && !isset($rule['args'])) {
                $unconditionallyAllowed = [...$unconditionallyAllowed, ...$rule['names']];
            }
        }
        $this->assertSame([], array_values(array_intersect(static::CAPABILITY_ONLY_SYSCALLS, $unconditionallyAllowed)));
    }
}
