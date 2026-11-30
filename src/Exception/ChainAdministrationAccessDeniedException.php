<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Exception;

use RuntimeException;

/**
 * The chain administration access checker denied the call (1.11): nothing was read or changed. The message names the
 * action only, never the issuer.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class ChainAdministrationAccessDeniedException extends RuntimeException
{
    /**
     * Creates the denial of one action.
     */
    public function __construct(public readonly string $action)
    {
        parent::__construct('Veri*Factu chain administration denied: ' . $action . '.');
    }
}
