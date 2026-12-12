/*
 * Writes the seccomp BPF program of the converter sandbox (docs/operations.md › Converter isolation › Sandbox) for the
 * architecture it is built on: every system call is allowed except those that let a job hold memory outside its
 * limits (SysV shared memory, message queues and semaphores: kernel memory that no address space, RSS or tmpfs counts;
 * memfd_create / memfd_secret: anonymous files beside the tmpfs). They answer EPERM. A system call of another
 * architecture (x32, a 32-bit ABI) kills the process (libseccomp's default for a foreign architecture).
 *
 *   clouddrive-sandbox-seccomp <output file>
 *
 * Built and run in the image build (Dockerfile, stage sandbox-seccomp); bubblewrap loads the program with --seccomp.
 */
#include <errno.h>
#include <fcntl.h>
#include <seccomp.h>
#include <stdio.h>
#include <unistd.h>

/* refused on every architecture; the build fails when one of them is unknown there */
static const char *const REQUIRED_REFUSED_SYSCALLS[] = {
    "shmget", "shmat", "shmctl", "msgget", "msgsnd", "msgctl", "semget", "semop", "semctl", "memfd_create", NULL,
};

/* refused where the architecture has them (older or newer system calls, the ipc multiplexer of 32-bit ABIs) */
static const char *const OPTIONAL_REFUSED_SYSCALLS[] = {
    "msgrcv", "semtimedop", "semtimedop_time64", "memfd_secret", "ipc", NULL,
};

static int refuse(scmp_filter_ctx context, const char *name, int required)
{
    int syscallNumber = seccomp_syscall_resolve_name(name);
    if (syscallNumber == __NR_SCMP_ERROR) {
        if (required) {
            fprintf(stderr, "clouddrive-sandbox-seccomp: %s is unknown on this architecture\n", name);
            return -1;
        }
        return 0;
    }
    if (seccomp_rule_add(context, SCMP_ACT_ERRNO(EPERM), syscallNumber, 0) != 0) {
        fprintf(stderr, "clouddrive-sandbox-seccomp: the rule for %s cannot be added\n", name);
        return -1;
    }
    return 0;
}

int main(int argc, char **argv)
{
    if (argc != 2) {
        fprintf(stderr, "usage: clouddrive-sandbox-seccomp <output file>\n");
        return 2;
    }
    scmp_filter_ctx context = seccomp_init(SCMP_ACT_ALLOW);
    if (context == NULL) {
        return 1;
    }
    for (int index = 0; REQUIRED_REFUSED_SYSCALLS[index] != NULL; index++) {
        if (refuse(context, REQUIRED_REFUSED_SYSCALLS[index], 1) != 0) {
            return 1;
        }
    }
    for (int index = 0; OPTIONAL_REFUSED_SYSCALLS[index] != NULL; index++) {
        if (refuse(context, OPTIONAL_REFUSED_SYSCALLS[index], 0) != 0) {
            return 1;
        }
    }
    int outputDescriptor = open(argv[1], O_WRONLY | O_CREAT | O_TRUNC, 0644);
    if (outputDescriptor < 0 || seccomp_export_bpf(context, outputDescriptor) != 0 || close(outputDescriptor) != 0) {
        fprintf(stderr, "clouddrive-sandbox-seccomp: %s cannot be written\n", argv[1]);
        return 1;
    }
    seccomp_release(context);
    return 0;
}
