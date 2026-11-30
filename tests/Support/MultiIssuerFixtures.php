<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Support;

use Nowo\VerifactuBundle\Certificate\Certificate;
use Nowo\VerifactuBundle\Client\AeatSubmissionClientInterface;
use Nowo\VerifactuBundle\Client\NullAeatSubmissionClient;
use Nowo\VerifactuBundle\Generator\BillingRecordXmlGenerator;
use Nowo\VerifactuBundle\Generator\HashChainGenerator;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\Recipient;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Provider\IssuerRegistryInterface;
use Nowo\VerifactuBundle\Repository\BillingRecordStoreInterface;
use Nowo\VerifactuBundle\Repository\HashChainRepositoryInterface;
use Nowo\VerifactuBundle\Service\BillingRecordProcessor;
use Nowo\VerifactuBundle\Validator\AeatBusinessRulesValidator;
use Nowo\VerifactuBundle\Validator\SpanishTaxIdValidator;
use Nowo\VerifactuBundle\Validator\XsdValidator;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use const OPENSSL_KEYTYPE_RSA;

/**
 * Builders of the 1.11 multi-issuer tests: a real processor with an issuer registry, records of a given issuer, and
 * throwaway certificates generated at runtime (no key material in the repository, no password).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class MultiIssuerFixtures
{
    /** The global (single-issuer) configuration the registry must override. */
    public const GLOBAL_ISSUER = '89890001K';

    public static function processor(
        HashChainRepositoryInterface $repository,
        ?IssuerRegistryInterface $registry = new TwoIssuerRegistry(),
        ?BillingRecordStoreInterface $store = null,
        ?AeatSubmissionClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        bool $strict = false,
    ): BillingRecordProcessor {
        $translator = new IdentityTranslator();

        return new BillingRecordProcessor(
            new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), $translator, $strict),
            new HashChainGenerator(),
            new BillingRecordXmlGenerator(),
            new XsdValidator($translator, true),
            $repository,
            $client ?? new NullAeatSubmissionClient(),
            $dispatcher ?? new EventDispatcher(),
            ['nif' => self::GLOBAL_ISSUER, 'name' => 'Global Issuer'],
            ['manufacturer_nif' => self::GLOBAL_ISSUER, 'manufacturer_name' => 'Nowo.tech', 'name' => 'VerifactuBundle', 'id' => '01', 'version' => '1.11.0'],
            ['number' => '001'],
            'verifactu',
            false,
            logger: $logger,
            recordStore: $store,
            issuerRegistry: $registry,
        );
    }

    /**
     * A valid F1 Alta of the issuer, optionally with one recipient (generation time stamped by the processor).
     */
    public static function record(string $issuerNif, string $number, ?Recipient $recipient = null): BillingRecord
    {
        return new BillingRecord(RecordType::Alta, $issuerNif, $number, '09-07-2026', 'F1', '21.00', '121.00', '', operationDescription: 'Multi issuer', recipients: $recipient instanceof Recipient ? [$recipient] : []);
    }

    /**
     * A self-signed PEM certificate with its key, whose subject carries the given fields (e.g. serialNumber
     * "IDCES-10000001S"). Generated at runtime; no password.
     *
     * @param array<string, string> $subject
     */
    public static function certificate(array $subject): Certificate
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new RuntimeException('Cannot generate a test key.');
        }
        $csr = openssl_csr_new($subject + ['countryName' => 'ES', 'commonName' => 'Test certificate'], $key, ['digest_alg' => 'sha256']);
        if ($csr === false || $csr === true) {
            throw new RuntimeException('Cannot build a test certificate request.');
        }
        $x509 = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        $pem  = '';
        $cert = '';
        if ($x509 === false || !openssl_pkey_export($key, $pem) || !openssl_x509_export($x509, $cert)) {
            throw new RuntimeException('Cannot export the test certificate.');
        }

        return Certificate::fromContents($pem . $cert, null, Certificate::FORMAT_PEM);
    }
}
