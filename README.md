# VerifactuBundle

[![CI](https://github.com/nowo-tech/VerifactuBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/VerifactuBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/verifactu-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/verifactu-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/verifactu-bundle.svg)](https://packagist.org/packages/nowo-tech/verifactu-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-6.4%20%7C%207.0%2B%20%7C%207.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/VerifactuBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/VerifactuBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Give it a star on GitHub! It helps us maintain and improve the project.

**Symfony bundle for Spanish Veri*Factu compliance (RD 1007/2023)** — SHA-256 hash chains, billing record XML, AEAT QR codes, validation, and submission hooks for SIF-compatible invoicing systems.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**, including when the kernel is **not** reset between requests (`reset_kernel` / `services_resetter` off). See [docs/FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md).

## Features

- ✅ **Hash chain (SHA-256)**: AEAT-compliant fingerprint calculation and encadenamiento
- ✅ **Billing record XML**: Registro de facturación generation (Alta / Anulación)
- ✅ **QR codes**: ISO/IEC 18004 QR with AEAT verification URL and mandatory legend
- ✅ **Business rules validation**: NIF/CIF/NIE, dates, amounts, invoice types
- ✅ **Symfony events**: Before/after generation and AEAT submission hooks
- ✅ **Console commands**: Validate records and verify hashes from CLI
- ✅ **Twig helpers**: `verifactu_qr_data_uri`, `verifactu_qr_url`, `verifactu_legend`
- ✅ **Pluggable storage**: `HashChainRepositoryInterface` with in-memory and Doctrine backends
- ✅ **Record log and read port**: optional record store plus `BillingRecordQueryInterface` (paged, filtered lists, counts, lookup by invoice) returning read-only views; bundle entities mapped by attributes, the shipped XML, or by your own mapping on any entity manager (`doctrine.register_mapping: false`)
- ✅ **Several issuers**: optional issuer registry (one profile per NIF: name, AEAT environment, NumeroInstalacion, certificate holder), independent chains per NIF, wrong-issuer certificates refused, recargo de equivalencia, chain administration port with host access checker and audit events, recipient data redacted from logs and errors
- ✅ **AEAT SOAP client**: mTLS submission to sandbox/production with client certificate
- ✅ **Batch submission**: up to 1000 stored records per AEAT request in chain order, per-record answers, AEAT wait time (TiempoEsperaEnvio), idempotent retries, after-commit events, Messenger message and `nowo:verifactu:submit-pending`
- ⚠️ **Record signing**: No-Veri*Factu modalidad with PKCS#12/PEM certificates — currently a plain enveloped XML-DSig signature, **not full XAdES** (see [CONFIGURATION.md](docs/CONFIGURATION.md#xades-signing-no-verifactu))
- ✅ **XSD validation**: Official AEAT schemas shipped with the bundle
- ✅ **Nowo integration**: `InvoiceDraft` + `InvoiceToBillingRecordMapper` for ERP adoption
- ✅ **Sandbox CLI**: `nowo:verifactu:submit-sandbox` smoke-test command
- ✅ **Veri*Factu and No-Veri*Factu modes**: Configuration-driven behaviour
- ✅ **i18n**: Validation messages in 7 locales (en, es, it, fr, pt, de, nl)

## Installation

```bash
composer require nowo-tech/verifactu-bundle
```

Register the bundle in `config/bundles.php`:

```php
<?php

return [
    // ...
    Nowo\VerifactuBundle\NowoVerifactuBundle::class => ['all' => true],
];
```

## Usage

See [docs/USAGE.md](docs/USAGE.md) for the full API. Quick example:

```php
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Service\BillingRecordProcessor;

/** @var BillingRecordProcessor $processor */
$processor = $container->get('nowo_verifactu.service.billing_record_processor');

$result = $processor->process(new BillingRecord(
    RecordType::Alta,
    issuerNif: '89890001K',
    invoiceSeriesNumber: 'FAC-2026-001',
    issueDate: '09-07-2026',
    invoiceType: 'F1',
    totalTaxAmount: '21.00',
    totalAmount: '121.00',
    generatedAt: '2026-07-09T16:00:00+02:00',
), submitToAeat: true);

if ([] === $result['errors']) {
    echo $result['record']->hash;
    echo $result['record']->xml;
}
```

## Demo

Symfony 8 demo with FrankenPHP:

```bash
make -C demo/symfony8 up
# Open http://localhost:8010
```

See [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md) for worker mode and AEAT SOAP timeout hierarchy.

This bundle is **FrankenPHP worker mode friendly** when AEAT SOAP timeouts stay below PHP and reverse-proxy write deadlines (**REQ-RUNTIME-001**).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)
- [AEAT sandbox testing](docs/SANDBOX.md)
- [Nowo integration guide](docs/INTEGRATION-NOWO.md)
- [FrankenPHP demo](docs/DEMO-FRANKENPHP.md)
- [FrankenPHP worker mode audit](docs/FRANKENPHP-WORKER-AUDIT.md)
- [Concurrency (REQ-RUNTIME-003)](docs/CONCURRENCY.md)

## Tests and coverage

| Stack | Coverage | How to run |
| --- | --- | --- |
| PHP | **100%** lines (`src/`) | `make test-coverage` / `composer test-coverage` |
| TypeScript / JavaScript | N/A | — |
| Python | N/A | — |

CI enforces PHP coverage at **100%** (Clover elements / line gate via `.scripts/coverage-check-100.php`).

```bash
make up && make install && make test
make test-coverage
make release-check
```

## License

This bundle is released under the [MIT License](LICENSE).

## Author

Created by [Nowo.tech](https://nowo.tech)
