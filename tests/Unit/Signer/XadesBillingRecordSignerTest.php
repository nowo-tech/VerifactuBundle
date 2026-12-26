<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\Signer;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Exception;
use InvalidArgumentException;
use Nowo\VerifactuBundle\Certificate\Certificate;
use Nowo\VerifactuBundle\Certificate\CertificateLoader;
use Nowo\VerifactuBundle\Certificate\CertificateProviderInterface;
use Nowo\VerifactuBundle\Generator\BillingRecordXmlGenerator;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Signer\XadesBillingRecordSigner;
use PHPUnit\Framework\TestCase;
use RobRichards\XMLSecLibs\XMLSecEnc;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

use function dirname;

use const OPENSSL_KEYTYPE_RSA;

/**
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class XadesBillingRecordSignerTest extends TestCase
{
    private const REFERENCE_RECORD_XML = '<sum1:RegistroAlta xmlns:sum1="https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroInformacion.xsd"><sum1:IDFactura><sum1:IDEmisorFactura>89890001K</sum1:IDEmisorFactura><sum1:NumSerieFactura>FAC-2026-001</sum1:NumSerieFactura></sum1:IDFactura><sum1:Huella>ABCDEF</sum1:Huella></sum1:RegistroAlta>';

    private string $certificatePath;

    protected function setUp(): void
    {
        $this->certificatePath = dirname(__DIR__, 2) . '/Fixtures/certs/test.p12';
    }

    public function testSignsBillingRecordXmlWithPkcs12Certificate(): void
    {
        $generator = new BillingRecordXmlGenerator();
        $record    = new BillingRecord(
            RecordType::Alta,
            '89890001K',
            'FAC-2026-001',
            '09-07-2026',
            'F1',
            '21.00',
            '121.00',
            '2026-07-09T16:00:00+02:00',
            hash: 'ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789',
            issuerName: 'Demo Company SL',
            operationDescription: 'Signed invoice',
        );

        $xml = $generator->generate(
            $record,
            ['name' => 'Demo Company SL'],
            [
                'manufacturer_name' => 'Nowo.tech',
                'manufacturer_nif'  => '89890001K',
                'name'              => 'VerifactuBundle',
                'id'                => '01',
                'version'           => '1.0.0',
            ],
            ['number' => '001'],
        );

        $signer = new XadesBillingRecordSigner(
            new CertificateLoader(),
            $this->certificatePath,
            'test',
        );

        $signedXml = $signer->sign($xml);

        self::assertStringContainsString('Signature', $signedXml);
        self::assertStringContainsString('RegistroAlta', $signedXml);
        self::assertNotSame($xml, $signedXml);
    }

    public function testPemCertificateSignatureVerifiesWithItsCertificate(): void
    {
        $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($privateKey);
        $csr = openssl_csr_new(['commonName' => 'Verifactu PEM round trip'], $privateKey);
        self::assertNotFalse($csr);
        self::assertNotTrue($csr);
        $x509 = openssl_csr_sign($csr, null, $privateKey, 1);
        self::assertNotFalse($x509);

        $password = bin2hex(random_bytes(8));
        $keyPem   = '';
        $certPem  = '';
        self::assertTrue(openssl_pkey_export($privateKey, $keyPem, $password));
        self::assertTrue(openssl_x509_export($x509, $certPem));

        $pemPath = sys_get_temp_dir() . '/verifactu-sign-' . uniqid('', true) . '.pem';
        file_put_contents($pemPath, $keyPem . "\n" . $certPem);

        try {
            $signedXml = (new XadesBillingRecordSigner(new CertificateLoader(), $pemPath, $password))
                ->sign('<RegistroAlta><IDFactura>FAC-PEM-001</IDFactura></RegistroAlta>');
        } finally {
            @unlink($pemPath);
        }

        $document = new DOMDocument();
        self::assertTrue($document->loadXML($signedXml));

        $dsig      = new XMLSecurityDSig();
        $signature = $dsig->locateSignature($document);
        self::assertNotNull($signature);
        $dsig->canonicalizeSignedInfo();
        self::assertTrue($dsig->validateReference());

        $key = $dsig->locateKey();
        self::assertInstanceOf(XMLSecurityKey::class, $key);
        XMLSecEnc::staticLocateKeyInfo($key, $signature);
        self::assertSame(1, $dsig->verify($key));

        // The embedded certificate is the one generated above (not the private key or the whole PEM file).
        $embedded = $key->getX509Certificate();
        self::assertNotNull($embedded);
        self::assertSame(openssl_x509_fingerprint($x509, 'sha256'), openssl_x509_fingerprint($embedded, 'sha256'));
    }

    public function testPkcs12SignatureRoundTripUsesTheExpectedAlgorithms(): void
    {
        $signedXml = $this->fixtureSigner()->sign(self::REFERENCE_RECORD_XML);

        $document = new DOMDocument();
        self::assertTrue($document->loadXML($signedXml));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ds', XMLSecurityDSig::XMLDSIGNS);

        // One enveloped signature on the record root: exclusive C14N, RSA-SHA256, one whole-document SHA-256 reference.
        self::assertSame(1, $this->nodeCount($xpath, '/*/ds:Signature'));
        self::assertSame(XMLSecurityDSig::EXC_C14N, $this->attribute($xpath, '//ds:SignedInfo/ds:CanonicalizationMethod/@Algorithm'));
        self::assertSame(XMLSecurityKey::RSA_SHA256, $this->attribute($xpath, '//ds:SignedInfo/ds:SignatureMethod/@Algorithm'));
        self::assertSame(1, $this->nodeCount($xpath, '//ds:SignedInfo/ds:Reference'));
        self::assertSame('', $this->attribute($xpath, '//ds:SignedInfo/ds:Reference/@URI'));
        self::assertSame(XMLSecurityDSig::SHA256, $this->attribute($xpath, '//ds:Reference/ds:DigestMethod/@Algorithm'));
        self::assertSame(1, $this->nodeCount($xpath, '//ds:Reference/ds:Transforms/ds:Transform'));
        self::assertSame('http://www.w3.org/2000/09/xmldsig#enveloped-signature', $this->attribute($xpath, '//ds:Reference/ds:Transforms/ds:Transform/@Algorithm'));
        self::assertSame(1, $this->nodeCount($xpath, '//ds:KeyInfo/ds:X509Data/ds:X509IssuerSerial/ds:X509SerialNumber'));

        $dsig      = new XMLSecurityDSig();
        $signature = $dsig->locateSignature($document);
        self::assertNotNull($signature);
        $dsig->canonicalizeSignedInfo();
        self::assertTrue($dsig->validateReference());
        $key = $dsig->locateKey();
        self::assertInstanceOf(XMLSecurityKey::class, $key);
        XMLSecEnc::staticLocateKeyInfo($key, $signature);
        self::assertSame(1, $dsig->verify($key));

        $p12 = [];
        self::assertTrue(openssl_pkcs12_read((string) file_get_contents($this->certificatePath), $p12, 'test'));
        $embedded = $key->getX509Certificate();
        self::assertNotNull($embedded);
        self::assertSame(openssl_x509_fingerprint($p12['cert'], 'sha256'), openssl_x509_fingerprint($embedded, 'sha256'));
    }

    public function testTamperedSignedRecordFailsReferenceValidation(): void
    {
        $signedXml = str_replace('FAC-2026-001', 'FAC-2026-002', $this->fixtureSigner()->sign(self::REFERENCE_RECORD_XML));

        $document = new DOMDocument();
        self::assertTrue($document->loadXML($signedXml));
        $dsig = new XMLSecurityDSig();
        self::assertNotNull($dsig->locateSignature($document));
        $dsig->canonicalizeSignedInfo();

        // The record content changed, so the SHA-256 digest of the reference no longer matches its DigestValue.
        // Control: the same computation matches the DigestValue of the untouched signed record.
        $untampered = $this->load($this->fixtureSigner()->sign(self::REFERENCE_RECORD_XML));
        self::assertSame($this->attribute($this->dsigXPath($untampered), '//ds:Reference/ds:DigestValue'), $this->envelopedDigest($untampered));
        self::assertNotSame($this->attribute($this->dsigXPath($document), '//ds:Reference/ds:DigestValue'), $this->envelopedDigest($document));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Reference validation failed');
        $dsig->validateReference();
    }

    /**
     * RSA PKCS#1 v1.5 signatures are deterministic: the same record and key give the same bytes. The reference file
     * was produced with robrichards/xmlseclibs 4.0.2 and 5.0.3 produces the same output, so a library upgrade that
     * changes canonicalization, digest, signature or KeyInfo output fails here.
     */
    public function testSignatureIsByteIdenticalToTheReferenceSignature(): void
    {
        self::assertSame(
            file_get_contents(dirname(__DIR__, 2) . '/Fixtures/signed/registro-alta-signed.xml'),
            $this->fixtureSigner()->sign(self::REFERENCE_RECORD_XML),
        );
    }

    public function testCertificateProviderIsAskedForTheIssuerOfTheRecord(): void
    {
        $provider = $this->createMock(CertificateProviderInterface::class);
        $provider->expects(self::once())->method('getCertificate')->with('89890001K')
            ->willReturn(Certificate::fromContents((string) file_get_contents($this->certificatePath), 'test'));
        $signer = new XadesBillingRecordSigner(new CertificateLoader(), '/ignored/static.p12', null, $provider);

        $signed = $signer->sign('<RegistroAnulacion xmlns="urn:x"><IDFactura><IDEmisorFacturaAnulada>89890001K</IDEmisorFacturaAnulada></IDFactura></RegistroAnulacion>');

        self::assertStringContainsString('SignatureValue', $signed);
    }

    public function testCertificateProviderWithoutCertificateForTheIssuerRefusesToSign(): void
    {
        $provider = $this->createMock(CertificateProviderInterface::class);
        $provider->method('getCertificate')->with('')->willReturn(null);

        $this->expectException(InvalidArgumentException::class);
        (new XadesBillingRecordSigner(new CertificateLoader(), null, null, $provider))->sign('<RegistroAlta/>');
    }

    public function testSignThrowsWhenCertificatePathIsMissing(): void
    {
        $signer = new XadesBillingRecordSigner(new CertificateLoader(), null, null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('certificate path is required');
        $signer->sign('<RegistroAlta/>');
    }

    public function testSignThrowsWhenXmlIsInvalid(): void
    {
        $signer = new XadesBillingRecordSigner(
            new CertificateLoader(),
            $this->certificatePath,
            'test',
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unable to load billing record XML');
        $signer->sign('not-xml');
    }

    private function fixtureSigner(): XadesBillingRecordSigner
    {
        return new XadesBillingRecordSigner(new CertificateLoader(), $this->certificatePath, 'test');
    }

    private function attribute(DOMXPath $xpath, string $expression): ?string
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->item(0)?->nodeValue;
    }

    private function load(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml));

        return $document;
    }

    private function dsigXPath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('ds', XMLSecurityDSig::XMLDSIGNS);

        return $xpath;
    }

    /**
     * SHA-256 (base64) of the record without its Signature, exclusive C14N: what the reference DigestValue must be.
     */
    private function envelopedDigest(DOMDocument $document): string
    {
        $copy      = $this->load((string) $document->saveXML());
        $signature = $this->dsigXPath($copy)->query('/*/ds:Signature');
        self::assertNotFalse($signature);
        $node = $signature->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        $node->parentNode?->removeChild($node);
        $root = $copy->documentElement;
        self::assertNotNull($root);
        $canonical = $root->C14N(true, false);
        self::assertNotFalse($canonical);

        return base64_encode(hash('sha256', $canonical, true));
    }

    private function nodeCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    public function testSignThrowsWhenXmlIsEmptyDocument(): void
    {
        $signer = new XadesBillingRecordSigner(
            new CertificateLoader(),
            $this->certificatePath,
            'test',
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unable to load billing record XML');
        // libxml rejects declaration-only / comment-only payloads before documentElement is set
        $signer->sign('<?xml version="1.0"?><!-- empty -->');
    }
}
