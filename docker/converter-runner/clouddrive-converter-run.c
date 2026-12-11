/*
 * clouddrive-converter-run: starts a document converter (LibreOffice) on foreign bytes away from the PHP worker.
 *
 *   clouddrive-converter-run probe
 *       exit 0 and "uid=<uid> gid=<gid>" when this process can switch to the converter identity, else exit 3
 *   clouddrive-converter-run run [--same-uid] [--max-file-bytes N] [--max-open-files N] [--max-processes N]
 *                                -- <absolute binary> [arguments ...]
 *       runs the binary in a session of its own as the converter identity (without --same-uid; exit 125 when the
 *       switch is not possible) and kills every process it left behind before it exits; the limits become the
 *       converter's RLIMIT_FSIZE (largest file it may write), RLIMIT_NOFILE (open descriptors) and RLIMIT_NPROC
 *       (processes of its uid), soft and hard, set in the converter process before it starts
 *   clouddrive-converter-run sweep <job directory>
 *       as the converter identity: kills every process of that identity, checks that none is left (exit 4 otherwise)
 *       and opens the directories (2770) and regular files (0660) the converter made below the job directory to the
 *       group, so the worker can read the output and remove them
 *
 * The converter identity (uid and gid) is fixed at compile time (CONVERTER_UID, CONVERTER_GID); it is never taken
 * from an argument, so the capabilities of this file (cap_setuid, cap_setgid, permitted only, never effective by
 * default) can only ever reach that one identity. They are raised only for the switch and cleared before anything
 * else runs. Without them (a container without SETUID / SETGID in its bounding set, no_new_privs) `probe` answers 3
 * and the worker runs the converter with `--same-uid`.
 *
 * Every mode first closes each descriptor above stderr it inherited from the worker (open files and sockets).
 *
 * `run`, in both modes:
 * - the environment is rebuilt from PATH, HOME, TMPDIR and LANG only;
 * - this process is a child subreaper: every descendant, also one that left with setsid() or a double fork, becomes
 *   its child when its parent dies; after the converter ends (or on TERM / INT / QUIT / HUP) every remaining
 *   descendant is killed with SIGKILL and reaped;
 * - the converter starts in a session of its own (setsid), with the parent-death signal SIGKILL, no_new_privs and
 *   umask 007; this process gets SIGTERM when its own parent dies.
 * With the converter identity the converter cannot read /proc/<worker>/environ, signal or trace the worker, nor read
 * the worker's files that are not world-readable.
 *
 * Exit codes: the converter's exit code, 128 + signal when a signal ended it, 125 when this program failed, 3 / 4 as
 * above, 2 for a usage error.
 */
#define _GNU_SOURCE
#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#include <ftw.h>
#include <grp.h>
#include <linux/capability.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/prctl.h>
#include <sys/resource.h>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <sys/types.h>
#include <sys/wait.h>
#include <time.h>
#include <unistd.h>

#ifndef CONVERTER_UID
#error "CONVERTER_UID must be defined at compile time"
#endif
#ifndef CONVERTER_GID
#error "CONVERTER_GID must be defined at compile time"
#endif

#define EXIT_USAGE 2
#define EXIT_NO_IDENTITY 3
#define EXIT_SURVIVORS 4
#define EXIT_RUNNER_FAILED 125

static const char *const kept_environment_names[] = {"PATH", "HOME", "TMPDIR", "LANG"};

static volatile sig_atomic_t stop_requested = 0;

static void request_stop(int signal_number)
{
    (void)signal_number;
    stop_requested = 1;
}

static void fail(const char *message)
{
    fprintf(stderr, "clouddrive-converter-run: %s: %s\n", message, strerror(errno));
}

static int set_capabilities(int raise_permitted)
{
    struct __user_cap_header_struct capability_header = {_LINUX_CAPABILITY_VERSION_3, 0};
    struct __user_cap_data_struct capability_data[2];
    memset(capability_data, 0, sizeof(capability_data));
    if (raise_permitted) {
        if (syscall(SYS_capget, &capability_header, capability_data) != 0) {
            return -1;
        }
        capability_data[0].effective = capability_data[0].permitted;
        capability_data[1].effective = capability_data[1].permitted;
    }
    return (int)syscall(SYS_capset, &capability_header, capability_data);
}

static int has_any_capability(void)
{
    struct __user_cap_header_struct capability_header = {_LINUX_CAPABILITY_VERSION_3, 0};
    struct __user_cap_data_struct capability_data[2];
    memset(capability_data, 0, sizeof(capability_data));
    if (syscall(SYS_capget, &capability_header, capability_data) != 0) {
        return 1;
    }
    for (int index = 0; index < 2; index++) {
        if (capability_data[index].permitted || capability_data[index].effective || capability_data[index].inheritable) {
            return 1;
        }
    }
    return 0;
}

/* Switches every uid and gid to the converter identity and drops every capability; 0 on success */
static int switch_to_converter_identity(void)
{
    uid_t converter_uid = (uid_t)CONVERTER_UID;
    gid_t converter_gid = (gid_t)CONVERTER_GID;
    if (converter_uid == 0 || converter_gid == 0) {
        errno = EINVAL;
        return -1;
    }
    if (getuid() != converter_uid || geteuid() != converter_uid) {
        if (set_capabilities(1) != 0) {
            return -1;
        }
        if (setgroups(1, &converter_gid) != 0 || setresgid(converter_gid, converter_gid, converter_gid) != 0
            || setresuid(converter_uid, converter_uid, converter_uid) != 0) {
            set_capabilities(0);
            return -1;
        }
    }
    if (set_capabilities(0) != 0 || has_any_capability()) {
        errno = EPERM;
        return -1;
    }
    uid_t real_uid, effective_uid, saved_uid;
    gid_t real_gid, effective_gid, saved_gid;
    if (getresuid(&real_uid, &effective_uid, &saved_uid) != 0 || getresgid(&real_gid, &effective_gid, &saved_gid) != 0
        || real_uid != converter_uid || effective_uid != converter_uid || saved_uid != converter_uid
        || real_gid != converter_gid || effective_gid != converter_gid || saved_gid != converter_gid) {
        errno = EPERM;
        return -1;
    }
    return 0;
}

static void drop_capabilities_or_exit(void)
{
    if (set_capabilities(0) != 0 || has_any_capability()) {
        fail("cannot drop the capabilities");
        _exit(EXIT_RUNNER_FAILED);
    }
}

/*
 * Closes every descriptor above stderr that the worker left open (PHP opens files and sockets without close-on-exec:
 * the converter lock, database, cache or storage connections), so neither this process nor the converter holds one.
 */
static int close_inherited_descriptors(void)
{
#ifdef SYS_close_range
    if (syscall(SYS_close_range, 3U, ~0U, 0U) == 0) {
        return 0;
    }
#endif
    DIR *descriptor_directory = opendir("/proc/self/fd");
    if (descriptor_directory == NULL) {
        return -1;
    }
    int directory_descriptor = dirfd(descriptor_directory);
    int descriptors[1024];
    int descriptor_count = 0;
    int is_complete = 0;
    while (!is_complete) {
        struct dirent *descriptor_entry;
        descriptor_count = 0;
        rewinddir(descriptor_directory);
        while ((descriptor_entry = readdir(descriptor_directory)) != NULL && descriptor_count < 1024) {
            char *number_end;
            long descriptor = strtol(descriptor_entry->d_name, &number_end, 10);
            if (*number_end == '\0' && descriptor > 2 && descriptor != directory_descriptor) {
                descriptors[descriptor_count++] = (int)descriptor;
            }
        }
        is_complete = descriptor_count < 1024;
        for (int index = 0; index < descriptor_count; index++) {
            close(descriptors[index]);
        }
    }
    closedir(descriptor_directory);
    return 0;
}

static int read_parent_pid(pid_t process_id, pid_t *parent_pid)
{
    char stat_path[64];
    char stat_line[1024];
    snprintf(stat_path, sizeof(stat_path), "/proc/%d/stat", (int)process_id);
    int stat_file = open(stat_path, O_RDONLY | O_CLOEXEC);
    if (stat_file < 0) {
        return -1;
    }
    ssize_t read_bytes = read(stat_file, stat_line, sizeof(stat_line) - 1);
    close(stat_file);
    if (read_bytes <= 0) {
        return -1;
    }
    stat_line[read_bytes] = '\0';
    /* the command name may hold spaces and parentheses: the fields follow the last ')' */
    char *command_end = strrchr(stat_line, ')');
    if (command_end == NULL) {
        return -1;
    }
    char state;
    int read_parent;
    if (sscanf(command_end + 1, " %c %d", &state, &read_parent) != 2) {
        return -1;
    }
    *parent_pid = (pid_t)read_parent;
    return 0;
}

static int read_real_uid(pid_t process_id, uid_t *real_uid)
{
    char status_path[64];
    snprintf(status_path, sizeof(status_path), "/proc/%d/status", (int)process_id);
    FILE *status_file = fopen(status_path, "re");
    if (status_file == NULL) {
        return -1;
    }
    char status_line[256];
    int is_found = -1;
    while (fgets(status_line, sizeof(status_line), status_file) != NULL) {
        unsigned int read_uid;
        if (sscanf(status_line, "Uid: %u", &read_uid) == 1) {
            *real_uid = (uid_t)read_uid;
            is_found = 0;
            break;
        }
    }
    fclose(status_file);
    return is_found;
}

/* SIGKILL to every child of this process (descendants whose parents died are its children: subreaper); the count */
static int kill_own_children(void)
{
    DIR *proc_directory = opendir("/proc");
    if (proc_directory == NULL) {
        return 0;
    }
    pid_t own_pid = getpid();
    int killed_count = 0;
    struct dirent *proc_entry;
    while ((proc_entry = readdir(proc_directory)) != NULL) {
        char *number_end;
        long process_id = strtol(proc_entry->d_name, &number_end, 10);
        if (*number_end != '\0' || process_id <= 0 || process_id == own_pid) {
            continue;
        }
        pid_t parent_pid;
        if (read_parent_pid((pid_t)process_id, &parent_pid) == 0 && parent_pid == own_pid) {
            kill((pid_t)process_id, SIGKILL);
            killed_count++;
        }
    }
    closedir(proc_directory);
    return killed_count;
}

/* Kills and reaps every descendant until none is left */
static void kill_and_reap_descendants(void)
{
    for (int round = 0; round < 1000; round++) {
        kill_own_children();
        int status;
        pid_t reaped_pid;
        int reaped_count = 0;
        while ((reaped_pid = waitpid(-1, &status, WNOHANG)) > 0) {
            reaped_count++;
        }
        if (reaped_pid < 0 && errno == ECHILD) {
            return;
        }
        if (reaped_count == 0) {
            struct timespec pause = {0, 10 * 1000 * 1000};
            nanosleep(&pause, NULL);
        }
    }
}

static char **build_environment(void)
{
    size_t kept_count = sizeof(kept_environment_names) / sizeof(kept_environment_names[0]);
    char **environment = calloc(kept_count + 1, sizeof(char *));
    if (environment == NULL) {
        return NULL;
    }
    size_t environment_index = 0;
    for (size_t name_index = 0; name_index < kept_count; name_index++) {
        const char *value = getenv(kept_environment_names[name_index]);
        if (value == NULL) {
            continue;
        }
        size_t entry_length = strlen(kept_environment_names[name_index]) + strlen(value) + 2;
        char *entry = malloc(entry_length);
        if (entry == NULL) {
            return NULL;
        }
        snprintf(entry, entry_length, "%s=%s", kept_environment_names[name_index], value);
        environment[environment_index++] = entry;
    }
    environment[environment_index] = NULL;
    return environment;
}

/* The converter's resource limits (0 = keep the inherited one), from the options of `run` */
struct converter_limits {
    unsigned long long max_file_bytes;
    unsigned long long max_open_files;
    unsigned long long max_processes;
};

static int apply_limit(int resource, unsigned long long value)
{
    if (value == 0) {
        return 0;
    }
    struct rlimit limit;
    limit.rlim_cur = (rlim_t)value;
    limit.rlim_max = (rlim_t)value;
    return setrlimit(resource, &limit);
}

/* a positive decimal number below 2^62, else 0 */
static unsigned long long parse_limit(const char *text)
{
    if (text == NULL || text[0] == '\0') {
        return 0;
    }
    unsigned long long value = 0;
    for (const char *digit = text; *digit != '\0'; digit++) {
        if (*digit < '0' || *digit > '9' || value > (1ULL << 58)) {
            return 0;
        }
        value = value * 10 + (unsigned long long)(*digit - '0');
    }
    return value;
}

static int run_converter(int is_same_uid, const struct converter_limits *limits, char **converter_arguments)
{
    if (converter_arguments[0] == NULL || converter_arguments[0][0] != '/') {
        fprintf(stderr, "clouddrive-converter-run: the converter is named by its absolute path\n");
        return EXIT_USAGE;
    }
    if (is_same_uid) {
        drop_capabilities_or_exit();
    } else if (switch_to_converter_identity() != 0) {
        fail("cannot switch to the converter identity");
        return EXIT_NO_IDENTITY;
    }
    /* no SA_RESTART: a stop interrupts the wait below */
    struct sigaction stop_action;
    memset(&stop_action, 0, sizeof(stop_action));
    stop_action.sa_handler = request_stop;
    sigemptyset(&stop_action.sa_mask);
    sigaction(SIGTERM, &stop_action, NULL);
    sigaction(SIGINT, &stop_action, NULL);
    sigaction(SIGQUIT, &stop_action, NULL);
    sigaction(SIGHUP, &stop_action, NULL);
    /* set after the identity switch: a change of credentials clears it */
    pid_t parent_pid = getppid();
    if (prctl(PR_SET_PDEATHSIG, SIGTERM) != 0 || getppid() != parent_pid) {
        fail("the parent is gone");
        return EXIT_RUNNER_FAILED;
    }
    if (prctl(PR_SET_CHILD_SUBREAPER, 1) != 0) {
        fail("cannot become a child subreaper");
        return EXIT_RUNNER_FAILED;
    }
    char **environment = build_environment();
    if (environment == NULL) {
        fail("cannot build the environment");
        return EXIT_RUNNER_FAILED;
    }

    pid_t runner_pid = getpid();
    pid_t converter_pid = fork();
    if (converter_pid < 0) {
        fail("cannot fork");
        return EXIT_RUNNER_FAILED;
    }
    if (converter_pid == 0) {
        signal(SIGTERM, SIG_DFL);
        signal(SIGINT, SIG_DFL);
        signal(SIGQUIT, SIG_DFL);
        signal(SIGHUP, SIG_DFL);
        if (setsid() < 0 || prctl(PR_SET_PDEATHSIG, SIGKILL) != 0 || getppid() != runner_pid
            || prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) != 0) {
            fail("cannot prepare the converter");
            _exit(EXIT_RUNNER_FAILED);
        }
        umask(007);
        if (apply_limit(RLIMIT_FSIZE, limits->max_file_bytes) != 0 || apply_limit(RLIMIT_NOFILE, limits->max_open_files) != 0
            || apply_limit(RLIMIT_NPROC, limits->max_processes) != 0) {
            fail("cannot set the converter's limits");
            _exit(EXIT_RUNNER_FAILED);
        }
        execve(converter_arguments[0], converter_arguments, environment);
        fail("cannot start the converter");
        _exit(EXIT_RUNNER_FAILED);
    }

    int converter_status = 0;
    int is_converter_done = 0;
    while (!is_converter_done) {
        if (stop_requested) {
            kill(converter_pid, SIGKILL);
        }
        int status;
        pid_t reaped_pid = waitpid(-1, &status, 0);
        if (reaped_pid == converter_pid) {
            converter_status = status;
            is_converter_done = 1;
        } else if (reaped_pid < 0 && errno == ECHILD) {
            break;
        }
    }
    kill_and_reap_descendants();
    if (stop_requested) {
        return 128 + SIGTERM;
    }
    if (WIFEXITED(converter_status)) {
        return WEXITSTATUS(converter_status);
    }
    if (WIFSIGNALED(converter_status)) {
        return 128 + WTERMSIG(converter_status);
    }
    return EXIT_RUNNER_FAILED;
}

/* The pids of processes of the converter identity other than this one; the count */
static int count_converter_processes(void)
{
    DIR *proc_directory = opendir("/proc");
    if (proc_directory == NULL) {
        return -1;
    }
    pid_t own_pid = getpid();
    int process_count = 0;
    struct dirent *proc_entry;
    while ((proc_entry = readdir(proc_directory)) != NULL) {
        char *number_end;
        long process_id = strtol(proc_entry->d_name, &number_end, 10);
        if (*number_end != '\0' || process_id <= 0 || process_id == own_pid) {
            continue;
        }
        uid_t real_uid;
        if (read_real_uid((pid_t)process_id, &real_uid) == 0 && real_uid == (uid_t)CONVERTER_UID) {
            process_count++;
        }
    }
    closedir(proc_directory);
    return process_count;
}

static volatile int is_unreadable_directory_opened = 0;

static int open_directory_to_group(const char *path, const struct stat *path_stat, int type_flag, struct FTW *walk_state)
{
    (void)walk_state;
    if (path_stat->st_uid != (uid_t)CONVERTER_UID) {
        return 0;
    }
    if (type_flag == FTW_D) {
        chmod(path, 02770);
    } else if (type_flag == FTW_DNR) {
        /* a directory the converter closed to itself: opened now, walked in the next round */
        if (chmod(path, 02770) == 0) {
            is_unreadable_directory_opened = 1;
        }
    } else if (type_flag == FTW_F) {
        chmod(path, 0660);
    }
    return 0;
}

static int sweep_converter_processes(const char *job_directory)
{
    if (job_directory[0] != '/') {
        fprintf(stderr, "clouddrive-converter-run: the job directory is named by its absolute path\n");
        return EXIT_USAGE;
    }
    if (switch_to_converter_identity() != 0) {
        fail("cannot switch to the converter identity");
        return EXIT_NO_IDENTITY;
    }
    /* kill(-1) reaches every process this identity may signal: every process of the converter, never this one */
    int remaining_count = -1;
    for (int round = 0; round < 50; round++) {
        kill(-1, SIGKILL);
        struct timespec pause = {0, 20 * 1000 * 1000};
        nanosleep(&pause, NULL);
        remaining_count = count_converter_processes();
        if (remaining_count == 0) {
            break;
        }
    }
    /* what the converter made (umask 007 or its own chmod) opened to the group: the worker reads and removes it */
    for (int walk_round = 0; walk_round < 64; walk_round++) {
        is_unreadable_directory_opened = 0;
        nftw(job_directory, open_directory_to_group, 16, FTW_PHYS);
        if (!is_unreadable_directory_opened) {
            break;
        }
    }
    if (remaining_count != 0) {
        fprintf(stderr, "clouddrive-converter-run: %d converter processes are left after the sweep\n", remaining_count);
        return EXIT_SURVIVORS;
    }
    return 0;
}

int main(int argument_count, char **arguments)
{
    if (close_inherited_descriptors() != 0) {
        fail("cannot close the inherited descriptors");
        return EXIT_RUNNER_FAILED;
    }
    if (argument_count >= 2 && strcmp(arguments[1], "probe") == 0) {
        if (switch_to_converter_identity() != 0) {
            fail("cannot switch to the converter identity");
            return EXIT_NO_IDENTITY;
        }
        printf("uid=%u gid=%u\n", (unsigned int)getuid(), (unsigned int)getgid());
        return 0;
    }
    if (argument_count >= 2 && strcmp(arguments[1], "run") == 0) {
        int argument_index = 2;
        int is_same_uid = 0;
        struct converter_limits limits = {0, 0, 0};
        while (argument_index < argument_count && strcmp(arguments[argument_index], "--") != 0) {
            if (strcmp(arguments[argument_index], "--same-uid") == 0) {
                is_same_uid = 1;
                argument_index++;
                continue;
            }
            unsigned long long *limit_value = NULL;
            if (strcmp(arguments[argument_index], "--max-file-bytes") == 0) {
                limit_value = &limits.max_file_bytes;
            } else if (strcmp(arguments[argument_index], "--max-open-files") == 0) {
                limit_value = &limits.max_open_files;
            } else if (strcmp(arguments[argument_index], "--max-processes") == 0) {
                limit_value = &limits.max_processes;
            }
            if (limit_value == NULL || argument_index + 1 >= argument_count || (*limit_value = parse_limit(arguments[argument_index + 1])) == 0) {
                fprintf(stderr, "usage: clouddrive-converter-run run [--same-uid] [--max-file-bytes N] [--max-open-files N] [--max-processes N] -- <absolute binary> [arguments ...]\n");
                return EXIT_USAGE;
            }
            argument_index += 2;
        }
        if (argument_index >= argument_count || strcmp(arguments[argument_index], "--") != 0 || argument_index + 1 >= argument_count) {
            fprintf(stderr, "usage: clouddrive-converter-run run [--same-uid] [--max-file-bytes N] [--max-open-files N] [--max-processes N] -- <absolute binary> [arguments ...]\n");
            return EXIT_USAGE;
        }
        return run_converter(is_same_uid, &limits, &arguments[argument_index + 1]);
    }
    if (argument_count == 3 && strcmp(arguments[1], "sweep") == 0) {
        return sweep_converter_processes(arguments[2]);
    }
    fprintf(stderr, "usage: clouddrive-converter-run probe | run [--same-uid] [limits] -- <binary> [arguments ...] | sweep <job directory>\n");
    return EXIT_USAGE;
}
