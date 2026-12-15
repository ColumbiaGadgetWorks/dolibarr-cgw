"""Shared by the server report scripts: read the settings file, sign and send.

The settings file has three lines (the Servers page shows them when it makes a key):
    REPORT_URL=https://.../custom/onboarding/public/server.php
    REPORT_HOST=truenas
    REPORT_KEY=<the key>
Keep it readable by root only (chmod 600).
"""
import hashlib
import hmac
import json
import os
import sys
import time
import urllib.error
import urllib.request


def settings(path):
    conf = {}
    with open(path, encoding="utf-8") as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            conf[k.strip()] = v.strip().strip('"').strip("'")
    for k in ("REPORT_URL", "REPORT_HOST", "REPORT_KEY"):
        if not conf.get(k):
            sys.exit(f"{path}: {k} is missing")
    if os.name == "posix" and os.stat(path).st_mode & 0o077:
        print(f"warning: {path} can be read by others; chmod 600 it", file=sys.stderr)
    return conf


def send(conf, report):
    body = json.dumps(report, ensure_ascii=True, separators=(",", ":")).encode()
    t = str(int(time.time()))
    sig = hmac.new(conf["REPORT_KEY"].encode(), t.encode() + b"." + body, hashlib.sha256).hexdigest()
    req = urllib.request.Request(conf["REPORT_URL"], data=body, method="POST", headers={
        "Content-Type": "application/json",
        "X-Server-Host": conf["REPORT_HOST"],
        "X-Server-Time": t,
        "X-Server-Signature": sig,
        "User-Agent": "cgw-server-report/1",
    })
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            reply = json.loads(r.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        sys.exit(f"Dolibarr refused the report: HTTP {e.code} {e.read().decode(errors='replace')[:300]}")
    except (urllib.error.URLError, OSError) as e:
        sys.exit(f"could not reach Dolibarr: {e}")
    print(reply.get("result", reply))


def main(build):
    """build() returns the report dict. Usage: script SETTINGS_FILE [--dry-run]"""
    args = [a for a in sys.argv[1:] if a != "--dry-run"]
    dry = "--dry-run" in sys.argv[1:]
    if len(args) != 1:
        sys.exit(f"usage: {sys.argv[0]} SETTINGS_FILE [--dry-run]")
    report = build()
    if dry:
        print(json.dumps(report, indent=2))
        return
    send(settings(args[0]), report)
