<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Provider;

use Nowo\VerifactuBundle\Model\IssuerProfile;

/**
 * An issuer registry over a fixed list of profiles (tests, or hosts that declare their issuers as a service argument).
 * Immutable: nothing is kept between calls but the list it was built with.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class InMemoryIssuerRegistry implements IssuerRegistryInterface
{
    /** @var array<string, IssuerProfile> */
    private readonly array $profiles;

    /**
     * Receives the profiles (one per NIF; a later profile of the same NIF replaces an earlier one).
     *
     * @param iterable<IssuerProfile> $profiles
     */
    public function __construct(iterable $profiles = [])
    {
        $byNif = [];
        foreach ($profiles as $profile) {
            $byNif[$profile->normalizedNif()] = $profile;
        }
        $this->profiles = $byNif;
    }

    /**
     * The profile registered for the NIF, or null.
     */
    public function getIssuerProfile(string $issuerNif): ?IssuerProfile
    {
        return $this->profiles[strtoupper(trim($issuerNif))] ?? null;
    }
}
