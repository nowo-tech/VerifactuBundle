<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Event;

use DateTimeImmutable;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Audit event of chain administration (VerifactuEvents::CHAIN_ADMINISTERED, 1.11): one per reset or repair, done or
 * refused, and one per denied call (any action). Dispatched only after the change committed (the write actions refuse
 * to run inside an open transaction), so a listener never audits a change that is later rolled back. A listener failure
 * is logged (class only) and changes nothing.
 *
 * It carries the action, the issuer NIF, the outcome, the chain head hash before and after, and the operator's reason
 * as given; never a record, a recipient or a certificate.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class ChainAdministeredEvent extends Event
{
    /** The change was made. */
    public const OUTCOME_DONE = 'done';

    /** Nothing was changed: the chain head was not the expected one (reset) or has moved to another record (repair). */
    public const OUTCOME_REFUSED = 'refused';

    /** The access checker denied the call: nothing was read or changed. */
    public const OUTCOME_DENIED = 'denied';

    /**
     * Creates the audit event.
     *
     * @param string $action one of ChainAdministrationAccessCheckerInterface::ACTION_*
     * @param string $outcome one of the OUTCOME_* constants
     */
    public function __construct(
        public readonly string $action,
        public readonly string $issuerNif,
        public readonly string $outcome,
        public readonly ?string $headBefore,
        public readonly ?string $headAfter,
        public readonly string $reason,
        public readonly DateTimeImmutable $occurredAt,
    ) {
    }
}
