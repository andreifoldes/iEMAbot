---
title: "MySQL backend (optional)"
sidebar_label: "MySQL backend"
description: "Run the collected-data database on MySQL 8.4 (for example Azure Database for MySQL) instead of the default SQLite file: settings, what differs, backups and switching over."
---

# MySQL backend (optional)

<span className="status status--partial">Partial</span> · the database layer works on MySQL (the whole backend test suite passes on both
engines), and a tool copies an existing SQLite database over. A check tool tells whether a given server is ready; a live run against an Azure server is still to come.

By default everything collected from participants is kept in one SQLite file in the data folder. A server can instead keep it in a
**MySQL 8.4** database, for example an Azure Database for MySQL that your IT group provides. Nothing else changes: the same tables,
the same exports, the same researcher screens. Study definitions, accounts and settings stay in the data folder either way; only
the collected data (answers, events, media copies, wearable data, phone sensing, messages) moves.

## Settings

Set these in the server's `configs.php` (the file on the data volume, not in git):

| Key | Meaning |
|---|---|
| `db_driver` | `sqlite` (default) or `mysql` |
| `mysql_host`, `mysql_port` | the server; use the address your IT group gives you (a private endpoint is often reached by IP) |
| `mysql_database`, `mysql_user` | database and account; the account needs full rights on that database (it creates the tables on first use) |
| `mysql_ssl` | `required` (default): encrypted, certificate and host name **not** checked, as for a private endpoint reached by IP. `verify`: also checks the certificate against `mysql_ssl_ca`. `off` |
| `mysql_ssl_ca` | path to the CA certificate file, for `mysql_ssl = verify` |

**The password is never a config value in git.** Pass it to the container as the `ESMIRA_MYSQL_PASSWORD` environment variable, or put
it in a file and point `ESMIRA_MYSQL_PASSWORD_FILE` at it (a Docker secret). Only as a last resort, `mysql_password` in the untracked
`configs.php`.

The image includes the `pdo_mysql` PHP extension. The tables are created on the first connection.

## What is different from SQLite

- **Text is compared exactly**, as SQLite does: the tables use the binary, no-padding collation `utf8mb4_0900_bin`, so participant ids
  that differ in case or trailing spaces are different participants.
- **Nothing is silently shortened or changed.** The server runs in strict mode and skips a repeated row with a no-op update, not
  `INSERT IGNORE`: a value that does not fit is an error, and the row goes to the spool like any refused write.
- **Deadlocks are retried**: a write that loses a lock race is run again (up to three times) before it counts as refused.
- **Media copies** (the optional copy of uploaded files inside the database) are limited by the server's `max_allowed_packet`; a file
  that would not fit keeps only its metadata and checksum, as for files above `sqlite_media_content_max_bytes`.
- A refused write still goes to the spool, and an unreachable database answers the app with a retryable error. The connect timeout is
  5 seconds.

## Checking a server before using it

`cli/mysql_check.php` tries the server the way the app will use it and prints PASS, WARN or FAIL per check: MySQL version (8.0.19 or
newer), encrypted connection, binary collation, `max_allowed_packet`, strict mode, the time one statement takes, and, in a scratch
table that it drops again, that the account can create tables, that text and binary bytes come back unchanged, that names differing
by case or a trailing space stay different, that a value that does not fit is an error, and that a 1 MB file survives. It creates none
of the app's own tables and only counts rows in them. It exits 0 when nothing failed and 2 when something did.

The server can be named on the command line instead of in the configuration (`--mysql-host`, `--mysql-port`, `--mysql-database`,
`--mysql-user`, `--mysql-ssl`); the password never is an option. Feeding it from a file keeps it out of the process list and the
environment (`php://stdin` rather than `/dev/stdin`: inside `docker exec` the web user cannot re-open the pipe, but PHP reads it directly):

```bash
docker exec -i -e ESMIRA_MYSQL_PASSWORD_FILE=php://stdin -u www-data <container> \
  php /var/www/html/cli/mysql_check.php --mysql-host=<host> --mysql-database=<database> --mysql-user=<user> < /path/to/password-file
```

`cli/sqlite_to_mysql.php` takes the same options. Run the check first, then the copy tool as a dry run, then with `--apply`.

## Moving an existing SQLite database over

`cli/sqlite_to_mysql.php` copies everything from the SQLite file into an empty MySQL database. It only reads the SQLite file, and it is
a **dry run unless you add `--apply`**:

```bash
export ESMIRA_MYSQL_PASSWORD=...        # from your IT group, never in a file in the repository
docker exec -e ESMIRA_MYSQL_PASSWORD -u www-data <container> php /var/www/html/cli/sqlite_to_mysql.php            # look first
docker exec -e ESMIRA_MYSQL_PASSWORD -u www-data <container> php /var/www/html/cli/sqlite_to_mysql.php --apply    # then copy
```

1. Set the `mysql_*` settings (and the password variable), but leave `db_driver` on `sqlite` for now. The dry run connects to MySQL
   (creating the empty tables if there are none), lists the rows per table and says what it would refuse.
2. Pause study uploads while it copies, or run it again afterwards (step 4).
3. After `--apply`, the tool counts every table on both sides; it exits with an error unless each table in MySQL has exactly the rows
   the SQLite file had. Row ids are kept.
4. Set `db_driver` to `mysql`, then run `cli/sqlite_reconcile.php`. If rows arrived in SQLite during the copy, run the tool once more
   with `--allow-non-empty`: it adds only the rows MySQL does not have yet.

It refuses, and writes nothing, when MySQL already holds rows (unless `--allow-non-empty`), or when the SQLite file has a column the
MySQL schema does not. Keep the SQLite file after the switch as a copy until the first MySQL restore test has passed.

## Switching a live server over

Do this when the check says READY, the copy has been tried, and the SQLite file stays where it is as a fallback.

1. **Password for the container.** Put the password in a file outside the repository and the data folder, readable only by the web user
   inside the container (uid 33 for `www-data`), and mount it read-only, for example `./secrets/mysql_pw:/run/secrets/mysql_pw:ro`, with
   `ESMIRA_MYSQL_PASSWORD_FILE=/run/secrets/mysql_pw` in the container's environment. Do not put it in `configs.php`.
2. **Settings** in the server's `configs.php` (the one in the config volume): `db_driver` = `mysql`, `mysql_host`, `mysql_port`,
   `mysql_database`, `mysql_user`; `mysql_ssl` stays `required` unless you have the CA file (then `verify` and `mysql_ssl_ca`).
   Add these last, in one edit, so the app never runs half configured.
3. **Catch up.** Run `cli/sqlite_to_mysql.php --apply --allow-non-empty` once more right before the switch; it adds only what MySQL
   does not have yet.
4. **Restart** the container, then check `cli/sqlite_reconcile.php` (CONSISTENT), send one test answer from the app, and look at the
   researcher's download.

**Going back:** set `db_driver` back to `sqlite` and restart. The SQLite file was never changed by the copy, but rows written to MySQL
after the switch are not copied back, so keep the window short, or accept that those rows stay in MySQL.

## Backups

The file backup tools do not apply: `sqlite_backup.php` and `purge_legacy_csv.php` stop with an explanation. A MySQL server is backed
up by the server itself; Azure Database for MySQL keeps automatic backups with point-in-time restore for a retention period you
can set. **Check that retention with your IT group, and test one restore, before real participants join.** The "server snapshot" in the
admin panel contains the data folder but not a MySQL database.

## Checking the database

`cli/sqlite_reconcile.php` also works on MySQL (it compares against any legacy files by copying the tables into a temporary SQLite file
first). A new MySQL server has no legacy files, so it reports nothing missing.

## Running the tests against MySQL

```bash
docker run -d --name esmira-mysql-test -e MYSQL_ROOT_PASSWORD=testroot -e MYSQL_DATABASE=iema_test -p 127.0.0.1:3307:3306 mysql:8.4
ESMIRA_TEST_DB=mysql ESMIRA_TEST_MYSQL_PORT=3307 ESMIRA_TEST_MYSQL_PASSWORD=testroot phpunit test/backend
```

The test database is emptied before every test, so use a scratch one. CI runs the backend suite on both engines.
