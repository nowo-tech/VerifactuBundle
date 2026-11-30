<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Model;

/**
 * One issuer NIF registered by a multi-issuer host (1.11): its name, the AEAT environment its records are chained and
 * sent for, an optional NumeroInstalacion, and the NIF the AEAT certificate of this issuer must identify.
 *
 * Returned by Provider\IssuerRegistryInterface for a record's issuer NIF. Holds no secret: the certificate itself
 * keeps coming from Certificate\CertificateProviderInterface, per NIF, and is checked against
 * expectedCertificateHolder() before it is used.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class IssuerProfile
{
    /**
     * Creates the profile.
     *
     * @param string|null $installationNumber NumeroInstalacion of this issuer (null = the software identity's)
     * @param string|null $certificateHolderNif the NIF the certificate must identify when it is not the issuer's own
     *                                          (a representative's certificate); null = the issuer NIF
     */
    public function __construct(
        public readonly string $nif,
        public readonly string $name,
        public readonly AeatEnvironment $environment,
        public readonly ?string $installationNumber = null,
        public readonly ?string $certificateHolderNif = null,
    ) {
    }

    /**
     * The issuer NIF as every key of the bundle stores it (trimmed, upper-case).
     */
    public function normalizedNif(): string
    {
        return strtoupper(trim($this->nif));
    }

    /**
     * The NIF the AEAT certificate of this issuer must identify (trimmed, upper-case).
     */
    public function expectedCertificateHolder(): string
    {
        $holder = strtoupper(trim((string) $this->certificateHolderNif));

        return $holder !== '' ? $holder : $this->normalizedNif();
    }

    /**
     * The issuer identity (NIF and name) of this profile.
     */
    public function toIssuerIdentity(): IssuerIdentity
    {
        return new IssuerIdentity($this->normalizedNif(), $this->name);
    }
}
