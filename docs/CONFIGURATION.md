# Configuration

Configuration root: `nowo_verifactu`

```yaml
nowo_verifactu:
    mode: verifactu              # verifactu | no_verifactu (also selects the QR URL: ValidarQR / ValidarQRNoVerifactu)
    aeat_spec_version: '1.0.0'   # reserved (exposed as a parameter only, no effect on output)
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
    providers:
        issuer: null             # service id of your IssuerProviderInterface (null = the issuer block above)
        issuer_enforced: true    # with providers.issuer: refuse records for another issuer NIF (false = opt out)
        software_identity: null  # service id of your SoftwareIdentityProviderInterface (null = software + installation)
        aeat_environment: null   # service id of your AeatEnvironmentProviderInterface (null = aeat.environment)
        certificate: null        # service id of your CertificateProviderInterface, per issuer NIF (null = aeat.certificate_*)
        issuer_registry: null    # service id of your IssuerRegistryInterface: several issuers, one profile per NIF (1.11; null = one issuer)
    chain_administration:
        access_checker: null     # service id of your ChainAdministrationAccessCheckerInterface (1.11; null = deny every call)
    validation:
        strict: false            # also reject records without recipients (F1, F3, R1 – R4) or TipoRectificativa (R1 – R5), and tax amounts off base × rate (1.12)
        amount_tolerance: null   # 1.12: tolerance per tax line, e.g. '0.05' (null = 0.01 per invoice line of the rate, at least 0.01)
        amount_tolerance_cap: '10.00' # 1.12: never above this; at most 10.00, the AEAT margin (Validaciones v1.2.2 §15.7, error 1142)
    xml:
        default_regime_key: null # ClaveRegimen for tax lines without one, e.g. '01' (null = omitted, as in 1.5)
    hash_chain:
        storage: memory          # memory | doctrine
        repository: null         # custom service id (optional)
        table_prefix: verifactu_ # deprecated, no effect: use doctrine.table_prefix
    record_store:
        storage: none            # none | memory | doctrine
        service: null            # custom BillingRecordStoreInterface service id (optional, wins over storage)
        query: null              # custom BillingRecordQueryInterface service id (optional; 1.10)
    doctrine:
        table_prefix: ''         # prepended to the bundle table names (REQ-ORM-002)
        mapping: attribute       # attribute | xml (bundle entities from Resources/config/doctrine/*.orm.xml)
        register_mapping: true   # false = you map Nowo\VerifactuBundle\Entity yourself (1.10)
    aeat:
        environment: sandbox     # sandbox | production
        submission_client: null  # custom client service id (optional)
        certificate_path: '%env(AEAT_CERT_PATH)%'
        certificate_password: '%env(AEAT_CERT_PASSWORD)%'
        certificate_type: personal  # personal | seal
        timeout: 30
        validate_xsd: true
        sign_xades: false        # auto-enabled for no_verifactu mode
    qr:
        size_mm: 35
        legend: verifactu
```

## Production setup

### SOAP client (Veri*Factu)

When `aeat.certificate_path` is set, the bundle auto-wires `SoapAeatSubmissionClient` with mTLS via cURL against the official AEAT endpoints.

### Hash chain persistence

Set `hash_chain.storage: doctrine` and install `doctrine/orm` + `doctrine/doctrine-bundle`. The bundle registers the `BillingRecordHashChain` entity automatically. Doctrine is optional: with the default `memory` storage the bundle never loads Doctrine classes, and `storage: doctrine` without DoctrineBundle installed fails at container build with an explicit `LogicException`. Alternatively set `hash_chain.repository` to your own `HashChainRepositoryInterface` service id (it is aliased to the interface).

**Production requires persistent storage.** With `aeat.environment: production` and an AEAT client (a `certificate_path` or a custom `submission_client`), the container refuses to compile while `hash_chain.storage` is `memory` and no `hash_chain.repository` is set: the memory storage is request-scoped, so every request would start a new chain.

**No flush, and your transaction.** The Doctrine repository and record store never call `flush()`, `clear()` or `resetManager()` on an EntityManager: they write with DBAL on the connection of the manager that maps the bundle entities and read with array-hydrated DQL, so your pending entities are never written by the bundle and nothing stays managed. `withChainLock()` opens a transaction on that connection; when you already opened one, it nests (savepoint or nesting level), so the chain head and the stored record commit or roll back with your invoice. Without your transaction it commits on its own. Store the invoice in the same transaction as the chain head (`EntityManager::wrapInTransaction()`), or be ready to re-issue the record: a chain head without a stored invoice breaks the next record's `previousHash` audit trail. Inside your transaction the chain row lock is held until it ends, including the AEAT call and the event listeners of `process()`.

**Concurrency.** `BillingRecordProcessor` reads the chain head, hashes the new record and stores the new head. When the repository implements `LockableHashChainRepositoryInterface`, that read-then-write runs inside `withChainLock()`, so concurrent requests for the same issuer NIF cannot chain onto the same previous record. The Doctrine repository opens a transaction, makes sure the issuer row exists (insert-if-absent of an empty head: `ON CONFLICT DO NOTHING` on PostgreSQL / SQLite, `ON DUPLICATE KEY UPDATE` on MySQL / MariaDB, so the first record of an issuer is serialised like the others), then reads it **once** with a pessimistic write lock (`SELECT … FOR UPDATE`) and hands that head to the processor. A locking read returns the latest committed head even inside a host transaction whose snapshot is older (MySQL / MariaDB REPEATABLE READ), and the record store takes its position from locking reads too. Multi-process tests (`tests/Concurrency`, CI job "Chain concurrency") check MySQL 8.4, MariaDB 11.4 and PostgreSQL 17, inside and outside a host transaction, with and without the record store, one issuer and 8 processes racing on the first record of 30 new issuers, plus a forced deadlock inside a host transaction on a kept-alive connection: no fork, a contiguous log, every record reachable from the head. Under contention the database may still report a deadlock or a lock wait timeout: nothing of the record is written. **How to retry depends on your transaction.** Without a transaction of yours, retry `process()` (DBAL `RetryableException`). Inside your transaction, roll back and retry the **whole unit of work** (your transaction, your writes and `process()`), never `process()` alone: on MySQL / MariaDB a deadlock makes InnoDB roll back your whole transaction, so the bundle closes the connection (DBAL's nesting level back to 0; the next statement reconnects) and throws `Exception\ChainTransactionLostException` (its previous exception is the database error); after it, your transaction no longer exists, so do not call `rollBack()` again. On PostgreSQL a deadlock (SQLSTATE 40P01) is a DBAL `RetryableException`, but a `lock_timeout` you configured (55P03) surfaces as a plain `DriverException`: treat it as retryable too. Custom repositories should implement the interface and pass the head they read under the lock to the operation (database row lock, Symfony Lock, etc.): a repository that calls `$operation()` without it makes the processor re-read the head with a plain `getLastState()`, which can return a stale head and **fork the chain on MySQL / MariaDB (REPEATABLE READ) inside your transaction**.

**SQLite is single-writer.** It has no row locks: its database lock serialises writers, so a concurrent writer fails with "database is locked" (it never forks). Use it for development and tests; in production use MySQL, MariaDB or PostgreSQL. If you must run several SQLite writers, set a busy timeout (PDO `timeout` / `PRAGMA busy_timeout`) and retry.

**Table prefix.** `doctrine.table_prefix` (default `''`; letters, digits and underscores only) is prepended to every table the bundle owns, to its unique constraint and to any many-to-many join table of bundle entities, so several applications can share one database. It is applied by a Doctrine `loadClassMetadata` listener scoped to the `Nowo\VerifactuBundle\Entity\` namespace (host entities are never renamed); the bundle reads through DQL and writes with DBAL using the table and column names of the class metadata, so every statement follows the prefixed name.

| `doctrine.table_prefix` | Table | Unique constraint |
| --- | --- | --- |
| `''` (default) | `verifactu_hash_chain` | `uniq_verifactu_hash_chain_issuer` |
| `app_` | `app_verifactu_hash_chain` | `app_uniq_verifactu_hash_chain_issuer` |

The record store table follows the same rule (`verifactu_billing_record`, `uniq_verifactu_billing_record_hash`).

Changing the prefix on an existing database requires renaming the table (see [UPGRADING.md](UPGRADING.md#to-190)).

**Deprecated / reserved options.** `hash_chain.table_prefix` is deprecated and has no effect (use `doctrine.table_prefix`). `aeat_spec_version` is accepted for forward compatibility but has no effect today.

The default `memory` storage is **request-scoped** (cleared at the start of every main request, also in FrankenPHP worker mode without `services_resetter`): every request starts a new chain. It is meant for development and tests; with `kernel.debug: false` it logs a warning on every stored record. Full worker-mode notes: [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

### Record store and chain verification

`record_store.storage: doctrine` keeps every chained record in `verifactu_billing_record` (issuer NIF, position, the
hashed fields, previous hash, hash, XML, signed XML, submission status and AEAT reference), appended inside the chain
lock so the head and the log never diverge. `memory` is request-scoped (development and tests). `record_store.service`
plugs your own `Repository\BillingRecordStoreInterface`. With a store, `Service\ChainVerifier` and
`nowo:verifactu:verify-chain` are available ([COMMANDS](COMMANDS.md#verify-a-stored-chain)); without one they are not
registered.

With a store, the read port `Repository\BillingRecordQueryInterface` (`nowo_verifactu.billing_record_query`, 1.10) lists,
counts and looks up records ([USAGE](USAGE.md#list-count-and-look-up-records)). On `storage: doctrine` it is
`DoctrineBillingRecordQuery` (SQL on the bundle's table); on any other store it walks `findByIssuer()` and filters in
PHP. `record_store.query` plugs your own implementation (for example over your own persistence); it is ignored when
there is no record store (`storage: none` and no `service`).

`doctrine.register_mapping` (like `doctrine.mapping`) is read when the container is prepended, so it must be a literal
`true` / `false`: `%env(bool:…)%` is not supported.

### Doctrine mapping (standard and DDD hosts)

The bundle entities (`BillingRecordHashChain`, `BillingRecordEntry`) are bundle-owned and referenced by IDs (issuer NIF,
position, hash), never by a relation to your entities. `doctrine.mapping: attribute` (default) maps them with PHP
attributes; `doctrine.mapping: xml` maps them from `src/Resources/config/doctrine/*.orm.xml`, for hosts whose ORM
configuration only loads XML mappings.

Both register the mapping on the **default** entity manager. To keep the bundle tables off your domain manager, set
`doctrine.register_mapping: false` (1.10) and map the shipped XML yourself on the manager of your choice:

```yaml
nowo_verifactu:
    doctrine:
        register_mapping: false
doctrine:
    orm:
        entity_managers:
            default:
                connection: default
                mappings: { App: { type: xml, dir: '%kernel.project_dir%/config/doctrine', prefix: 'App\Domain', is_bundle: false } }
            verifactu:
                connection: default          # or another connection (see below)
                mappings:
                    NowoVerifactu:
                        type: xml
                        is_bundle: false
                        dir: '%kernel.project_dir%/vendor/nowo-tech/verifactu-bundle/src/Resources/config/doctrine'
                        prefix: 'Nowo\VerifactuBundle\Entity'
```

The chain head repository, the record store and the record query resolve the manager that maps the entities
(`ManagerRegistry::getManagerForClass()`) and write with DBAL on its connection, never through a flush. Keep that
manager on **the connection of your invoices** if you need the record and the invoice in one transaction (the default
and recommended setup): with a separate connection, your transaction and the bundle's writes commit independently, and
a rollback of your invoice no longer undoes its record. `doctrine.table_prefix` still applies (the prefix listener runs
on every connection). Keep the default (`true`) unless you map the entities yourself: with `false` and no mapping of
your own, the Doctrine storages fail at their first call (no entity manager maps the bundle entities).

### Runtime issuer and software identity

By default the issuer and the `SistemaInformatico` block come from `issuer`, `software` and `installation`. To keep them
in your database (and edit them without a cache clear), implement `Provider\IssuerProviderInterface` and/or
`Provider\SoftwareIdentityProviderInterface` and set `providers.issuer` / `providers.software_identity` to the service
ids. They are called on every `process()` and every SOAP submission, never cached by the bundle. `IdSistemaInformatico`
is up to two characters and `NumeroInstalacion` free text (for example `SB` and `1`).

With `providers.issuer` set, the provider is the authority on the issuer NIF: a record whose `issuerNif` differs from
the provider's NIF is refused with a validation error (`validation.issuer_nif.provider_mismatch`) and is never chained,
signed nor submitted, so the certificate of one issuer is never used for a NIF a caller chose. In a multi-tenant host,
make the provider return the issuer of the current tenant. `providers.issuer_enforced: false` turns the check off, only
for hosts that send records for several NIFs while their provider returns one issuer; the certificate provider is then
the only authorization point.

### Runtime AEAT environment and certificate

`providers.aeat_environment` points at your `Provider\AeatEnvironmentProviderInterface` ("sandbox" or "production"),
asked by the SOAP client, the QR Twig functions and `nowo:verifactu:submit-sandbox` on every call.
`providers.certificate` points at your `Certificate\CertificateProviderInterface`: `getCertificate($issuerNif)` returns
`Certificate::fromPath($path, $password)` or `Certificate::fromContents($pkcs12OrPemBytes, $password, 'p12'|'pem')`
(for example decrypted from your database), or null when the issuer has none. The SOAP client and the XAdES signer ask
it on every call; contents are written to a private (0600) temporary file only for the cURL call and deleted right
after, also on failure. `Certificate` hides its contents and password from dumps. A certificate provider enables the
SOAP client and the signer like a `certificate_path` does. With an environment provider, the container refuses the
in-memory hash chain together with an AEAT client (the provider may switch to production at runtime).

### Several issuers (1.11)

`providers.issuer_registry` points at your `Provider\IssuerRegistryInterface`. With it, each record is resolved by its
issuer NIF on every call: `getIssuerProfile($nif)` returns an `IssuerProfile` (NIF, name, `AeatEnvironment`, optional
NumeroInstalacion, optional certificate holder NIF) or null (the record is refused). The profile's environment replaces
`aeat.environment` / `providers.aeat_environment` for that issuer, and the SOAP client and the signer refuse a
certificate whose subject does not identify the issuer (or the declared holder). Like an environment provider, a
registry counts as "may be production" for the container's persistent-chain check. See
[USAGE](USAGE.md#several-issuers-per-nif-profiles).

Secrets (REQ-RUNTIME-004 rules 6 – 7): the profile holds no secret. Certificates and their passwords come from your
`providers.certificate`, per NIF, out of environment variables or Symfony secrets (`Certificate::fromPath()`) or out of
your encrypted storage (`Certificate::fromContents()` after decryption); never from a plain database column. The bundle
never logs, dumps, serialises or caches them (`Certificate` masks its contents and password, and refuses
serialisation). `providers.issuer_registry` and `chain_administration.access_checker` are service ids, read at
container build: they are not runtime settings.

| Setting | Type | Default | Secret | Env-only | Runtime source |
| --- | --- | --- | --- | --- | --- |
| Issuer name, AEAT environment, NumeroInstalacion, certificate holder (per NIF) | `IssuerProfile` | none (no registry) | no | no | `IssuerRegistryInterface`, every call |
| AEAT certificate and password (per NIF) | `Certificate` | `aeat.certificate_path` / `_password` | **yes** | env or encrypted storage only | `CertificateProviderInterface`, every call |
| `providers.issuer_registry`, `chain_administration.access_checker` | service id | null | no | yes (container build) | — |

### Record completeness (AEAT validations)

Records built as in 1.5 produce the same XML. The 1.6 fields (recipients, rectification, operation date, ClaveRegimen,
CalificacionOperacion / OperacionExenta) are validated when set ([USAGE](USAGE.md#complete-records-recipients-rectifications-tax-qualification)).
Two AEAT rules reject records that 1.5 could not complete: invoices F1, F3, R1 – R4 need at least one recipient, and
R1 – R5 need TipoRectificativa (AEAT "Validaciones y errores" v1.2.2, §3.1.3 items 3 and 13). Set
`validation.strict: true` to refuse such records before they are chained (recommended). ClaveRegimen is optional in the
schema but the AEAT warns when an IVA line has none and rejects it from 2027-01-01 (§15.6): pass it per line or set
`xml.default_regime_key` (for example `'01'`, general regime).

Tax amounts (1.12): with `validation.strict: true`, each S1 tax line (no OperacionExenta) must carry CuotaRepercutida =
round_half_up(base × TipoImpositivo / 100, 2) and CuotaRecargoEquivalencia = round_half_up(base ×
TipoRecargoEquivalencia / 100, 2), within `validation.amount_tolerance`, and with the sign of the base (a zero amount
or base has no sign). The AEAT rejects CuotaRepercutida off by more than ±10.00 € with error 1142 and with the opposite
sign to the base with error 1143 ("Validaciones" v1.2.2 of 08/04/2026, §15.7); the bundle applies both rules to
CuotaRecargoEquivalencia too. The arithmetic is exact (cents or bcmath) and the numbers follow the XSD
(`ImporteSgn12.2Type`, `Tipo2.2Type`: a leading `+` and a trailing dot such as `99.` are valid, `.5` is not); with
`strict`, a non-empty base, rate or amount of an S1 line that is not such a number is refused, since it cannot be
checked. S2, N1, N2 and exempt lines are not checked. Without `strict` every failure is only logged as a warning.

As §15.7 says, the amount "deberá validarse (excepto si TipoRectificativa = "I" o TipoFactura "R2","R3")": rectifying
records by differences (TipoRectificativa I) and invoices R2 or R3 are never refused on these amounts, only logged as
a warning. R1, R4 and R5 by substitution (S) are refused like any other invoice.

Tolerance: `amount_tolerance` null (default) gives each breakdown line 0.01 € per invoice line (`BillingRecord::$lines`)
whose tax rate equals the breakdown's TipoImpositivo, at least 0.01 €. Lines are counted once per record, by rate: two
breakdown lines with the same rate (for example under two ClaveRegimen) both get the full count, which is generous by
design. A fixed `amount_tolerance` (for example `'0.05'`) replaces that count. Either is capped by
`amount_tolerance_cap` (default `10.00`), which itself may not exceed the AEAT margin of 10.00 €: higher values are
refused when the container is built.

### Batch submission (1.7)

```yaml
nowo_verifactu:
    record_store:
        storage: doctrine          # the queue of records to send
    submission:
        batch_size: 1000           # records per AEAT request (1 – 1000)
        claim_timeout: 300         # s; a batch claimed by a process that died is claimed again (> aeat.timeout)
        default_wait: 60           # s between submissions when the AEAT gave no TiempoEsperaEnvio
        flow_control_scope: issuer # issuer: one AEAT wait per NIF (one SIF installation per issuer); global: one wait for every issuer
        flow_control: null         # service id of a Submission\FlowControlInterface (null = CacheFlowControl over the pool below)
        flow_control_cache_pool: cache.app # PSR-6 pool of the default flow control; must be SHARED by every node
        max_attempts: 5            # SOAP Client refusals of a record sent on its own before it is failed (record code) or held (unknown code)
        pause_seconds: 3600        # circuit breaker pause, and at most one ISSUER_SUBMISSION_STALLED alert per this long
        issuer_fault_codes: [4104, 4105, 4107, 4108, …] # Client fault Codigo about the issuer: pause at once (default: AeatFaultClassifier)
        record_fault_codes: [4102, 4106, 4119, 4136, 4137] # Client fault Codigo about a record: fail it without probing
        duplicate_confirmation: null # service id of a Submission\DuplicateConfirmationInterface (null = duplicates stay unconfirmed)
        client: null               # service id of a Client\BatchAeatSubmissionClientInterface (null = the AEAT client)
```

Without a record store the submitter, `nowo:verifactu:submit-pending` and the Messenger handler are not registered.
With symfony/messenger installed, `SubmitPendingBillingRecordsHandler` handles `SubmitPendingBillingRecords`; route the
message to an async transport. A custom `aeat.submission_client` must also implement `BatchAeatSubmissionClientInterface`
(or set `submission.client`). See [USAGE](USAGE.md#batch-submission-to-the-aeat).

- **`flow_control_scope`.** Orden HAC/1177/2024 art. 16.2 sets the wait per *sistema informático*. The AEAT FAQ for
  developers (v1.3, §4) says a "multi-OT" SIF must meet the requirements individually for each taxpayer it manages, and
  that in a SaaS each separate invoicing (each issuer) has its own installation number because it counts as an
  independent "SIF virtual". So `issuer` (the default) is right when every issuer is its own SIF installation, with its
  own `NumeroInstalacion` (`providers.software_identity` per issuer). When several issuers share ONE installation
  number, it is literally one SIF: use `global` (one wait for all of them, serialised under one database lock).
- **`flow_control_cache_pool`.** The wait must be seen by every process and every node that submits. `cache.app` is a
  per-node filesystem pool by default: with several nodes, define a shared pool (Redis, Memcached, PDO/Doctrine DBAL)
  and set it here, e.g. `framework.cache.pools.cache.verifactu_flow: { adapter: cache.adapter.redis }`. Clearing the
  pool forgets the wait (the next submission may go early): exclude it from routine `cache:pool:clear` runs.
- **`max_attempts`, `issuer_fault_codes`, `record_fault_codes` (circuit breaker).** Only a SOAP Fault with faultcode
  `Client` (*Servicios web* v1.0.3 §5.1: the message is malformed or carries wrong data) is about what the message
  carries; its `Codigo[NNNN]` says whom it is about (`Submission\AeatFaultClassifier`, defaults from the AEAT list of
  message-level errors, `errores.properties` of the Veri*Factu services):
  - an issuer code (header, NIF, representative, certificate, authorisation, service: 4104, 4105, 4107, 4108, 4110 –
    4112, 4115 – 4118, 4120 – 4135, 4139 – 4141): nothing is counted, the issuer is paused at once;
  - a record code (4102 schema, 4106 date format, 4119 encoding, 4136 / 4137 node): the batch is halved until the
    record at fault goes alone; after `max_attempts` refusals on its own it is marked `failed`;
  - any other code (4103, 4109, 4113, 4114, 4138, new codes): the batch is halved the same way, but the record is then
    held as a suspect and other records go alone as probes (see USAGE). Unknown is the safe fallback.
  Both lists take 4-digit AEAT codes (1000 – 9999). The issuer list wins at runtime, and the configuration refuses a
  record code that is in `issuer_fault_codes` or in the default issuer list (`AeatFaultClassifier::DEFAULT_ISSUER_CODES`):
  moving an issuer code such as 4104 to the record list would fail every record on a header error. To stop treating a
  default issuer code as one, remove it from `issuer_fault_codes` only (it is then probed as unknown).
  Never counted: `Server` faults ("Reenviar mensaje"), HTML / empty / non-SOAP bodies, HTTP 401 / 403 / 404 / 405 / 407
  / 408 / 429 / 500 pages / 502 – 504 and transport errors; the records stay pending and, from the second request in a
  row without an answer (no answer in between; an earlier refusal does not count), `ISSUER_SUBMISSION_STALLED` is
  dispatched (at most once per `pause_seconds`; marker key `noanswer|<NIF>` in the flow control store).
- **`pause_seconds`.** How long a paused issuer waits (kept in the flow control store with the key `pause|<NIF>`; the
  pending Messenger wake-up is `wake|<NIF>`). The container always wires a flow control; a submitter built by hand
  without one never pauses and never dispatches `ISSUER_SUBMISSION_STALLED`.
- **`duplicate_confirmation`.** See [duplicates](USAGE.md#batch-submission-to-the-aeat).

### XAdES signing (No-Veri*Factu)

In `no_verifactu` mode, billing records are signed automatically when a certificate is configured. You can force signing in Veri*Factu mode with `aeat.sign_xades: true`.

> **Limitation:** despite the `XadesBillingRecordSigner` / `sign_xades` names, the signer currently produces a **plain enveloped XML-DSig** signature (RSA-SHA256, exclusive C14N, X.509 certificate in `KeyInfo`). It does **not** add the XAdES `QualifyingProperties` / `SignedProperties` (signing time, signing certificate digest, policy) that the AEAT requires for No-Veri*Factu records (XAdES Enveloped). Do not rely on it as a legally valid No-Veri*Factu signature yet; plug your own `BillingRecordSignerInterface` implementation if you need XAdES today.

### XSD validation

Official AEAT schemas ship under `src/Resources/schemas/aeat/`. Disable with `aeat.validate_xsd: false` only for debugging.

### AEAT SOAP timeout (REQ-RUNTIME-001)

`aeat.timeout` (seconds, range 5–120, default **30**) is applied to both `CURLOPT_TIMEOUT` and `CURLOPT_CONNECTTIMEOUT` in `CurlSoapTransport`.

In FrankenPHP demos, keep:

**operation (`aeat.timeout`) &lt; PHP `max_execution_time` &lt; Caddy `servers.timeouts.write`**

See [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md#timeouts-aeat-soap--frankenphp) for the demo values (30 / 45 / 60).

## Runtime settings (REQ-RUNTIME-004)

**The issuer, the software identity, the AEAT environment and the certificate can come from your database**, through the
provider ports of [Runtime issuer and software identity](#runtime-issuer-and-software-identity) and
[Runtime AEAT environment and certificate](#runtime-aeat-environment-and-certificate), or per NIF with an
[issuer registry](#several-issuers-111). Without a provider the configured value is used. The bundle asks the providers
on every call.

Every other setting is env-only. Many protect the integrity of the fiscal records: a stored value could change how a
chain is built, checked or sent.

| Key | Type | Default | Secret | Env-only | Why |
| --- | --- | --- | --- | --- | --- |
| `issuer.nif`, `.name` | string | `''` | no | no | `providers.issuer` (`IssuerProviderInterface`) or the registry |
| `software.id`, `.name`, `.version`, `.manufacturer_nif`, `.manufacturer_name`, `.solo_verifactu` | string ×5 / bool | `01` / `NowoVerifactu` / `1.0.0` / `''` / `Nowo.tech` / `true` | no | no | `providers.software_identity` (`SoftwareIdentityProviderInterface`) |
| `installation.number` | string | `001` | no | no | `providers.software_identity`, or the registry per NIF |
| `aeat.environment` | enum | `sandbox` | no | no | `providers.aeat_environment` (`AeatEnvironmentProviderInterface`) or the registry; it selects between the fixed AEAT hosts |
| `aeat.certificate_path` | string\|null | `null` | no | no | `providers.certificate` (`CertificateProviderInterface`), from encrypted storage |
| `aeat.certificate_password` | string\|null | `null` | **yes** | no | `providers.certificate`, from encrypted storage |
| `aeat.certificate_type` | enum | `personal` | no | yes | selects the AEAT host for a personal or a seal certificate |
| `mode` | enum | `verifactu` | no | yes | compile-time wiring and fiscal integrity: signing and QR of every record |
| `aeat_spec_version` | string | `1.0.0` | no | yes | reserved, no effect |
| `providers.issuer`, `.software_identity`, `.aeat_environment`, `.certificate`, `.issuer_registry` | string\|null | `null` | no | yes | compile-time wiring: service ids |
| `providers.issuer_enforced` | bool | `true` | no | yes | **security control**: refuses a record for another issuer than the provider's |
| `chain_administration.access_checker` | string\|null | `null` (every call is denied) | no | yes | **security control** and compile-time wiring: service id |
| `hash_chain.storage`, `.repository` | enum / string\|null | `memory` / `null` | no | yes | compile-time wiring: where the chain is kept |
| `hash_chain.table_prefix` | string | `verifactu_` | no | yes | deprecated, no effect |
| `record_store.storage`, `.service`, `.query` | enum / string\|null / string\|null | `none` / `null` / `null` | no | yes | compile-time wiring: where the records are kept |
| `doctrine.mapping`, `.register_mapping`, `.table_prefix` | enum / bool / string | `attribute` / `true` / `''` | no | yes | compile-time wiring: database mapping |
| `validation.strict`, `.amount_tolerance`, `.amount_tolerance_cap` | bool / string\|null / string (at most 10.00) | `false` / `null` (0.01 per line) / `10.00` | no | yes | fiscal integrity: which records are refused before they are chained |
| `xml.default_regime_key` | enum\|null | `null` | no | yes | fiscal integrity: content of the records |
| `submission.batch_size`, `.claim_timeout`, `.default_wait`, `.max_attempts`, `.pause_seconds` | int (1–1000) / int (≥ 30, s) / int (≥ 0, s) / int (≥ 1) / int (≥ 60, s) | `1000` / `300` / `60` / `5` / `3600` | no | yes | batch size, time limits and rate limits of the submission |
| `submission.issuer_fault_codes`, `.record_fault_codes` | list of int (1000–9999) | the lists of `AeatFaultClassifier` | no | yes | fiscal integrity: which AEAT errors pause an issuer or fail a record; checked when the container is built |
| `submission.flow_control_scope` | enum | `issuer` | no | yes | rate limit: who shares one AEAT wait |
| `submission.flow_control`, `.flow_control_cache_pool`, `.duplicate_confirmation`, `.client` | string\|null / string / string\|null / string\|null | `null` / `cache.app` / `null` / `null` | no | yes | compile-time wiring: service ids |
| `aeat.submission_client` | string\|null | `null` | no | yes | compile-time wiring: service id |
| `aeat.timeout` | int (5–120, s) | `30` | no | yes | time limit of a request |
| `aeat.validate_xsd`, `.sign_xades` | bool | `true` / `false` | no | yes | fiscal integrity: whether records are checked and signed |
| `qr.size_mm`, `.legend` | int (30–40, mm) / enum | `35` / `verifactu` | no | yes | content of the QR code that goes on the invoice |

## Translations

Validation messages use the `NowoVerifactuBundle` translation domain under `src/Resources/translations/`.

Override any key from your application:

```yaml
# translations/NowoVerifactuBundle.es.yaml
validation:
  issuer_nif:
    invalid: 'NIF del emisor no válido (texto personalizado).'
```

Supported locales: `en`, `es`, `it`, `fr`, `pt`, `de`, `nl`.
