<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Certificate;

use Nowo\VerifactuBundle\Exception\IssuerCertificateMismatchException;
use Nowo\VerifactuBundle\Model\IssuerProfile;
use Nowo\VerifactuBundle\Validator\SpanishTaxIdValidator;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

use function array_filter;
use function array_values;
use function in_array;
use function is_array;
use function is_string;

/**
 * Tells which Spanish NIFs an AEAT certificate identifies, and refuses a certificate that does not identify the issuer
 * it is used for (1.11, issuer registry).
 *
 * The NIFs are read from the X.509 subject: serialNumber (FNMT / eIDAS "IDCES-12345678Z"), organizationIdentifier
 * ("VATES-B12345678", entity and representative certificates), UID / x500UniqueIdentifier, and the NIF-shaped tokens of
 * the commonName ("NAME - 12345678Z", "12345678Z NAME (R: B12345678)"). Only values with a valid check character
 * (SpanishTaxIdValidator) count, so a nine-letter word is never taken for a NIF. A certificate with none fails closed.
 *
 * Nothing is cached and nothing is logged; the key material lives only for the call.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
#[AsAlias(id: self::SERVICE_NAME, public: true)]
final class CertificateHolderVerifier
{
    public const SERVICE_NAME = 'nowo_verifactu.certificate.holder_verifier';

    /** Subject fields that hold one identifier each (after an optional "IDCES-" / "VATES-" style prefix). */
    private const ID_FIELDS = ['serialNumber', 'organizationIdentifier', 'UID', 'x500UniqueIdentifier'];

    /**
     * Receives the certificate loader and the Spanish tax id validator.
     */
    public function __construct(
        private readonly CertificateLoader $certificateLoader = new CertificateLoader(),
        private readonly SpanishTaxIdValidator $taxIdValidator = new SpanishTaxIdValidator(),
    ) {
    }

    /**
     * Throws unless the certificate identifies the issuer's expected certificate holder.
     *
     * @throws IssuerCertificateMismatchException
     */
    public function assertIdentifies(#[SensitiveParameter] Certificate $certificate, IssuerProfile $profile): void
    {
        try {
            $holders = $this->holderNifs($certificate);
        } catch (Throwable) {
            // Wrong password, corrupt file: the loader's own message may name the path; never relayed.
            throw new IssuerCertificateMismatchException(IssuerCertificateMismatchException::REASON_UNREADABLE);
        }
        if (!in_array($profile->expectedCertificateHolder(), $holders, true)) {
            throw new IssuerCertificateMismatchException(IssuerCertificateMismatchException::REASON_WRONG_HOLDER);
        }
    }

    /**
     * The valid Spanish NIFs the certificate subject identifies (upper-case, without country prefix), in subject order.
     *
     * @return list<string>
     */
    public function holderNifs(#[SensitiveParameter] Certificate $certificate): array
    {
        $material = $this->certificateLoader->loadCertificate($certificate);
        $parsed   = openssl_x509_parse($material['certificate']);
        $subject  = is_array($parsed) && is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];

        $nifs = [];
        foreach (self::ID_FIELDS as $field) {
            foreach ($this->values($subject[$field] ?? null) as $value) {
                if (preg_match('/^(?:[A-Z]{3}ES-|ES)?([0-9A-Z]{9})$/D', strtoupper(trim($value)), $match) === 1) {
                    $nifs[] = $match[1];
                }
            }
        }
        foreach ($this->values($subject['CN'] ?? null) as $commonName) {
            if (preg_match_all('/(?<![0-9A-Z])([0-9XYZKLM][0-9]{7}[A-Z]|[A-HJ-NP-SUVW][0-9]{7}[0-9A-J])(?![0-9A-Z])/', strtoupper($commonName), $matches) > 0) {
                $nifs = [...$nifs, ...$matches[1]];
            }
        }

        $valid = [];
        foreach ($nifs as $nif) {
            if ($this->taxIdValidator->isValid($nif) && !in_array($nif, $valid, true)) {
                $valid[] = $nif;
            }
        }

        return $valid;
    }

    /**
     * @return list<string>
     */
    private function values(mixed $field): array
    {
        if (is_string($field)) {
            return [$field];
        }

        return is_array($field) ? array_values(array_filter($field, is_string(...))) : [];
    }
}
