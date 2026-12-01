<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use LogicException;
use Nowo\VerifactuBundle\Administration\ChainAdministrationAccessCheckerInterface;
use Nowo\VerifactuBundle\Certificate\CertificateProviderInterface;
use Nowo\VerifactuBundle\Client\AeatSubmissionClientInterface;
use Nowo\VerifactuBundle\Client\BatchAeatSubmissionClientInterface;
use Nowo\VerifactuBundle\Client\NullAeatSubmissionClient;
use Nowo\VerifactuBundle\Client\SoapAeatSubmissionClient;
use Nowo\VerifactuBundle\Command\SubmitPendingCommand;
use Nowo\VerifactuBundle\Command\VerifyChainCommand;
use Nowo\VerifactuBundle\Doctrine\TablePrefixListener;
use Nowo\VerifactuBundle\Messenger\SubmitPendingBillingRecords;
use Nowo\VerifactuBundle\Messenger\SubmitPendingBillingRecordsHandler;
use Nowo\VerifactuBundle\Provider\AeatEnvironmentProviderInterface;
use Nowo\VerifactuBundle\Provider\IssuerProviderInterface;
use Nowo\VerifactuBundle\Provider\IssuerRegistryInterface;
use Nowo\VerifactuBundle\Provider\SoftwareIdentityProviderInterface;
use Nowo\VerifactuBundle\Repository\BillingRecordQueryInterface;
use Nowo\VerifactuBundle\Repository\BillingRecordStoreInterface;
use Nowo\VerifactuBundle\Repository\DoctrineBillingRecordQuery;
use Nowo\VerifactuBundle\Repository\DoctrineBillingRecordStore;
use Nowo\VerifactuBundle\Repository\DoctrineHashChainRepository;
use Nowo\VerifactuBundle\Repository\HashChainRepositoryInterface;
use Nowo\VerifactuBundle\Repository\InMemoryBillingRecordStore;
use Nowo\VerifactuBundle\Repository\InMemoryHashChainRepository;
use Nowo\VerifactuBundle\Repository\StoreBackedBillingRecordQuery;
use Nowo\VerifactuBundle\Repository\SubmissionQueueInterface;
use Nowo\VerifactuBundle\Service\BillingRecordBatchSubmitter;
use Nowo\VerifactuBundle\Service\ChainVerifier;
use Nowo\VerifactuBundle\Signer\BillingRecordSignerInterface;
use Nowo\VerifactuBundle\Signer\XadesBillingRecordSigner;
use Nowo\VerifactuBundle\Submission\AeatFaultClassifier;
use Nowo\VerifactuBundle\Submission\CacheFlowControl;
use Nowo\VerifactuBundle\Submission\FlowControlInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;

use function interface_exists;
use function is_string;

use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOL;

/**
 * Loads Veri*Factu bundle services and publishes configuration parameters.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class NowoVerifactuExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Loads the services and exposes the processed configuration as container parameters.
     *
     * @param array<int, array<string, mixed>> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $processor     = new Processor();
        $configuration = new Configuration();
        $config        = $processor->processConfiguration($configuration, $configs);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');

        // Check storage first and probe the Doctrine parent class by name: autoloading
        // DoctrineHashChainRepository itself fails hard when doctrine/doctrine-bundle is not installed.
        if ($config['hash_chain']['storage'] === 'doctrine') {
            if (!class_exists(ServiceEntityRepository::class)) {
                throw new LogicException('nowo_verifactu.hash_chain.storage "doctrine" requires doctrine/doctrine-bundle and doctrine/orm. Install them (composer require doctrine/doctrine-bundle doctrine/orm) or configure hash_chain.repository with your own persistent repository.');
            }

            $loader->load('services_doctrine.yaml');
        }

        $container->setParameter('nowo_verifactu.mode', $config['mode']);
        $container->setParameter('nowo_verifactu.aeat_spec_version', $config['aeat_spec_version']);
        $container->setParameter('nowo_verifactu.issuer', $config['issuer']);
        $container->setParameter('nowo_verifactu.software', $config['software']);
        $container->setParameter('nowo_verifactu.installation', $config['installation']);
        $container->setParameter('nowo_verifactu.qr', $config['qr']);
        $container->setParameter('nowo_verifactu.aeat.environment', $config['aeat']['environment']);
        $container->setParameter('nowo_verifactu.aeat.certificate_path', $config['aeat']['certificate_path']);
        $container->setParameter('nowo_verifactu.aeat.certificate_password', $config['aeat']['certificate_password']);
        $container->setParameter('nowo_verifactu.aeat.certificate_type', $config['aeat']['certificate_type']);
        $container->setParameter('nowo_verifactu.aeat.timeout', $config['aeat']['timeout']);
        $container->setParameter('nowo_verifactu.aeat.validate_xsd', $config['aeat']['validate_xsd']);
        $container->setParameter('nowo_verifactu.aeat.sign_xades', $config['aeat']['sign_xades']);
        $container->setParameter('nowo_verifactu.doctrine.table_prefix', $config['doctrine']['table_prefix']);
        $container->setParameter('nowo_verifactu.doctrine.mapping', $config['doctrine']['mapping']);
        $container->setParameter('nowo_verifactu.doctrine.register_mapping', $config['doctrine']['register_mapping']);
        $container->setParameter('nowo_verifactu.validation.strict', $config['validation']['strict']);
        $container->setParameter('nowo_verifactu.validation.amount_tolerance', $config['validation']['amount_tolerance']);
        $container->setParameter('nowo_verifactu.validation.amount_tolerance_cap', $config['validation']['amount_tolerance_cap']);
        // A host issuer provider is the authority on the issuer NIF: records for another NIF are refused (opt-out:
        // providers.issuer_enforced false, for multi-NIF hosts whose provider returns a single issuer).
        $container->setParameter('nowo_verifactu.providers.issuer_enforced', $config['providers']['issuer'] !== null && $config['providers']['issuer_enforced']);
        $container->setParameter('nowo_verifactu.xml.default_regime_key', $config['xml']['default_regime_key']);

        $this->assertPersistentChainForProduction($config);
        $this->configureHashChainRepository($container, $config);
        $this->configureProviders($container, $config);
        $store = $this->configureRecordStore($container, $config);
        $this->configureSubmissionClient($container, $config);
        $this->configureBatchSubmission($container, $config, $store);
        $this->configureSigner($container, $config);
        $this->registerTablePrefixListener($container);
    }

    /**
     * Registers the Doctrine mapping of the bundle entities when DoctrineBundle is enabled: attributes by default, or
     * the XML files of Resources/config/doctrine with `nowo_verifactu.doctrine.mapping: xml`. With
     * `nowo_verifactu.doctrine.register_mapping: false` nothing is registered: the host maps the entities itself (on
     * the entity manager of its choice); the stores and the query follow whichever manager maps them.
     */
    public function prepend(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('doctrine') || !$this->registersMapping($container)) {
            return;
        }

        $xml = $this->requestedMapping($container) === 'xml';

        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'mappings' => [
                    'NowoVerifactuBundle' => [
                        'is_bundle' => true,
                        'type'      => $xml ? 'xml' : 'attribute',
                        'dir'       => $xml ? 'Resources/config/doctrine' : 'Entity',
                        'prefix'    => 'Nowo\\VerifactuBundle\\Entity',
                    ],
                ],
            ],
        ]);
    }

    /**
     * Returns the configuration alias `nowo_verifactu`.
     */
    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * Production submissions chain each record onto the previous one: with the request-scoped memory storage every
     * request would start a new chain, so a production AEAT client without persistent storage is refused here.
     *
     * @param array<string, mixed> $config
     */
    private function assertPersistentChainForProduction(array $config): void
    {
        $submitsToAeat = $config['aeat']['submission_client'] !== null || $this->hasCertificate($config);

        // A runtime environment provider (or an issuer registry, per issuer) may switch to production at any time, so it
        // counts as production here.
        if (($config['aeat']['environment'] === 'production' || $config['providers']['aeat_environment'] !== null || $config['providers']['issuer_registry'] !== null)
            && $submitsToAeat
            && $config['hash_chain']['repository'] === null
            && $config['hash_chain']['storage'] === 'memory'
        ) {
            $source = match (true) {
                $config['aeat']['environment'] === 'production'   => 'nowo_verifactu.aeat.environment "production"',
                $config['providers']['aeat_environment'] !== null => 'nowo_verifactu.providers.aeat_environment (it may return production at runtime)',
                default                                           => 'nowo_verifactu.providers.issuer_registry (an issuer may be in production)',
            };

            throw new LogicException($source . ' submits records to the AEAT, but nowo_verifactu.hash_chain.storage is "memory" (request-scoped: every request would start a new hash chain). Set hash_chain.storage: doctrine or a persistent hash_chain.repository.');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureHashChainRepository(ContainerBuilder $container, array $config): void
    {
        if ($config['hash_chain']['repository'] !== null) {
            $container->setAlias('nowo_verifactu.hash_chain_repository', $config['hash_chain']['repository']);
            $container->setAlias(HashChainRepositoryInterface::class, $config['hash_chain']['repository']);

            return;
        }

        if ($config['hash_chain']['storage'] === 'doctrine' && $container->hasDefinition(DoctrineHashChainRepository::class)) {
            $container->setAlias(HashChainRepositoryInterface::class, DoctrineHashChainRepository::class);
            $container->setAlias('nowo_verifactu.hash_chain_repository', DoctrineHashChainRepository::class);

            return;
        }

        $container->setAlias('nowo_verifactu.hash_chain_repository', InMemoryHashChainRepository::class);
        $container->getDefinition(InMemoryHashChainRepository::class)
            ->setArgument('$warnNotPersistent', $container->hasParameter('kernel.debug') && $container->getParameter('kernel.debug') === false);
    }

    /**
     * The last `doctrine.mapping` value of the raw `nowo_verifactu` configs (prepend runs before they are processed).
     */
    private function requestedMapping(ContainerBuilder $container): string
    {
        $mapping = 'attribute';
        foreach ($container->getExtensionConfig(Configuration::ALIAS) as $config) {
            $value = $config['doctrine']['mapping'] ?? null;
            if (is_string($value)) {
                $mapping = $value;
            }
        }

        return $mapping;
    }

    /**
     * The last `doctrine.register_mapping` value of the raw `nowo_verifactu` configs (true unless one says false).
     */
    private function registersMapping(ContainerBuilder $container): bool
    {
        $register = true;
        foreach ($container->getExtensionConfig(Configuration::ALIAS) as $config) {
            $value = $config['doctrine']['register_mapping'] ?? null;
            if ($value !== null) {
                $register = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
            }
        }

        return $register;
    }

    /**
     * Points the provider interfaces at the host's services when configured (the defaults read the static config).
     *
     * @param array<string, mixed> $config
     */
    private function configureProviders(ContainerBuilder $container, array $config): void
    {
        if ($config['providers']['issuer'] !== null) {
            $container->setAlias(IssuerProviderInterface::class, $config['providers']['issuer']);
        }

        if ($config['providers']['software_identity'] !== null) {
            $container->setAlias(SoftwareIdentityProviderInterface::class, $config['providers']['software_identity']);
        }

        if ($config['providers']['aeat_environment'] !== null) {
            $container->setAlias(AeatEnvironmentProviderInterface::class, $config['providers']['aeat_environment']);
        }

        if ($config['providers']['certificate'] !== null) {
            $container->setAlias(CertificateProviderInterface::class, $config['providers']['certificate']);
        }

        // Multi-issuer mode (1.11) exists only when the host configures a registry: the processor, the SOAP client and
        // the signer take it as an optional reference, so without this alias they behave exactly as before.
        if ($config['providers']['issuer_registry'] !== null) {
            $container->setAlias(IssuerRegistryInterface::class, $config['providers']['issuer_registry']);
        }

        if ($config['chain_administration']['access_checker'] !== null) {
            $container->setAlias(ChainAdministrationAccessCheckerInterface::class, $config['chain_administration']['access_checker']);
        }
    }

    /**
     * Wires the optional record store and, only when one exists, the chain verifier and its command.
     *
     * @param array<string, mixed> $config
     */
    private function configureRecordStore(ContainerBuilder $container, array $config): ?string
    {
        $service = $config['record_store']['service'];
        $storage = $config['record_store']['storage'];

        if ($service === null && $storage === 'doctrine') {
            if (!class_exists(ServiceEntityRepository::class)) {
                throw new LogicException('nowo_verifactu.record_store.storage "doctrine" requires doctrine/doctrine-bundle and doctrine/orm. Install them or configure record_store.service with your own BillingRecordStoreInterface.');
            }

            $container->setDefinition(DoctrineBillingRecordStore::class, (new Definition(DoctrineBillingRecordStore::class))
                ->setArgument('$managerRegistry', new Reference('doctrine')));
            $container->setAlias(DoctrineBillingRecordStore::SERVICE_NAME, DoctrineBillingRecordStore::class)->setPublic(true);
            $service = DoctrineBillingRecordStore::class;
        } elseif ($service === null && $storage === 'memory') {
            $service = InMemoryBillingRecordStore::class;
        }

        if ($service === null) {
            foreach ([ChainVerifier::class, VerifyChainCommand::class] as $id) {
                $container->removeDefinition($id);
            }
            // The resource scan aliases the interface to its only scanned implementation (the in-memory store)
            $container->removeAlias(ChainVerifier::SERVICE_NAME);
            $container->removeAlias(BillingRecordStoreInterface::class);

            return null;
        }

        $container->setAlias(BillingRecordStoreInterface::class, $service);
        $container->setAlias('nowo_verifactu.billing_record_store', $service)->setPublic(true);
        $this->configureRecordQuery($container, $config, $service);

        return $service;
    }

    /**
     * Wires the record read port (1.10) next to the record store: the host's record_store.query, the Doctrine query
     * for the bundle's Doctrine store, or a query that walks any other store.
     *
     * @param array<string, mixed> $config
     */
    private function configureRecordQuery(ContainerBuilder $container, array $config, string $store): void
    {
        $query = $config['record_store']['query'];

        if ($query === null && $store === DoctrineBillingRecordStore::class) {
            $container->setDefinition(DoctrineBillingRecordQuery::class, (new Definition(DoctrineBillingRecordQuery::class))
                ->setArgument('$managerRegistry', new Reference('doctrine')));
            $container->setAlias(DoctrineBillingRecordQuery::SERVICE_NAME, DoctrineBillingRecordQuery::class)->setPublic(true);
            $query = DoctrineBillingRecordQuery::class;
        } elseif ($query === null) {
            $container->setDefinition(StoreBackedBillingRecordQuery::class, new Definition(StoreBackedBillingRecordQuery::class, [new Reference($store)]));
            $query = StoreBackedBillingRecordQuery::class;
        }

        $container->setAlias(BillingRecordQueryInterface::class, $query);
        $container->setAlias('nowo_verifactu.billing_record_query', $query)->setPublic(true);
    }

    /**
     * Wires the batch submitter (V7) over the record store, which must implement SubmissionQueueInterface (the bundle
     * stores do). Without a record store there is nothing to send: the submitter, its command and its Messenger
     * handler are removed.
     *
     * @param array<string, mixed> $config
     */
    private function configureBatchSubmission(ContainerBuilder $container, array $config, ?string $store): void
    {
        if ($store === null) {
            $container->removeDefinition(BillingRecordBatchSubmitter::class);
            $container->removeDefinition(SubmitPendingCommand::class);
            $container->removeAlias(BillingRecordBatchSubmitter::SERVICE_NAME);

            return;
        }
        if ($config['submission']['claim_timeout'] <= $config['aeat']['timeout']) {
            throw new LogicException('nowo_verifactu.submission.claim_timeout must be longer than nowo_verifactu.aeat.timeout: a claim must outlive the AEAT request it protects.');
        }

        $container->setAlias(SubmissionQueueInterface::class, $store);

        $client = $config['submission']['client']
            ?? $config['aeat']['submission_client']
            ?? ($this->hasCertificate($config) ? SoapAeatSubmissionClient::class : NullAeatSubmissionClient::class);
        $container->setAlias(BatchAeatSubmissionClientInterface::class, $client);

        $flowControl = $config['submission']['flow_control'];
        if ($flowControl === null) {
            $container->setDefinition(CacheFlowControl::class, new Definition(CacheFlowControl::class, [new Reference($config['submission']['flow_control_cache_pool'])]));
            $flowControl = CacheFlowControl::class;
        }
        $container->setAlias(FlowControlInterface::class, $flowControl);

        $container->getDefinition(BillingRecordBatchSubmitter::class)
            ->setArgument('$queue', new Reference(SubmissionQueueInterface::class))
            ->setArgument('$client', new Reference(BatchAeatSubmissionClientInterface::class))
            ->setArgument('$flowControl', new Reference(FlowControlInterface::class))
            ->setArgument('$clock', new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->setArgument('$batchSize', $config['submission']['batch_size'])
            ->setArgument('$claimTimeout', $config['submission']['claim_timeout'])
            ->setArgument('$defaultWait', $config['submission']['default_wait'])
            ->setArgument('$flowControlScope', $config['submission']['flow_control_scope'])
            ->setArgument('$duplicateConfirmation', $config['submission']['duplicate_confirmation'] !== null ? new Reference($config['submission']['duplicate_confirmation']) : null)
            ->setArgument('$maxAttempts', $config['submission']['max_attempts'])
            ->setArgument('$pauseSeconds', $config['submission']['pause_seconds'])
            ->setArgument('$faultClassifier', new Definition(AeatFaultClassifier::class, [
                array_values(array_map('intval', $config['submission']['issuer_fault_codes'])),
                array_values(array_map('intval', $config['submission']['record_fault_codes'])),
            ]));

        if (interface_exists(MessageBusInterface::class)) {
            $container->setDefinition(SubmitPendingBillingRecordsHandler::class, (new Definition(SubmitPendingBillingRecordsHandler::class, [
                new Reference(BillingRecordBatchSubmitter::class),
                new Reference(MessageBusInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('clock', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]))->addTag('messenger.message_handler', ['handles' => SubmitPendingBillingRecords::class]));
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureSubmissionClient(ContainerBuilder $container, array $config): void
    {
        if ($config['aeat']['submission_client'] !== null) {
            $container->setAlias('nowo_verifactu.aeat_submission_client', $config['aeat']['submission_client']);
            $container->setAlias(AeatSubmissionClientInterface::class, $config['aeat']['submission_client']);

            return;
        }

        if ($this->hasCertificate($config)) {
            $container->setAlias(AeatSubmissionClientInterface::class, SoapAeatSubmissionClient::class);
            $container->setAlias('nowo_verifactu.aeat_submission_client', SoapAeatSubmissionClient::class);

            return;
        }

        $container->setAlias('nowo_verifactu.aeat_submission_client', NullAeatSubmissionClient::class);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configureSigner(ContainerBuilder $container, array $config): void
    {
        if (($config['aeat']['sign_xades'] || $config['mode'] === 'no_verifactu') && $this->hasCertificate($config)) {
            $container->setAlias(BillingRecordSignerInterface::class, XadesBillingRecordSigner::class);
        }
    }

    /**
     * A static certificate path or a runtime certificate provider.
     *
     * @param array<string, mixed> $config
     */
    private function hasCertificate(array $config): bool
    {
        return ($config['aeat']['certificate_path'] !== null && $config['aeat']['certificate_path'] !== '')
            || $config['providers']['certificate'] !== null;
    }

    /**
     * Applies doctrine.table_prefix to the bundle entity metadata (REQ-ORM-002); no-op while the prefix is empty.
     * Without DoctrineBundle the `doctrine.event_listener` tag is never collected and the private service is removed.
     */
    private function registerTablePrefixListener(ContainerBuilder $container): void
    {
        $container->setDefinition(TablePrefixListener::class, (new Definition(TablePrefixListener::class))
            ->setArgument('$tablePrefix', '%nowo_verifactu.doctrine.table_prefix%')
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata'])
            ->setPublic(false));
    }
}
