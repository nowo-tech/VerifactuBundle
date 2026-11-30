<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Integration;

use LogicException;
use Nowo\VerifactuBundle\Administration\ChainAdministration;
use Nowo\VerifactuBundle\Administration\ChainAdministrationInterface;
use Nowo\VerifactuBundle\DependencyInjection\NowoVerifactuExtension;
use Nowo\VerifactuBundle\Exception\ChainAdministrationAccessDeniedException;
use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Provider\IssuerRegistryInterface;
use Nowo\VerifactuBundle\Service\BillingRecordProcessor;
use Nowo\VerifactuBundle\Tests\Kernel\MultiIssuerTestKernel;
use Nowo\VerifactuBundle\Tests\Kernel\TestKernel;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 1.11 wiring: without `providers.issuer_registry` nothing changes (no registry anywhere, administration denied); with
 * it the container's processor chains each issuer in its own environment, and the administration port follows the
 * configured access checker.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class MultiIssuerContainerTest extends TestCase
{
    public function testDefaultConfigurationHasNoRegistryAndDeniesAdministration(): void
    {
        $kernel = new TestKernel('test', false);
        $kernel->boot();
        $container = $kernel->getContainer();
        /** @var BillingRecordProcessor $processor */
        $processor = $container->get(BillingRecordProcessor::SERVICE_NAME);

        self::assertNull((new ReflectionProperty(BillingRecordProcessor::class, 'issuerRegistry'))->getValue($processor));
        $admin = $container->get(ChainAdministration::SERVICE_NAME);
        self::assertInstanceOf(ChainAdministrationInterface::class, $admin);
        $this->expectException(ChainAdministrationAccessDeniedException::class);
        try {
            $admin->head('89890001K');
        } finally {
            $kernel->shutdown();
        }
    }

    public function testRegistryKernelChainsEachIssuerInItsEnvironment(): void
    {
        $kernel = new MultiIssuerTestKernel('test', false);
        $kernel->boot();
        $container = $kernel->getContainer();
        /** @var BillingRecordProcessor $processor */
        $processor = $container->get(BillingRecordProcessor::SERVICE_NAME);

        $a = $processor->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'K-1'));
        $b = $processor->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_B, 'K-2'));
        self::assertSame([], $a['errors']);
        self::assertSame(AeatEnvironment::Sandbox, $a['record']->environment);
        self::assertSame(AeatEnvironment::Production, $b['record']->environment);
        self::assertStringContainsString('not registered', implode(' ', $processor->process(MultiIssuerFixtures::record('89890001K', 'K-3'))['errors']));

        /** @var ChainAdministrationInterface $admin */
        $admin = $container->get(ChainAdministration::SERVICE_NAME);
        self::assertSame($b['record']->hash, $admin->head(TwoIssuerRegistry::ISSUER_B)?->hash);
        self::assertTrue($admin->verify(TwoIssuerRegistry::ISSUER_B)->isValid());
        $kernel->shutdown();
    }

    public function testExtensionAliasesAndProductionSafety(): void
    {
        $container = new ContainerBuilder();
        (new NowoVerifactuExtension())->load([[]], $container);
        self::assertFalse($container->hasAlias(IssuerRegistryInterface::class));
        self::assertFalse($container->hasDefinition(IssuerRegistryInterface::class));

        $container = new ContainerBuilder();
        (new NowoVerifactuExtension())->load([['providers' => ['issuer_registry' => 'app.registry'], 'chain_administration' => ['access_checker' => 'app.checker']]], $container);
        self::assertSame('app.registry', (string) $container->getAlias(IssuerRegistryInterface::class));
        self::assertSame('app.checker', (string) $container->getAlias('Nowo\VerifactuBundle\Administration\ChainAdministrationAccessCheckerInterface'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('providers.issuer_registry');
        (new NowoVerifactuExtension())->load([['providers' => ['issuer_registry' => 'app.registry', 'certificate' => 'app.certificates']]], new ContainerBuilder());
    }
}
