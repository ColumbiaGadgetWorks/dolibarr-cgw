#!/usr/bin/env python3
"""Daily update report of an Arch Linux server, for Dolibarr's Servers page.

    python3 report-arch.py /etc/server-report.env [--dry-run]

Run it as root once a day (systemd timer, see the README). It changes nothing on
the system: waiting updates are worked out against a copy of pacman's package
lists in a temporary folder. It reports the packages worth a look before an
upgrade (kernel, NVIDIA, glibc, OpenSSL...), whether the running kernel has been
replaced (a restart is needed), and security fixes if arch-audit is installed.
Packages from the AUR (pacman -Qm) are listed by name but not checked.
"""
import os
import re
import shutil
import subprocess
import sys
import tempfile
from datetime import datetime

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import report_common  # noqa: E402

IMPORTANT = re.compile(r"^(linux(-lts|-zen|-hardened)?(-headers)?|nvidia\S*|cuda\S*|glibc|openssl|openssh|systemd|tailscale|python|pacman|grub|mkinitcpio)$")


def run(*cmd, **kw):
    return subprocess.run(list(cmd), capture_output=True, text=True, timeout=kw.pop("timeout", 300), **kw)


def pending_updates():
    """Lines like 'linux 7.2.14.arch1-1 -> 7.3.8.arch1-1', against fresh lists in a temp copy."""
    if shutil.which("checkupdates"):
        r = run("checkupdates")
        if r.returncode in (0, 2):  # 2: nothing to update
            return [l for l in r.stdout.splitlines() if l.strip()]
    tmp = tempfile.mkdtemp(prefix="server-report-")
    try:
        os.chmod(tmp, 0o755)  # pacman downloads as its own unprivileged user
        os.makedirs(os.path.join(tmp, "db"))
        os.symlink("/var/lib/pacman/local", os.path.join(tmp, "db", "local"))
        r = run("pacman", "-Sy", "--dbpath", os.path.join(tmp, "db"), "--logfile", "/dev/null")
        if r.returncode != 0:
            raise RuntimeError("pacman could not read the package lists: " + (r.stderr.strip() or r.stdout.strip())[-300:])
        r = run("pacman", "-Qu", "--dbpath", os.path.join(tmp, "db"))
        return [l for l in r.stdout.splitlines() if l.strip()]
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


def last_upgrade():
    last = 0
    try:
        with open("/var/log/pacman.log", encoding="utf-8", errors="replace") as f:
            for line in f:
                if "starting full system upgrade" in line:
                    m = re.match(r"\[([0-9T:+\-]+)\]", line)
                    if m:
                        try:
                            last = int(datetime.fromisoformat(m.group(1).replace("+0000", "+00:00")).timestamp())
                        except ValueError:
                            pass
    except OSError:
        pass
    return last


def build():
    osname = "Arch Linux"
    try:
        with open("/etc/os-release", encoding="utf-8") as f:
            osname = dict(l.rstrip().split("=", 1) for l in f if "=" in l).get("PRETTY_NAME", osname).strip('"')
    except OSError:
        pass
    kernel = os.uname().release
    report = {"os": f"{osname}, kernel {kernel}", "pending": 0, "security": -1, "reboot": False,
              "important": [], "apps": [], "last_update": last_upgrade(), "note": ""}
    notes = []

    try:
        ups = pending_updates()
        report["pending"] = len(ups)
        report["important"] = [l for l in ups if IMPORTANT.match(l.split()[0])]
    except Exception as e:
        notes.append(str(e))

    if shutil.which("arch-audit"):
        r = run("arch-audit", "--upgradable", "--quiet")
        if r.returncode == 0:
            vuln = [l.strip() for l in r.stdout.splitlines() if l.strip()]
            report["security"] = len(vuln)
            report["important"] += [f"security: {v}" for v in vuln[:10]]

    # Arch removes the old kernel's modules when the kernel is upgraded.
    if not os.path.isdir(f"/usr/lib/modules/{kernel}"):
        report["reboot"] = True
        report["important"].insert(0, f"Running kernel {kernel} was replaced: restart to use the new one")

    try:
        foreign = [l.split()[0] for l in run("pacman", "-Qm").stdout.splitlines() if l.strip()]
        foreign = [p for p in foreign if not p.endswith("-debug")]
        if foreign:
            notes.append("AUR packages not checked: " + ", ".join(foreign[:12]) + (" ..." if len(foreign) > 12 else ""))
    except OSError as e:
        notes.append(f"pacman not run: {e}")

    report["note"] = "; ".join(notes)
    return report


if __name__ == "__main__":
    report_common.main(build)
