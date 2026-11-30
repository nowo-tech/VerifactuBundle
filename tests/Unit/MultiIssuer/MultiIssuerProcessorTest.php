<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\MultiIssuer;

use InvalidArgumentException;
use Nowo\VerifactuBundle\Event\BeforeBillingRecordGenerationEvent;
use Nowo\VerifactuBundle\Event\VerifactuEvents;
use Nowo\VerifactuBundle\Generator\HashChainGenerator;
use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\IssuerProfile;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Provider\InMemoryIssuerRegistry;
use Nowo\VerifactuBundle\Provider\IssuerRegistryInterface;
use Nowo\VerifactuBundle\Repository\InMemoryBillingRecordStore;
use Nowo\VerifactuBundle\Repository\InMemoryHashChainRepository;
use Nowo\VerifactuBundle\Service\ChainVerifier;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * 1.11 per-NIF issuer: with an issuer registry every record takes the name, environment and NumeroInstalacion of its
 * own issuer, each issuer keeps its own chain, and an unregistered NIF is refused.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class MultiIssuerProcessorTest extends TestCase
{
    public function testInterleavedIssuersKeepSeparateChains(): void
    {
        $heads     = new InMemoryHashChainRepository();
        $store     = new InMemoryBillingRecordStore();
        $processor = MultiIssuerFixtures::processor($heads, store: $store);

        /** @var array<string, list<BillingRecord>> $chained */
        $chained = [TwoIssuerRegistry::ISSUER_A => [], TwoIssuerRegistry::ISSUER_B => []];
        for ($i = 1; $i <= 6; ++$i) {
            $issuer = $i % 2 === 1 ? TwoIssuerRegistry::ISSUER_A : TwoIssuerRegistry::ISSUER_B;
            $result = $processor->process(MultiIssuerFixtures::record($issuer, 'M-' . $i));
            self::assertSame([], $result['errors']);
            $chained[$issuer][] = $result['record'];
        }

        foreach ($chained as $issuer => $records) {
            $previous = null;
            foreach ($records as $record) {
                // Each record chains onto the previous record of the SAME issuer, never onto the other one.
                self::assertSame($previous, $record->previousHash, $issuer);
                $previous = $record->hash;
            }
            self::assertSame($previous, $heads->getLastState($issuer)?->hash);
            self::assertTrue((new ChainVerifier($store, $heads, new HashChainGenerator()))->verify($issuer)->isValid());
        }

        $a = $chained[TwoIssuerRegistry::ISSUER_A][0];
        $b = $chained[TwoIssuerRegistry::ISSUER_B][0];
        self::assertSame(AeatEnvironment::Sandbox, $a->environment);
        self::assertSame(AeatEnvironment::Production, $b->environment);
        self::assertSame(AeatEnvironment::Production, $heads->getLastState(TwoIssuerRegistry::ISSUER_B)?->environment);
        self::assertSame('Issuer A Test SL', $a->issuerName);
        self::assertSame('Issuer B Test SL', $b->issuerName);
        self::assertStringContainsString('<NumeroInstalacion>A-001</NumeroInstalacion>', (string) $a->xml);
        // No NumeroInstalacion of its own: the software identity's.
        self::assertStringContainsString('<NumeroInstalacion>001</NumeroInstalacion>', (string) $b->xml);
        self::assertNull($heads->getLastState(MultiIssuerFixtures::GLOBAL_ISSUER));
    }

    public function testBatchUsesTheProfileOfItsIssuer(): void
    {
        $heads  = new InMemoryHashChainRepository();
        $result = MultiIssuerFixtures::processor($heads)->processBatch([
            MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_B, 'B-1'),
            MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_B, 'B-2'),
        ]);

        self::assertSame([], $result['errors']);
        self::assertSame(AeatEnvironment::Production, $result['records'][1]->environment);
        self::assertSame('Issuer B Test SL', $result['records'][0]->issuerName);
        self::assertSame($result['records'][0]->hash, $result['records'][1]->previousHash);
    }

    public function testUnregisteredIssuerIsRefused(): void
    {
        $heads     = new InMemoryHashChainRepository();
        $processor = MultiIssuerFixtures::processor($heads);

        $single = $processor->process(MultiIssuerFixtures::record(MultiIssuerFixtures::GLOBAL_ISSUER, 'X-1'));
        self::assertSame(['validation.issuer_nif.not_registered'], $single['errors']);

        // An empty NIF takes the global issuer, which the registry does not know either.
        $empty = $processor->process(MultiIssuerFixtures::record('', 'X-2'));
        self::assertSame(['validation.issuer_nif.not_registered'], $empty['errors']);

        $batch = $processor->processBatch([MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'A-1'), MultiIssuerFixtures::record(MultiIssuerFixtures::GLOBAL_ISSUER, 'X-3')]);
        self::assertSame([1 => ['validation.issuer_nif.not_registered']], $batch['errors']);
        self::assertNull($heads->getLastState(TwoIssuerRegistry::ISSUER_A));
        self::assertNull($heads->getLastState(MultiIssuerFixtures::GLOBAL_ISSUER));
    }

    public function testRegistryAnsweringForAnotherNifIsNotTrusted(): void
    {
        $lying = new class implements IssuerRegistryInterface {
            public function getIssuerProfile(string $issuerNif): IssuerProfile
            {
                return new IssuerProfile(TwoIssuerRegistry::ISSUER_B, 'Somebody else', AeatEnvironment::Production);
            }
        };
        $result = MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), $lying)->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'L-1'));

        self::assertSame(['validation.issuer_nif.not_registered'], $result['errors']);
    }

    public function testListenerMovingTheRecordToAnUnregisteredIssuerIsRefused(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(VerifactuEvents::BEFORE_BILLING_RECORD_GENERATION, static function (BeforeBillingRecordGenerationEvent $event): void {
            $event->setRecord(MultiIssuerFixtures::record(MultiIssuerFixtures::GLOBAL_ISSUER, 'MOVED'));
        });
        $heads = new InMemoryHashChainRepository();

        $single = MultiIssuerFixtures::processor($heads, dispatcher: $dispatcher)->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'E-1'));
        $batch  = MultiIssuerFixtures::processor($heads, dispatcher: $dispatcher)->processBatch([MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'E-2')]);

        self::assertSame(['validation.issuer_nif.not_registered'], $single['errors']);
        self::assertSame([0 => ['validation.issuer_nif.not_registered']], $batch['errors']);
        self::assertNull($heads->getLastState(MultiIssuerFixtures::GLOBAL_ISSUER));
    }

    public function testRecordNameWinsOverTheProfileName(): void
    {
        $record = new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_A, 'N-1', '09-07-2026', 'F1', '21.00', '121.00', '', issuerName: 'Own name', operationDescription: 'x');
        $result = MultiIssuerFixtures::processor(new InMemoryHashChainRepository())->process($record);

        self::assertSame('Own name', $result['record']->issuerName);
    }

    public function testProfileWithoutNameLeavesTheRecordWithout(): void
    {
        $registry = new InMemoryIssuerRegistry([new IssuerProfile(TwoIssuerRegistry::ISSUER_A, '', AeatEnvironment::Sandbox)]);
        $result   = MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), $registry)->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'N-2'));

        self::assertSame([], $result['errors']);
        // Never the global issuer's name: it may be another organisation.
        self::assertNull($result['record']->issuerName);
    }

    public function testRepairChecksTheIssuerProfile(): void
    {
        $heads     = new InMemoryHashChainRepository();
        $processor = MultiIssuerFixtures::processor($heads);
        $chained   = MultiIssuerFixtures::processor(new InMemoryHashChainRepository())->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_B, 'R-1'), persistChainState: false)['record'];

        self::assertTrue($processor->persistSubmittedRecord($chained, ['success' => true, 'reference' => 'CSV']));
        self::assertSame($chained->hash, $heads->getLastState(TwoIssuerRegistry::ISSUER_B)?->hash);

        $other = MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), new InMemoryIssuerRegistry([new IssuerProfile(TwoIssuerRegistry::ISSUER_B, 'B', AeatEnvironment::Sandbox)]));
        try {
            $other->persistSubmittedRecord($chained, ['success' => true]);
            self::fail('A record of another environment than the issuer\'s must be refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('environment', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not registered');
        MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), new InMemoryIssuerRegistry())->persistSubmittedRecord($chained, ['success' => true]);
    }

    public function testInMemoryRegistryNormalisesAndReplaces(): void
    {
        $registry = new InMemoryIssuerRegistry([
            new IssuerProfile(' 10000001s ', 'First', AeatEnvironment::Sandbox),
            new IssuerProfile('10000001S', 'Second', AeatEnvironment::Production, null, ' b00000000 '),
        ]);

        $profile = $registry->getIssuerProfile(' 10000001s');
        self::assertInstanceOf(IssuerProfile::class, $profile);
        self::assertSame('Second', $profile->name);
        self::assertSame('B00000000', $profile->expectedCertificateHolder());
        self::assertSame(['nif' => '10000001S', 'name' => 'Second'], $profile->toIssuerIdentity()->toArray());
        self::assertSame('10000001S', (new IssuerProfile('10000001S', 'x', AeatEnvironment::Sandbox))->expectedCertificateHolder());
        self::assertNull($registry->getIssuerProfile('10000002Q'));
    }
}
