<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Exception;

use Throwable;

/**
 * Marks a bundle exception after which the host's WHOLE unit of work may be retried automatically (1.11).
 *
 * Guarantee, per process() call (ZFS-L2): the call that throws it sent nothing to the AEAT, and nothing of the host's
 * transaction can commit (the database rolled it back, or it is aborted and must be rolled back). It says nothing about
 * EARLIER calls of the same unit: a unit that already ran `process(..., submitToAeat: true)` has sent that record, and
 * replaying the unit sends it again. A unit is therefore replay-safe only when none of its process() calls uses
 * `submitToAeat: true` (chain in the unit, send afterwards with the batch submitter). Then a retry policy that rolls
 * back (when `$connection->isTransactionActive()`) and runs the unit again from its beginning (transaction, the host's
 * own writes, process()) chains each record once. Retry the unit, never process() alone.
 *
 * Implemented by ChainTransactionLostException. Never by SubmittedRecordNotCommittedException (the AEAT holds the
 * record: a retry would send a second one). doctrine/dbal is not a hard dependency of the bundle, so this is the
 * bundle's own marker, not DBAL's RetryableException: a host retry policy checks `instanceof
 * RetryableUnitExceptionInterface` along getPrevious() (or uses ChainTransactionLostException::find()).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
interface RetryableUnitExceptionInterface extends Throwable
{
}
