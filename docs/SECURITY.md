# Security policy

## Table of contents

- [Supported versions](#supported-versions)
- [Reporting a vulnerability](#reporting-a-vulnerability)
- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Mitigations](#mitigations)
- [Secrets and cryptography](#secrets-and-cryptography)
- [Logging](#logging)
- [Dependencies and updates](#dependencies-and-updates)
- [Permissions and exposure](#permissions-and-exposure)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [AI security audit (REQ-SEC-004)](#ai-security-audit-req-sec-004)

## Supported versions

Security fixes are applied to the current major version line. Please upgrade to the latest patch release to receive security updates.

## Reporting a vulnerability

If you discover a security issue, please report it responsibly:

1. **Do not** open a public GitHub issue for security-sensitive bugs.
2. Send details to the maintainers (e.g. via the contact information on the [repository](https://github.com/nowo-tech/VerifactuBundle) or the Nowo.tech website).
3. Include a clear description, steps to reproduce, and the impact of the issue.
4. Allow time for a fix and coordinated disclosure before any public disclosure.

We will acknowledge your report and work on a fix. We appreciate responsible disclosure and will credit reporters when the issue is fixed (unless you prefer to remain anonymous).

## Scope

VerifactuBundle builds Spanish Veri*Factu billing records (registros de facturación): it validates invoice data, computes the SHA-256 hash chain per issuer NIF, renders the AEAT XML, optionally signs it, renders the invoice QR code and legend, optionally stores every chained record (record store, 1.6) and submits the record to the AEAT SOAP service over mutual TLS, one by one or in batches of up to 1000 records (batch submitter, 1.7).

**Covered:** the bundle services, the Doctrine hash chain storage, the record store (`verifactu_billing_record`), the batch submitter (`BillingRecordBatchSubmitter`, the `SubmitPendingBillingRecords` Messenger message and its handler, the flow control store), the six console commands (`nowo:verifactu:validate-record`, `nowo:verifactu:verify-hash`, `nowo:verifactu:submit-sandbox`, `nowo:verifactu:verify-chain`, `nowo:verifactu:reset-chain`, `nowo:verifactu:submit-pending`), the Twig functions and the AEAT client.

**Not covered (host responsibility):** authentication / authorisation of whoever creates invoices in the host application, storage and backup of issued invoices, protection of the certificate files and of the database, the HTTP endpoints of the host (the bundle ships **no controllers or routes**), and legal compliance of the host invoicing workflow.

## Attack surface

| Input | Source | Trust level |
|-------|--------|-------------|
| Bundle configuration (`nowo_verifactu.*`: issuer, software, certificate path / password, environment, table prefix) | Host `config/packages`, environment variables / Symfony secrets | Operator (trusted) |
| `BillingRecord` / `InvoiceDraft` values (NIF, series and number, dates, amounts, invoice type, issuer name, description, lines, tax breakdown) | Host code, often derived from user-entered invoice data | **Untrusted** |
| Console command options (`--nif`, `--numserie`, `--fecha`, `--importe`, `--hash`, `--submit`, `--issuer`, `--force`, …) | CLI operator | Operator |
| `submit-pending` options `--fail=<position>`, `--resolve=<position> --as=… --csv=…`, `--retry-failed` | CLI operator; they change the fiscal state of stored records | **Operator, privileged** (like `submit-sandbox --submit`) |
| Record store (`verifactu_billing_record`, optionally prefixed): stored XML, hash, submission state, AEAT CSV | Database | Trusted storage, integrity-critical (it is what the batch submitter sends) |
| Flow control store (PSR-6 pool, default `cache.app`; keys per issuer NIF or `*`, `pause\|<NIF>`, `stalled\|<NIF>`, `noanswer\|<NIF>`, `wake\|<NIF>`) | Cache shared by every submitting process | Trusted; controls when requests go out (not integrity of records) |
| `SubmitPendingBillingRecords` messages (issuer NIF, run counter, wake-up flag) | Host code / Messenger transport | Host (trusted); the NIF only selects stored records |
| Certificate files (PKCS#12 / PEM) read by `CertificateLoader` | Path from configuration | Operator; file contents are secret |
| AEAT SOAP responses parsed by `SoapAeatSubmissionClient` | Network (official AEAT endpoints over TLS) | Semi-trusted |
| Hash chain state (`verifactu_hash_chain` table or custom repository) | Database | Trusted storage, integrity-critical |
| Twig functions `verifactu_qr_data_uri()`, `verifactu_qr_url()`, `verifactu_legend()` | Host templates | Output only |

## Threat model

| Threat | Applies | Mitigation |
|--------|---------|------------|
| XML injection in the generated record / SOAP envelope | Yes (untrusted invoice data) | Every text value is escaped with `htmlspecialchars(…, ENT_XML1 \| ENT_QUOTES)` (`BillingRecordXmlGenerator::escape()`, `SoapEnvelopeBuilder`); the result is validated against the official AEAT XSD (`XsdValidator`, enabled by default). |
| Invalid or malicious business data (bad NIF, dates, amounts, invoice types) | Yes | `AeatBusinessRulesValidator` + `SpanishTaxIdValidator` (NIF / NIE / CIF check digits) run before hashing; records with errors are not submitted. |
| XXE / entity expansion when parsing XML | Low | Only bundle-generated XML is parsed with `DOMDocument::loadXML()` without `LIBXML_NOENT` / `LIBXML_DTDLOAD` (libxml ≥ 2.9 does not load external entities); AEAT responses are read with bounded regular expressions, not an XML parser. |
| Hash chain tampering or forking | Yes (legal integrity) | The chain head is read once, under the lock, and written inside `withChainLock()` (transaction, insert-if-absent of the issuer row, then `SELECT … FOR UPDATE` in the Doctrine repository), so concurrent processes never chain onto the same predecessor, the first record of an issuer included (multi-process tests on MySQL, MariaDB and PostgreSQL in CI); `nowo:verifactu:verify-chain` walks the stored log; `nowo:verifactu:verify-hash` recomputes a record hash. Protect the table with database permissions. |
| SSRF / request to an attacker-controlled host | No | Endpoints are fixed AEAT URLs chosen by `AeatEndpointResolver` from `mode` / `environment` / `certificate_type` (enums); no URL comes from input. |
| Man-in-the-middle on AEAT submission | Low | cURL with explicit `CURLOPT_SSL_VERIFYPEER` / `CURLOPT_SSL_VERIFYHOST = 2`, HTTPS only (`CURLOPT_PROTOCOLS`), no redirects, a 10 MiB response cap, plus the client certificate (mTLS). |
| Accidental production registration | Yes | `nowo:verifactu:submit-sandbox --submit` refuses non-sandbox environments unless `--allow-production`, explicit `--nif` / `--numserie` and an interactive confirmation are given. `submit-pending` and the Messenger handler send only stored records, to the AEAT environment each record was chained for; records without an environment (rows written before 1.6) are never sent. |
| Wrong fiscal state set by hand (`submit-pending --fail` / `--resolve` / `--retry-failed`) | Yes (operator) | Each needs `--issuer` and a numeric position and touches one row of that issuer in the allowed states (`--fail`: pending, held, confirming; `--resolve`: unconfirmed; `--retry-failed`: only what the batch submitter or `--fail` failed). `--resolve --as=accepted\|accepted_errors` is the operator's word: it needs a CSV (at most 120 printable characters) but is **not verified** at the AEAT; check the record (Huella) at the AEAT first. A pending record already transmitted may be registered although its answer was lost: query it before `--fail`. Restrict these options like `submit-sandbox --submit`. |
| Sending a record while it is stored failed, or two batches of one issuer at once | Low | Claims, probes, `--fail` and `--retry-failed` run under the issuer's chain lock (`withChainLock()`), one batch in flight per issuer; answers are stored only for the claim token that sent them (multi-process tests on MySQL, MariaDB and PostgreSQL in CI). |
| Healthy records failed, or the queue blocked, by AEAT refusals | Yes (AEAT errors) | Only SOAP `Client` faults count; the AEAT code decides (`AeatFaultClassifier`; the configuration refuses a record code that is an issuer code); unknown codes are probed and a suspect is failed only after a probe was answered and the suspect was refused alone again; issuer-wide errors pause the issuer (`ISSUER_SUBMISSION_PAUSED`) instead of failing records. See [USAGE](USAGE.md#batch-submission-to-the-aeat). |
| Flow control store cleared or not shared | Low | The next request may go before the AEAT wait time (art. 16.2), or a pause ends early; records are never lost or failed by it. Use one shared pool for every node and exclude it from routine `cache:pool:clear`. |
| Chain lost between requests in production | Yes | The container refuses `aeat.environment: production` + an AEAT client + `hash_chain.storage: memory` without a custom repository. |
| Denial of service (slow AEAT, huge payloads) | Yes | `aeat.timeout` (5–120 s, default 30) bounds `CURLOPT_TIMEOUT` and `CURLOPT_CONNECTTIMEOUT`; keep AEAT timeout < PHP `max_execution_time` < proxy timeout ([DEMO-FRANKENPHP](DEMO-FRANKENPHP.md)). |
| XSS through Twig output | Low | `verifactu_qr_data_uri()` is marked safe but only returns `data:image/png;base64,…` built by the bundle; `verifactu_qr_url()` and `verifactu_legend()` are auto-escaped by Twig. |
| CSRF / authorisation bypass | Not applicable | No HTTP endpoints, forms or routes. Hosts that expose invoice creation must protect their own routes. |
| Deserialization of untrusted data | No | No `unserialize()`; value objects are built from typed constructors. |
| Path traversal | Low | The only file paths are the certificate path from configuration (operator) and the shipped XSD files. |
| Command injection | No | No subprocess or shell execution. |
| Record signed or sent with another issuer's certificate (multi-issuer host, tenant mix-up) | Yes (1.11, issuer registry) | The registry refuses unregistered NIFs; the SOAP client and the signer check that the certificate subject (serialNumber, organizationIdentifier, UID, common-name NIF tokens with valid check characters) identifies the issuer or its declared certificate holder, and refuse otherwise before signing or transmitting (`IssuerCertificateMismatchException`, message without NIFs). The holder is the organizationIdentifier (and the commonName `(R: …)` entity) when present, else the person's serialNumber / UID, else the commonName tokens; a representative's own NIF counts only when the profile names it as `certificateHolderNif`; prefixes `IDCES-`, `VATES-`, `ES` only. This is a subject identity check only: **no CA, validity period or trust-chain check** is done by the bundle (the AEAT does it on the TLS handshake). With `submitToAeat: true` the certificate is checked before the record is chained, by clients that implement `Client\IssuerCertificateCheckInterface` (the bundle's SOAP client does; a host client that does not is checked only when it sends). Known edges: a commonName `(R: X)` counts next to the organizationIdentifier even when X differs from it; every organizationIdentifier value of the subject counts; a person named in `certificateHolderNif` passes with any certificate of theirs; a certificate with neither an organizationIdentifier nor a serialNumber / UID falls back to the commonName, and one without any NIF is refused. Without a registry the host's certificate provider stays the authorization point, as before. |
| Recipient personal data in logs, events, stored errors or exception messages | Yes (AEAT and libxml echo field values) | `RecipientRedactor` (1.11) replaces every recipient name, NIF and foreign id with `[redacted]`, tolerating letter case, collapsed or removed whitespace, stripped or combining (NFD) accents, soft hyphens, character references (`&#233;`, `&#39;`) and truncation of long values, and failing closed (the whole text redacted) if a pattern cannot run; a raw body cut inside one of those elements, or malformed with a nested, mismatched or self-closing tag of those elements, is redacted to its end, and an element of any size is redacted in place (1.11.1); values that fold to fewer than 3 characters are ignored; values rewritten with other separators or in another order, and SOAP `<detail>` elements, are not covered; in AEAT error texts (single and batch answers, line descriptions; in raw bodies only inside DescripcionErrorRegistro and faultstring, so statuses and codes stay) and XSD errors before they are logged, stored, dispatched or returned; a canary test checks every output. Events that carry the record itself keep it (their payload). |
| Chain reset / repair by an unauthorised caller | Yes (1.11, `ChainAdministrationInterface`) | Every call asks the host's `ChainAdministrationAccessCheckerInterface` (default: deny all); resets are a compare-and-set under the chain lock; every write and every denial is audited (`CHAIN_ADMINISTERED`) after its commit. The console commands stay operator tools. |
| Cross-request state leaks (FrankenPHP worker) | Low | The in-memory repository is cleared at the start of every main request and on `kernel.reset`; see [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md). |
| Table name collisions in a shared database | Low | `doctrine.table_prefix` namespaces the bundle table (REQ-ORM-002). |

## Mitigations

- **Business rules:** NIF / NIE letters and CIF control characters are checked; issue dates must be real calendar dates (`dd-mm-yyyy`); amounts must match the AEAT format (optional sign, up to 12 integer digits, up to 2 decimals). Invalid UTF-8 in text values is replaced (`ENT_SUBSTITUTE`) instead of producing an empty element. Field lengths are enforced by the XSD validation (enabled by default).
- **Mutable record fields:** `BillingRecord::$previousHash`, `$hash`, `$xml` and `$signedXml` are public and writable (the `with*()` methods return copies). Treat a processed record as read-only; listeners of `BeforeBillingRecordGenerationEvent` may replace the record, listeners of `AfterBillingRecordGeneratedEvent` and of the AEAT submission events receive a copy, so their writes never reach the AEAT, the returned record or the chain head (since 1.4.1).
- **Host transaction:** the chain head is committed by `process()` before the host stores the invoice; store both in one transaction (see [CONFIGURATION.md](CONFIGURATION.md)).
- **Validate, then hash:** `BillingRecordProcessor` validates business rules and (by default) the XSD before the record is chained and stored; do not disable `aeat.validate_xsd` or bypass `AeatBusinessRulesValidator` in production.
- **Strict AEAT success detection:** a submission is successful only when the HTTP status is 2xx and `EstadoRegistro` = `Correcto`; missing status, `AceptadoConErrores`, `Incorrecto`, SOAP faults and non-2xx responses are failures.
- **Dry runs do not advance the chain:** `nowo:verifactu:submit-sandbox` without `--submit` (or with `--dry-run`) never stores a new chain head.
- **Locked read-then-write:** custom repositories should implement `LockableHashChainRepositoryInterface`; without a lock, concurrent requests can fork the chain. SQLite ignores `FOR UPDATE`: use a server database in production.
- **Batch submission:** the submitter refuses to run inside a database transaction, sends outside any transaction, counts an attempt right before transmission and commits the answers before dispatching events; an AEAT duplicate is never reported as accepted without a `DuplicateConfirmationInterface` confirming the Huella. Stateless in FrankenPHP worker mode (kernel reset off): everything is read again from the record store and the flow control store on every call.
- **Safe defaults:** `aeat.environment: sandbox`, `hash_chain.storage: memory` (non-persistent, warns outside debug), `validate_xsd: true`, no certificate configured → `NullAeatSubmissionClient` (never contacts the AEAT).

## Secrets and cryptography

- **Certificates and passwords** come from configuration backed by environment variables (`AEAT_CERT_PATH`, `AEAT_CERT_PASSWORD`) or Symfony secrets; never commit certificate files or passwords. Restrict certificate file permissions (e.g. `0600`) and rotate them before expiry.
- Certificate passwords are `#[\SensitiveParameter]` in `CertificateLoader`, `CurlSoapTransport::send()`, `SoapAeatSubmissionClient` and `XadesBillingRecordSigner`, so they are redacted from stack traces; the loaded key material never carries the password. Configure `certificate_password: '%env(AEAT_CERT_PASSWORD)%'`; `scripts/aeat-sandbox-submit.php` reads `AEAT_CERT_PASSWORD` and warns when `--cert-password` is used (visible in the process list).
- **PEM certificates:** a `.pem` file must contain the private key (optionally encrypted) and its certificate; the loader exports the private key and the first certificate separately and refuses a file without a certificate or with a certificate that does not match the key.
- **Hash chain:** SHA-256 over the AEAT-defined fields (validated against the official AEAT vectors); the hash is integrity evidence, not a secret.
- **Signing:** private keys are loaded in memory only while signing. **Known limitation:** `XadesBillingRecordSigner` emits a plain enveloped XML-DSig signature (RSA-SHA256, exclusive C14N), not full XAdES (no `QualifyingProperties` / `SignedProperties`), so No-Veri*Factu records signed by the bundle do not yet meet the AEAT XAdES requirement. Provide your own `BillingRecordSignerInterface` if you need XAdES today.
- No secrets are hard-coded; test fixtures use throwaway certificates and placeholder passwords, PEM tests generate their keys at runtime, and `tests/`, `demo/`, `scripts/` and tooling are `export-ignore`d from dist archives.

## Logging

- The bundle logs through an optional PSR-3 `LoggerInterface` only: `InMemoryHashChainRepository` logs a warning with the issuer NIF only when the non-persistent storage is used outside debug.
- It never logs certificate passwords, private keys, certificate contents or SOAP payloads, and (1.11) never the
  recipients' names, NIFs or foreign ids: AEAT error texts and XSD errors are redacted (`RecipientRedactor`) before
  they are logged, stored, dispatched or returned. The AEAT raw response is returned to the caller (`raw_response`) and is not logged by the bundle; hosts that log it must treat it as containing personal and tax data (NIF, names, amounts).
- Console commands print validation errors and AEAT error messages to the operator only.

## Dependencies and updates

- Runtime dependencies: Symfony components, `robrichards/xmlseclibs` (XML-DSig), `endroid/qr-code`, `ext-openssl` / `ext-curl` / `ext-dom`; Doctrine ORM / DoctrineBundle are optional.
- CI runs `composer audit` and Dependabot (Composer + GitHub Actions) proposes updates weekly; Critical / High advisories are fixed in a patch release.
- Host applications should run `composer audit` and keep OpenSSL / libxml / cURL patched on the host.

## Permissions and exposure

- **HTTP:** none — the bundle registers no routes or controllers.
- **CLI:** restrict who can run console commands in production. What each command writes:

  | Command | Sends to the AEAT | Writes |
  |---------|-------------------|--------|
  | `validate-record`, `verify-hash`, `verify-chain` | No | Nothing (read-only) |
  | `submit-sandbox` | Only with `--submit` (a real record, to the configured environment) | With `--submit`: the chain head (`verifactu_hash_chain`) and, with a record store, the record |
  | `reset-chain` | No | Deletes the issuer's chain head (`verifactu_hash_chain`); asks for confirmation unless `--force` |
  | `submit-pending` | Yes: the stored waiting records of the issuer(s), to each record's environment | Submission state, attempts, errors and AEAT CSV of the records (`verifactu_billing_record`); the flow control store; `--fail`, `--resolve`, `--retry-failed` change one issuer's stored states by hand and send nothing |

- **Messenger:** the `SubmitPendingBillingRecords` handler sends like `submit-pending` (without the manual options) and dispatches itself again with a delay; only the host dispatches the first message.
- **Database:** the bundle tables (`verifactu_hash_chain` and, with a record store, `verifactu_billing_record`, optionally prefixed) are written; grant the application user the minimum privileges and audit changes to them. The record store is integrity-relevant: its XML is what the batch submitter sends and its states are the fiscal status of each record.
- **Cache:** the flow control pool holds the AEAT wait, the pauses and the alert markers; share it between nodes and do not let untrusted code write to it.
- **Network:** outbound HTTPS to the official AEAT endpoints only, and only when a certificate is configured.

## Release security checklist (12.4.1)

Before tagging a release, confirm:

| Item | Notes |
|------|--------|
| **SECURITY.md** | This document is current and linked from the README where applicable. |
| **`.gitignore` and `.env`** | `.env` and local env files are ignored; no committed secrets. |
| **No secrets in repo** | No API keys, passwords, certificate files, or tokens in tracked files. |
| **Recipe / Flex** | Default recipe or installer templates do not ship production secrets. |
| **Input / output** | Inputs validated; XSD enforced when enabled; Twig outputs escaped where user-controlled. |
| **Dependencies** | `composer audit` run; issues triaged. |
| **Logging** | Logs do not print certificate passwords, private keys, or full SOAP payloads with PII unnecessarily. |
| **Cryptography** | Certificates from secure config; never hardcoded. |
| **Permissions / exposure** | AEAT submission routes and CLI commands documented; production roles configured. |
| **Limits / DoS** | SOAP `timeout` configured; hierarchy AEAT op &lt; PHP &lt; Caddy write (see DEMO-FRANKENPHP); avoid unbounded XML processing on untrusted input. |
| **AI security audit (REQ-SEC-004)** | Pass recorded in monorepo `BUNDLES_SECURITY_ANALYSIS.md`. |

Record confirmation in the release PR or tag notes.

## AI security audit (REQ-SEC-004)

| Field | Value |
|-------|--------|
| Date | 2026-10-30 |
| Method | Independent static AI security review of `main` 9efb999 (1.3.0) |
| Grade | **Pass (good)** |
| Overall risk | **Low** |
| Open Critical / High / Medium | None |
| Low | L1 PEM loader returned the public key and the whole PEM file; L2 `submit-sandbox --submit` only warned outside the sandbox; L3 production + SOAP client + memory storage was accepted; L4 tests / demos / tooling shipped in dist archives → **Fixed in the next release** |
| Notes | Info items addressed: CIF check digit, calendar dates, strict AEAT amounts, `ENT_SUBSTITUTE`, `table_prefix` regex anchored with `D`, `#[SensitiveParameter]` on every certificate password, explicit cURL TLS policy (HTTPS only, no redirects, peer/host verification, response size cap), demo bound to 127.0.0.1 with masked NIF logs, `twig/twig` ≥ 3.19, host transaction and `BillingRecord` mutability documented |
| Record | Monorepo `BUNDLES_SECURITY_ANALYSIS.md`, Appendix BI |
