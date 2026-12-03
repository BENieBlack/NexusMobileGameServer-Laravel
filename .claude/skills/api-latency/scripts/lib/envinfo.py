"""測定条件（機種名・OS・git）。ホスト名・ユーザー名・絶対パスは入れない。"""
import os
import platform
import subprocess


def _run(args, cwd=None):
    try:
        return subprocess.run(args, cwd=cwd, capture_output=True, text=True, timeout=10).stdout.strip()
    except (OSError, subprocess.SubprocessError):
        return ""


def cpu_model():
    if platform.system() == "Darwin":
        v = _run(["sysctl", "-n", "machdep.cpu.brand_string"])
        if v:
            return v
    try:
        with open("/proc/cpuinfo", encoding="utf-8") as f:
            for line in f:
                if line.lower().startswith("model name"):
                    return line.split(":", 1)[1].strip()
    except OSError:
        pass
    return platform.processor() or "unknown"


def git_info(cwd):
    branch = _run(["git", "rev-parse", "--abbrev-ref", "HEAD"], cwd) or "unknown"
    commit = _run(["git", "rev-parse", "--short=7", "HEAD"], cwd) or "unknown"
    return branch, commit[:7]


def collect(cwd):
    branch, commit = git_info(cwd)
    return {
        "git_branch": branch,
        "git_commit": commit,
        "cpu_model": cpu_model(),
        "cpu_logical_cores": os.cpu_count(),
        "os": "%s %s" % (platform.system(), platform.release()),
    }
