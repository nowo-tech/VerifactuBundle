<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Signer;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use Nowo\VerifactuBundle\Certificate\Certificate;
use Nowo\VerifactuBundle\Certificate\CertificateHolderVerifier;
use Nowo\VerifactuBundle\Certificate\CertificateLoader;
use Nowo\VerifactuBundle\Certificate\CertificateProviderInterface;
use Nowo\VerifactuBundle\Exception\IssuerCertificateMismatchException;
use Nowo\VerifactuBundle\Model\IssuerProfile;
use Nowo\VerifactuBundle\Provider\IssuerRegistryInterface;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Enveloped XML-DSig signer for AEAT billing records (No-Veri*Factu). Despite the class name, the signature is plain
 * XML-DSig (exclusive C14N, RSA-SHA256, SHA-256), not full XAdES.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
#[AsAlias(id: self::SERVICE_NAME, public: true)]
final class XadesBillingRecordSigner implements BillingRecordSignerInterface
{
    public const SERVICE_NAME = 'nowo_verifactu.signer.xades';

    /**
     * Receives the certificate loader and the configured certificate path and password, or a certificate provider.
     *
     * With a provider, the certificate is asked on every signature for the issuer of the record (IDEmisorFactura /
     * IDEmisorFacturaAnulada of the XML), and the static path is ignored. With an issuer registry (1.11) that issuer
     * must be registered and the certificate must identify its expected holder, or nothing is signed
     * (IssuerCertificateMismatchException).
     */
    public function __construct(
        private readonly CertificateLoader $certificateLoader,
        private readonly ?string $certificatePath = null,
        #[SensitiveParameter]
        private readonly ?string $certificatePassword = null,
        private readonly ?CertificateProviderInterface $certificateProvider = null,
        private readonly ?IssuerRegistryInterface $issuerRegistry = null,
        private readonly CertificateHolderVerifier $holderVerifier = new CertificateHolderVerifier(),
    ) {
    }

    /**
     * Signs the billing record XML with an enveloped XML-DSig signature.
     */
    public function sign(string $xml): string
    {
        $certificate = $this->certificateProvider instanceof CertificateProviderInterface
            ? $this->certificateProvider->getCertificate($this->issuerOf($xml))
            : ($this->certificatePath === null || $this->certificatePath === '' ? null : Certificate::fromPath($this->certificatePath, $this->certificatePassword));
        if (!$certificate instanceof Certificate) {
            throw new InvalidArgumentException('A certificate path is required for XAdES signing.');
        }
        if ($this->issuerRegistry instanceof IssuerRegistryInterface) {
            $nif     = strtoupper(trim($this->issuerOf($xml)));
            $profile = $this->issuerRegistry->getIssuerProfile($nif);
            if (!$profile instanceof IssuerProfile || $profile->normalizedNif() !== $nif) {
                throw new IssuerCertificateMismatchException(IssuerCertificateMismatchException::REASON_UNKNOWN_ISSUER);
            }
            $this->holderVerifier->assertIdentifies($certificate, $profile);
        }

        $material = $this->certificateLoader->loadCertificate($certificate);

        $document                     = new DOMDocument();
        $document->preserveWhiteSpace = false;
        $document->formatOutput       = false;
        if (!@$document->loadXML($xml)) {
            throw new InvalidArgumentException('Unable to load billing record XML for signing.');
        }

        $root = $document->documentElement;
        // @codeCoverageIgnoreStart
        if (!$root instanceof DOMElement) {
            throw new InvalidArgumentException('Billing record XML has no root element.');
        }
        // @codeCoverageIgnoreEnd

        $dsig = new XMLSecurityDSig();
        $dsig->setCanonicalMethod(XMLSecurityDSig::EXC_C14N);
        // XMLSecurityDSig::addReference PHPDoc expects DOMDocument (library signs documentElement).
        $dsig->addReference(
            $document,
            XMLSecurityDSig::SHA256,
            ['http://www.w3.org/2000/09/xmldsig#enveloped-signature'],
            ['force_uri' => true],
        );

        $key = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'private']);
        $key->loadKey($material['private_key'], false);
        $dsig->sign($key);
        $dsig->add509Cert($material['certificate'], true, false, ['issuerSerial' => true]);
        $dsig->appendSignature($root);

        return $document->saveXML() ?: $xml;
    }

    /**
     * The issuer NIF of the record (the first IDEmisorFactura / IDEmisorFacturaAnulada; RegistroAnterior comes later).
     */
    private function issuerOf(string $xml): string
    {
        return preg_match('/<(?:[\w.-]+:)?IDEmisorFactura(?:Anulada)?>([^<]*)</', $xml, $matches) === 1 ? strtoupper(trim($matches[1])) : '';
    }
}
