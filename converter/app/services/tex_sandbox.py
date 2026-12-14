"""Enforce resource and Linux access restrictions before executing a TeX tool."""

import ctypes
import errno
import os
import platform
import resource
import signal
import sys
from pathlib import Path


LIBC = ctypes.CDLL(None, use_errno=True)
LIBC.syscall.restype = ctypes.c_long
LIBC.prctl.argtypes = (ctypes.c_int, ctypes.c_ulong, ctypes.c_ulong, ctypes.c_ulong, ctypes.c_ulong)

# Linux UAPI numbers are shared by the AMD64 and ARM64 Docker targets.
LANDLOCK_CREATE_RULESET = 444
LANDLOCK_ADD_RULE = 445
LANDLOCK_RESTRICT_SELF = 446
LANDLOCK_CREATE_RULESET_VERSION = 1
LANDLOCK_RULE_PATH_BENEATH = 1
PR_SET_PDEATHSIG = 1
PR_SET_NO_NEW_PRIVS = 38

EXECUTE = 1 << 0
WRITE_FILE = 1 << 1
READ_FILE = 1 << 2
READ_DIR = 1 << 3
REMOVE_DIR = 1 << 4
REMOVE_FILE = 1 << 5
MAKE_DIR = 1 << 7
MAKE_REG = 1 << 8
REFER = 1 << 13
TRUNCATE = 1 << 14
READ_TREE = READ_FILE | READ_DIR
WORK_TREE = READ_TREE | WRITE_FILE | REMOVE_DIR | REMOVE_FILE | MAKE_DIR | MAKE_REG | REFER | TRUNCATE
HANDLED = (TRUNCATE << 1) - 1

RUNTIME_DIRS = (
    "/usr/lib", "/usr/share/texlive", "/usr/share/texmf", "/usr/share/fonts",
    "/usr/local/share/fonts", "/usr/local/share/texmf", "/usr/share/fontconfig",
    "/usr/share/locale", "/usr/share/zoneinfo", "/var/lib/texmf", "/var/cache/fontconfig",
    "/etc/fonts", "/etc/texmf",
)
RUNTIME_FILES = ("/etc/ld.so.cache", "/etc/localtime", "/dev/urandom", "/dev/random")


class PathRule(ctypes.Structure):
    _pack_ = 1
    _fields_ = (("allowed_access", ctypes.c_uint64), ("parent_fd", ctypes.c_int32))


def checked(result: int, operation: str) -> int:
    if result < 0:
        code = ctypes.get_errno()
        raise OSError(code, f"{operation}: {os.strerror(code)}")
    return result


def sys_call(number: int, operation: str, *args) -> int:
    return checked(LIBC.syscall(number, *args), operation)


def restrict_files(work: Path, executable: Path) -> None:
    loaders = {"x86_64": "/lib64/ld-linux-x86-64.so.2", "aarch64": "/lib/ld-linux-aarch64.so.1"}
    loader = loaders.get(platform.machine())
    if loader is None:
        raise RuntimeError("unsupported Linux architecture")
    abi = sys_call(LANDLOCK_CREATE_RULESET, "Landlock ABI", 0, 0, LANDLOCK_CREATE_RULESET_VERSION)
    if abi < 3:
        raise RuntimeError("Landlock ABI 3 or newer is required")

    rules = ctypes.c_uint64(HANDLED)
    rules_fd = sys_call(LANDLOCK_CREATE_RULESET, "Landlock ruleset", ctypes.byref(rules), ctypes.sizeof(rules), 0)

    def allow(path: Path, rights: int) -> None:
        fd = os.open(path, os.O_PATH | os.O_CLOEXEC)
        try:
            rule = PathRule(rights, fd)
            sys_call(LANDLOCK_ADD_RULE, "Landlock path rule", rules_fd, LANDLOCK_RULE_PATH_BENEATH,
                     ctypes.byref(rule), 0)
        finally:
            os.close(fd)

    try:
        allow(work, WORK_TREE)
        allow(executable, EXECUTE | READ_FILE)
        allow(Path(loader), EXECUTE | READ_FILE)
        for directory in RUNTIME_DIRS:
            path = Path(directory)
            if path.is_dir():
                allow(path, READ_TREE)
        for filename in RUNTIME_FILES:
            path = Path(filename)
            if path.is_file() or path.is_char_device():
                allow(path, READ_FILE)
        allow(Path("/dev/null"), READ_FILE | WRITE_FILE)
        sys_call(LANDLOCK_RESTRICT_SELF, "Landlock restriction", rules_fd, 0)
    finally:
        os.close(rules_fd)


def restrict_syscalls() -> None:
    seccomp = ctypes.CDLL("libseccomp.so.2")
    seccomp.seccomp_init.argtypes = (ctypes.c_uint32,)
    seccomp.seccomp_init.restype = ctypes.c_void_p
    seccomp.seccomp_syscall_resolve_name.argtypes = (ctypes.c_char_p,)
    seccomp.seccomp_rule_add.argtypes = (ctypes.c_void_p, ctypes.c_uint32, ctypes.c_int, ctypes.c_uint)
    seccomp.seccomp_load.argtypes = (ctypes.c_void_p,)
    seccomp.seccomp_release.argtypes = (ctypes.c_void_p,)
    seccomp.seccomp_release.restype = None

    allow = 0x7FFF0000  # SCMP_ACT_ALLOW
    deny = 0x00050000 | errno.EPERM  # SCMP_ACT_ERRNO(EPERM)
    context = seccomp.seccomp_init(allow)
    if not context:
        raise RuntimeError("seccomp_init failed")
    try:
        for name in (b"socket", b"socketpair", b"io_uring_setup", b"setsid", b"setpgid"):
            syscall = seccomp.seccomp_syscall_resolve_name(name)
            if syscall < 0 or seccomp.seccomp_rule_add(context, deny, syscall, 0) != 0:
                raise RuntimeError(f"seccomp could not restrict {name.decode()}")
        if seccomp.seccomp_load(context) != 0:
            raise RuntimeError("seccomp_load failed")
    finally:
        seccomp.seccomp_release(context)


def limit_resources(memory_mb: int) -> None:
    memory = memory_mb * 1024 * 1024
    max_output = 64 * 1024 * 1024
    resource.setrlimit(resource.RLIMIT_AS, (memory, memory))
    resource.setrlimit(resource.RLIMIT_FSIZE, (max_output, max_output))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))


def main() -> None:
    scoped_dir, expected_parent, memory_mb, executable, *args = sys.argv[1:]
    try:
        if os.geteuid() == 0:
            raise RuntimeError("TeX sandbox must run as an unprivileged user")
        checked(LIBC.prctl(PR_SET_PDEATHSIG, signal.SIGKILL, 0, 0, 0), "parent-death signal")
        if os.getppid() != int(expected_parent):
            raise RuntimeError("worker process already exited")
        checked(LIBC.prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0), "no new privileges")
        work = Path(scoped_dir).resolve(strict=True)
        if work == Path("/") or not Path.cwd().is_relative_to(work):
            raise RuntimeError("working directory is outside the job")
        binary = Path(executable).resolve(strict=True)
        limit_resources(int(memory_mb))
        restrict_syscalls()
        restrict_files(work, binary)
        os.execv(executable, [executable, *args])
    except (OSError, RuntimeError, ValueError) as error:
        print(f"Sandbox setup failed: {error}", file=sys.stderr)
        sys.exit(125)


if __name__ == "__main__":
    main()
