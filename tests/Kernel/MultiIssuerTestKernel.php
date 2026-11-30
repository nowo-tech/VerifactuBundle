<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Kernel;

use Nowo\VerifactuBundle\Repository\InMemoryHashChainRepository;
use Nowo\VerifactuBundle\Tests\Support\AllowAllChainAdministrationAccessChecker;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

use function dirname;

/**
 * The integration test kernel with an issuer registry (two issuers, one in production), the in-memory record store and
 * a chain administration checker that grants everything (1.11).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class MultiIssuerTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function getProjectDir(): string
    {
        return dirname(__DIR__) . '/Fixtures/app';
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/verifactu-multi-issuer/' . $this->environment . '/cache';
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->register(TwoIssuerRegistry::class);
        $container->register(AllowAllChainAdministrationAccessChecker::class);
        // A registry may put an issuer in production: the chain must be persistent (a custom repository here).
        $container->loadFromExtension('nowo_verifactu', [
            'record_store'         => ['storage' => 'memory'],
            'hash_chain'           => ['repository' => InMemoryHashChainRepository::class],
            'providers'            => ['issuer_registry' => TwoIssuerRegistry::class],
            'chain_administration' => ['access_checker' => AllowAllChainAdministrationAccessChecker::class],
        ]);
    }
}
