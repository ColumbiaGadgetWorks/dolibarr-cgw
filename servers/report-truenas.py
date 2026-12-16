#!/usr/bin/env python3
"""Daily update report of a TrueNAS SCALE server, for Dolibarr's Servers page.

    python3 report-truenas.py /mnt/<pool>/scripts/server-report/report.env [--dry-run]

Run it once a day from a TrueNAS cron job (System, Advanced, Cron Jobs). It only
reads, through midclt: the TrueNAS version and whether a newer one is out, apps
with updates, and whether a restart is waiting for a new boot environment.
A TrueNAS release whose notes mention security or a CVE counts as a security update.
"""
import json
import os
import re
import subprocess
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import report_common  # noqa: E402


def mid(method, *args):
    out = subprocess.run(["midclt", "call", method, *[a if isinstance(a, str) else json.dumps(a) for a in args]],
                         capture_output=True, text=True, timeout=120)
    if out.returncode != 0:
        raise RuntimeError(f"midclt {method}: {out.stderr.strip()[-300:]}")
    text = out.stdout.strip()
    if not text:
        return None
    try:
        return json.loads(text)
    except ValueError:  # some calls (system.version) print a bare string
        return text


def build():
    report = {"os": mid("system.version"), "pending": 0, "security": 0, "reboot": False,
              "important": [], "apps": [], "last_update": 0, "note": ""}
    notes = []

    try:
        st = mid("update.status") or {}
        new = (st.get("status") or {}).get("new_version") or {}
        if new.get("version"):
            report["pending"] = 1
            text = new.get("release_notes") or ""
            first = next((l.strip("#- ").strip() for l in text.splitlines() if l.strip("#- ").strip()
                          and not l.strip("#- ").strip().lower().startswith("truenas ")), "")
            report["important"].append(f"TrueNAS {new['version']} is available" + (f": {first}" if first else ""))
            if re.search(r"\bsecurity\b|CVE-\d{4}-\d+", text, re.I):
                report["security"] = 1
    except Exception as e:  # keep reporting the rest
        notes.append(f"update check failed: {e}")
        report["security"] = -1

    try:
        envs = mid("boot.environment.query", [], {"select": ["id", "active", "activated", "created"]}) or []
        active = next((b for b in envs if b.get("active")), None)
        nxt = next((b for b in envs if b.get("activated")), None)
        if active and nxt and nxt["id"] != active["id"]:
            report["reboot"] = True
            report["important"].append(f"Restart to finish: {nxt['id']} boots next")
        created = (active or {}).get("created")
        if isinstance(created, dict) and "$date" in created:
            report["last_update"] = int(created["$date"] / 1000)
    except Exception as e:
        notes.append(f"boot environments not read: {e}")

    try:
        apps = mid("app.query", [], {"select": ["name", "state", "human_version", "upgrade_available", "image_updates_available"]}) or []
        for a in sorted(apps, key=lambda a: a["name"]):
            if not (a.get("upgrade_available") or a.get("image_updates_available")):
                continue
            line = a["name"]
            if a.get("upgrade_available"):
                try:
                    s = mid("app.upgrade_summary", a["name"]) or {}
                    line += f" {a.get('human_version', '?')} -> {s.get('latest_human_version') or s.get('latest_version') or 'newer'}"
                except Exception:
                    line += f" {a.get('human_version', '?')} -> newer"
            else:
                line += ": newer image"
            if a.get("state") != "RUNNING":
                line += f" ({a.get('state', '?').lower()})"
            report["apps"].append(line)
    except Exception as e:
        notes.append(f"apps not read: {e}")

    report["note"] = "; ".join(notes)
    return report


if __name__ == "__main__":
    report_common.main(build)
