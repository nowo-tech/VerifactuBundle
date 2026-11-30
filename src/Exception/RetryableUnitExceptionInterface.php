<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Exception;

use Throwable;

/**
 * Marks a bundle exception after which the host's WHOLE unit of work may be retried automatically (1.11).
 *
 * Guarantee: when it is thrown, nothing of the unit committed (the database rolled the host's transaction back, or it
 * is aborted and must be rolled back) and nothing was sent to the AEAT. A retry policy that rolls back (when
 * `$connection->isTransactionActive()`), then runs the unit again from its beginning (transaction, the host's own writes,
 * process()), chains the record once. Retry the unit, never process() alone.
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
