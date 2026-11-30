<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\MultiIssuer;

use ArrayObject;
use LogicException;
use Nowo\VerifactuBundle\Exception\ChainTransactionLostException;
use Nowo\VerifactuBundle\Exception\RetryableUnitExceptionInterface;
use Nowo\VerifactuBundle\Exception\SubmittedRecordNotCommittedException;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\RecordingAeatSubmissionClient;
use Nowo\VerifactuBundle\Tests\Support\TransactionStateHashChainRepository;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * 1.11: ChainTransactionLostException is a retryable unit failure (RetryableUnitExceptionInterface): it is thrown only
 * before anything reaches the AEAT and while nothing of the unit can commit, so a host retry policy that rolls back and
 * replays the whole unit chains and sends the record exactly once.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class RetryableChainTransactionLostTest extends TestCase
{
    public function testItIsMarkedRetryableAndFoundAlongThePreviousChain(): void
    {
        $lost = new ChainTransactionLostException(new RuntimeException('deadlock'));

        self::assertContains(RetryableUnitExceptionInterface::class, class_implements($lost));
        self::assertSame($lost, ChainTransactionLostException::find($lost));
        self::assertSame($lost, ChainTransactionLostException::find(new LogicException('NoActiveTransaction', 0, $lost)));
        self::assertNull(ChainTransactionLostException::find(new RuntimeException('other')));
        // Never retryable: the AEAT already holds the record.
        self::assertNotContains(RetryableUnitExceptionInterface::class, class_implements(SubmittedRecordNotCommittedException::class));
    }

    public function testHostRetryPolicyReplaysTheUnitAndSendsOnce(): void
    {
        // Inside the host's transaction; the head check before the AEAT request finds the head gone on the first try.
        $repository = new TransactionStateHashChainRepository(true, [1]);
        $client     = new RecordingAeatSubmissionClient(new ArrayObject());
        $processor  = MultiIssuerFixtures::processor($repository, client: $client);
        $record     = MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'T-1');

        $attempts = 0;
        $result   = null;
        while ($result === null) {
            ++$attempts;
            $snapshot = $repository->getLastState(TwoIssuerRegistry::ISSUER_A);
            try {
                $result = $processor->process($record, submitToAeat: true);
            } catch (Throwable $failure) {
                // A generic host retry policy: only the bundle's retryable marker, at most 3 attempts.
                if (!$failure instanceof RetryableUnitExceptionInterface || $attempts >= 3) {
                    throw $failure;
                }
                self::assertSame([], $client->sent, 'Nothing reaches the AEAT before a retryable failure.');
                // The database rolled the unit back: the head written by the failed attempt is gone.
                $snapshot === null ? $repository->reset(TwoIssuerRegistry::ISSUER_A) : $repository->storeLastState($snapshot);
            }
        }

        self::assertSame(2, $attempts);
        self::assertCount(1, $client->sent);
        self::assertSame($result['record']->hash, $client->sent[0]['hash']);
        self::assertNull($result['record']->previousHash, 'The replay chains onto the head before the lost attempt, once.');
        self::assertSame($result['record']->hash, $repository->getLastState(TwoIssuerRegistry::ISSUER_A)?->hash);
    }
}
