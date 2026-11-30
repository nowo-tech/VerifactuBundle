<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Provider;

use Nowo\VerifactuBundle\Model\IssuerProfile;

/**
 * The issuers a multi-issuer host registers (1.11), selected per issuer NIF: name, AEAT environment, NumeroInstalacion
 * and the NIF the AEAT certificate must identify.
 *
 * Optional: without it (the default, `providers.issuer_registry: null`) the bundle behaves exactly as before, with one
 * issuer, one environment and one certificate configuration. With it, every record is resolved by its own issuer NIF
 * on every call (processor, SOAP client, signer), never at container build: a record whose NIF the registry does not
 * know is refused, its environment is the profile's (each issuer keeps its own hash chain, in its own environment),
 * and the certificate CertificateProviderInterface returns for that NIF must identify
 * IssuerProfile::expectedCertificateHolder(), or nothing is signed or sent.
 *
 * Return null for an unknown NIF; never a profile of another NIF (the bundle refuses it). The registry is also an
 * authorization point: return a profile only when the current tenant may issue for that NIF. Do not cache profiles in
 * the service across requests (FrankenPHP worker mode); the certificate and its password are not part of the profile.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
interface IssuerRegistryInterface
{
    /**
     * The profile of the issuer NIF (trimmed, upper-case), or null when the host does not register it.
     */
    public function getIssuerProfile(string $issuerNif): ?IssuerProfile;
}
