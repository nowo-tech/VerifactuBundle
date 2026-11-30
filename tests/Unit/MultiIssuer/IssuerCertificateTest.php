<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\MultiIssuer;

use Nowo\VerifactuBundle\Certificate\Certificate;
use Nowo\VerifactuBundle\Certificate\CertificateHolderVerifier;
use Nowo\VerifactuBundle\Certificate\CertificateLoader;
use Nowo\VerifactuBundle\Certificate\CertificateProviderInterface;
use Nowo\VerifactuBundle\Client\AeatEndpointResolver;
use Nowo\VerifactuBundle\Client\SoapAeatSubmissionClient;
use Nowo\VerifactuBundle\Client\SoapEnvelopeBuilder;
use Nowo\VerifactuBundle\Client\SoapTransportInterface;
use Nowo\VerifactuBundle\Event\BeforeBillingRecordGenerationEvent;
use Nowo\VerifactuBundle\Event\VerifactuEvents;
use Nowo\VerifactuBundle\Exception\IssuerCertificateMismatchException;
use Nowo\VerifactuBundle\Model\AeatEnvironment;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\IssuerProfile;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Provider\InMemoryIssuerRegistry;
use Nowo\VerifactuBundle\Repository\InMemoryHashChainRepository;
use Nowo\VerifactuBundle\Signer\XadesBillingRecordSigner;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * 1.11: with an issuer registry, the certificate used for an issuer must identify that issuer (or the holder its
 * profile declares); a wrong-issuer certificate is refused before anything is signed or transmitted.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class IssuerCertificateTest extends TestCase
{
    /** @var array<string, Certificate> */
    private array $certificates = [];

    protected function setUp(): void
    {
        $this->certificates = [
            TwoIssuerRegistry::ISSUER_A => MultiIssuerFixtures::certificate(['serialNumber' => 'IDCES-' . TwoIssuerRegistry::ISSUER_A]),
            TwoIssuerRegistry::ISSUER_B => MultiIssuerFixtures::certificate(['organizationIdentifier' => 'VATES-' . TwoIssuerRegistry::ISSUER_B]),
            'cn'                        => MultiIssuerFixtures::certificate(['commonName' => 'FERNANDEZ GARCIA MARIA - ' . TwoIssuerRegistry::ISSUER_A . ' (R: ' . TwoIssuerRegistry::ISSUER_B . ')']),
            'uid'                       => MultiIssuerFixtures::certificate(['UID' => TwoIssuerRegistry::ISSUER_B, 'serialNumber' => 'NOT-A-NIF']),
            'none'                      => MultiIssuerFixtures::certificate(['commonName' => 'No tax id here 12345678A']),
            // A representative's certificate: the person (A) acts for the entity B12345674.
            'representative' => MultiIssuerFixtures::certificate(['serialNumber' => 'IDCES-' . TwoIssuerRegistry::ISSUER_A, 'organizationIdentifier' => 'VATES-B12345674', 'commonName' => TwoIssuerRegistry::ISSUER_A . ' NOMBRE (R: B12345674)']),
            // A personal certificate whose common name happens to carry a company tax id.
            'cif-in-cn'    => MultiIssuerFixtures::certificate(['serialNumber' => 'IDCES-' . TwoIssuerRegistry::ISSUER_A, 'commonName' => 'NOMBRE - ' . TwoIssuerRegistry::ISSUER_A . ' B12345674']),
            'lower-prefix' => MultiIssuerFixtures::certificate(['serialNumber' => 'idces-' . strtolower(TwoIssuerRegistry::ISSUER_A)]),
            'other-prefix' => MultiIssuerFixtures::certificate(['serialNumber' => 'PASES-' . TwoIssuerRegistry::ISSUER_A]),
        ];
    }

    public function testHolderNifsAreReadFromTheSubject(): void
    {
        $verifier = new CertificateHolderVerifier(new CertificateLoader());

        self::assertSame([TwoIssuerRegistry::ISSUER_A], $verifier->holderNifs($this->certificates[TwoIssuerRegistry::ISSUER_A]));
        self::assertSame([TwoIssuerRegistry::ISSUER_B], $verifier->holderNifs($this->certificates[TwoIssuerRegistry::ISSUER_B]));
        // Common name tokens: the holder and the represented entity; a nine-letter word is never a NIF.
        self::assertSame([TwoIssuerRegistry::ISSUER_A, TwoIssuerRegistry::ISSUER_B], $verifier->holderNifs($this->certificates['cn']));
        self::assertSame([TwoIssuerRegistry::ISSUER_B], $verifier->holderNifs($this->certificates['uid']));
        // 12345678A has a wrong check letter.
        self::assertSame([], $verifier->holderNifs($this->certificates['none']));
        // ZFS-L1: the entity is the holder of a representative certificate; a CN token never adds to a structured holder.
        self::assertSame(['B12345674'], $verifier->holderNifs($this->certificates['representative']));
        self::assertSame([TwoIssuerRegistry::ISSUER_A], $verifier->holderNifs($this->certificates['cif-in-cn']));
        self::assertSame([TwoIssuerRegistry::ISSUER_A], $verifier->holderNifs($this->certificates['lower-prefix']));
        self::assertSame([], $verifier->holderNifs($this->certificates['other-prefix']));
    }

    public function testRepresentativeCertificateIdentifiesTheEntityAndTheNamedPersonOnly(): void
    {
        $verifier = new CertificateHolderVerifier();
        $verifier->assertIdentifies($this->certificates['representative'], new IssuerProfile('B12345674', 'B', AeatEnvironment::Sandbox));
        // The representative's own NIF counts only when the profile names it as the certificate holder.
        $verifier->assertIdentifies($this->certificates['representative'], new IssuerProfile(TwoIssuerRegistry::ISSUER_B, 'B', AeatEnvironment::Sandbox, null, TwoIssuerRegistry::ISSUER_A));

        foreach ([[$this->certificates['representative'], TwoIssuerRegistry::ISSUER_A], [$this->certificates['cif-in-cn'], 'B12345674']] as [$certificate, $issuer]) {
            try {
                $verifier->assertIdentifies($certificate, new IssuerProfile($issuer, 'X', AeatEnvironment::Sandbox));
                self::fail('Not the holder: ' . $issuer);
            } catch (IssuerCertificateMismatchException $exception) {
                self::assertSame(IssuerCertificateMismatchException::REASON_WRONG_HOLDER, $exception->reason);
            }
        }
    }

    public function testWrongCertificateIsRefusedBeforeTheRecordIsChained(): void
    {
        $transport = $this->transport();
        $client    = $this->client($transport, $this->provider([TwoIssuerRegistry::ISSUER_A => $this->certificates[TwoIssuerRegistry::ISSUER_B]]));
        $heads     = new InMemoryHashChainRepository();

        try {
            MultiIssuerFixtures::processor($heads, client: $client)->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'P-1'), submitToAeat: true);
            self::fail('A wrong certificate must be refused.');
        } catch (IssuerCertificateMismatchException) {
        }
        // ZFS-L4: the head did not move and nothing was sent.
        self::assertNull($heads->getLastState(TwoIssuerRegistry::ISSUER_A));
        self::assertSame([], $transport->calls);
        // Without submission nothing is checked and the record is chained.
        self::assertSame([], MultiIssuerFixtures::processor($heads, client: $client)->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'P-2'))['errors']);
        // Without a registry the client has nothing to check.
        (new SoapAeatSubmissionClient(new SoapEnvelopeBuilder(), new AeatEndpointResolver(), $transport, ['nif' => 'x'], 'verifactu', 'sandbox', null, null))->assertIssuerCertificate(TwoIssuerRegistry::ISSUER_A);
    }

    public function testCabeceraTakesTheProfileNameAfterAListenerMovedTheRecord(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(VerifactuEvents::BEFORE_BILLING_RECORD_GENERATION, static function (BeforeBillingRecordGenerationEvent $event): void {
            $record = $event->getRecord();
            $event->setRecord(new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_B, $record->invoiceSeriesNumber, $record->issueDate, 'F1', '21.00', '121.00', '', operationDescription: 'moved'));
        });
        $transport = $this->transport();
        $client    = $this->client($transport, $this->provider($this->certificates));

        $result = MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), client: $client, dispatcher: $dispatcher)->process(MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, 'C-1'), submitToAeat: true);
        self::assertSame([], $result['errors']);
        self::assertStringContainsString('<sf:NombreRazon>Issuer B Test SL</sf:NombreRazon><sf:NIF>' . TwoIssuerRegistry::ISSUER_B . '</sf:NIF>', $transport->calls[0]['payload']);
        self::assertStringContainsString('<NombreRazonEmisor>Issuer B Test SL</NombreRazonEmisor>', $transport->calls[0]['payload']);

        // A stored record that still names another issuer is sent with the profile's name in the Cabecera.
        $stale = new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_B, 'C-2', '09-07-2026', 'F1', '21.00', '121.00', '2026-07-09T10:00:00+02:00', xml: '<RegistroAlta/>', issuerName: 'Issuer A Test SL');
        $client->submitBatch([$stale]);
        self::assertStringContainsString('<sf:NombreRazon>Issuer B Test SL</sf:NombreRazon>', $transport->calls[1]['payload']);
    }

    public function testAssertIdentifies(): void
    {
        $verifier = new CertificateHolderVerifier();
        $profileA = new IssuerProfile(TwoIssuerRegistry::ISSUER_A, 'A', AeatEnvironment::Sandbox);
        $verifier->assertIdentifies($this->certificates[TwoIssuerRegistry::ISSUER_A], $profileA);
        // A representative's certificate, declared as the certificate holder of the profile.
        $verifier->assertIdentifies($this->certificates[TwoIssuerRegistry::ISSUER_B], new IssuerProfile(TwoIssuerRegistry::ISSUER_A, 'A', AeatEnvironment::Sandbox, null, TwoIssuerRegistry::ISSUER_B));

        foreach ([[$this->certificates[TwoIssuerRegistry::ISSUER_B], IssuerCertificateMismatchException::REASON_WRONG_HOLDER], [$this->certificates['none'], IssuerCertificateMismatchException::REASON_WRONG_HOLDER], [Certificate::fromContents('not a certificate', null, Certificate::FORMAT_PEM), IssuerCertificateMismatchException::REASON_UNREADABLE]] as [$certificate, $reason]) {
            try {
                $verifier->assertIdentifies($certificate, $profileA);
                self::fail('The certificate must be refused.');
            } catch (IssuerCertificateMismatchException $exception) {
                self::assertSame($reason, $exception->reason);
                self::assertStringNotContainsString(TwoIssuerRegistry::ISSUER_A, $exception->getMessage());
            }
        }
        self::assertStringContainsString('not registered', (new IssuerCertificateMismatchException(IssuerCertificateMismatchException::REASON_UNKNOWN_ISSUER))->getMessage());
    }

    public function testSoapClientSendsEachIssuerWithItsOwnHeaderAndEnvironment(): void
    {
        $transport = $this->transport();
        $client    = $this->client($transport, $this->provider($this->certificates));

        self::assertTrue($client->submit($this->chained(TwoIssuerRegistry::ISSUER_A, 'S-1'))['success']);
        self::assertTrue($client->submitBatch([$this->chained(TwoIssuerRegistry::ISSUER_B, 'S-2')])->isFailure() === false);
        // A record that carries no environment goes to its issuer's.
        $client->submit(new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_B, 'S-3', '09-07-2026', 'F1', '21.00', '121.00', '2026-07-09T10:00:00+02:00', xml: '<RegistroAlta/>'));

        self::assertCount(3, $transport->calls);
        self::assertStringContainsString('<sf:NombreRazon>Issuer A Test SL</sf:NombreRazon><sf:NIF>' . TwoIssuerRegistry::ISSUER_A . '</sf:NIF>', $transport->calls[0]['payload']);
        self::assertStringContainsString('prewww1.aeat.es', $transport->calls[0]['endpoint']);
        self::assertStringContainsString('<sf:NombreRazon>Issuer B Test SL</sf:NombreRazon>', $transport->calls[1]['payload']);
        self::assertStringNotContainsString('prewww', $transport->calls[1]['endpoint']);
        self::assertStringNotContainsString('prewww', $transport->calls[2]['endpoint']);
    }

    public function testSoapClientRefusesAWrongIssuerCertificateBeforeSending(): void
    {
        $transport = $this->transport();
        // The host's provider mixes tenants up: issuer A gets B's certificate.
        $client = $this->client($transport, $this->provider([TwoIssuerRegistry::ISSUER_A => $this->certificates[TwoIssuerRegistry::ISSUER_B]]));

        foreach ([fn () => $client->submit($this->chained(TwoIssuerRegistry::ISSUER_A, 'W-1')), fn () => $client->submitBatch([$this->chained(TwoIssuerRegistry::ISSUER_A, 'W-2')], static fn () => self::fail('Not an attempt: nothing may be transmitted.'))] as $call) {
            try {
                $call();
                self::fail('A certificate of another issuer must be refused.');
            } catch (IssuerCertificateMismatchException $exception) {
                self::assertSame(IssuerCertificateMismatchException::REASON_WRONG_HOLDER, $exception->reason);
            }
        }

        $this->expectException(IssuerCertificateMismatchException::class);
        $this->expectExceptionMessage('not registered');
        try {
            $client->submit(MultiIssuerFixtures::record(MultiIssuerFixtures::GLOBAL_ISSUER, 'U-1'));
        } finally {
            self::assertSame([], $transport->calls);
        }
    }

    public function testSignerRefusesAWrongIssuerCertificate(): void
    {
        $xml      = (string) $this->chained(TwoIssuerRegistry::ISSUER_A, 'X-1')->xml;
        $registry = new TwoIssuerRegistry();

        $signed = (new XadesBillingRecordSigner(new CertificateLoader(), null, null, $this->provider($this->certificates), $registry))->sign($xml);
        self::assertStringContainsString('SignatureValue', $signed);

        try {
            (new XadesBillingRecordSigner(new CertificateLoader(), null, null, $this->provider([TwoIssuerRegistry::ISSUER_A => $this->certificates[TwoIssuerRegistry::ISSUER_B]]), $registry))->sign($xml);
            self::fail('A certificate of another issuer must be refused.');
        } catch (IssuerCertificateMismatchException $exception) {
            self::assertSame(IssuerCertificateMismatchException::REASON_WRONG_HOLDER, $exception->reason);
        }

        $this->expectException(IssuerCertificateMismatchException::class);
        (new XadesBillingRecordSigner(new CertificateLoader(), null, null, $this->provider($this->certificates), new InMemoryIssuerRegistry()))->sign($xml);
    }

    private function chained(string $issuer, string $number): BillingRecord
    {
        return MultiIssuerFixtures::processor(new InMemoryHashChainRepository())->process(MultiIssuerFixtures::record($issuer, $number), persistChainState: false)['record'];
    }

    /**
     * @param array<string, Certificate> $certificates
     */
    private function provider(array $certificates): CertificateProviderInterface
    {
        return new class($certificates) implements CertificateProviderInterface {
            /**
             * @param array<string, Certificate> $certificates
             */
            public function __construct(private readonly array $certificates)
            {
            }

            public function getCertificate(string $issuerNif): ?Certificate
            {
                return $this->certificates[$issuerNif] ?? null;
            }
        };
    }

    private function client(SoapTransportInterface $transport, CertificateProviderInterface $provider): SoapAeatSubmissionClient
    {
        return new SoapAeatSubmissionClient(
            new SoapEnvelopeBuilder(),
            new AeatEndpointResolver(),
            $transport,
            ['nif' => MultiIssuerFixtures::GLOBAL_ISSUER, 'name' => 'Global Issuer'],
            'verifactu',
            'sandbox',
            null,
            null,
            certificateProvider: $provider,
            issuerRegistry: new TwoIssuerRegistry(),
        );
    }

    /**
     * @return object{calls: list<array{endpoint: string, payload: string}>}&SoapTransportInterface
     */
    private function transport(): SoapTransportInterface
    {
        return new class implements SoapTransportInterface {
            /** @var list<array{endpoint: string, payload: string}> */
            public array $calls = [];

            public function send(string $endpoint, string $soapAction, string $payload, string $certificatePath, ?string $certificatePassword, int $timeout): array
            {
                $this->calls[] = ['endpoint' => $endpoint, 'payload' => $payload];

                return ['status_code' => 200, 'body' => '<tikR:RespuestaRegFactuSistemaFacturacion xmlns:tikR="r"><tikR:EstadoEnvio>Correcto</tikR:EstadoEnvio><tikR:CSV>CSV1</tikR:CSV><tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro></tikR:RespuestaRegFactuSistemaFacturacion>'];
            }
        };
    }
}
