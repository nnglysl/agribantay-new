# Hostinger MariaDB Unit 7 forward repair

This is a local, inactive, production-specific repair package for exactly one
known state: the six reviewed MariaDB migration rows and all four reviewed
triggers are present, while `agribantay_house_safeguards_v1` is absent.

It is not a migration runner, a legacy-inventory initializer, a seeder, or a
replacement for `scripts/hostinger-mariadb`. It never loads an application
`.env` as repair credentials and cannot run while `release-manifest.php` has
its deliberately null approval-key pin.

## Exact intended change

After target-bound signed approval and a new truthful pre-repair checkpoint,
the only DDL is the existing reviewed result of:

```php
PoultryHouseFoundationReadiness::auditProcedureSql('mariadb')
```

No migration is discovered or executed. The migration journal must hash
identically before and after. The tool snapshots every table before and after
and refuses a changed operational record. It also requires that the procedure
is absent, verifies all six exact migration entries, validates the existing
foundation/trigger bodies and common trigger definer, and checks application
readiness using the exact repair connection after creation.

## Authority and checkpoint

The request JSON, credentials, TLS CA, signed approval, detached signature,
public key, backup evidence, maintenance evidence, and checkpoint directory
must all remain outside the repository and web root. The checkpoint is named
`pre_unit7_repair_verified`; it is not represented as, and cannot substitute
for, a missing Unit 6 installer checkpoint.

Approval is bound to the server identity, target, creator/common trigger
definer, source manifest, expected migration journal digest, expected schema
digest, expected record snapshot digest, backup/maintenance evidence hashes,
nonce, and one-hour validity window. A future reviewed release must replace
the null key pin. The source digests are fixed for this local package; any
reviewed code change requires a freshly reviewed manifest. No environment variable or
command-line option can bypass those stops.

## Stop and recovery rule

MariaDB DDL may commit before a client reports failure. On every failure or
uncertain connection result, retain the checkpoint, hold writes, and inspect
the actual procedure/readiness/journal/record snapshot before a separately
approved forward decision. Do not rerun automatically, alter triggers, edit
migration history, or issue a manual drop/repair.
