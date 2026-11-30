<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Concurrency;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\VerifactuBundle\Entity\BillingRecordHashChain;
use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Repository\BillingRecordStoreInterface;
use Nowo\VerifactuBundle\Repository\HashChainRepositoryInterface;
use Nowo\VerifactuBundle\Service\BillingRecordProcessor;
use Nowo\VerifactuBundle\Service\ChainVerifier;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function count;
use function dirname;
use function in_array;
use function sprintf;

use const FILE_IGNORE_NEW_LINES;
use const PHP_BINARY;
use const STDERR;

/**
 * 1.11 two issuers on a real server database (MySQL, MariaDB, PostgreSQL), with the issuer registry (A sandbox, B
 * production): several processes chain records of both issuers interleaved, inside and outside a host transaction,
 * and the two chains never cross (no record of A chains onto a record of B), never fork, each stays in its own AEAT
 * environment; and the chain lock is per issuer: while A's chain row is locked, B chains at once. Skipped unless
 * VERIFACTU_TEST_DATABASE_URL is set (the `concurrency` CI job sets it).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
#[Group('concurrency')]
final class MultiIssuerConcurrencyTest extends TestCase
{
    private const RECORDS = 20;

    private const WORKERS = 6;

    private const DEADLINE_SECONDS = 300;

    private const HOLD_MS = 3000;

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        foreach (['plain', 'hosttx', 'hosttx_read'] as $mode) {
            yield $mode => [$mode];
        }
    }

    #[DataProvider('modes')]
    public function testInterleavedIssuersNeverCrossNorFork(string $mode): void
    {
        [$kernel, $doctrine] = $this->bootWithFreshSchema();
        $container           = $kernel->getContainer();

        [$lines, $retries] = $this->runWorkers($mode);
        self::assertSame([], array_values(array_filter($lines, static fn (string $l): bool => $l[0] === 'E')), 'Only retryable lock errors are allowed');
        self::assertSame(array_fill(0, self::WORKERS, 'N 0'), array_values(array_filter($lines, static fn (string $l): bool => $l[0] === 'N')));

        /** @var array<string, list<array{string, string}>> $committed issuer => [previous hash, hash] */
        $committed = [];
        foreach (array_filter($lines, static fn (string $l): bool => $l[0] === 'C') as $line) {
            [, $issuer, $previous, $hash] = explode(' ', $line);
            $committed[$issuer][]         = [$previous, $hash];
        }
        self::assertSame([TwoIssuerRegistry::ISSUER_A, TwoIssuerRegistry::ISSUER_B], array_values(array_intersect([TwoIssuerRegistry::ISSUER_A, TwoIssuerRegistry::ISSUER_B], array_keys($committed))));
        self::assertCount(2, $committed);

        /** @var HashChainRepositoryInterface $heads */
        $heads = $doctrine->getRepository(BillingRecordHashChain::class);
        /** @var BillingRecordStoreInterface $store */
        $store = $container->get('nowo_verifactu.billing_record_store');
        /** @var ChainVerifier $verifier */
        $verifier     = $container->get(ChainVerifier::SERVICE_NAME);
        $environments = [TwoIssuerRegistry::ISSUER_A => AeatEnvironment::Sandbox, TwoIssuerRegistry::ISSUER_B => AeatEnvironment::Production];
        foreach ($committed as $issuer => $records) {
            $other       = $issuer === TwoIssuerRegistry::ISSUER_A ? TwoIssuerRegistry::ISSUER_B : TwoIssuerRegistry::ISSUER_A;
            $ownHashes   = array_column($records, 1);
            $otherHashes = array_column($committed[$other], 1);
            self::assertCount(self::WORKERS * self::RECORDS / 2, $records);
            $previousHashes = array_column($records, 0);
            self::assertSame($previousHashes, array_unique($previousHashes), 'Fork in the chain of ' . $issuer);
            foreach ($previousHashes as $previous) {
                self::assertNotContains($previous, $otherHashes, 'A record of ' . $issuer . ' chained onto a record of ' . $other);
                self::assertTrue($previous === '' || in_array($previous, $ownHashes, true));
            }
            self::assertCount(1, array_filter($previousHashes, static fn (string $p): bool => $p === ''), 'One first record per issuer');

            $head = $heads->getLastState($issuer);
            self::assertSame($environments[$issuer], $head?->environment);
            $result = $verifier->verify($issuer);
            self::assertSame([], $result->problems, $issuer);
            self::assertSame(count($records), $result->checkedRecords);
            foreach ($store->findByIssuer($issuer) as $stored) {
                self::assertSame($environments[$issuer], $stored->record->environment);
                self::assertSame($issuer, $stored->record->issuerNif);
            }
        }

        fwrite(STDERR, sprintf("[%s] %d records of 2 issuers, %d retried lock errors\n", $this->nameWithDataSet(), self::WORKERS * self::RECORDS, $retries));
        $kernel->shutdown();
    }

    public function testTheChainLockIsPerIssuer(): void
    {
        [$kernel] = $this->bootWithFreshSchema();
        /** @var BillingRecordProcessor $processor */
        $processor = $kernel->getContainer()->get(BillingRecordProcessor::SERVICE_NAME);
        // Both issuer rows exist (the holder locks an existing row).
        foreach ([TwoIssuerRegistry::ISSUER_A, TwoIssuerRegistry::ISSUER_B] as $issuer) {
            self::assertSame([], $processor->process(MultiIssuerFixtures::record($issuer, 'SEED'))['errors']);
        }

        $directory = sys_get_temp_dir() . '/verifactu-concurrency/per-issuer-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o777, true);
        $environment = ['VERIFACTU_TEST_DATABASE_URL' => ConcurrencyKernel::databaseUrl(), 'VERIFACTU_TEST_RECORD_STORE' => 'doctrine', 'VERIFACTU_TEST_ISSUER_REGISTRY' => '1'] + getenv();
        $command     = [PHP_BINARY, __DIR__ . '/chain-lock-holder.php', TwoIssuerRegistry::ISSUER_A, $directory, (string) self::HOLD_MS];
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (CLI test helper; the deadline below terminates a hung holder)
        $process = proc_open($command, [1 => ['file', $directory . '/out', 'w'], 2 => ['file', $directory . '/err', 'w']], $pipes, dirname(__DIR__, 2), $environment);
        if ($process === false) {
            throw new RuntimeException('Cannot start the lock holder.');
        }
        $deadline = microtime(true) + 60;
        while (!is_file($directory . '/ready') && proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFileExists($directory . '/ready', (string) @file_get_contents($directory . '/err'));

        // B is not blocked by A's lock.
        $b         = $processor->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_B, 'B-FREE'));
        $bFinished = microtime(true);
        self::assertSame([], $b['errors']);
        self::assertFileDoesNotExist($directory . '/released', 'B must chain while A is still locked');

        // A waits for its own lock.
        $a         = $processor->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'A-WAIT'));
        $aFinished = microtime(true);
        self::assertSame([], $a['errors']);

        while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(10_000);
        }
        proc_close($process);
        self::assertFileExists($directory . '/released', (string) @file_get_contents($directory . '/err'));
        $released = (float) file_get_contents($directory . '/released');
        self::assertLessThan($released, $bFinished);
        self::assertGreaterThan($released, $aFinished);
        fwrite(STDERR, sprintf("[per-issuer lock] B chained %.0f ms before A's lock was released; A waited until it was\n", ($released - $bFinished) * 1000));
        $kernel->shutdown();
    }

    /**
     * @return array{ConcurrencyKernel, ManagerRegistry}
     */
    private function bootWithFreshSchema(): array
    {
        if (ConcurrencyKernel::databaseUrl() === '') {
            self::markTestSkipped('Set VERIFACTU_TEST_DATABASE_URL (MySQL, MariaDB or PostgreSQL) to run the concurrency tests.');
        }
        $kernel = new ConcurrencyKernel('test', false, 'doctrine', true);
        $kernel->boot();
        /** @var ManagerRegistry $doctrine */
        $doctrine = $kernel->getContainer()->get('doctrine');
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $doctrine->getManager();
        $schemaTool    = new SchemaTool($entityManager);
        $metadata      = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        return [$kernel, $doctrine];
    }

    /**
     * @return array{list<string>, int}
     */
    private function runWorkers(string $mode): array
    {
        $directory = sys_get_temp_dir() . '/verifactu-concurrency/multi-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o777, true);
        $environment = [
            'VERIFACTU_TEST_DATABASE_URL'    => ConcurrencyKernel::databaseUrl(),
            'VERIFACTU_TEST_RECORD_STORE'    => 'doctrine',
            'VERIFACTU_TEST_ISSUER_REGISTRY' => '1',
            'VERIFACTU_TEST_START_AT'        => (string) (microtime(true) + 3),
        ] + getenv();

        $processes = [];
        for ($worker = 1; $worker <= self::WORKERS; ++$worker) {
            $command = [PHP_BINARY, __DIR__ . '/worker.php', $mode, (string) self::RECORDS, (string) $worker, $directory . '/w' . $worker . '.log', '2'];
            // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (CLI test helper; the deadline below terminates hung workers)
            $process = proc_open($command, [1 => ['file', $directory . '/out' . $worker, 'w'], 2 => ['file', $directory . '/err' . $worker, 'w']], $pipes, dirname(__DIR__, 2), $environment);
            if ($process === false) {
                throw new RuntimeException('Cannot start a worker process.');
            }
            $processes[$worker] = $process;
        }

        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        $lines    = [];
        foreach ($processes as $worker => $process) {
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(50_000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
                self::fail(sprintf('Worker %d did not finish within %d s.', $worker, self::DEADLINE_SECONDS));
            }
            proc_close($process);
            $log = file($directory . '/w' . $worker . '.log', FILE_IGNORE_NEW_LINES);
            self::assertIsArray($log, (string) @file_get_contents($directory . '/err' . $worker));
            $lines = [...$lines, ...$log];
        }

        $retries = count(array_filter($lines, static fn (string $l): bool => $l[0] === 'R'));

        return [array_values(array_filter($lines, static fn (string $l): bool => $l[0] !== 'R')), $retries];
    }
}
