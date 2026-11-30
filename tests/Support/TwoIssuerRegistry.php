<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Support;

use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Model\IssuerProfile;
use Nowo\VerifactuBundle\Provider\InMemoryIssuerRegistry;
use Nowo\VerifactuBundle\Provider\IssuerRegistryInterface;

/**
 * Two fake issuers (valid check letters, not real taxpayers): A in the sandbox with its own NumeroInstalacion, B in
 * production. Used by the unit, integration and multi-process tests of the issuer registry (1.11).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class TwoIssuerRegistry implements IssuerRegistryInterface
{
    public const ISSUER_A = '10000001S';
    public const ISSUER_B = '10000002Q';

    private readonly InMemoryIssuerRegistry $inner;

    public function __construct()
    {
        $this->inner = new InMemoryIssuerRegistry([
            new IssuerProfile(self::ISSUER_A, 'Issuer A Test SL', AeatEnvironment::Sandbox, 'A-001'),
            new IssuerProfile(self::ISSUER_B, 'Issuer B Test SL', AeatEnvironment::Production),
        ]);
    }

    public function getIssuerProfile(string $issuerNif): ?IssuerProfile
    {
        return $this->inner->getIssuerProfile($issuerNif);
    }
}
