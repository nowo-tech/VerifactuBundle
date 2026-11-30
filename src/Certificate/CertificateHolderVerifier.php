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
 * Tells which Spanish NIF an AEAT certificate is issued to, and refuses a certificate that does not identify the issuer
 * it is used for (1.11, issuer registry).
 *
 * Holder rules (ZFS-L1), on the X.509 subject:
 *
 * - organizationIdentifier ("VATES-B12345674", entity seals and representative certificates) is the holder when
 *   present, together with the `(R: <NIF>)` entity of the commonName. The person's serialNumber / UID of such a
 *   certificate (the representative) counts only when the issuer profile names it in `certificateHolderNif`.
 * - Otherwise the serialNumber / UID / x500UniqueIdentifier ("IDCES-12345678Z", personal certificates) is the holder.
 * - Only when the subject has none of those structured fields, the NIF-shaped tokens of the commonName are used as a
 *   fallback.
 *
 * Accepted prefixes: `IDCES-`, `VATES-` and `ES`, case-insensitively; any other prefix is not a Spanish NIF. Only values
 * with a valid check character (SpanishTaxIdValidator) count. A certificate with no holder fails closed. This is an
 * identity check of the subject only: no CA, validity period or trust chain is verified (the AEAT does that on the TLS
 * handshake).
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

    /** Subject fields of a person (or of the certificate itself when no organizationIdentifier is present). */
    private const PERSON_FIELDS = ['serialNumber', 'UID', 'x500UniqueIdentifier'];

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
            $identities = $this->identities($certificate);
        } catch (Throwable) {
            // Wrong password, corrupt file: the loader's own message may name the path; never relayed.
            throw new IssuerCertificateMismatchException(IssuerCertificateMismatchException::REASON_UNREADABLE);
        }
        $expected = $profile->expectedCertificateHolder();
        $holders  = $this->holdersOf($identities);
        // A representative's own NIF counts only when the profile names it as the certificate holder.
        $named = trim((string) $profile->certificateHolderNif) !== '' && in_array($expected, $identities['persons'], true);
        if (!in_array($expected, $holders, true) && !$named) {
            throw new IssuerCertificateMismatchException(IssuerCertificateMismatchException::REASON_WRONG_HOLDER);
        }
    }

    /**
     * The NIFs the certificate is issued to under the holder rules (upper-case, without prefix): the entity when the
     * subject has an organizationIdentifier, otherwise the person, otherwise the commonName tokens.
     *
     * @return list<string>
     */
    public function holderNifs(#[SensitiveParameter] Certificate $certificate): array
    {
        return $this->holdersOf($this->identities($certificate));
    }

    /**
     * @param array{entities: list<string>, persons: list<string>, commonName: list<string>} $identities
     *
     * @return list<string>
     */
    private function holdersOf(array $identities): array
    {
        if ($identities['entities'] !== []) {
            return $identities['entities'];
        }

        return $identities['persons'] !== [] ? $identities['persons'] : $identities['commonName'];
    }

    /**
     * The valid NIFs of the subject, by role: entities (organizationIdentifier, plus the commonName `(R: …)` entity),
     * persons (serialNumber, UID, x500UniqueIdentifier) and the commonName fallback (only when the subject has no
     * structured identifier at all).
     *
     * @return array{entities: list<string>, persons: list<string>, commonName: list<string>}
     */
    private function identities(#[SensitiveParameter] Certificate $certificate): array
    {
        $material = $this->certificateLoader->loadCertificate($certificate);
        $parsed   = openssl_x509_parse($material['certificate']);
        $subject  = is_array($parsed) && is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];

        $entities = $this->structured($this->values($subject['organizationIdentifier'] ?? null));
        $persons  = [];
        foreach (self::PERSON_FIELDS as $field) {
            $persons = [...$persons, ...$this->structured($this->values($subject[$field] ?? null))];
        }
        $commonNames = $this->values($subject['CN'] ?? null);
        $fallback    = [];
        if ($entities === [] && $persons === []) {
            foreach ($commonNames as $commonName) {
                $fallback = [...$fallback, ...$this->tokens($commonName, '/(?<![0-9A-Z])([0-9XYZ][0-9]{7}[A-Z]|[A-HJ-NP-SUVW][0-9]{7}[0-9A-J])(?![0-9A-Z])/')];
            }
        } elseif ($entities !== []) {
            // The represented entity of a representative certificate: "… (R: B12345674)".
            foreach ($commonNames as $commonName) {
                $entities = [...$entities, ...$this->tokens($commonName, '/\(R:\s*([0-9A-Z]{9})\)/')];
            }
        }

        return [
            'entities'   => $this->valid($entities),
            'persons'    => $this->valid($persons),
            'commonName' => $this->valid($fallback),
        ];
    }

    /**
     * Structured identifier values with an accepted prefix (IDCES-, VATES-, ES; any case), without the prefix.
     *
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function structured(array $values): array
    {
        $nifs = [];
        foreach ($values as $value) {
            if (preg_match('/^(?:IDCES-|VATES-|ES)?([0-9A-Z]{9})$/D', strtoupper(trim($value)), $match) === 1) {
                $nifs[] = $match[1];
            }
        }

        return $nifs;
    }

    /**
     * @return list<string>
     */
    private function tokens(string $commonName, string $pattern): array
    {
        return preg_match_all($pattern, strtoupper($commonName), $matches) > 0 ? array_values($matches[1]) : [];
    }

    /**
     * The values with a valid check character, without duplicates, in order.
     *
     * @param list<string> $nifs
     *
     * @return list<string>
     */
    private function valid(array $nifs): array
    {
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
