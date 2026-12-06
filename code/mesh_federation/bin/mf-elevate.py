#!/usr/bin/env python3
"""
Ephemeral PTY privilege-elevation runner for www-data -> OS admin -> root.
Reads password from stdin (first line), never from argv or env.
Usage: mf-elevate.py <os_user> <shell_command>
"""

from __future__ import annotations

import os
import pty
import re
import select
import sys
import time

SUDO_PROMPT = "__MF_SUDO_PW__:"


def main() -> int:
    if len(sys.argv) != 3:
        sys.stderr.write("Usage: mf-elevate.py <os_user> <command>\n")
        return 2

    os_user = sys.argv[1].strip()
    cmd = sys.argv[2]

    if not re.fullmatch(r"[a-z_][a-z0-9_-]{0,31}", os_user):
        sys.stderr.write("Invalid OS username.\n")
        return 2

    password = sys.stdin.readline().rstrip("\r\n")
    if not password:
        sys.stderr.write("Empty password.\n")
        return 2

    if os_user == "root":
        su_args = ["su", "-", "root", "-c", cmd]
    else:
        quoted = "'" + cmd.replace("'", "'\"'\"'") + "'"
        su_args = ["su", "-", os_user, "-c", f"sudo -S -p '{SUDO_PROMPT}' sh -c {quoted}"]

    pid, fd = pty.fork()
    if pid == 0:
        os.environ["LC_ALL"] = "C"
        os.environ["LANG"] = "C"
        os.execvp("su", su_args)

    out = bytearray()
    sent_su = False
    sent_sudo = False
    exit_status: int | None = None
    deadline = time.time() + 45

    while time.time() < deadline:
        r, _, _ = select.select([fd], [], [], 0.25)
        if fd in r:
            try:
                chunk = os.read(fd, 4096)
            except OSError:
                break
            if not chunk:
                break
            out.extend(chunk)
            text = out.decode("utf-8", errors="replace")
            low = text.lower()
            if not sent_su and ("password:" in low or "пароль:" in low):
                os.write(fd, (password + "\n").encode("utf-8"))
                sent_su = True
                out.clear()
            elif sent_su and not sent_sudo and SUDO_PROMPT.lower() in low:
                os.write(fd, (password + "\n").encode("utf-8"))
                sent_sudo = True
                out.clear()
        else:
            wpid, status = os.waitpid(pid, os.WNOHANG)
            if wpid == pid:
                exit_status = status
                break

    # Drain any remaining buffered PTY output
    while True:
        try:
            r, _, _ = select.select([fd], [], [], 0.05)
            if fd not in r:
                break
            chunk = os.read(fd, 4096)
            if not chunk:
                break
            out.extend(chunk)
        except OSError:
            break

    os.close(fd)

    if exit_status is None:
        # Give child a short moment if it closed PTY right before exiting
        for _ in range(10):
            wpid, status = os.waitpid(pid, os.WNOHANG)
            if wpid == pid:
                exit_status = status
                break
            time.sleep(0.05)

    sys.stdout.write(out.decode("utf-8", errors="replace"))

    if exit_status is None:
        try:
            os.kill(pid, 9)
            os.waitpid(pid, 0)
        except OSError:
            pass
        sys.stderr.write("Timed out waiting for privileged command.\n")
        return 124

    if os.WIFEXITED(exit_status):
        return os.WEXITSTATUS(exit_status)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
