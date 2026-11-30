<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Administration;

use DateTimeImmutable;
use LogicException;
use Nowo\VerifactuBundle\Event\ChainAdministeredEvent;
use Nowo\VerifactuBundle\Event\VerifactuEvents;
use Nowo\VerifactuBundle\Exception\ChainAdministrationAccessDeniedException;
use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\ChainVerificationResult;
use Nowo\VerifactuBundle\Model\HashChainState;
use Nowo\VerifactuBundle\Repository\HashChainRepositoryInterface;
use Nowo\VerifactuBundle\Repository\LockableHashChainRepositoryInterface;
use Nowo\VerifactuBundle\Repository\TransactionStateAwareInterface;
use Nowo\VerifactuBundle\Service\BillingRecordProcessor;
use Nowo\VerifactuBundle\Service\ChainVerifier;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function hash_equals;
use function strtoupper;
use function trim;

/**
 * Default chain administration (1.11): the access checker, the chain lock, then the audit event after the commit.
 *
 * Stateless: every call reads the chain again (FrankenPHP worker mode).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
#[AsAlias(id: self::SERVICE_NAME, public: true)]
final class ChainAdministration implements ChainAdministrationInterface
{
    public const SERVICE_NAME = 'nowo_verifactu.service.chain_administration';

    /**
     * Receives the chain repository, the processor (repair), the verifier (null without a record store), the access
     * checker and the event dispatcher.
     */
    public function __construct(
        private readonly HashChainRepositoryInterface $hashChainRepository,
        private readonly BillingRecordProcessor $processor,
        private readonly ChainAdministrationAccessCheckerInterface $accessChecker,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ?ChainVerifier $chainVerifier = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function head(string $issuerNif): ?HashChainState
    {
        $nif = $this->granted(ChainAdministrationAccessCheckerInterface::ACTION_INSPECT, $issuerNif);

        return $this->hashChainRepository->getLastState($nif);
    }

    public function verify(string $issuerNif, ?string $anchor = null, AeatEnvironment|string|null $environment = null): ChainVerificationResult
    {
        $nif = $this->granted(ChainAdministrationAccessCheckerInterface::ACTION_VERIFY, $issuerNif);
        if (!$this->chainVerifier instanceof ChainVerifier) {
            throw new LogicException('Verifying a Veri*Factu chain needs a record store (nowo_verifactu.record_store).');
        }

        return $this->chainVerifier->verify($nif, $anchor, $environment);
    }

    public function resetChain(string $issuerNif, string $expectedHeadHash, string $reason = ''): bool
    {
        $nif = $this->granted(ChainAdministrationAccessCheckerInterface::ACTION_RESET, $issuerNif, $reason);
        $this->assertOutsideTransaction();
        $expected  = strtoupper(trim($expectedHeadHash));
        $operation = function (?HashChainState ...$locked) use ($nif, $expected): array {
            $head = $locked === [] ? $this->hashChainRepository->getLastState($nif) : $locked[0];
            $hash = $head instanceof HashChainState ? strtoupper(trim($head->hash)) : null;
            if ($hash === null || $expected === '' || !hash_equals($hash, $expected)) {
                return [false, $hash];
            }
            $this->hashChainRepository->reset($nif);

            return [true, $hash];
        };
        /** @var array{bool, ?string} $outcome */
        $outcome = $this->hashChainRepository instanceof LockableHashChainRepositoryInterface
            ? $this->hashChainRepository->withChainLock($nif, $operation)
            : $operation();
        [$done, $head] = $outcome;

        // After the commit of withChainLock(): the audit never reports a reset that is rolled back.
        $this->audit(ChainAdministrationAccessCheckerInterface::ACTION_RESET, $nif, $done ? ChainAdministeredEvent::OUTCOME_DONE : ChainAdministeredEvent::OUTCOME_REFUSED, $head, $done ? null : $head, $reason);

        return $done;
    }

    public function repairSubmittedRecord(BillingRecord $record, array $submission): bool
    {
        $nif = $this->granted(ChainAdministrationAccessCheckerInterface::ACTION_REPAIR, $record->issuerNif);
        $this->assertOutsideTransaction();
        $before = $this->hashChainRepository->getLastState($nif)?->hash;
        $stored = $this->processor->persistSubmittedRecord($record, $submission);
        $after  = $this->hashChainRepository->getLastState($nif)?->hash;
        $this->audit(ChainAdministrationAccessCheckerInterface::ACTION_REPAIR, $nif, $stored ? ChainAdministeredEvent::OUTCOME_DONE : ChainAdministeredEvent::OUTCOME_REFUSED, $before, $after, '');

        return $stored;
    }

    /**
     * The normalised NIF when the action is granted; audits and throws otherwise.
     *
     * @throws ChainAdministrationAccessDeniedException
     */
    private function granted(string $action, string $issuerNif, string $reason = ''): string
    {
        $nif = strtoupper(trim($issuerNif));
        if ($nif !== '' && $this->accessChecker->isGranted($action, $nif)) {
            return $nif;
        }
        $this->audit($action, $nif, ChainAdministeredEvent::OUTCOME_DENIED, null, null, $reason);

        throw new ChainAdministrationAccessDeniedException($action);
    }

    /**
     * A write inside the caller's transaction would be audited before it commits (and could be rolled back after it).
     */
    private function assertOutsideTransaction(): void
    {
        $repository = $this->hashChainRepository;
        if ($repository instanceof TransactionStateAwareInterface && $repository->isInsideTransaction()) {
            throw new LogicException('Veri*Factu chain administration writes run outside any transaction: their audit event is dispatched after their own commit.');
        }
    }

    /**
     * Dispatches the audit event; a listener failure is logged (class only) and changes nothing.
     */
    private function audit(string $action, string $nif, string $outcome, ?string $headBefore, ?string $headAfter, string $reason): void
    {
        $event = new ChainAdministeredEvent($action, $nif, $outcome, $headBefore, $headAfter, $reason, $this->clock?->now() ?? new DateTimeImmutable());
        try {
            $this->eventDispatcher->dispatch($event, VerifactuEvents::CHAIN_ADMINISTERED);
        } catch (Throwable $exception) {
            $this->logger?->error('A {event} listener failed ({exception_class}); the chain administration result is kept.', [
                'event'           => VerifactuEvents::CHAIN_ADMINISTERED,
                'exception_class' => $exception::class,
            ]);
        }
    }
}
