<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Client;

use Nowo\VerifactuBundle\Exception\IssuerCertificateMismatchException;

/**
 * A submission client that can check, before anything is chained, that the certificate it would use for an issuer is
 * that issuer's (1.11, issuer registry). BillingRecordProcessor asks it before chaining a record that
 * `process(..., submitToAeat: true)` will send, so a wrong certificate never leaves a chained head behind (ZFS-L4).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
interface IssuerCertificateCheckInterface
{
    /**
     * Throws when the issuer is not registered or its certificate does not identify it; does nothing without an issuer
     * registry.
     *
     * @throws IssuerCertificateMismatchException
     */
    public function assertIssuerCertificate(string $issuerNif): void;
}
