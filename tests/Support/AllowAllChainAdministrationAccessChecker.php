<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Support;

use Nowo\VerifactuBundle\Administration\ChainAdministrationAccessCheckerInterface;

/**
 * Grants every chain administration action (container tests only).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class AllowAllChainAdministrationAccessChecker implements ChainAdministrationAccessCheckerInterface
{
    public function isGranted(string $action, string $issuerNif): bool
    {
        return true;
    }
}
