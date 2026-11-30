<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Exception;

use RuntimeException;
use Throwable;

/**
 * The database ended the host's whole transaction while the chain lock ran inside it (typically a MySQL / MariaDB
 * deadlock: InnoDB rolls back the entire transaction, so the savepoint of the chain lock no longer exists), or the
 * bundle found the new chain head gone from the host's transaction before an AEAT submission.
 *
 * MySQL / MariaDB ($connectionClosed true): the bundle has closed the connection (DBAL's transaction nesting level is
 * back to 0; the next statement reconnects), so nothing keeps writing outside a transaction. Everything the host did in
 * that transaction is gone: roll back nothing more. PostgreSQL and other platforms ($connectionClosed false): the
 * (aborted) transaction is still open, roll it back. In both cases `if ($connection->isTransactionActive())
 * $connection->rollBack();` is right. Then retry the WHOLE unit of work (open the transaction again, redo the host's
 * writes, call process() again), never process() alone. getPrevious() is the database error (usually a DBAL
 * RetryableException), or null when the head read returned another head.
 *
 * Inside Doctrine's Connection::transactional() on MySQL / MariaDB, its rollBack() finds no open transaction and throws
 * NoActiveTransaction with this exception as its previous one: look for it along getPrevious() (find()).
 *
 * Retryable (1.11, RetryableUnitExceptionInterface), per process() call: the call that throws it sent nothing to the
 * AEAT (after the AEAT request a lost head becomes SubmittedRecordNotCommittedException, never retryable), and nothing
 * of the host's transaction can commit. A unit is replay-safe only when none of its process() calls uses
 * `submitToAeat: true` (an earlier call of the unit would be sent again): chain inside the unit with process($record),
 * and send with the batch submitter, whose claim token and Huella keep a replayed submission from registering twice.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class ChainTransactionLostException extends RuntimeException implements RetryableUnitExceptionInterface
{
    /** Most previous exceptions find() walks (a cycle-safe bound). */
    private const MAX_DEPTH = 32;

    /**
     * Wraps the database error that ended the transaction (null when the head read returned another head).
     *
     * @param bool $connectionClosed whether the bundle closed the connection (MySQL / MariaDB); false when the host's
     *                               transaction is still open and must be rolled back
     */
    public function __construct(?Throwable $previous = null, public readonly bool $connectionClosed = true)
    {
        parent::__construct(
            $connectionClosed
                ? 'The database rolled back your whole transaction while the Veri*Factu chain lock ran inside it; the connection was closed. Restart your unit of work (transaction, your writes and process()), not process() alone.'
                : 'Your transaction can no longer commit the Veri*Factu chain head (the database aborted it). Roll it back and restart your unit of work (transaction, your writes and process()), not process() alone.',
            0,
            $previous,
        );
    }

    /**
     * This exception, found in the failure or along its getPrevious() chain (Connection::transactional() wraps it in
     * NoActiveTransaction on MySQL / MariaDB); null when the failure does not carry it.
     */
    public static function find(Throwable $failure): ?self
    {
        $current = $failure;
        for ($depth = 0; $current instanceof Throwable && $depth < self::MAX_DEPTH; ++$depth) {
            if ($current instanceof self) {
                return $current;
            }
            $current = $current->getPrevious();
        }

        return null;
    }
}
