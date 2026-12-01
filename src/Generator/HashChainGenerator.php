<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Generator;

use Nowo\VerifactuBundle\Model\Amount;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\CodeNormalizer;
use Nowo\VerifactuBundle\Model\RecordType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Computes AEAT SHA-256 fingerprints and hash chains for billing records.
 *
 * @see Orden HAC/1177/2024, artículo 13 — field order and concatenation format.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
#[AsAlias(id: self::SERVICE_NAME, public: true)]
final class HashChainGenerator
{
    public const SERVICE_NAME = 'nowo_verifactu.generator.hash_chain_generator';

    /**
     * Builds the canonical input string for a billing record fingerprint.
     */
    public function buildInputString(BillingRecord $record): string
    {
        if ($record->recordType === RecordType::Alta) {
            return $this->buildAltaInputString($record, Amount::canonical(...));
        }

        return $this->buildAnulacionInputString($record);
    }

    /**
     * Computes the uppercase SHA-256 hex fingerprint for a billing record.
     */
    public function computeHash(BillingRecord $record): string
    {
        $input = $this->buildInputString($record);

        return strtoupper(hash('sha256', $input));
    }

    /**
     * Verifies that a stored hash matches the record data.
     *
     * The AEAT treats an amount with one or two decimals as the same value in the fingerprint (hash specification
     * v0.1.2, §3), so a hash over the canonical amounts ("12.30") and a hash over the amounts without insignificant
     * zeros ("12.3", as VerifactuBundle 1.1 – 1.4.1 computed it) are both accepted.
     */
    public function verifyHash(BillingRecord $record, string $expectedHash): bool
    {
        $expected = strtoupper(trim($expectedHash));
        if (hash_equals($expected, $this->computeHash($record))) {
            return true;
        }

        if ($record->recordType !== RecordType::Alta) {
            return false;
        }

        // Also the forms 1.12.0 and earlier could have chained: amounts without insignificant zeros, and/or TipoFactura
        // trimmed but not upper-cased (a record with validate_xsd off and a lower-case code).
        foreach ([[Amount::withoutTrailingZeros(...), false], [Amount::canonical(...), true], [Amount::withoutTrailingZeros(...), true]] as [$amount, $trimOnly]) {
            if (hash_equals($expected, strtoupper(hash('sha256', $this->buildAltaInputString($record, $amount, $trimOnly))))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verifies chain integrity: previous hash in record matches stored previous hash.
     */
    public function verifyChainLink(BillingRecord $record, ?string $storedPreviousHash): bool
    {
        $recordPrevious = $record->previousHash ?? '';

        if ($storedPreviousHash === null) {
            return $recordPrevious === '';
        }

        return hash_equals(strtoupper($storedPreviousHash), strtoupper($recordPrevious));
    }

    /**
     * @param callable(string): string $amount
     * @param bool $trimOnly TipoFactura as VerifactuBundle 1.12.0 and earlier hashed it (trimmed, not upper-cased)
     */
    private function buildAltaInputString(BillingRecord $record, callable $amount, bool $trimOnly = false): string
    {
        $fields = [
            'IDEmisorFactura'          => $this->normalize($record->issuerNif),
            'NumSerieFactura'          => $this->normalize($record->invoiceSeriesNumber),
            'FechaExpedicionFactura'   => $this->normalize($record->issueDate),
            'TipoFactura'              => $trimOnly ? $this->normalize($record->invoiceType) : CodeNormalizer::invoiceType($record->invoiceType),
            'CuotaTotal'               => $amount($record->totalTaxAmount),
            'ImporteTotal'             => $amount($record->totalAmount),
            'Huella'                   => $this->normalize($record->previousHash ?? ''),
            'FechaHoraHusoGenRegistro' => $this->normalize($record->generatedAt),
        ];

        return $this->concatenateFields($fields);
    }

    private function buildAnulacionInputString(BillingRecord $record): string
    {
        // RegistroAnulacion/IDFactura uses the *Anulada element names (AEAT hash spec v0.1.2, §3.b).
        $fields = [
            'IDEmisorFacturaAnulada'        => $this->normalize($record->issuerNif),
            'NumSerieFacturaAnulada'        => $this->normalize($record->invoiceSeriesNumber),
            'FechaExpedicionFacturaAnulada' => $this->normalize($record->issueDate),
            'Huella'                        => $this->normalize($record->previousHash ?? ''),
            'FechaHoraHusoGenRegistro'      => $this->normalize($record->generatedAt),
        ];

        return $this->concatenateFields($fields);
    }

    /**
     * @param array<string, string> $fields
     */
    private function concatenateFields(array $fields): string
    {
        $parts = [];
        foreach ($fields as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        return implode('&', $parts);
    }

    private function normalize(string $value): string
    {
        return trim($value);
    }
}
