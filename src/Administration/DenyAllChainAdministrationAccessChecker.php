<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Administration;

/**
 * Default access checker of chain administration: denies every action (fail closed). A host enables chain
 * administration by aliasing its own checker (`nowo_verifactu.chain_administration.access_checker`).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class DenyAllChainAdministrationAccessChecker implements ChainAdministrationAccessCheckerInterface
{
    /**
     * Always false.
     */
    public function isGranted(string $action, string $issuerNif): bool
    {
        return false;
    }
}
