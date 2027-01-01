# Opening and restoring a backup

Every night `cron/backup.php` writes `backup/backup_YYYYMMDD_HHMMSS.sql.gz` on the server (14 kept), and —
when **Off-site backup** is ON — `cron/backup-offsite.php` emails the same file, **encrypted**, to the company
mailbox as `backup_….sql.gz.enc`. Keep those emails.

You need the **backup password** typed in *Admin → Settings → backup_offsite_password*. It is not in the email
and not recoverable: keep it on paper, away from the office computer.

## 1. Decrypt (any computer with OpenSSL — Linux, macOS, Git Bash on Windows)

    openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -md sha256 -in backup_XXXX.sql.gz.enc -out backup.sql.gz

It asks for the password. "bad decrypt" = wrong password.

## 2. Look before you restore

    gunzip -c backup.sql.gz | head -5          # "-- S Hari Global database backup" and its date
    gunzip -c backup.sql.gz | grep -c "^INSERT INTO `bookings`"

## 3. Restore into an EMPTY database (never over the live one)

    mysql -u root -e "CREATE DATABASE shari_restore CHARACTER SET utf8mb4"
    gunzip -c backup.sql.gz | mysql -u root shari_restore
    mysql -u root shari_restore -e "SELECT COUNT(*) FROM bookings; SELECT MAX(created_at) FROM bookings"

Only when the numbers look right: point `config/config.php` at the restored database (new server), or copy
the missing rows across. The dump starts with `DROP TABLE IF EXISTS` for every table — running it against the
live database replaces everything in it with the night the backup was taken.

## One-press check (tc1, 1 Jan 2027)

*Admin → Backups → "Check the newest backup"* loads the newest file into a separate database
(`shari_restore_check`), counts every table against the file, and drops that database. It also runs by itself every
Sunday. Set up once, as root:

    mysql -e "GRANT ALL PRIVILEGES ON \`shari\_restore\_check\`.* TO 'shariuser'@'localhost'"
    # crontab: 30 4 * * 0 /usr/sbin/runuser -u www-data -- /usr/bin/php <webroot>/cron/backup-job.php check 0

It never puts a backup over the live database: that would erase every ticket sold after the backup was made. A real
restore stays by hand, steps 3 and 5.

## Restore drill

Do steps 1–3 once every three months with a real email. A backup that has never been opened is a hope, not a
backup. Last drill: _(write the date here)_.

## 4. Whole-server backup on the VPS (database + uploads + config) — sec1, 3 Dec 2026

The nightly `cron/backup.php` covers the **database only**. Before a risky change, or once a month, take the
three parts by hand on the VPS (`ssh root@<vps>`; paths from `deploy/VPS-SETUP.md`):

    APP=/var/www/shreehariglobal.in/public_html
    BK=/root/backups/full-$(date +%Y%m%d-%H%M); mkdir -p "$BK"; chmod 700 "$BK"

    # a) database: one consistent snapshot, live site keeps running (InnoDB)
    mysqldump --single-transaction --routines --triggers --events shari | gzip > "$BK/shari.sql.gz"

    # b) files people uploaded (photos, KYC, payment proofs, tickets, QR, invoices)
    tar -czf "$BK/files.tar.gz" -C "$APP" uploads tickets qr invoice

    # c) config + keys (SECRETS - never into git, never by email unencrypted)
    tar -czf "$BK/config.tar.gz" -C "$APP" config/config.php payment/icici_config.php .deploy.env 2>/dev/null
    chmod 600 "$BK"/*.gz

    # d) check it, then copy it OFF the server
    gunzip -t "$BK/shari.sql.gz" && tar -tzf "$BK/files.tar.gz" | wc -l && ls -la "$BK"
    # scp -r root@<vps>:"$BK" .   (from the office computer) - encrypt config.tar.gz before it goes anywhere else

## 5. Restore on the VPS (new server, or after a disaster)

Never restore over the live database while the site takes bookings. Restore into a new database, check,
then switch.

    mysql -e "CREATE DATABASE shari_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    gunzip -c "$BK/shari.sql.gz" | mysql shari_restore
    # compare with the dump's source (or with yesterday's numbers on the Admin home page)
    for t in admins users bookings booking_legs booking_passengers payments settings schedules routes buses audit_logs; do
      echo "$t $(mysql -N -e "SELECT COUNT(*) FROM shari_restore.\`$t\`")"
    done
    mysql -N -e "SELECT MAX(created_at) FROM shari_restore.bookings"

    # files + config back (on a new server: into an empty public_html after the code is deployed)
    tar -xzf "$BK/files.tar.gz"  -C "$APP"
    tar -xzf "$BK/config.tar.gz" -C "$APP"
    chown -R www-data:www-data "$APP"/uploads "$APP"/tickets "$APP"/qr "$APP"/invoice

    # switch: point DB_NAME in config/config.php at shari_restore (or rename the databases in a quiet
    # minute), then: systemctl reload php8.3-fpm ; curl -sI https://www.shreehariglobal.in/ | head -1
    # (must be 200) ; open /admin/login.php ; book nothing until a test PNR opens.

The migrations of every release are additive (new tables / columns / settings only), so a dump from before
a release still runs with the newer code; the newer code's switches simply read their defaults (OFF).

## Restore test done (3 Dec 2026, local MariaDB 12.3, sec1)

Exactly steps 4a + 5 on the development copy (database `shari_test_p6`, 234 tables, ~210 000 audit rows):

| step | result |
|---|---|
| `mysqldump --single-transaction --routines --triggers --events shari_test_p6 \| gzip` | 15.5 MB, 26 s |
| `CREATE DATABASE shari_p6_restore` + `gunzip -c … \| mysql shari_p6_restore` | 99 s, no errors |
| tables in source vs restore | 234 = 234 (0 routines, 0 triggers both sides) |
| `COUNT(*)` of **every** base table, source vs restore | 234 tables, **0 differences** (admins 56, bookings 312, booking_passengers 312, payments 311, settings 910, schedules 345, audit_logs 209 434 …) |
| clean-up | `DROP DATABASE shari_p6_restore` |

On the VPS the same dump takes about as long per row; run the monthly drill late at night (after the last bus is booked).
