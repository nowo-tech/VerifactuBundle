# Feature Specification: VerifactuBundle baseline (production AEAT compliance)

**Feature Branch**: `001-baseline`  
**Created**: 2026-07-09  
**Status**: Active  
**Last updated**: 2026-12-30

**Related docs**: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md), [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/USAGE.md`](../../docs/USAGE.md), [`docs/SANDBOX.md`](../../docs/SANDBOX.md), [`docs/INTEGRATION-NOWO.md`](../../docs/INTEGRATION-NOWO.md), [`docs/FRANKENPHP-WORKER-AUDIT.md`](../../docs/FRANKENPHP-WORKER-AUDIT.md)  
**Code inventory**: [`code-inventory.md`](code-inventory.md)

---

## Summary

**Package**: `nowo-tech/verifactu-bundle`  
**Configuration root**: `nowo_verifactu`

Symfony bundle for Spanish Veri*Factu (RD 1007/2023): SHA-256 hash chains, billing record XML (Alta/Anulación), XSD validation, XAdES signing, AEAT SOAP submission, QR codes, and Nowo ERP integration hooks.


## Notes / release sync

- **2026-09-25 (v1.0.9):** FrankenPHP worker mode with kernel not reset between requests (scenario B): request-scoped in-memory hash chain, Doctrine fresh reads + closed EntityManager recovery, XsdValidator libxml restore, `hash_chain.repository` aliases `HashChainRepositoryInterface`. See [`docs/FRANKENPHP-WORKER-AUDIT.md`](../../docs/FRANKENPHP-WORKER-AUDIT.md).
- **2026-09-03 (v1.0.8):** FrankenPHP/PHPStan static-state fix; CI matrix drops PHP 8.1; demo FrankenPHP image includes `pdo_mysql`.

---

## User Scenarios

### US-01 — Hash chain compliance (P1)

**Given** a valid `BillingRecord`, **When** `HashChainGenerator::computeHash()` runs, **Then** the SHA-256 fingerprint matches AEAT field order and test vectors.

### US-02 — XML generation (P1)

**Given** a record with computed hash, **When** `BillingRecordXmlGenerator::generate()` runs, **Then** XML contains mandatory AEAT nodes and passes official XSD validation.

### US-03 — QR on invoices (P2)

**Given** a processed record, **When** Twig helpers or `QrCodeGenerator` run, **Then** a scannable QR with AEAT URL and legend is produced.

### US-04 — AEAT SOAP submission (P1)

**Given** a configured client certificate, **When** `SoapAeatSubmissionClient::submit()` runs, **Then** the record is sent via mTLS SOAP to AEAT sandbox/production.

### US-05 — Persistent hash chain (P1)

**Given** `hash_chain.storage: doctrine`, **When** multiple records are processed, **Then** encadenamiento survives container restarts.

### US-06 — No-Veri*Factu XAdES (P2)

**Given** `mode: no_verifactu` and a certificate, **When** a record is processed, **Then** signed XML is produced.

### US-07 — Nowo ERP adoption (P2)

**Given** an `InvoiceDraft`, **When** `InvoiceToBillingRecordMapper::map()` runs, **Then** a `BillingRecord` is ready for `BillingRecordProcessor`.

### US-08 — Sandbox smoke test (P3)

**Given** CLI access, **When** `nowo:verifactu:submit-sandbox --dry-run` runs, **Then** hash/XML are generated without AEAT credentials.

---

## Requirements

### Bundle & configuration

- **FR-BUNDLE-001**: Bundle MUST expose alias `nowo_verifactu`.
- **FR-CFG-001**: Config MUST support `mode`, `issuer`, `software`, `installation`, `hash_chain`, `aeat`, `qr`.
- **FR-CFG-002**: Extension MUST load services, publish parameters, and prepend Doctrine mapping when applicable.

### Hash & XML

- **FR-HASH-001**: `HashChainGenerator` MUST build Alta and Anulación input strings per AEAT order.
- **FR-HASH-002**: Hash MUST be uppercase SHA-256 hex (64 chars).
- **FR-XML-001**: `BillingRecordXmlGenerator` MUST produce RegistroAlta/Anulacion XML with official field names.
- **FR-XML-003**: `CodeNormalizer` MUST be the one place that trims and upper-cases TipoFactura and TipoRectificativa, so validator, XML generator and hash chain read a record the same way.
- **FR-XSD-001**: `XsdValidator` MUST validate against bundled AEAT XSD schemas.
- **FR-XSD-002**: `XsdValidator` MUST restore the previous `libxml_use_internal_errors()` value after every validation (worker-safe).

### FrankenPHP worker mode

- **FR-WORKER-001**: Default in-memory hash-chain storage MUST be request-scoped (cleared on every main `kernel.request` and on `kernel.reset`) so workers without `services_resetter` never build per-worker chains.
- **FR-WORKER-002**: `DoctrineHashChainRepository` MUST read the last state fresh from the database (not a stale identity map), detach managed entities after use, and reset a closed EntityManager before the next call.
- **FR-WORKER-003**: When `hash_chain.repository` is set, the extension MUST alias both `nowo_verifactu.hash_chain_repository` and `HashChainRepositoryInterface` to that service.

### Validation & QR

- **FR-VAL-001**: `AeatBusinessRulesValidator` MUST validate NIF, dates, amounts, invoice type.
- **FR-VAL-003** (1.12): `TaxAmountCalculator` MUST compute `round_half_up(base × rate / 100, 2)` in integer cents, never through float, with the same result with and without bcmath; a value that is not an AEAT amount or percentage gives no result.
- **FR-VAL-002**: `SpanishTaxIdValidator` MUST accept valid NIF/NIE/CIF formats.
- **FR-QR-001**: `QrUrlBuilder` MUST build sandbox/production AEAT URLs.
- **FR-QR-002**: `QrCodeGenerator` MUST produce PNG/data URI at configured size.

### Processing & integration

- **FR-PROC-001**: `BillingRecordProcessor` MUST chain hashes via `HashChainRepositoryInterface`.
- **FR-PROC-002**: Processor MUST dispatch before/after generation events.
- **FR-INT-001**: `InvoiceToBillingRecordMapper` MUST map `InvoiceDraft` to `BillingRecord`.
- **FR-STORE-001**: `DoctrineHashChainRepository` MUST persist hash chain state per issuer NIF.

### AEAT client & signing

- **FR-CLIENT-001**: `AeatSubmissionClientInterface` MUST be replaceable.
- **FR-CLIENT-002**: `SoapAeatSubmissionClient` MUST submit via SOAP 1.1 + mTLS.
- **FR-SIGN-001**: `XadesBillingRecordSigner` MUST sign records with PKCS#12/PEM certificates.
- **FR-CERT-001**: `CertificateLoader` MUST load PKCS#12 and PEM material.

### Runtime providers, record log & batch submission

- **FR-PROV-001**: Issuer, software identity and AEAT environment MUST come from runtime providers (`IssuerProviderInterface`, `SoftwareIdentityProviderInterface`, `AeatEnvironmentProviderInterface`; config-backed defaults) read per record, never at container build; only `sandbox` / `production` exist (`AeatEnvironment`).
- **FR-CERT-002**: The client certificate MUST come from `CertificateProviderInterface` per issuer NIF (default `ConfigCertificateProvider`); transports that take certificate contents avoid temporary files (`TemporaryCertificateFile` only as a fallback).
- **FR-STORE-002**: The optional record log (`BillingRecordStoreInterface`, Doctrine or in-memory) MUST keep every chained record per issuer in chain order with its submission state; bundle rows are written through DBAL (`DbalRowWriter`), never by flushing the host entity manager.
- **FR-STORE-003**: The record list read port (`BillingRecordQueryInterface`, 1.10) MUST list, count and look up stored records of one issuer NIF as read-only views (`BillingRecordView`, no XML, no entity) filtered and ordered by `BillingRecordCriteria` / `BillingRecordSort`, never return another issuer's records, match invoice numbers byte for byte, write / lock / flush nothing and keep no state between calls; `DoctrineBillingRecordQuery` (array-hydrated DQL) and `StoreBackedBillingRecordQuery` (any `BillingRecordStoreInterface`) implement it, sharing `BillingRecordQueryPaging` argument checks, and `record_store.query` replaces it.
- **FR-BATCH-001**: `BillingRecordBatchSubmitter` MUST send stored records of one issuer in chain order, up to 1000 per SuministroLR request, store each AEAT answer, split refused batches and confirm duplicates.
- **FR-BATCH-002**: `RecordSubmittedEvent` / `RecordSubmissionFailedEvent` MUST be dispatched once per record only after its outcome is committed in the record log; `IssuerSubmissionPausedEvent` once per pause and `IssuerSubmissionStalledEvent` when the AEAT gave no answer to two submissions in a row.
- **FR-BATCH-003**: With symfony/messenger, `SubmitPendingBillingRecords` + handler MUST send the next batch and schedule the following one.
- **FR-FLOW-001**: AEAT flow control (TiempoEsperaEnvio) MUST be honoured across processes (`FlowControlInterface`, default `CacheFlowControl` on a shared PSR-6 pool).
- **FR-VERIFY-001**: `ChainVerifier` MUST check positions, fingerprints and links of the stored chain of an issuer (`verify-chain`).
- **FR-ISSUER-001** (1.11): With `providers.issuer_registry`, every record MUST be resolved by its own issuer NIF through `IssuerRegistryInterface` (`IssuerProfile`: name, AEAT environment, NumeroInstalacion, certificate holder) on every call; an unregistered NIF, or a profile of another NIF, MUST be refused before anything is chained; each issuer keeps its own chain, lock and environment. Without a registry the single-issuer behaviour MUST be unchanged.
- **FR-CERT-003** (1.11): With an issuer registry, the SOAP client and the signer MUST refuse a certificate whose subject does not identify the issuer or its declared holder (`CertificateHolderVerifier`, `IssuerCertificateMismatchException`) before signing or transmitting, and before chaining a record `process(..., submitToAeat: true)` will send; the holder is the organizationIdentifier when present, a representative's own NIF only when the profile names it.
- **FR-XML-002** (1.11): `TaxBreakdown::$surchargeRate` / `$surchargeAmount` MUST render TipoRecargoEquivalencia / CuotaRecargoEquivalencia in the DetalleDesglose XSD order, only when set, and be validated (both or neither, S1 IVA lines only, formats, strict RE rate per IVA rate).
- **FR-RETRY-001** (1.11): `ChainTransactionLostException` MUST implement `RetryableUnitExceptionInterface` and be thrown only before the failing `process()` call reached the AEAT (a per-call guarantee), so a host may replay a whole unit whose `process()` calls do not use `submitToAeat: true`.
- **FR-ADMIN-001** (1.11): `ChainAdministrationInterface` MUST check `ChainAdministrationAccessCheckerInterface` (default deny) on every call, run resets as a compare-and-set under the chain lock outside any caller transaction, and dispatch `ChainAdministeredEvent` after the commit (denials included).
- **FR-REDACT-001** (1.11): Recipient names, NIFs and foreign ids MUST NOT reach logs, event texts, stored errors, returned errors or exception messages (`RecipientRedactor` over AEAT answers and XSD errors).

### CLI & Twig

- **FR-CLI-001**: Commands: validate-record, verify-hash, submit-sandbox, submit-pending, verify-chain, reset-chain.
- **FR-TWIG-001**: Twig extension with qr_data_uri, qr_url, legend functions.
- **FR-I18N-001**: Seven locale translation files for validation messages.

---

## Success Criteria

- **SC-001**: **141/141** artifacts mapped in [`code-inventory.md`](code-inventory.md).
- **SC-002**: AEAT example hash test vector passes in PHPUnit.
- **SC-003**: PHPUnit + PHPStan pass in CI; coverage target ~100% (minimum 80% enforced in CI).
- **SC-004**: XSD validation passes for generated Alta and Anulación XML in tests.
- **SC-005**: Worker-mode integration tests pass without `services_resetter` (in-memory request scope + Doctrine fresh reads).

---

## Out of scope

- Full ERP / invoicing module
- AEAT Consulta (query) web service
- PDF invoice generation
- Symfony Messenger retry queue (planned)
