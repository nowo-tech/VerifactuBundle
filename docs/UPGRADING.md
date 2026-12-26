# Upgrade Guide

## Table of contents

- [Unreleased](#unreleased)
- [To 1.12.2](#to-1122)
- [To 1.12.1](#to-1121)
- [To 1.12.0](#to-1120)
- [To 1.11.1](#to-1111)
- [To 1.11.0](#to-1110)
- [To 1.10.2](#to-1102)
- [To 1.10.1](#to-1101)
- [To 1.10.0](#to-1100)
- [To 1.9.0](#to-190)
- [To 1.8.0](#to-180)
- [To 1.7.0](#to-170)
- [To 1.6.0](#to-160)
- [To 1.5.0](#to-150)
- [To 1.4.1](#to-141)
- [To 1.4.0](#to-140)
- [To 1.3.0](#to-130)
- [To 1.2.0](#to-120)
- [To 1.1.0](#to-110)
- [To 1.0.12](#to-1012)
- [To 1.0.11](#to-1011)
- [To 1.0.10](#to-1010)
- [From 1.0.8 to 1.0.9](#from-108-to-109)
- [Upgrading to 1.0.6](#upgrading-to-106)
- [Upgrading to 1.0.5](#upgrading-to-105)
- [Upgrading to 1.0.3](#upgrading-to-103)
- [Upgrading to 1.0.2](#upgrading-to-102)
- [Upgrading to 1.0.1](#upgrading-to-101)
  - [Integrators](#integrators)
  - [Bundle contributors](#bundle-contributors)
- [Upgrading to 1.0.0](#upgrading-to-100)
  - [First stable release](#first-stable-release)
  - [Requirements](#requirements)
  - [Installation](#installation)
  - [Minimal configuration](#minimal-configuration)
  - [Breaking changes](#breaking-changes)
  - [Migration steps](#migration-steps)
- [General upgrade notes](#general-upgrade-notes)
- [Getting help](#getting-help)
- [From 1.0.7 to 1.0.8](#from-107-to-108)

## Unreleased

## To 1.12.2

From **1.12.1**:

```bash
composer update nowo-tech/verifactu-bundle
```

```bash
composer update nowo-tech/verifactu-bundle robrichards/xmlseclibs --with-dependencies
```

No configuration or schema change. `robrichards/xmlseclibs` may now be 5.x (`^4.0.2 || ^5.0.3`), because 4.x is
affected by [GHSA-c6f7-963g-57x7](https://github.com/advisories/GHSA-c6f7-963g-57x7) and has no fixed release:

- **PHP 8.3 or later:** Composer installs xmlseclibs 5.0.3 or later and `composer audit` is clean. If another package
  still requires xmlseclibs `^4.0` (for example `onelogin/php-saml` 4.x), Composer keeps 4.x and reports the advisory
  until that package allows 5.x.
- **PHP 8.2:** xmlseclibs 5 requires PHP 8.3, so 4.x stays installed and the advisory stays reported. Recent Composer
  versions (2.9+) also refuse to resolve the affected versions. Move to PHP 8.3, or accept the advisory in your
  application's `composer.json` until you do. The bundle uses xmlseclibs only to sign with your configured
  certificate; it does not verify signatures or read RSA keys from incoming XML. Check first that no other package
  of your application verifies untrusted XML signatures with xmlseclibs (for example a SAML library):

  ```json
  {
      "config": {
          "audit": {
              "ignore": {
                  "GHSA-c6f7-963g-57x7": "PHP 8.2: robrichards/xmlseclibs 5.0.3 (first fixed) requires PHP 8.3; nowo-tech/verifactu-bundle only signs with our own key. Remove after moving to PHP 8.3."
              }
          }
      }
  }
  ```

- **Certificate size limit in 5.0.3:** xmlseclibs 5.0.3 rejects keys and certificates whose ASN.1 integers are
  oversized (RSA parameters over 16384 bits, or more than 16384 bytes of integers and object identifiers in one key or
  certificate). Real AEAT / FNMT certificates (2048- or 4096-bit RSA, under a few KB) are far below the limit and are
  not affected.

Signed records do not change: the signature value, digest, canonicalization and algorithms are identical with 4.x and
5.x. Only `X509IssuerName` in `KeyInfo` can differ, for certificate issuers with multi-valued RDNs or DC/UID
attributes, where 5.x writes the full name that 4.x shortened; that element is not part of the signed content.

## To 1.12.1

From **1.12.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

No configuration or schema change. Behaviour changes to know about:

- With `validation.strict: true`, an S1 line (or a line without CalificacionOperacion, not exempt) whose
  TipoImpositivo is empty is now refused (`validation.tax_breakdown.amount.unverifiable`); 1.12.0 skipped it. Without
  `strict`, and for R*/I, R2 and R3 records (§15.7), it is only logged as a warning (the XSD check still refuses it).
- Amounts and rates with surrounding white space or NUL are no longer trimmed by the amount check: with `strict`
  they are refused as unverifiable (without `strict` the XSD check still refuses them).
- The amount-check warnings start with the literal text `Verifactu: Cuota check:`; search your logs for it. The 1.12.0
  wording (`Verifactu: {field} of invoice ...`, which only contained "Cuota" after placeholder interpolation) is gone.
- A padded or lower-case TipoFactura / TipoRectificativa is now written and hashed normalised (trimmed, upper-case),
  as the validator reads it. Such codes (refused by the XSD check in 1.12.0) are now accepted and sent normalised, and
  the record store keeps the normalised TipoFactura. `verify-chain` still accepts records chained by 1.12.0 with the
  trimmed-only form.

## To 1.12.0

From **1.11.x**:

```bash
composer update nowo-tech/verifactu-bundle
```

- **Hosts with `validation.strict: true` may now get refusals.** Each S1 tax line (no OperacionExenta) must carry
  CuotaRepercutida = round_half_up(base × TipoImpositivo / 100, 2) and, with recargo de equivalencia,
  CuotaRecargoEquivalencia = round_half_up(base × TipoRecargoEquivalencia / 100, 2), within the tolerance. The AEAT
  rejects CuotaRepercutida off by more than ±10.00 € with error 1142 ("Validaciones" v1.2.2, 08/04/2026, §15.7); the
  bundle refuses smaller differences by default, before the record is chained. S2, N1, N2 and exempt lines are not
  checked.
- **The sign must match** the base (AEAT error 1143), for CuotaRepercutida and CuotaRecargoEquivalencia; zero has no
  sign.
- **§15.7 exception.** The amount "deberá validarse (excepto si TipoRectificativa = "I" o TipoFactura "R2","R3")":
  rectifications by differences (I) and R2 / R3 invoices are only warned about, even with `strict`. R1, R4 and R5 by
  substitution (S) are refused like other invoices.
- **Numbers.** Bases, rates and amounts are read as the XSD does (`+99.00` and `99.` are valid, `.5` is not). With
  `strict`, a non-empty S1 base, rate or amount that is not such a number is refused, since it cannot be checked.
- **Tolerance.** By default 0.01 € per invoice line (`BillingRecord::$lines`) with the breakdown's rate, at least
  0.01 €, so invoices that round per line still pass (lines are counted once per record by rate; every breakdown line
  with that rate gets the full count). It is capped by `amount_tolerance_cap` (default `10.00`, the AEAT margin;
  higher values are refused at container build). If you round differently (for example per unit), set a fixed
  tolerance:

  ```yaml
  nowo_verifactu:
      validation:
          strict: true
          amount_tolerance: '0.05'      # per DetalleDesglose line; null = 0.01 per invoice line of the rate
          amount_tolerance_cap: '10.00' # never above this (the AEAT margin, §15.7)
  ```

- **Without `strict`** nothing changes for acceptance: a difference is only logged as a warning (service `logger`).
  Check your logs for warnings starting with "Verifactu: Cuota check:" before turning `strict` on (1.12.1 made that
  prefix literal; 1.12.0 only had it after placeholder interpolation).
- New translation keys `validation.tax_breakdown.tax_amount.mismatch`,
  `validation.tax_breakdown.surcharge_amount.mismatch`, `validation.tax_breakdown.amount.sign_mismatch` and
  `validation.tax_breakdown.amount.unverifiable` (7 locales); override them in your translations if needed.
- `AeatBusinessRulesValidator` has new optional constructor arguments (`amountTolerance`, `amountToleranceCap`,
  `logger`, `calculator`) after the existing ones; code that builds it by hand keeps working.
- Raw responses: a closing tag with white space before `>` no longer redacts the rest of the body, and CDATA or
  comments or processing instructions inside `DescripcionErrorRegistro` / `faultstring` now redact to the end
  (ZFS-v4-I1, ZFS-v4-I2, ZFU-I1, ZFU-I2).

## To 1.11.1

From **1.11.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

## To 1.11.0

From **1.10.x**:

```bash
composer update nowo-tech/verifactu-bundle
```

No configuration, schema or code change is needed: every addition is opt-in and the default configuration produces
the same records, XML, hashes and SOAP envelopes as 1.10.

- **Several issuers (optional).** Implement `Provider\IssuerRegistryInterface` (one `Model\IssuerProfile` per NIF:
  name, `AeatEnvironment`, optional NumeroInstalacion and certificate holder) and set
  `nowo_verifactu.providers.issuer_registry` to its service id. Then records of unregistered NIFs are refused, each
  issuer is chained, stored and sent in its own environment, and a certificate that does not identify its issuer is
  refused. With a registry the record's NIF is trimmed and upper-cased, every profile must have a name, and the
  record's name must be the profile's (or empty);
  without one, NIFs and names are written exactly as before. Return certificates per NIF from your `providers.certificate` (env paths or your encrypted storage; never
  plain database columns, never logged). A registry counts as "may be production": the container then requires a
  persistent chain (`hash_chain.storage: doctrine` or `hash_chain.repository`) when it can submit. An issuer that moves
  from the sandbox to production starts a new chain: reset its head first (`nowo:verifactu:reset-chain` or
  `ChainAdministrationInterface::resetChain()`).
- **Recargo de equivalencia (optional).** Pass `surchargeRate` and `surchargeAmount` to `TaxBreakdown` (named
  arguments; they are the last two). CuotaTotal stays yours: include the RE amounts in it as your invoice does.
- **Retries.** `ChainTransactionLostException` now implements `Exception\RetryableUnitExceptionInterface`. A retry
  policy that catches the marker, rolls back when a transaction is still active and replays the whole unit is safe
  only for a unit whose `process()` calls do not use `submitToAeat: true`: the guarantee is per call (the failing call
  sent nothing), and an earlier call of the unit with `submitToAeat: true` would be sent again. Code that already caught `ChainTransactionLostException` keeps working.
- **Chain administration (optional).** `ChainAdministrationInterface` denies everything until you alias your checker
  with `nowo_verifactu.chain_administration.access_checker`. The console commands are unchanged.
- **Redaction.** AEAT error texts (`submission.errors`, `AeatBatchResponse::$failure`, line descriptions, stored
  `submission_error`, and in `raw_response` the DescripcionErrorRegistro and faultstring texts) and XSD errors no longer
  contain the recipients' names, NIFs or foreign ids: `[redacted]` stands in their place (free texts are also
  entity-decoded). If you parsed those values out of the AEAT text, read them from the record.

## To 1.10.2

From **1.10.1**:

```bash
composer update nowo-tech/verifactu-bundle
```

The bundle's Doctrine mapping no longer declares the `NowoVerifactu` short alias (DoctrineBundle 3.4 deprecates the
`alias` mapping option). Hosts that used `NowoVerifactu:Entity` in DQL or `getRepository('NowoVerifactu:...')` must use the
fully qualified class names (`Nowo\VerifactuBundle\Entity\...::class`). Nothing else changes.

## To 1.10.1

From **1.10.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

## To 1.10.0

From **1.9.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

From **1.9.0** — minor, no configuration change required:

```bash
composer update nowo-tech/verifactu-bundle
```

- **New index on the record store** (`record_store.storage: doctrine` only): `idx_verifactu_billing_record_invoice`
  on `verifactu_billing_record (issuer_nif, invoice_series_number)`, used by the new invoice lookups. Generate a
  migration (`php bin/console doctrine:migrations:diff`) or run it yourself (prefix the names with your
  `doctrine.table_prefix`):

  ```sql
  CREATE INDEX idx_verifactu_billing_record_invoice ON verifactu_billing_record (issuer_nif, invoice_series_number);
  ```

  Without it everything works, the lookups just scan the issuer's rows.
- **Read the record log through `Repository\BillingRecordQueryInterface`** (service `nowo_verifactu.billing_record_query`,
  available whenever a record store is) instead of querying `verifactu_billing_record` or `BillingRecordEntry` yourself:

  ```php
  $page  = $query->page(new BillingRecordCriteria($issuerNif), offset: 0, limit: 50); // newest first
  $total = $query->count(new BillingRecordCriteria($issuerNif));
  $hash  = $query->findByInvoice($issuerNif, 'FAC-2026-001')?->hash;
  ```

  With your own `record_store.service`, the default query walks your store's `findByIssuer()` on every call; for a
  large log implement the interface in your persistence and set `record_store.query`.
- **Mapping the bundle entities yourself** (optional): set `nowo_verifactu.doctrine.register_mapping: false` and map
  `Nowo\VerifactuBundle\Entity` from `vendor/nowo-tech/verifactu-bundle/src/Resources/config/doctrine` on the manager
  of your choice ([CONFIGURATION](CONFIGURATION.md#doctrine-mapping-standard-and-ddd-hosts)). The default (`true`)
  registers the mapping on the default manager, as before.

## To 1.9.0

From **1.8.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

From **1.8.0** — minor, no configuration change:

```bash
composer update nowo-tech/verifactu-bundle
```

- **Behaviour change (BC note):** `process()` and `processBatch()` now **rethrow** a database error (any
  `Doctrine\DBAL\Exception` in the chain of previous exceptions) thrown by an `AFTER_BILLING_RECORD_GENERATED` or
  `BEFORE_AEAT_SUBMISSION` listener **while a transaction is open on the chain's connection** (your transaction around
  `process()`). Before, it was returned in `event_errors` and the record was submitted and returned as chained although
  the database had aborted (PostgreSQL) or ended (MySQL / MariaDB deadlock) your transaction. Nothing has been sent to the
  AEAT when it is rethrown: roll back and replay your whole unit of work, as for a lock conflict. A host on
  nowo-tech/transaction-doctrine answers a deadlock or lock-wait timeout with 409 + `CONFLICT_001`. Every other listener
  error, every failure outside a transaction and every failure after the AEAT submission stays in `event_errors` /
  `store_errors` as before.
- **Behaviour change (BC note), `process(..., submitToAeat: true)` inside your transaction** (now logged as a
  warning): the chain head is read again before the AEAT request (`ChainTransactionLostException` and nothing is sent
  when it is gone) and after it. A database failure after the request (the record store, or an `AFTER_AEAT_SUBMISSION`
  listener), or a head that is gone, now throws `SubmittedRecordNotCommittedException` instead of returning
  `store_errors` / `event_errors`. The AEAT holds the record: roll back (if the connection is still open), then call
  `BillingRecordProcessor::persistSubmittedRecord($e->record, $e->submission)` before chaining anything else for the
  issuer, and never call `process()` again for that invoice. **Never retry it automatically**: it has no previous
  exception on purpose (the database error is `$e->databaseError`, the head loss `$e->headLoss`), so transaction-doctrine
  answers it as a 500, not a 409; in a Messenger handler wrap it in `UnrecoverableMessageHandlingException`. Better: use
  the record store with the batch submitter.
- **Catch-and-commit fails loudly:** when the bundle throws inside your still-open transaction it marks it rollback-only,
  so a `commit()` after catching the exception throws `CommitFailedRollbackOnly` (DBAL 3: `ConnectionException`). Roll
  back instead, always, in your own error handling: a transaction left open survives into the next request of a
  kept-alive worker on every platform (the next request's autocommit-style writes join it and are lost), and neither
  transaction-doctrine's `WorkerConnectionHygiene` (it does not recognise these exceptions) nor `services_resetter`
  (it never rolls connections back) cleans it up for you.
- `persistSubmittedRecord()` must run after the rollback, outside any transaction (`LogicException` otherwise).
- `auto_commit: false` connections are supported: when the bundle closes a lost connection it clears the rollback-only
  mark on the implicit transaction DBAL reopens.
- `persistSubmittedRecord()` accepts only the unchanged record of that exception (not an import API): a record whose
  hash is not its fingerprint, whose XML lacks it, or whose environment or issuer does not match is refused with
  `InvalidArgumentException` and nothing is written.
- **Exception change (BC note), MySQL / MariaDB:** every retryable error inside the chain lock while it runs in your
  transaction (also a lock-wait timeout) now closes the connection and throws `ChainTransactionLostException`; before,
  only a deadlock whose savepoint rollback failed did. When the bundle finds the head gone before an AEAT request
  (`ChainTransactionLostException` without a previous exception) nothing was sent and restarting the unit is safe, but
  transaction-doctrine does not see a transient failure in it and answers 500: map it to 409 yourself if you want a
  retry. `BillingRecordBatchSubmitter::submitPending()` now throws the database error (a `RetryableException`) of a
  lost transaction inside its own locks instead of `ChainTransactionLostException`.
- **`process()` inside `Connection::transactional()` / `wrapInTransaction()`:** on MySQL / MariaDB, when the bundle
  closes the connection (the transaction is already gone), Doctrine's `rollBack()` throws `NoActiveTransaction` with
  the bundle's exception as its previous one. Catch `Throwable` and use `SubmittedRecordNotCommittedException::find()`
  (or look along `getPrevious()` for `ChainTransactionLostException`). On PostgreSQL the bundle never closes the
  connection for a lost head: the aborted transaction stays open and your rollback works
  (`ChainTransactionLostException::$connectionClosed` tells which).
- **Exception change (BC note), DBAL 3 without `use_savepoints`, MySQL / MariaDB:** a deadlock inside the chain lock
  while it runs in your transaction now throws `ChainTransactionLostException` (the `DeadlockException` is its previous
  exception) and closes the connection, as it already did on DBAL 4 or with savepoints. Before, the plain
  `DeadlockException` came out with DBAL still believing your transaction was open. If you catch `RetryableException`
  around a unit that calls `process()`, also catch `ChainTransactionLostException` (both mean: restart the whole unit).
  transaction-doctrine classifies both as `CONFLICT_001`.
- A custom `hash_chain.repository` can implement the new `Repository\TransactionStateAwareInterface`
  (`isInsideTransaction()`, `verifyHeadInTransaction()`, `setRollbackOnly()`) to get the same behaviour; without it,
  listener errors stay contained as in 1.8.
- No new runtime dependency: nowo-tech/transaction-doctrine (`^1.7`, the first version with
  `TransientFailureClassifier::findConflict()`) is only a dev dependency (it pins the host conflict contract
  in the tests). The bundle wraps no connection and installs no commit tracking.
- If you ran 1.1.0 – 1.8.0 on DBAL 3 without savepoints, or 1.4.1 – 1.8.0 with `process()` inside your transaction on
  PostgreSQL (1.5.0 – 1.8.0 for record-store failures): run `nowo:verifactu:verify-chain` for each issuer and look for two records with the same previous hash
  or a head missing from the record log.
- Read [CONCURRENCY.md](CONCURRENCY.md) for the write paths, the conflict codes, the residual risks (in particular
  `process(..., submitToAeat: true)` inside your transaction) and worker mode with the kernel reset off.

## To 1.8.0

From **1.7.0** — minor, strictly additive, no configuration change:

```bash
composer update nowo-tech/verifactu-bundle
```

- New `Service\BillingRecordProcessorInterface`, aliased to `BillingRecordProcessor`. Type-hint the interface; a host can re-alias it to its own implementation. `process()` and `processBatch()` still return arrays. `processToResult()` and `processBatchToResult()` return the new `BillingRecordResult` / `BillingRecordBatchResult` value objects with the same content.
- A host that **implements** `BillingRecordProcessorInterface` (or decorates the processor) must provide the four methods; the bundle's own class does.
- The Spanish tax id patterns now end with `/D` (REQ-SEC-006 item 5). No effect on valid ids.

## To 1.7.0

From **1.6.0** — minor:

```bash
composer update nowo-tech/verifactu-bundle
```

- **Nothing changes until you use the batch submitter.** `process(..., submitToAeat: true)` still sends one record and
  marks it `accepted` / `failed`.
- **Database (with `record_store.storage: doctrine`):** new nullable / defaulted columns and one index on the record
  log. Generate a migration (`php bin/console doctrine:migrations:diff`, then `migrate`) or apply (add your
  `doctrine.table_prefix`):

  ```sql
  -- MySQL / MariaDB
  ALTER TABLE verifactu_billing_record ADD submission_attempts INT DEFAULT 0 NOT NULL, ADD submission_claim VARCHAR(32) DEFAULT NULL,
      ADD submission_claimed_at DATETIME DEFAULT NULL, ADD submission_error_code INT DEFAULT NULL,
      ADD submission_error LONGTEXT DEFAULT NULL, ADD submission_failures INT DEFAULT 0 NOT NULL,
      ADD submitted_at DATETIME DEFAULT NULL;
  CREATE INDEX idx_verifactu_billing_record_submission ON verifactu_billing_record (issuer_nif, submission_status, position);

  -- PostgreSQL
  ALTER TABLE verifactu_billing_record ADD submission_attempts INT DEFAULT 0 NOT NULL, ADD submission_claim VARCHAR(32) DEFAULT NULL,
      ADD submission_claimed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, ADD submission_error_code INT DEFAULT NULL,
      ADD submission_error TEXT DEFAULT NULL, ADD submission_failures INT DEFAULT 0 NOT NULL,
      ADD submitted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
  CREATE INDEX idx_verifactu_billing_record_submission ON verifactu_billing_record (issuer_nif, submission_status, position);

  -- SQLite
  ALTER TABLE verifactu_billing_record ADD COLUMN submission_attempts INTEGER DEFAULT 0 NOT NULL;
  ALTER TABLE verifactu_billing_record ADD COLUMN submission_claim VARCHAR(32) DEFAULT NULL;
  ALTER TABLE verifactu_billing_record ADD COLUMN submission_claimed_at DATETIME DEFAULT NULL;
  ALTER TABLE verifactu_billing_record ADD COLUMN submission_error_code INTEGER DEFAULT NULL;
  ALTER TABLE verifactu_billing_record ADD COLUMN submission_error CLOB DEFAULT NULL;
  ALTER TABLE verifactu_billing_record ADD COLUMN submission_failures INTEGER DEFAULT 0 NOT NULL;
  ALTER TABLE verifactu_billing_record ADD COLUMN submitted_at DATETIME DEFAULT NULL;
  CREATE INDEX idx_verifactu_billing_record_submission ON verifactu_billing_record (issuer_nif, submission_status, position);
  ```

  Existing rows keep their status: `pending` rows are sent by the batch submitter; `accepted` and `failed` rows (from
  `process(..., submitToAeat: true)`) are not sent again.
- **Rows written before 1.6 are never sent.** They have no `environment` (NULL), so nothing tells whether they were
  chained for the sandbox or for production. The batch submitter never claims them: a host that tested in the sandbox
  with the record store on 1.5 and runs production now would otherwise send its test records to production. Check what
  they are first:

  ```sql
  SELECT issuer_nif, COUNT(*) FROM verifactu_billing_record
   WHERE environment IS NULL AND submission_status = 'pending' GROUP BY issuer_nif;
  ```

  Then, only if you are sure, stamp them explicitly (`'production'` or `'sandbox'`) and they are sent with the next
  batch; or leave them alone (or set them to `failed`) if they must never be sent:

  ```sql
  UPDATE verifactu_billing_record SET environment = 'production'
   WHERE environment IS NULL AND submission_status = 'pending' AND issuer_nif = 'YOUR_NIF';
  ```
- **Adopting batch submission:** chain with `process()` / `processBatch()` without `submitToAeat`, then, after your
  commit, dispatch `SubmitPendingBillingRecords($nif)` (route it to an async transport) or run
  `nowo:verifactu:submit-pending` from a scheduler. Do not mix both paths for the same records. Listen to
  `AFTER_RECORD_SUBMISSION` for the per-record outcome; correct `rejected` records with a new record
  (`correction: 'S', previousRejection: 'X'`).
- **Custom code:** a host `record_store.service` must implement `SubmissionQueueInterface` to use the submitter; a
  custom `aeat.submission_client` must implement `BatchAeatSubmissionClientInterface` (or set `submission.client`).
  `submission.claim_timeout` must be longer than `aeat.timeout`. A custom `BatchAeatSubmissionClientInterface` must call
  its `$beforeTransmit` callable right before the request leaves (attempts are counted there).
- **Flow control state:** it lives in `submission.flow_control_cache_pool` (default `cache.app`, a per-node filesystem
  pool). With several nodes, point it to a shared pool (Redis, Memcached, Doctrine DBAL); see CONFIGURATION.
- **Flow control scope:** keep `issuer` only when every issuer is its own SIF installation (own `NumeroInstalacion`,
  AEAT FAQ v1.3 §4); several issuers under one installation number need `global`.
- **Duplicates and refused records:** an AEAT duplicate for a record sent before is stored as `unconfirmed` unless you
  configure `submission.duplicate_confirmation` (resolve it with `--resolve` after checking at the AEAT); a record the
  AEAT keeps refusing on its own (SOAP Client fault with a record code, or confirmed after a probe was answered)
  becomes `failed` and dispatches `RECORD_SUBMISSION_FAILED`; an issuer the AEAT refuses as a whole (an issuer code
  such as 4104, or every probe refused) is paused instead and dispatches `ISSUER_SUBMISSION_PAUSED`; two requests in a
  row without any answer dispatch `ISSUER_SUBMISSION_STALLED`. Listen to the three and alert someone. `--list` shows the records
  that need a person, `--fail` marks one failed, `--retry-failed` requeues. The default AEAT code lists are in
  `Submission\AeatFaultClassifier`; extend them with `submission.issuer_fault_codes` / `record_fault_codes` if the
  AEAT adds codes.
- **Tests of your own:** set `VERIFACTU_FORBID_NETWORK=1` in your PHPUnit configuration and CI so the bundle's cURL
  transport can never reach the AEAT from a test.

## To 1.6.0

From **1.5.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

From **1.5.0** — minor. With Doctrine storage, add two columns (below). With `providers.issuer`, check the issuer
enforcement.

```bash
composer update nowo-tech/verifactu-bundle
```

- **Database: two nullable `environment` columns.** With `hash_chain.storage: doctrine` and/or
  `record_store.storage: doctrine`, the chain head (`verifactu_hash_chain`) and the record log
  (`verifactu_billing_record`) get `environment` (string, length 10, nullable: `sandbox` or `production`). Existing
  rows keep null, which means the configured `nowo_verifactu.aeat.environment`: chains started before 1.6 continue as
  they are. Generate the migration with `php bin/console doctrine:migrations:diff` and run
  `php bin/console doctrine:migrations:migrate`, or apply the SQL below (add your `doctrine.table_prefix` to the table
  names; skip a table you do not use):

  ```sql
  -- MySQL / MariaDB
  ALTER TABLE verifactu_hash_chain ADD environment VARCHAR(10) DEFAULT NULL;
  ALTER TABLE verifactu_billing_record ADD environment VARCHAR(10) DEFAULT NULL;

  -- PostgreSQL
  ALTER TABLE verifactu_hash_chain ADD environment VARCHAR(10) DEFAULT NULL;
  ALTER TABLE verifactu_billing_record ADD environment VARCHAR(10) DEFAULT NULL;

  -- SQLite
  ALTER TABLE verifactu_hash_chain ADD COLUMN environment VARCHAR(10) DEFAULT NULL;
  ALTER TABLE verifactu_billing_record ADD COLUMN environment VARCHAR(10) DEFAULT NULL;
  ```

- **One AEAT environment per chain.** A record is never chained onto a head of the other environment
  (`ChainEnvironmentMismatchException`). Before your first production record after testing in the sandbox with the
  same issuer, run `php bin/console nowo:verifactu:reset-chain --issuer=<NIF>` (add `--force` in non-interactive
  runs); the next record starts a new chain. `verify-chain` checks the environment of the current head unless you pass
  `--environment`; after the reset, `--environment sandbox` reports the later production records, as that chain is
  closed.
- **Issuer enforcement (security).** With `providers.issuer` set, a record whose `issuerNif` differs from the provider's
  NIF is now refused (`validation.issuer_nif.provider_mismatch`) and never chained, signed nor submitted. Why: the
  certificate is selected by the record's NIF, so a caller-supplied NIF could otherwise make the bundle sign and submit
  with another issuer's certificate. Recommended for multi-tenant hosts: make your `IssuerProviderInterface` return
  the issuer of the current tenant (records may then leave `issuerNif` empty). Opt out only if your provider returns a
  single issuer while you send records for several NIFs:

  ```yaml
  nowo_verifactu:
      providers:
          issuer: App\Verifactu\IssuerProvider
          issuer_enforced: false
  ```

  Your `CertificateProviderInterface` then stays the only check: return a certificate only for NIFs the current user
  or tenant may issue for.
- **Environment provider values.** `AeatEnvironmentProviderInterface::getEnvironment()` returns
  `Model\AeatEnvironment`; map stored values with `AeatEnvironment::fromValue()`, which throws
  `InvalidAeatEnvironmentException` for anything but `sandbox` / `production` (never a silent fallback).
- **Stricter AEAT rules** (validations v1.2.2): IDType 07 only with country ES (and ES only with 03 or 07),
  ClaveRegimen only on IVA / IPSI / IGIC lines (IPSI: 01, 08, 11, 18, 19, 20), no E2 / E3 under ClaveRegimen 01 on
  IVA or IGIC lines, including lines that get 01 from `xml.default_regime_key`.
- **Custom SOAP transports.** A transport that only implements `SoapTransportInterface` (a decorator, a retrying or
  logging transport) receives certificates given by contents as a temporary file on every submission. Implement
  `CertificateAwareSoapTransportInterface` (delegating to `CurlSoapTransport::sendWithCertificate()`) to keep the key
  in memory.

- **Same XML for the same input.** The new `BillingRecord` / `InvoiceDraft` / `TaxBreakdown` arguments are optional and
  trailing; a record built as in 1.5 produces the same RegistroAlta.
- **Complete your records.** The AEAT rejects F1, F3 and R1 – R4 invoices without recipients and R1 – R5 without
  TipoRectificativa. Pass `recipients` and `rectificationType` (and `rectifiedInvoices` / `rectificationAmount`), then
  set `nowo_verifactu.validation.strict: true` so incomplete records are refused before they are chained. Pass a
  ClaveRegimen per tax line or set `nowo_verifactu.xml.default_regime_key` (the AEAT rejects IVA lines without one from
  2027-01-01).
- **New validation messages** for the new fields only; existing records validate as before unless `strict` is on.
- **Runtime environment and certificate.** Nothing changes with the static configuration. To read them from your
  database, implement `AeatEnvironmentProviderInterface` / `CertificateProviderInterface` and set
  `providers.aeat_environment` / `providers.certificate`. If you construct `SoapAeatSubmissionClient`,
  `XadesBillingRecordSigner`, `VerifactuTwigExtension`, `AeatBusinessRulesValidator`, `BillingRecordXmlGenerator` or
  `SubmitToAeatSandboxCommand` yourself, the new arguments are optional and last.
- **After `ChainTransactionLostException`** run no further statement of that unit of work on the connection: it
  autocommits on the reconnected session. Start a new transaction and redo the whole unit.

## To 1.5.0

From **1.4.1**:

```bash
composer update nowo-tech/verifactu-bundle
```

From **1.4.1** — minor, no configuration change required:

```bash
composer update nowo-tech/verifactu-bundle
```

- **Amounts are written in a canonical form.** `<CuotaTotal>`, `<ImporteTotal>`, the QR `importe` and the record
  returned by `process()` now carry two decimals (`12.3` → `12.30`, `0` → `0.00`, `-0012.5` → `-12.50`), and the
  fingerprint hashes the same string. The values are equal; only the text changes. For a record whose amounts had
  trailing zeros (or no decimals) the new Huella differs from what 1.4.1 computed for the same input. Chaining is not
  affected (the next record only needs the stored hash), and `HashChainGenerator::verifyHash()` /
  `nowo:verifactu:verify-hash` accept both forms, so records stored by 1.1 – 1.4.1 still verify (1.0.x used a float normaliser: a few of its hashes, for `-0.00` or
  amounts above 10^10, do not). If you compared hashes
  with hard-coded values in your own tests, recompute them.
- **No flush of your EntityManager.** With `hash_chain.storage: doctrine`, `process()` used to flush the manager of the
  chain entity (usually your default one), writing your pending entities as a side effect. It now writes the chain head
  with DBAL and leaves your unit of work alone. If your code relied on that flush, call `$entityManager->flush()`
  yourself. The repository no longer resets a closed EntityManager; it does not need an open one.
- **Transactions.** The chain lock now joins your transaction when one is open on the same connection (the head, and
  the record store, commit or roll back with your data). Without your transaction it commits on its own, as before.
  With DBAL 4 the nested transaction is a savepoint. With DBAL 3 without savepoints, an exception inside the lock marks
  your transaction rollback-only (your `commit()` then throws): roll back and retry.
- **Chain lock.** The Doctrine repository now creates the issuer row before the first record and reads the head once
  under the lock. Under contention the database may report a deadlock or lock wait timeout instead of forking the
  chain. Without a transaction of yours, retry `process()` (DBAL `RetryableException`). **Inside your transaction,
  roll back and retry the whole unit of work** (transaction, your writes, `process()`), never `process()` alone. On
  MySQL / MariaDB a deadlock rolls back your whole transaction on the server: the bundle then closes the connection
  (so DBAL never keeps a nesting level for a transaction that no longer exists, which in FrankenPHP worker mode would
  let later requests write without the lock) and throws `Nowo\VerifactuBundle\Exception\ChainTransactionLostException`
  wrapping the database error; do not call `rollBack()` after it. On PostgreSQL, a `lock_timeout` (SQLSTATE 55P03)
  arrives as a plain `DriverException`, not a `RetryableException`: treat it as retryable if you set one.
- **Custom lockable repositories.** If you implement `LockableHashChainRepositoryInterface`, pass the head you read
  under the lock to `$operation($head)`. Calling `$operation()` without it still runs (the processor then calls
  `getLastState()`, a plain read), but on MySQL / MariaDB (REPEATABLE READ) inside your transaction that read can be
  stale and **fork the chain**.
- **Record store on an existing chain.** When you enable `record_store` for an issuer that already has records, the
  first stored record continues from the old head; `verify-chain` accepts it and prints the hash it continues from
  (pass `--anchor=<old head>` to require it). Records before that are not in the store.
- **Generation time.** Pass an empty `generatedAt` to let the processor stamp it inside the chain lock (recommended);
  a value you pass is kept.
- **New optional table** `verifactu_billing_record` when you enable `record_store.storage: doctrine`: generate a
  migration (`doctrine:migrations:diff`) or update the schema. Nothing changes while `record_store.storage` is `none`.
- **Providers.** Without configuration the issuer and software identity still come from `nowo_verifactu.issuer`,
  `software` and `installation`. If you construct `BillingRecordProcessor` or `SoapAeatSubmissionClient` yourself, the
  new arguments (`$recordStore`, `$issuerProvider`, `$softwareIdentityProvider`; `$issuerProvider`) are optional and
  last.
- **`psr/clock`** (PSR-20 interfaces) is a new dependency.

## To 1.4.1

From **1.4.0** — fix, no configuration change:

```bash
composer update nowo-tech/verifactu-bundle
```

- Listeners on `VerifactuEvents::BEFORE_AEAT_SUBMISSION` / `AFTER_AEAT_SUBMISSION` now run when
  `process(..., submitToAeat: true)` submits a record (they never ran before). They receive
  `BeforeAeatSubmissionEvent` / `AfterAeatSubmissionEvent`. If you registered a listener on those names expecting a
  different event class, update its type hint.
- The events cannot veto the submission and carry a copy of the record; what is sent to the AEAT is unchanged.
- An exception thrown by one of your `AFTER_BILLING_RECORD_GENERATED`, `BEFORE_AEAT_SUBMISSION` or
  `AFTER_AEAT_SUBMISSION` listeners does **not** propagate from `process()` any more (for `AFTER_BILLING_RECORD_GENERATED`
  it did since 1.0.0, after the hash chain had already advanced): the record is still submitted (when requested) and
  returned, and the failure is reported in `$result['event_errors']` (list of `['event' => …, 'exception' => Throwable]`)
  and logged. Read that key if a listener does work you rely on.
- **To veto a record, use `BEFORE_BILLING_RECORD_GENERATION`**: it runs before validation and chaining, and an exception
  thrown there still propagates from `process()` with nothing chained. Throwing from the post-chaining events no longer
  stops anything.
- `AFTER_BILLING_RECORD_GENERATED` listeners now receive a **copy** of the record. If a listener wrote to
  `$event->getRecord()->xml`, `signedXml` or `hash` (which corrupted what was sent to the AEAT), that write no longer
  has any effect. Reading the record is unchanged.
- If you construct `BillingRecordProcessor` yourself, nothing changes: the new `?LoggerInterface $logger` argument is
  optional and last.

## To 1.4.0

From **1.3.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

Behaviour changes (security hardening):

- **Production with memory storage now fails at container build.** `aeat.environment: production` together with `aeat.certificate_path` (or `aeat.submission_client`) requires `hash_chain.storage: doctrine` or a persistent `hash_chain.repository`. Before, every request silently started a new hash chain.
- **`nowo:verifactu:submit-sandbox --submit` refuses non-sandbox environments.** Add `--allow-production`, pass `--nif` and `--numserie` explicitly and confirm the prompt (scripts running non-interactively are refused).
- **CIF check digit enforced.** Issuer CIFs with a wrong control character (e.g. the placeholder `B12345678`) are now reported as `validation.issuer_nif.invalid`.
- **Stricter dates and amounts.** Impossible dates (`31-02-2026`) and amounts like `1e3`, `121.005` or with more than 12 integer digits are rejected. Format amounts with `number_format($value, 2, '.', '')`.
- **PEM certificates** must contain both the private key and the matching certificate; `CertificateLoader::load()` no longer returns a `password` key.
- `twig/twig` `^3.19` is required.

## To 1.3.0

From **1.2.0**:

```bash
composer update nowo-tech/verifactu-bundle
```

No change is required: with the default configuration the table keeps its name (`verifactu_hash_chain`).

- **New `doctrine.table_prefix`.** To namespace the bundle table, set it and migrate the existing table:

  ```yaml
  nowo_verifactu:
      doctrine:
          table_prefix: app_   # verifactu_hash_chain -> app_verifactu_hash_chain
  ```

  Then rename the table (and its unique index `uniq_verifactu_hash_chain_issuer` -> `app_uniq_verifactu_hash_chain_issuer`) with a Doctrine migration (`bin/console doctrine:migrations:diff` generates it) or `ALTER TABLE verifactu_hash_chain RENAME TO app_verifactu_hash_chain`. Do not let `doctrine:schema:update` drop and recreate it: the table holds the head of the legal hash chain.
- **`hash_chain.table_prefix` is deprecated.** It never had any effect; remove it from `config/packages/nowo_verifactu.yaml` to silence the deprecation.

## To 1.2.0

From **1.1.0** — TaxBreakdown tax type emitted as DetalleDesglose/Impuesto; Symfony >=6.4.

```bash
composer update nowo-tech/verifactu-bundle
```

- **Symfony requirement raised to `^6.4 || ^7.0 || ^8.0`.** Symfony 6.0–6.3 were allowed but never tested in CI; upgrade to Symfony 6.4 LTS or later before updating the bundle.
- **`<Impuesto>` is now emitted** for each `TaxBreakdown` whose `taxType` is not empty. `taxType` must be an AEAT `ImpuestoType` code: `01` (IVA), `02` (IPSI), `03` (IGIC) or `05` (Otros). Any other value (e.g. `'IVA'`) now makes the XML fail XSD validation. Pass `''` to omit the element (AEAT then assumes IVA).

## To 1.1.0

From **1.0.12** — AEAT compliance and hardening: spec-correct Anulación hash, one DetalleDesglose per tax rate, strict SOAP success detection, chain lock, QR mode.

```bash
composer update nowo-tech/verifactu-bundle
```

- **Anulación hash input changed** to the spec-correct `IDEmisorFacturaAnulada` / `NumSerieFacturaAnulada` / `FechaExpedicionFacturaAnulada` fields (validated with the official AEAT vectors). Anulación hashes stored before this release will not pass `verify-hash-chain`.
- AEAT responses are only successful with HTTP 2xx and `EstadoRegistro=Correcto` (namespaced responses are now parsed). Before, a missing status counted as success.
- `verifactu:submit-sandbox` without `--submit` (or with `--dry-run`) no longer advances the persistent hash chain.
- Invoices with several VAT rates now emit one `DetalleDesglose` per `TaxBreakdown`.
- QR URLs in `no_verifactu` mode point to `ValidarQRNoVerifactu`.
- `storage: doctrine` without DoctrineBundle now fails at container build with a clear `LogicException`; the memory storage no longer requires Doctrine.
- The signer produces plain enveloped XML-DSig, **not XAdES** (now documented); No-Veri*Factu signing requirements are not yet met.

## To 1.0.12

From **1.0.11** — dependency refresh and repository maintenance.

```bash
composer update nowo-tech/verifactu-bundle
```

- No breaking changes. No application upgrade steps.

## To 1.0.11

From **1.0.10** — dependency updates only.

```bash
composer update nowo-tech/verifactu-bundle
```

No breaking changes. **No application upgrade steps.**

## To 1.0.10

From **1.0.9** — REQ-CS-008 Igor FrankenPHP worker audit (igor-php require-dev, igor.json, make igor).

```bash
composer update nowo-tech/verifactu-bundle
php bin/console cache:clear
```

- No application upgrade steps for require-dev Igor tooling (REQ-CS-008). Consumers do not pull `igor-php/igor-php` transitively.

This guide helps you install and upgrade versions of the **Verifactu Bundle** (`nowo-tech/verifactu-bundle`).

For a full list of changes per version, see [CHANGELOG.md](CHANGELOG.md).

## From 1.0.8 to 1.0.9

FrankenPHP worker mode hardening (kernel not reset between requests). Full audit: [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

- **`hash_chain.repository` is now honoured by `BillingRecordProcessor`:** the configured service id is aliased to `HashChainRepositoryInterface`. If you set this option and relied (unknowingly) on the in-memory storage, records now chain through your service.
- **In-memory storage (`hash_chain.storage: memory`, default) is request-scoped.** It is cleared at the start of every main request and on `kernel.reset`. Classic PHP-FPM behaviour is unchanged; in FrankenPHP worker mode the chain no longer survives between requests (it used to fork per worker). With `kernel.debug: false` every store logs a warning. For a legally valid chain use `hash_chain.storage: doctrine` or a persistent `hash_chain.repository`.
- **Doctrine storage** always reads the last hash from the database and detaches the `BillingRecordHashChain` entity after use: do not rely on it staying managed in your EntityManager.

No public signature removed; `InMemoryHashChainRepository` gained optional constructor arguments (`?LoggerInterface $logger = null, bool $warnNotPersistent = false`) and a `clear()` method.

```bash
composer update nowo-tech/verifactu-bundle
```

## Upgrading to 1.0.6

No application upgrade steps.

```bash
composer update nowo-tech/verifactu-bundle
```

## Upgrading to 1.0.5

**Demos only.** Pin Hot Reload Bundle to `^1.4` (FrankenPHP Mercure/`hot_reload`, `dev`/`test`). No public API or config schema changes.

```bash
composer update nowo-tech/verifactu-bundle
```

## Upgrading to 1.0.3

**Maintainer / CI hygiene.** No public API or config schema changes.

```bash
composer require nowo-tech/verifactu-bundle:^1.0.3
```

Integrators: no application changes.

## Upgrading to 1.0.2

**CI / maintainer tooling.** No public API or config schema changes.

```bash
composer require nowo-tech/verifactu-bundle:^1.0.2
```

Integrators: no application changes.

## Upgrading to 1.0.1

**Compliance and hardening release.** No breaking public API or config schema changes.

```bash
composer require nowo-tech/verifactu-bundle:^1.0.1
```

### Integrators

- No application code changes required for typical DI consumers.
- Default `nowo_verifactu.aeat.timeout` remains **30** seconds (`CURLOPT_TIMEOUT` / `CURLOPT_CONNECTTIMEOUT`).
- Under FrankenPHP, keep **AEAT SOAP timeout &lt; PHP `max_execution_time` &lt; Caddy `servers.timeouts.write`**. Demo defaults: **30 / 45 / 60**. See [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md#timeouts-aeat-soap--frankenphp) and [CONFIGURATION.md](CONFIGURATION.md#aeat-soap-timeout-req-runtime-001).

### Bundle contributors

- Run `make setup-hooks` once per clone (REQ-GIT-001).
- `make release-check` now requires **100%** PHP line coverage and open-PR / git-hygiene gates.

## Upgrading to 1.0.0

### First stable release

**1.0.0** is the first stable release of the Verifactu Bundle. There is no previous public Packagist version to migrate from.

### Requirements

| Component | Constraint |
| --------- | ---------- |
| PHP | `>=8.1 <8.6` |
| Symfony | `^6.0 \|\| ^7.0 \|\| ^8.0` |
| Extensions | `curl`, `dom`, `libxml`, `openssl` |

Optional for persistent hash chains: `doctrine/orm` and `doctrine/doctrine-bundle`.

### Installation

```bash
composer require nowo-tech/verifactu-bundle:^1.0
```

Register the bundle in `config/bundles.php`:

```php
<?php

return [
    // ...
    Nowo\VerifactuBundle\NowoVerifactuBundle::class => ['all' => true],
];
```

### Minimal configuration

```yaml
# config/packages/nowo_verifactu.yaml
nowo_verifactu:
    mode: verifactu
    issuer:
        nif: '89890001K'
        name: 'My Company SL'
    software:
        id: '01'
        name: 'MyApp'
        version: '1.0.0'
        manufacturer_nif: 'B12345678'
        manufacturer_name: 'Nowo.tech'
        solo_verifactu: true
    installation:
        number: '001'
    hash_chain:
        storage: memory   # use doctrine in production
    aeat:
        environment: sandbox
        validate_xsd: true
```

For production AEAT submission and Doctrine storage, see [CONFIGURATION.md](CONFIGURATION.md) and [SANDBOX.md](SANDBOX.md).

### Breaking changes

None — this is the initial public API.

### Migration steps

1. Install the package with Composer as above.
2. Add configuration under `nowo_verifactu`.
3. Process records via `BillingRecordProcessor` (or map from `InvoiceDraft` with `InvoiceToBillingRecordMapper`).
4. Clear cache: `php bin/console cache:clear`.

See [USAGE.md](USAGE.md) for API examples and [COMMANDS.md](COMMANDS.md) for CLI.

## General upgrade notes

1. Always test in a development environment first.
2. Review [CHANGELOG.md](CHANGELOG.md) for the target version.
3. Prefer Doctrine hash-chain storage before production AEAT submissions so encadenamiento survives restarts.
4. Keep AEAT certificates outside the web root; use environment variables for paths and passwords.

## Getting help

1. Check [CHANGELOG.md](CHANGELOG.md) and [USAGE.md](USAGE.md).
2. Review [SECURITY.md](SECURITY.md) for certificate and submission guidance.
3. Open an issue on [GitHub](https://github.com/nowo-tech/VerifactuBundle/issues).

## From 1.0.7 to 1.0.8

No application upgrade steps.

```bash
composer update nowo-tech/verifactu-bundle
```

