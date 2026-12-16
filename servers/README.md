# Server update reports

Each of the organization's servers sends Dolibarr a short report of its waiting
updates once a day. Dolibarr keeps the last one per server and tells the people
chosen on **Members → Onboarding → Servers** (or **CGW → Onboarding → Servers**):

- every week, on the day and hour set there, a summary of the servers that need
  something (nothing is sent when all are up to date);
- right away when a server reports security updates, and when one has not
  reported for the set number of days (then once more when it reports again).

They are emailed (the members of the chosen user group), and the notice is also
posted in the Discord Alerts thread when that is ticked.

Dolibarr has no login to any server. A server signs each report with its own key
(HMAC-SHA256 over `<unix time>.<body>`); a report with another signature, an old
time, or for a server that is not ticked "Checked" is refused.

| Script | For | What it reads |
|---|---|---|
| `report-truenas.py` | TrueNAS SCALE | TrueNAS version and whether a newer one is out (security when its notes mention security or a CVE), apps with updates, a restart waiting for a new boot environment |
| `report-arch.py` | Arch Linux | waiting packages (worked out on a temporary copy of the package lists; the system is not touched), the ones worth a look first (kernel, NVIDIA, glibc, OpenSSL, OpenSSH, systemd...), a restart needed after a kernel upgrade, security fixes if `arch-audit` is installed. AUR packages are named, not checked |

Both need only Python 3 and `report_common.py` next to them. `--dry-run` prints
the report instead of sending it.

## Adding a server

1. On the Servers page press **New server**, give it a name and an id (e.g.
   `truenas`), pick its kind and save.
2. Press **Make its key**. Copy the three lines it shows into a settings file on
   the server, readable by root only (`chmod 600`). The key is shown only once;
   **Make a new key** replaces it.
3. Copy the two scripts it needs (`report_common.py` and its `report-*.py`) to
   the server and run it once by hand. Its answer ends up on the Servers page.
4. Make it run every day, as below.

On the organization's network, `REPORT_URL` can be Dolibarr's own address,
e.g. `http://DOLIBARR-LAN-ADDRESS:PORT/custom/onboarding/public/server.php`.

### TrueNAS

Keep the files on a pool (the system disk is replaced by every TrueNAS update),
e.g. `/mnt/data/scripts/server-report/`, with the settings in `report.env` there.
Then add a cron job (System → Advanced → Cron Jobs):

- Command: `python3 /mnt/data/scripts/server-report/report-truenas.py /mnt/data/scripts/server-report/report.env`
- Run as: an administrator that can run `midclt` (e.g. `truenas_admin`); the settings file must be readable by it
- Schedule: daily, e.g. 06:15

### Arch Linux

As root:

```sh
install -d -m 700 /opt/server-report
install -m 644 report_common.py report-arch.py /opt/server-report/
install -m 600 /dev/null /etc/server-report.env   # then put the three lines in it
cat > /etc/systemd/system/server-report.service <<'EOF'
[Unit]
Description=Send the daily update report to Dolibarr
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/bin/python3 /opt/server-report/report-arch.py /etc/server-report.env
EOF
cat > /etc/systemd/system/server-report.timer <<'EOF'
[Unit]
Description=Daily update report to Dolibarr

[Timer]
OnCalendar=*-*-* 06:20
RandomizedDelaySec=10min
Persistent=true

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload && systemctl enable --now server-report.timer
systemctl start server-report.service && journalctl -u server-report.service -n 5
```

`pacman -S pacman-contrib` (for `checkupdates`) and `arch-audit` make the report
quicker and add security fixes; neither is needed.

## The report

`POST public/server.php` with the headers `X-Server-Host`, `X-Server-Time` and
`X-Server-Signature`, and this JSON (every field optional):

```json
{
  "os": "TrueNAS-25.10.9",
  "pending": 3,
  "security": 1,
  "reboot": false,
  "important": ["linux 7.2.14.arch1-1 -> 7.3.8.arch1-1"],
  "apps": ["mariadb 13.1.2_1.1.29 -> 13.1.2_1.1.30"],
  "last_update": 1797364778,
  "note": "anything else"
}
```

`security` is -1 when the script cannot tell. At most 40 lines of `important`
and of `apps` are kept.
