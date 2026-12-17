# Deploy targets

> Canonical procedure for every deploy target the project ships to. Linked from `release-workflow.md` Phase 4 and `hotfix-release.md` step 7. Replaces the scattered guidance previously held only in auto-memory `feedback_*.md` files.

There are **seven** deploy targets, in three classes:

| Class | Targets | DB engine | Path style |
|---|---|---|---|
| Production-grade (host PHP) | `demo.simplephpipam.com`, `ipam.seanmousseau.com` | SQLite (demo), MySQL (prod) | OpenLiteSpeed vhost on `192.168.80.23` |
| Multi-engine testing | `ipam`, `ipam-maria`, `ipam-mysql`, `ipam-postgres` | SQLite, MariaDB, MySQL, PostgreSQL | Apache vhost in `dev_seanmousseau_com-apache-php-1` container on `192.168.80.28` |
| Marketing site | `simplephpipam.com` | n/a (WordPress) | OpenLiteSpeed vhost on `192.168.80.23` — see `marketing-site.md` |

---

## Pre-deploy invariants

These apply to every target:

1. **Always deploy via the release tarball + `upgrade.sh`.** Never raw-rsync the working tree. `rsync` honours `.gitignore` and silently skips `vendor/`, breaking every page that uses a Composer class (PHPMailer, TwoFactorAuth, lbuchs/WebAuthn, phpseclib).
2. **Bundle must already exist** in `releases/ipam-X.Y.Z/ipam-X.Y.Z.tar.gz` and be committed to the repo (regular release Phase 2 step 14, hotfix step 5).
3. **Verify the SHA256** locally before pushing to any target:
   ```bash
   shasum -a 256 -c releases/ipam-X.Y.Z/SHA256SUMS
   ```
4. **Deploy order matters when the release contains migrations.** Demo first (lowest blast radius), then the four testing instances, then prod. Catch migration issues on disposable targets before touching the prod DB.

---

## Class 1 — Production-grade hosts (`192.168.80.23`)

PHP runs on the host. DB is reachable from the host. `upgrade.sh` runs natively.

**Each site runs as its own user** (suEXEC isolation): `site-ipamdemo` for demo, `site-ipam` for prod, `site-simplephpipam` for the marketing site. Never `chown` these trees to `nobody:nogroup`. Directories are `0750` and files `0640`.

`upgrade.sh` keeps the owner but widens modes (directories `0755`, `*.php` including `config.php` `0644`) and runs `migrate.php` as root, so restore owner and modes afterwards. Save this as `deploy-lsws.sh`:

```bash
# args: <version> <site>; runs on 192.168.80.23 as root
set -euo pipefail
V=$1; T=/usr/local/lsws/vhosts/$2/html; W=/root/ipam-deploy-$V
O=$(stat -c %U:%G "$T")
case "$O" in site-*) ;; *) echo "unexpected owner $O"; exit 1 ;; esac
harden() {
  chown -R "$O" "$T"
  find "$T" -type d -exec chmod 0750 {} +
  find "$T" -path "$T/data" -prune -o -type f -name '*.sh' -exec chmod 0750 {} +
  find "$T" -path "$T/data" -prune -o -type f ! -name '*.sh' -exec chmod 0640 {} +
  chmod 0640 "$T/data/.htaccess"
}
trap harden EXIT      # also runs if the upgrade fails
(cd "$W" && sha256sum -c SHA256SUMS)
rm -rf "$W/x" && mkdir "$W/x" && tar -xzf "$W/ipam-$V.tar.gz" -C "$W/x"
cd "$W/x/ipam-$V" && bash upgrade.sh --yes "$T"
```

Copy the bundle once, then deploy **demo first**. Deploy prod only after demo and the testing instances (Class 2) are verified:

```bash
TAG=X.Y.Z; H=root@192.168.80.23
bao-ssh $H "mkdir -p /root/ipam-deploy-${TAG}"
for f in ipam-${TAG}.tar.gz SHA256SUMS; do
  bao-ssh $H "cat > /root/ipam-deploy-${TAG}/$f" < releases/ipam-${TAG}/$f
done
bao-ssh $H "bash -s -- ${TAG} demo.simplephpipam.com" < deploy-lsws.sh
# ... verify demo, deploy and verify Class 2, then:
bao-ssh $H "bash -s -- ${TAG} ipam.seanmousseau.com" < deploy-lsws.sh
```

### Verify

```bash
curl -skL -c /tmp/demo.cookies https://demo.simplephpipam.com/login.php | grep -oE "app\.css\?v=${TAG}"
curl -sk https://ipam.seanmousseau.com/login.php  | grep -oE "app\.css\?v=${TAG}"
```

On demo, `login.php` redirects to `demo_gate.php`, which carries the same version string (hence `-L`).

The `login.php` page is the cheapest post-deploy probe — unauthenticated, fast, and the `<link rel="stylesheet" href="assets/app.css?v=X.Y.Z.<mtime>">` cache-buster (emitted by `page_header()` in `lib.php`) carries the deployed version string. **`version.php` is not a probe** — it only defines the `IPAM_VERSION` constant and emits no body, so OpenLiteSpeed/Apache return 403 on a direct GET.

---

## Class 2 — Multi-engine testing instances (`192.168.80.28`)

The four instances live under `/opt/container_data/dev.seanmousseau.com/html/testing/{ipam,ipam-maria,ipam-mysql,ipam-postgres}/` on the host, mapped to `/var/www/html/testing/...` inside container `dev_seanmousseau_com-apache-php-1`.

**`upgrade.sh` must run inside the container** because DB hostnames (`mariadb`, `mysql`, `postgres`) are Docker-network-only and do not resolve from the host. The host then re-owns the files for Apache.

```bash
TAG=X.Y.Z
bao-ssh root@192.168.80.28 "cat > /tmp/ipam-${TAG}.tar.gz" < releases/ipam-${TAG}/ipam-${TAG}.tar.gz
bao-ssh root@192.168.80.28 "
  set -e
  docker cp /tmp/ipam-${TAG}.tar.gz dev_seanmousseau_com-apache-php-1:/tmp/
  docker exec dev_seanmousseau_com-apache-php-1 bash -c '
    set -e
    rm -rf /tmp/ipam-${TAG} && mkdir /tmp/ipam-${TAG}
    tar -xzf /tmp/ipam-${TAG}.tar.gz -C /tmp/ipam-${TAG}
    cd /tmp/ipam-${TAG}/ipam-${TAG}
    for dir in ipam ipam-maria ipam-mysql ipam-postgres; do
      bash upgrade.sh --yes /var/www/html/testing/\$dir
    done
  '
  chown -R www-data:www-data /opt/container_data/dev.seanmousseau.com/html/testing/
"
```

Apache inside the container runs as `www-data`. The trailing host-side chown is what keeps the SQLite WAL files writable when SSH'd into the host or when the container restarts.

### Verify (all four)

```bash
for inst in ipam ipam-maria ipam-mysql ipam-postgres; do
  printf "%-16s " "${inst}:"
  curl -sk -u "${IPAM_BASIC_USER}:${IPAM_BASIC_PASS}" \
    "https://dev-direct.seanmousseau.com:8343/testing/${inst}/login.php" \
    | grep -oE "app\.css\?v=${TAG}" | head -1
done
```

Each line should print `app.css?v=X.Y.Z` (the cache-buster carries the deployed version). A blank line or a `<br>`-laden 500 error means the migration failed for that engine — investigate before declaring the deploy complete. As above, `version.php` is not a probe.

### Migration verification

After upgrade, tail the audit log on each instance for any `migration.failed` entries — the `apply_migrations()` machinery records both successes and exceptions. SQLite WAL contention (a stale `cron.php` holding the lock) is the single most common cause of false-positive migration failures here; see `test-suites.md` footgun (2).

---

## Class 3 — Marketing site (`simplephpipam.com`)

See **`marketing-site.md`** — that doc is the source of truth. Summary only:

1. Update `website/front-page.php` (4 version slots: hero badge, hero download button, quickstart download button, quickstart `tar` command).
2. Add or refresh feature cards if the release introduces user-visible features.
3. Link any new `docs/<slug>.md` from the relevant feature card (the `feedback_marketing_docs_links.md` rule).
4. Deploy via `git push` on `simple-php-ipam-website`, then sync to `192.168.80.23` and restore the `site-simplephpipam` owner and modes.
5. **Cache purge is a sequence, not one command** — follow "Cache purge" in `marketing-site.md`, ending with **Empty Entire Cache** in the LiteSpeed Cache plugin. `wp litespeed-purge all` alone can leave the edge stale. QUIC.cloud edge caches even 404s, so partial purges leave stale state.

---

## Cron wrapper script (per-target requirement, v3.27.1+)

Observability gap O2 from Pass A 2026-05-08: `cron.php` emits failures to STDERR; if the cron entry redirects `> /dev/null 2>&1`, every failure disappears. The encrypt-write-path bug failed silently for two weeks because of this exact gap.

**Every deploy target's cron wrapper must redirect to a log file**, not `/dev/null`. The recommended shape:

```bash
#!/bin/bash
# /root/scripts/ipam-cron.sh — invoked by /etc/crontab every 15 min
# run as the site owner (site-ipam), never root or nobody
T=/usr/local/lsws/vhosts/ipam.seanmousseau.com/html
runuser --user "$(stat -c %U "$T")" -- /usr/local/lsws/lsphp85/bin/php \
    "$T/cron.php" \
    >> /var/log/ipam-cron.log 2>&1
```

Plus a `logrotate` config at `/etc/logrotate.d/ipam-cron`:

```
/var/log/ipam-cron.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    create 0640 root adm
}
```

v3.27.1's other observability fixes (O1 `cron.php $fail()` → audit + error_log; O3 orchestrator preflight failed-row INSERT; O4 `backup.preflight_failed` audit verb; O5 overdue detector reads last-run status) cover the visibility gap from inside the application. **The cron wrapper redirect is the host-side belt-and-suspenders** — the application can write to error_log and audit_log even when STDERR is `/dev/null`'d, but operators reading the wrapper script for the first time should see logging by default.

**Verify after deploy:**

```bash
bao-ssh root@192.168.80.23 'tail -f /var/log/ipam-cron.log' &
# wait for next */15 cron tick
# expect to see JSON lines like {"task":"tmp_cleanup",...}
```

If `/var/log/ipam-cron.log` is missing or empty after 30 min, the wrapper script needs the redirect added.

### Implementation on testing host (`192.168.80.28`)

The four testing instances share a single wrapper invoked every 15 min:

- **Path:** `root@192.168.80.28:/opt/container_data/dev.seanmousseau.com/scripts/ipam-cron.sh`
- **Schedule:** every 15 minutes (`/etc/crontab` on the host).
- **Log:** `root@192.168.80.28:/var/log/ipam-cron.log` (host-side, not inside the container).
- **Behaviour:** runs `cron.php` for each of the 4 testing instances in sequence — sqlite, mysql, mariadb, postgres — by `docker exec`ing the apache-php container as `www-data`. Each invocation prints a header line so the log is grep-able by instance.

Current contents (post-2026-05-09 cleanup):

```bash
#!/bin/bash
#
# IPAM testing-instance cron driver. Exits non-zero on any instance failure
# so the host crontab MAILTO alert (and any wrapping monitor) actually fires.
# The v3.27.1 observability chain (audit row + error_log + STDERR) only
# closes if the host-cron exit code propagates too.
#
set -uo pipefail

CONTAINER="${IPAM_CONTAINER:-dev_seanmousseau_com-apache-php-1}"
INSTANCES=(
    "ipam:sqlite"
    "ipam-mysql:mysql"
    "ipam-maria:mariadb"
    "ipam-postgres:postgres"
)

ts() { date '+%Y-%m-%d %H:%M:%S'; }

echo
echo "=== IPAM cron sweep starting at $(ts) ==="

failed=()
for entry in "${INSTANCES[@]}"; do
    inst="${entry%%:*}"; label="${entry##*:}"
    start=$(date +%s)
    echo
    echo "--- ${label} (${inst}) — $(ts) ---"
    if docker exec "$CONTAINER" runuser --user www-data -- \
            php "/var/www/html/testing/${inst}/cron.php"; then
        echo "    ok ($(( $(date +%s) - start ))s)"
    else
        rc=$?
        echo "    FAIL exit=${rc} ($(( $(date +%s) - start ))s)"
        failed+=("${label}")
    fi
done

echo
if [ ${#failed[@]} -gt 0 ]; then
    echo "=== IPAM cron sweep FAILED at $(ts): ${failed[*]} ==="
    exit 1
fi
echo "=== IPAM cron sweep OK at $(ts) ==="
exit 0
```

Design properties worth noting:

- **`exit 1` on any instance failure.** Without this the host-cron MAILTO never fires and the v3.27.1 observability chain has a hole at the host-cron layer. (The application-side audit row + `error_log()` still fire, but the operator's per-tick alert path goes silent.)
- **`set -uo pipefail` (without `-e`).** We deliberately do NOT exit on first failure — one engine being unhealthy shouldn't block the other three from running. Failures are collected into `failed[]` and reported at the end.
- **Container name parameterised** via `${IPAM_CONTAINER:-…}` so a docker-compose project rename doesn't silently break the script.
- **Per-instance timing** surfaces creeping slowness (e.g. the v3.27.1 scanner soft-budget is 60s; if an instance starts running 90s, you'll see it in the log before the budget actually fires).
- **Wrapper doesn't redirect** — the host crontab line applies `>> /var/log/ipam-cron.log 2>&1`. Keeps the script reusable for ad-hoc invocations.

**Tail it during a deploy verification:**

```bash
bao-ssh root@192.168.80.28 'tail -f /var/log/ipam-cron.log'
```

Each tick produces ~4 instance blocks; on a healthy install you should see no `cron.task_failed` rows in any instance's audit log either.

### Implementation on prod host (`192.168.80.23`)

`/root/scripts/ipam-cron.sh` runs every 15 minutes from `/etc/crontab` and covers demo and prod in parallel, each as the owner of its docroot. The sweep logs to `/var/log/ipam-cron.log`, and each site to `/var/log/ipam-cron-<domain>.log`.

---

## Recurring footguns

| Footgun | Symptom | Fix |
|---|---|---|
| `chown` to `nobody:nogroup` on `192.168.80.23` | PHP, running as the site user, cannot read `0640` files; the site goes down | Keep the `site-*` owner, see Class 1 |
| Raw rsync from working tree | `Class "PHPMailer\PHPMailer\PHPMailer" not found` on first SMTP page hit | Always tarball + `upgrade.sh` |
| Forgot the chown after rsync to `192.168.80.28` | `attempt to write a readonly database` from SQLite | `chown -R www-data:www-data` after every transfer |
| `upgrade.sh` run on host (not container) for testing instances | `SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for mariadb failed` | Run inside container — Docker-internal hostnames don't resolve from host |
| Demo + prod deployed in parallel without checking demo first | Prod inherits a broken migration | Always demo → testing → prod, in that order |
| Marketing site updated without `wp rewrite flush` | `/docs/<new-slug>/` returns 404 even after `litespeed-purge all` | Run the full cache purge from `marketing-site.md` |
| `vendor/` ad-hoc rsync | Composer class not found, but only on some pages | Use the tarball; if you must rsync, sync `vendor/` separately and chown |
| `releases/ipam-X.Y.Z/` not committed before deploy | Hard to roll back; SHA mismatch on subsequent fetches | Commit the bundle in the same PR as the version bump |

---

## Rollback

`upgrade.sh` makes a timestamped backup of the target directory and the SQLite DB (when present) before applying. Roll back by stopping the vhost, swapping the directory back, and restoring the DB:

```bash
# on whichever target needs reverting
cd /usr/local/lsws/vhosts/<vhost>/        # or /var/www/html/testing/<inst>/ in the container
ls -1d html.backup.* | tail -1            # find the most recent backup
O=$(stat -c %U:%G html)                   # site-* on .23, www-data on the testing instances
mv html html.failed && mv html.backup.<timestamp> html
chown -R "$O" html
```

For prod MySQL rollbacks (no on-disk SQLite to revert), use the `mysqldump` taken by Phase 4 deploy prep — the release-workflow doc covers this.

---

## Cross-references

- `release-workflow.md` Phase 4 — invokes this doc.
- `hotfix-release.md` step 7 — invokes this doc.
- `marketing-site.md` — full procedure for Class 3.
- `test-suites.md` — pre-deploy local gate, including the 7 dev-direct footguns.
- `lessons-learned.md` §3 — release/deploy lessons across versions.
