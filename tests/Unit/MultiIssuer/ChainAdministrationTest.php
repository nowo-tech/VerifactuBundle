<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\MultiIssuer;

use LogicException;
use Nowo\VerifactuBundle\Administration\ChainAdministration;
use Nowo\VerifactuBundle\Administration\ChainAdministrationAccessCheckerInterface;
use Nowo\VerifactuBundle\Administration\DenyAllChainAdministrationAccessChecker;
use Nowo\VerifactuBundle\Event\ChainAdministeredEvent;
use Nowo\VerifactuBundle\Event\VerifactuEvents;
use Nowo\VerifactuBundle\Exception\ChainAdministrationAccessDeniedException;
use Nowo\VerifactuBundle\Generator\HashChainGenerator;
use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Repository\HashChainRepositoryInterface;
use Nowo\VerifactuBundle\Repository\InMemoryBillingRecordStore;
use Nowo\VerifactuBundle\Repository\InMemoryHashChainRepository;
use Nowo\VerifactuBundle\Service\ChainVerifier;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\RecordingLogger;
use Nowo\VerifactuBundle\Tests\Support\TransactionStateHashChainRepository;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function in_array;

/**
 * 1.11 ChainAdministrationInterface: access through the host checker (deny by default), compare-and-set reset under the
 * chain lock, repair, verification, and the audit event after the commit; one issuer never touches another.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class ChainAdministrationTest extends TestCase
{
    /** @var list<ChainAdministeredEvent> */
    private array $audit = [];

    public function testEverythingIsDeniedByDefaultAndAudited(): void
    {
        $admin = $this->admin(new InMemoryHashChainRepository(), new DenyAllChainAdministrationAccessChecker());

        foreach ([
            ChainAdministrationAccessCheckerInterface::ACTION_INSPECT => static fn () => $admin->head(TwoIssuerRegistry::ISSUER_A),
            ChainAdministrationAccessCheckerInterface::ACTION_VERIFY  => static fn () => $admin->verify(TwoIssuerRegistry::ISSUER_A),
            ChainAdministrationAccessCheckerInterface::ACTION_RESET   => static fn () => $admin->resetChain(TwoIssuerRegistry::ISSUER_A, 'ABC', 'why'),
            ChainAdministrationAccessCheckerInterface::ACTION_REPAIR  => static fn () => $admin->repairSubmittedRecord(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'D-1'), []),
        ] as $action => $call) {
            try {
                $call();
                self::fail('Denied by default.');
            } catch (ChainAdministrationAccessDeniedException $exception) {
                self::assertSame($action, $exception->action);
                self::assertStringNotContainsString(TwoIssuerRegistry::ISSUER_A, $exception->getMessage());
            }
        }
        self::assertSame(ChainAdministrationAccessCheckerInterface::ACTIONS, array_map(static fn (ChainAdministeredEvent $e): string => $e->action, $this->audit));
        self::assertSame([ChainAdministeredEvent::OUTCOME_DENIED], array_values(array_unique(array_map(static fn (ChainAdministeredEvent $e): string => $e->outcome, $this->audit))));
        self::assertSame('why', $this->audit[2]->reason);
    }

    public function testEmptyNifIsDeniedEvenByAGrantingChecker(): void
    {
        $this->expectException(ChainAdministrationAccessDeniedException::class);
        $this->admin(new InMemoryHashChainRepository(), $this->checker())->head('  ');
    }

    public function testInspectVerifyAndCompareAndSetResetPerIssuer(): void
    {
        $heads     = new InMemoryHashChainRepository();
        $store     = new InMemoryBillingRecordStore();
        $processor = MultiIssuerFixtures::processor($heads, store: $store);
        $a         = $processor->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'A-1'))['record'];
        $b         = $processor->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_B, 'B-1'))['record'];
        $admin     = $this->admin($heads, $this->checker([TwoIssuerRegistry::ISSUER_A]), $store);

        self::assertSame($a->hash, $admin->head(' ' . strtolower(TwoIssuerRegistry::ISSUER_A))?->hash);
        self::assertTrue($admin->verify(TwoIssuerRegistry::ISSUER_A)->isValid());
        self::assertSame(AeatEnvironment::Sandbox, $admin->verify(TwoIssuerRegistry::ISSUER_A, null, 'sandbox')->environment);

        // The checker grants A only: B is untouched and the call denied.
        try {
            $admin->resetChain(TwoIssuerRegistry::ISSUER_B, (string) $b->hash);
            self::fail('B is not granted.');
        } catch (ChainAdministrationAccessDeniedException) {
        }

        self::assertFalse($admin->resetChain(TwoIssuerRegistry::ISSUER_A, 'NOT-THE-HEAD', 'stale screen'));
        self::assertFalse($admin->resetChain(TwoIssuerRegistry::ISSUER_A, ''));
        self::assertSame($a->hash, $heads->getLastState(TwoIssuerRegistry::ISSUER_A)?->hash);
        self::assertTrue($admin->resetChain(TwoIssuerRegistry::ISSUER_A, strtolower((string) $a->hash), 'move to production'));
        self::assertNull($heads->getLastState(TwoIssuerRegistry::ISSUER_A));
        self::assertSame($b->hash, $heads->getLastState(TwoIssuerRegistry::ISSUER_B)?->hash);
        self::assertFalse($admin->resetChain(TwoIssuerRegistry::ISSUER_A, (string) $a->hash), 'An empty chain has nothing to reset.');

        $resets = array_values(array_filter($this->audit, static fn (ChainAdministeredEvent $e): bool => $e->action === ChainAdministrationAccessCheckerInterface::ACTION_RESET));
        self::assertSame([ChainAdministeredEvent::OUTCOME_DENIED, ChainAdministeredEvent::OUTCOME_REFUSED, ChainAdministeredEvent::OUTCOME_REFUSED, ChainAdministeredEvent::OUTCOME_DONE, ChainAdministeredEvent::OUTCOME_REFUSED], array_map(static fn (ChainAdministeredEvent $e): string => $e->outcome, $resets));
        self::assertSame($a->hash, $resets[3]->headBefore);
        self::assertNull($resets[3]->headAfter);
        self::assertSame('move to production', $resets[3]->reason);
        self::assertSame('2026-07-09', $resets[3]->occurredAt->format('Y-m-d'));
    }

    public function testResetRunsUnderTheChainLock(): void
    {
        $heads     = new TransactionStateHashChainRepository(false);
        $processor = MultiIssuerFixtures::processor($heads);
        $a         = $processor->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'A-1'))['record'];

        self::assertTrue($this->admin($heads, $this->checker())->resetChain(TwoIssuerRegistry::ISSUER_A, (string) $a->hash));
        self::assertNull($heads->getLastState(TwoIssuerRegistry::ISSUER_A));
    }

    public function testRepairIsAudited(): void
    {
        $heads   = new InMemoryHashChainRepository();
        $chained = MultiIssuerFixtures::processor(new InMemoryHashChainRepository())->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'R-1'), persistChainState: false)['record'];
        $other   = MultiIssuerFixtures::processor($heads)->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'R-0'))['record'];
        $admin   = $this->admin($heads, $this->checker());

        // The head moved to another record: refused, nothing written.
        self::assertFalse($admin->repairSubmittedRecord($chained, ['success' => true]));
        $heads->reset(TwoIssuerRegistry::ISSUER_A);
        self::assertTrue($admin->repairSubmittedRecord($chained, ['success' => true, 'reference' => 'CSV']));

        self::assertSame([ChainAdministeredEvent::OUTCOME_REFUSED, ChainAdministeredEvent::OUTCOME_DONE], array_map(static fn (ChainAdministeredEvent $e): string => $e->outcome, $this->audit));
        self::assertSame($other->hash, $this->audit[0]->headBefore);
        self::assertSame($chained->hash, $this->audit[1]->headAfter);
    }

    public function testWritesRefuseToRunInsideATransaction(): void
    {
        $admin = $this->admin(new TransactionStateHashChainRepository(true), $this->checker());

        foreach ([static fn () => $admin->resetChain(TwoIssuerRegistry::ISSUER_A, 'ABC'), static fn () => $admin->repairSubmittedRecord(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'X'), [])] as $call) {
            try {
                $call();
                self::fail('Inside a transaction the audit would come before the commit.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('outside any transaction', $exception->getMessage());
            }
        }
        self::assertSame([], $this->audit);
    }

    public function testVerifyNeedsARecordStore(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('record store');
        $this->admin(new InMemoryHashChainRepository(), $this->checker())->verify(TwoIssuerRegistry::ISSUER_A);
    }

    public function testAuditListenerFailureIsContained(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(VerifactuEvents::CHAIN_ADMINISTERED, static function (): never {
            throw new RuntimeException('audit sink down');
        });
        $logger = new RecordingLogger();
        $admin  = new ChainAdministration(new InMemoryHashChainRepository(), MultiIssuerFixtures::processor(new InMemoryHashChainRepository()), $this->checker(), $dispatcher, null, $logger);

        self::assertFalse($admin->resetChain(TwoIssuerRegistry::ISSUER_A, 'ABC'));
        self::assertCount(1, $logger->records);
        self::assertSame(RuntimeException::class, $logger->records[0]['context']['exception_class']);
    }

    private function admin(HashChainRepositoryInterface $heads, ChainAdministrationAccessCheckerInterface $checker, ?InMemoryBillingRecordStore $store = null): ChainAdministration
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(VerifactuEvents::CHAIN_ADMINISTERED, function (ChainAdministeredEvent $event): void {
            $this->audit[] = $event;
        });

        return new ChainAdministration(
            $heads,
            MultiIssuerFixtures::processor($heads, store: $store),
            $checker,
            $dispatcher,
            $store instanceof InMemoryBillingRecordStore ? new ChainVerifier($store, $heads, new HashChainGenerator()) : null,
            null,
            new MockClock('2026-07-09 10:00:00'),
        );
    }

    /**
     * @param list<string>|null $issuers granted issuers (null = all)
     */
    private function checker(?array $issuers = null): ChainAdministrationAccessCheckerInterface
    {
        return new class($issuers) implements ChainAdministrationAccessCheckerInterface {
            /**
             * @param list<string>|null $issuers
             */
            public function __construct(private readonly ?array $issuers)
            {
            }

            public function isGranted(string $action, string $issuerNif): bool
            {
                return $this->issuers === null || in_array($issuerNif, $this->issuers, true);
            }
        };
    }
}
