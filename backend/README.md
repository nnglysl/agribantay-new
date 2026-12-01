# AgriBantay backend: security and isolated fixtures

## Scope of this remediation

These changes affect demo seeders, an offline audit script, tests, and firmware console logging. They do not reset existing passwords, rotate keys, migrate a schema, or update existing records. Production provisioning is a separate procedure; demo seeders are not an account installer.

## Guarded demo data

All writing demo seeders must run through DatabaseSeeder. The shared guard requires all of the following:

- APP_ENV is local or testing and DEMO_SEEDING_ENABLED is explicitly true (false by default).
- The selected connection is SQLite :memory:, or an existing file named agribantay-demo-<unique-suffix>.sqlite directly in the system temporary directory. MySQL/MariaDB and ordinary SQLite paths are refused before connecting.
- Every application table is empty. Only the migrations schema ledger may contain rows. A second run is refused, including when the existing data is synthetic.

The complete fixture run is transactional and a failure rolls back its new rows. Child seeders refuse direct invocation, including --class entry points. There is no force override. Do not point these tools at the operational local database, copy an operational dump into a demo target, or weaken the guard to make a populated database pass. Provision any disposable schema separately under its own approved workflow; no migrations are part of this remediation.

UserSeeder creates seven synthetic users and FarmSeeder creates four synthetic farms. AdditionalFarmSeeder optionally adds ten owners/farms. Fixture emails use example.invalid, mobile numbers and farm coordinates are null, and names/addresses explicitly identify synthetic data. Map-pin and SMS demos need separately authored, non-identifying test fixtures and mocked delivery. No real numbers or physical device keys should be added.

Each seeded account receives a unique cryptographically random password, hashed with the existing application hasher. Passwords are never printed or logged. New fixture accounts require the existing password-change flow. Automated tests create their own credentials; UserFactory remains a test-only fixture and is not called by these seeders.

For an interactive local demo, DEMO_SEEDING_PROMPT_PASSWORDS=true enables a hidden prompt for each new account. Supply a unique password-manager-generated temporary password of at least 12 characters. Hidden-input fallback is disabled; terminals unable to hide input must fail. Passwords are not supplied in command arguments, source, or environment variables. Noninteractive runs should leave prompting disabled; their generated credentials are intentionally unavailable for interactive login.

On an already provisioned, empty disposable SQLite schema, configure the disposable connection and opt-in in that process, then use php artisan db:seed. Do not reuse cached operational configuration. Do not run this command on the existing local or production database. Optional DEMO_SEEDING_INCLUDE_ADDITIONAL=true and DEMO_SEEDING_INCLUDE_HISTORY=true include the extra farms and trend/alert scenarios during the same initial run. Alert backfill never deletes previous alerts. Relationships are resolved using fixture identities rather than numeric IDs.

## Read-only legacy-default password audit

scripts/security/check-default-seeder-passwords.php is standalone CLI code outside public/. It does not bootstrap Laravel or read .env. It requires an explicit MySQL/MariaDB connection and candidate; the previously committed password is not embedded. It compares using password_verify against the current hashes in bounded batches. Salted hashes must not be compared directly.

Operational use requires separate authorization and a temporary account granted SELECT only on the required users columns (id, role, status, password), without write, DDL, EXECUTE, or administrative privileges. Use a local socket/loopback connection on the host or an authenticated SSH tunnel. The tool requests a read-only transaction and always rolls it back. Database server access logs may record connections and SELECT statements; the candidate is never part of a query. No credentials should be sent over an unprotected remote database connection.

The script accepts only --stdin. Provide one UTF-8 JSON object with string fields dsn, username, password (audit database credential), and candidate (legacy password to check). Use protected process-to-process stdin from a trusted terminal/secret manager. Do not store the JSON in the repository, pass it in arguments, paste literal secrets into shell history, or run under terminal tracing/session recording. The following PowerShell example prompts securely; replace only the non-secret connection placeholders after authorization:

~~~powershell
$settings = @{ dsn = 'mysql:host=127.0.0.1;dbname=<approved-database>;charset=utf8mb4'; username = '<SELECT-only-audit-user>'; password = ''; candidate = '' }
$auditPreviousEncoding = $OutputEncoding
try {
    $OutputEncoding = [System.Text.UTF8Encoding]::new($false)
    $settings.password = ([pscredential]::new('audit', (Read-Host 'Audit database password' -AsSecureString))).GetNetworkCredential().Password
    $settings.candidate = ([pscredential]::new('candidate', (Read-Host 'Legacy password candidate' -AsSecureString))).GetNetworkCredential().Password
    $settings | ConvertTo-Json -Compress | php scripts/security/check-default-seeder-passwords.php --stdin
    # Inspect $LASTEXITCODE privately.
} finally {
    $settings.Clear()
    $OutputEncoding = $auditPreviousEncoding
}
~~~

Input necessarily exists briefly in process memory; clearing variables cannot guarantee memory erasure. Use a trusted workstation and close the session afterward. Output contains only total checked/matching/unverifiable counts and allowlisted role/status counts; it excludes IDs, names, contacts, hashes, and the candidate. Treat even aggregate results as restricted operational information. Exit codes: 0 = complete/no matches; 2 = matches or unverifiable hashes need review; 1 = invalid input/connection/query failure, no complete result. A zero result does not prove password strength or exclude other historic defaults. Run against a stable snapshot or during a controlled window; concurrent password changes can affect results. Read-only access still consumes CPU and database resources.

Do not automatically reset matching accounts. Review the results privately, then obtain separate approval for an account-owner-aware recovery plan. This implementation was tested with synthetic SQLite memory data only; no operational audit or MySQL/MariaDB integration was performed.

## Validation without migrations

Run PHPUnit directly, not composer setup/test scripts that may migrate or clear application configuration. The new tests explicitly select their own SQLite :memory: connection and create literal schema fixtures. No operational database, migration runner, SMS provider, email delivery, or physical device is used.

~~~text
php vendor/phpunit/phpunit/phpunit --no-progress --do-not-cache-result tests/Feature/DemoSeederSafetyTest.php tests/Unit/DefaultSeederPasswordAuditTest.php
node --test ../firmware/tests/credential-logging.test.mjs
~~~

The focused regression selection also covers role/veterinarian/inspection notifications, farmer reading history and retired-service visibility using literal in-memory schemas and mocked providers. Frontend monitoring/dashboard/authorization tests use mocks. Firmware checks preserve the pre-change non-logging code and reject sensitive console sinks; they do not replace compilation or hardware validation. See [firmware security and HTTPS assessment](../firmware/SECURITY-AND-HTTPS.md).

Final validation: 46 focused backend tests (868 assertions), 77 frontend tests, and two firmware source checks passed. The four previously failing expectations were updated to match verified current behavior: farm-level history labels, completed veterinary service history, and role-specific notification visibility. No application logic was changed to satisfy these expectations.
