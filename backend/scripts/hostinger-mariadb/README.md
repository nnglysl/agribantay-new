# Hostinger MariaDB installer (source preparation)

This is a separate CLI-only, one-unit-at-a-time installer for the reviewed six
AGRIBANTAY migrations and the separate safeguards procedure. It is **not
activated** in this source revision: `release-manifest.php` has a null public
key pin. No command-line switch or environment variable overrides that stop.
Do not run it on any database until a separately reviewed release pins the
operator's public verification key, verifies the Hostinger identity, and a
disposable MariaDB 11.8.9 rehearsal proves the complete path.

## Order and journal

1. `2026_10_30_000000_create_device_assignment_events_table`
2. `2026_10_31_000000_create_farm_control_documents_table`
3. `2026_11_02_000000_create_poultry_house_inventory_foundation_mariadb`
4. `2026_11_02_000100_add_house_context_to_device_assignment_events_mariadb`
5. `2026_11_02_000200_add_house_assignment_to_sensors_mariadb`
6. `2026_11_02_000300_add_house_provenance_to_monitoring_history_mariadb`
7. `agribantay_house_safeguards_v1()` procedure, with **no** migrations row.

The runner passes one exact hash-verified path to Laravel's `Migrator` with
`step=true`. It verifies one exact journal append and the prior journal rows.
The existing duplicate historical migration name is required twice and is
never corrected, deleted, or recreated. The optional ammonia ADC migration and
the four MySQL-only house migrations are excluded and actively rejected in the
history check. The four MariaDB candidate files are unchanged. Their fixture
guard still runs unless the dedicated CLI has an active one-unit grant bound
to the identified connection.

## Authority and target identity

For each unit, an operator must supply an external request JSON, an external
approval JSON and detached base64 RSA/SHA-256 signature, a public key matching
the release pin, and external backup and maintenance evidence files. The
approval JSON keys must appear in the exact order checked by `Contract.php`.
It signs the selected database, numeric endpoint and port, server ID, current
user/definer, exact MariaDB version, unit, source manifest hash, prior
checkpoint hash, backup/maintenance evidence hashes, one-hour validity window,
and nonce. The private signing key must remain off this host and outside Git.
The request also supplies TLS CA path and credentials, which must remain outside
`public_html` and the repository. The installer checks the signed approval and
evidence **before** opening a database connection. This release only targets
the explicitly named production schema; it does not claim that a copy with
the same schema name is production. A separate production identity review of
the server ID, endpoint, account, TLS certificate, and backup is required.

The approved creator account must have `CREATE`, `ALTER`, `INDEX`, `REFERENCES`,
`TRIGGER`, `CREATE ROUTINE`, `ALTER ROUTINE`, `EXECUTE`, `SELECT`, and migration
journal `INSERT` on the schema, with visible metadata for the verification
queries. The routine and all triggers must have the same durable definer.
`GRANT ALL PRIVILEGES ON schema.*` is promising but does not prove TLS, binary
logging restrictions, metadata visibility, creator longevity, or the runtime
account's `EXECUTE` privilege. Verify these separately before activation.

## Checkpoints and recovery

Each run holds an advisory lock and creates a fresh private checkpoint file
outside the repository and web root. It records starting evidence before DDL
and a verified record only after journal, object, and original-record checks.
The next unit requires the exact hash of the previous checkpoint. A failed or
uncertain run writes `stopped_unknown_partial_ddl` when possible. MariaDB DDL
can commit even if later statements fail; never call `down()`, delete a partial
object, edit migration rows, or rerun automatically. Keep the database in
maintenance, compare actual schema and journal with the checkpoint and backup,
then prepare a separately approved forward repair. A lost or unwritable
checkpoint is a stop condition.

## Disposable MariaDB 11.8.9 rehearsal

`disposable.php` is a separate test-only entry point. It never loads `.env`,
`install.php`, or `Authority.php`; it has no host or port argument. Its only DSN
is fixed to `127.0.0.1` and uses the private fixture's reviewed port (3307–3399,
never 3306). The production approval key pin stays null. It cannot
create a server or database, import an export, grant privileges, or repair DDL.

After **separate approval for fixture creation and database execution**, prepare
one private runtime at `sys_get_temp_dir()/agribantay-phase104-mariadb-<nonce>`
with its own `data/` directory and MariaDB 11.8.9 bound only to a reviewed,
available loopback port from 3307–3399. Prepare a sanitized copy of the older Hostinger baseline offline; remove
credentials and personal records, preserve the real migrations ledger including
both rows of the historical duplicate, and ensure neither prerequisite table
nor any poultry-house object or completion row is present. Import that copy
only into a newly generated `agribantay_house_phase8_<12 lowercase hex>` schema
on the isolated server. Never point an import at the operational MySQL server.

Create a unique `p3m_<12 lowercase hex>` account with `USAGE ON *.*` and
`ALL PRIVILEGES` only on that fixture schema. Create the InnoDB
`phase8_fixture_ownership` table with `token_sha256 CHAR(64)` and
`created_at_epoch BIGINT`; insert exactly one row holding the SHA-256 of a fresh
64-hex token and the current epoch second. The token itself goes only in a
private fixture manifest, never in SQL output, logs, Git, or `public_html`.
The old fixture builder cannot be used unchanged for the complete seven-unit
test because it already has a prerequisite table and synthetic migration names.

Create `environments/<schema>/checkpoints/` under the private runtime and put
`fixture.json` in `environments/<schema>/`. Its exact ordered keys are
`database`, `token`, `username`, `password`, `datadir`, `checkpoint_dir`, `port`, and
`created_at`; the port must exactly match the isolated MariaDB listener and the last value must equal the ownership row's epoch. Restrict
filesystem access to the test operator. The runner rejects a manifest older
than 24 hours, a symlinked or misplaced data/checkpoint directory, an account
outside the `p3m_` namespace, or any extra host/port key.

Run one unit per process only after the fixture is reviewed:

```text
php backend/scripts/hostinger-mariadb/disposable.php <private-fixture.json> 1
```

Inspect the starting and verified checkpoint and database evidence before
running units 2 through 7 with the same command and next unit number. Before
every unit the runner checks actual `DATABASE()`, `VERSION()`, `CURRENT_USER()`,
`@@server_id`, `@@port`, `@@bind_address`, and canonical `@@datadir`, plus
enforcement, ownership, scoped grants, history, prior checkpoint, source
hashes, and planned-object absence/presence. Units 1–2 receive these checks
before their unguarded prerequisite migrations. Units 3–6 additionally run
the unchanged fixture guard; its environment values are set only after the
independent identity and ownership checks and cleared afterward. The same
`UnitExecution` implementation performs each exact migration/procedure,
journal, record-preservation, object, and checkpoint verification for both
runners. The snapshot stops above 100,000 total rows, 256 MiB serialized data,
or a 2 MiB row rather than buffering an unbounded table.

For failure testing, use a fresh owned fixture per fault. After any failure,
missing verified checkpoint, connection loss, or possible partial DDL, stop;
do not rerun that unit, call `down()`, drop objects, or advance. Preserve the
fixture and checkpoint for manual comparison of actual schema and ledger, then
prepare a separately reviewed forward-repair test. Dispose of the fixture
only through the fixture owner's reviewed cleanup process. None of these
database steps is authorized by the source-only Phase 3 work.

No frontend build, application route/controller change, `.env` change, or
ordinary `php artisan migrate` is part of this installer. Any broader release
deployment needs its own reviewed preparation and approval.
