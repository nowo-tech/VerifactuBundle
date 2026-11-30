<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Administration;

/**
 * Host access-checker port of chain administration (1.11): decides whether the current caller (user, tenant, operator)
 * may run an action on an issuer's chain. Asked on every ChainAdministrationInterface call, before anything is read or
 * written; a denial throws ChainAdministrationAccessDeniedException and is audited.
 *
 * The default (DenyAllChainAdministrationAccessChecker) denies everything: alias your own implementation with
 * `nowo_verifactu.chain_administration.access_checker`. The console commands (reset-chain, verify-chain,
 * submit-pending) are operator tools and do not go through it, as before.
 *
 * Stateless: keep no caller between calls (FrankenPHP worker mode).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
interface ChainAdministrationAccessCheckerInterface
{
    /** Read the chain head of an issuer. */
    public const ACTION_INSPECT = 'inspect';

    /** Walk and verify the stored chain of an issuer. */
    public const ACTION_VERIFY = 'verify';

    /** Reset the chain head of an issuer (the next record starts a new chain). */
    public const ACTION_RESET = 'reset';

    /** Store a record the AEAT received but whose head did not commit (SubmittedRecordNotCommittedException). */
    public const ACTION_REPAIR = 'repair';

    /** Every action, for settings screens and role maps. */
    public const ACTIONS = [self::ACTION_INSPECT, self::ACTION_VERIFY, self::ACTION_RESET, self::ACTION_REPAIR];

    /**
     * Whether the current caller may run the action on the issuer's chain ($issuerNif trimmed, upper-case).
     */
    public function isGranted(string $action, string $issuerNif): bool;
}
