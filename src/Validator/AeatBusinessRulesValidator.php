<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Validator;

use InvalidArgumentException;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\CodeNormalizer;
use Nowo\VerifactuBundle\Model\Recipient;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Model\RectificationAmount;
use Nowo\VerifactuBundle\Model\TaxBreakdown;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Contracts\Translation\TranslatorInterface;

use function abs;
use function in_array;
use function is_numeric;
use function max;
use function min;
use function number_format;
use function sprintf;

/**
 * Validates AEAT business rules for billing records before hash/XML generation.
 *
 * The rules on the 1.6 fields (recipients, rectification, operation date, ClaveRegimen, CalificacionOperacion /
 * OperacionExenta) follow the AEAT document "Validaciones y errores" v1.2.2, §3.1.3 (items 3 – 7, 13, 15) and the
 * SuministroInformacion.xsd enumerations. They only apply to fields the record sets, so a 1.5 record validates as
 * before. With `$strict` (nowo_verifactu.validation.strict) the validator also rejects what the AEAT rejects because a
 * field earlier versions could not send is missing: recipients on F1, F3, R1 – R4 and TipoRectificativa on R1 – R5.
 *
 * Amounts (1.12): on subject, non-exempt lines (S1 or no CalificacionOperacion, no OperacionExenta), CuotaRepercutida
 * must be round_half_up(BaseImponibleOimporteNoSujeto × TipoImpositivo / 100, 2) and CuotaRecargoEquivalencia
 * round_half_up(BaseImponibleOimporteNoSujeto × TipoRecargoEquivalencia / 100, 2), within the tolerance (default
 * 0.01 € per invoice line of the breakdown's rate, at least 0.01 €), capped by the AEAT margin of ±10.00 € ("Validaciones
 * y errores" v1.2.2, 08/04/2026, §15.7, error 1142), and with the sign of the base (error 1143). With `$strict` a
 * failure refuses the record, except where §15.7 does not validate the amount ("excepto si TipoRectificativa = "I" o
 * TipoFactura "R2","R3""); without `$strict`, and in those cases, it is only logged as a warning. Integer cents or
 * bcmath (TaxAmountCalculator), never float.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
#[AsAlias(id: self::SERVICE_NAME, public: true)]
final class AeatBusinessRulesValidator
{
    public const SERVICE_NAME = 'nowo_verifactu.validator.aeat_business_rules';

    /**
     * Receives the Spanish tax id validator and the translator.
     */
    /** ClaveRegimen values of SuministroInformacion.xsd (IdOperacionesTrascendenciaTributariaType). */
    public const REGIME_KEYS = ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '14', '15', '17', '18', '19', '20', '21'];

    /** ClaveRegimen values allowed with Impuesto 02 (IPSI, Ceuta and Melilla), validations v1.2.2 §15.6. */
    public const IPSI_REGIME_KEYS = ['01', '08', '11', '18', '19', '20'];

    /**
     * Recargo de equivalencia rates allowed for each IVA rate (Ley 37/1992 art. 161, and the temporary 5 %, 2 % and
     * 7.5 % rates of 2023 – 2024); checked with `$strict` only.
     */
    public const SURCHARGE_RATES = [
        '21.00' => ['5.20', '1.75'],
        '10.00' => ['1.40'],
        '7.50'  => ['1.00'],
        '5.00'  => ['0.62'],
        '4.00'  => ['0.50'],
        '2.00'  => ['0.26'],
        '0.00'  => ['0.00'],
    ];

    /** AEAT margin for CuotaRepercutida against base × TipoImpositivo: ±10.00 € (Validaciones v1.2.2 §15.7, error 1142). */
    public const AEAT_AMOUNT_MARGIN = '10.00';

    private const AEAT_AMOUNT_MARGIN_CENTS = 1000;

    private const RECTIFYING_TYPES   = ['R1', 'R2', 'R3', 'R4', 'R5'];
    private const WITHOUT_RECIPIENTS = ['F2', 'R5'];
    private const QUALIFICATIONS     = ['S1', 'S2', 'N1', 'N2'];
    private const EXEMPTIONS         = ['E1', 'E2', 'E3', 'E4', 'E5', 'E6', 'E7', 'E8'];
    private const FOREIGN_ID_TYPES   = ['02', '03', '04', '05', '06', '07'];

    private readonly TaxAmountCalculator $calculator;
    private readonly ?int $toleranceCents;
    private readonly int $toleranceCapCents;

    /**
     * Receives the Spanish tax id validator, the translator, the strict flag and the amount tolerance.
     *
     * @param bool $strict also require the recipients (F1, F3, R1 – R4) and TipoRectificativa (R1 – R5)
     *                     the AEAT requires, and refuse tax amounts that do not match base × rate
     * @param string|null $amountTolerance fixed tolerance per breakdown line, e.g. '0.05' (null = 0.01 € per invoice
     *                                     line of the breakdown's rate, at least 0.01 €)
     * @param string $amountToleranceCap the largest tolerance allowed (default: the AEAT margin, 10.00 €)
     *
     * @throws InvalidArgumentException when a tolerance is not a non-negative amount with up to 2 decimals
     */
    public function __construct(
        private readonly SpanishTaxIdValidator $taxIdValidator,
        private readonly TranslatorInterface $translator,
        private readonly bool $strict = false,
        private readonly ?string $defaultRegimeKey = null,
        ?string $amountTolerance = null,
        string $amountToleranceCap = self::AEAT_AMOUNT_MARGIN,
        private readonly ?LoggerInterface $logger = null,
        ?TaxAmountCalculator $calculator = null,
    ) {
        $this->calculator        = $calculator ?? new TaxAmountCalculator();
        $this->toleranceCents    = $amountTolerance === null ? null : $this->toleranceToCents($amountTolerance, 'amount_tolerance');
        $this->toleranceCapCents = $this->toleranceToCents($amountToleranceCap, 'amount_tolerance_cap');
        if ($this->toleranceCapCents > self::AEAT_AMOUNT_MARGIN_CENTS) {
            throw new InvalidArgumentException(sprintf('nowo_verifactu.validation.amount_tolerance_cap must not exceed the AEAT margin of %s, "%s" given.', self::AEAT_AMOUNT_MARGIN, $amountToleranceCap));
        }
    }

    /**
     * Checks the record against the AEAT business rules.
     *
     * @return list<string> Validation error messages (empty when valid)
     */
    public function validate(BillingRecord $record): array
    {
        $errors = [];

        if (!$this->taxIdValidator->isValid($record->issuerNif)) {
            $errors[] = $this->translator->trans('validation.issuer_nif.invalid', [], 'NowoVerifactuBundle');
        }

        if (trim($record->invoiceSeriesNumber) === '') {
            $errors[] = $this->translator->trans('validation.invoice_series_number.empty', [], 'NowoVerifactuBundle');
        }

        if (!$this->isValidDate($record->issueDate)) {
            $errors[] = $this->translator->trans('validation.issue_date.invalid', [], 'NowoVerifactuBundle');
        }

        if ($record->recordType === RecordType::Alta && trim($record->invoiceType) === '') {
            $errors[] = $this->translator->trans('validation.invoice_type.empty', [], 'NowoVerifactuBundle');
        }

        if ($record->recordType === RecordType::Alta && !$this->isValidAmount($record->totalAmount)) {
            $errors[] = $this->translator->trans('validation.total_amount.invalid', [], 'NowoVerifactuBundle');
        }

        if ($record->recordType === RecordType::Alta && !$this->isValidAmount($record->totalTaxAmount)) {
            $errors[] = $this->translator->trans('validation.total_tax_amount.invalid', [], 'NowoVerifactuBundle');
        }

        if (trim($record->generatedAt) === '') {
            $errors[] = $this->translator->trans('validation.generated_at.empty', [], 'NowoVerifactuBundle');
        }

        if ($record->recordType === RecordType::Alta) {
            foreach ($this->altaFieldErrors($record) as $key) {
                $errors[] = $this->translator->trans($key, [], 'NowoVerifactuBundle');
            }
        }

        if (!$this->hasValidCorrectionFlags($record)) {
            $errors[] = $this->translator->trans('validation.correction_flags.invalid', [], 'NowoVerifactuBundle');
        }

        return $errors;
    }

    /**
     * Subsanacion / RechazoPrevio / SinRegistroPrevio (AEAT Servicios web v1.0.3, Anexo II §9.1 – §10.2): Alta takes
     * Subsanacion S / N and RechazoPrevio N / S / X, where S and X (X: an Alta of a record the AEAT rejected) need
     * Subsanacion S (AEAT Validaciones v1.2.2 §3.1.3 item 2); Anulacion takes SinRegistroPrevio S / N and RechazoPrevio S / N.
     */
    private function hasValidCorrectionFlags(BillingRecord $record): bool
    {
        $flag  = static fn (?string $value): string => strtoupper(trim((string) $value));
        $yesNo = ['', BillingRecord::FLAG_YES, BillingRecord::FLAG_NO];

        if ($record->recordType === RecordType::Alta) {
            return in_array($flag($record->correction), $yesNo, true)
                && in_array($flag($record->previousRejection), [...$yesNo, BillingRecord::PREVIOUS_REJECTION_NOT_REGISTERED], true)
                && $flag($record->withoutPreviousRecord) === ''
                // RechazoPrevio S or X needs Subsanacion S (Validaciones v1.2.2 §3.1.3 item 2; Servicios web §9.1.3).
                && (in_array($flag($record->previousRejection), ['', BillingRecord::FLAG_NO], true) || $flag($record->correction) === BillingRecord::FLAG_YES);
        }

        return $flag($record->correction) === ''
            && in_array($flag($record->previousRejection), $yesNo, true)
            && in_array($flag($record->withoutPreviousRecord), $yesNo, true);
    }

    /**
     * The error returned when a record's issuer NIF differs from the host's issuer provider.
     *
     * @return list<string>
     */
    public function issuerMismatchErrors(): array
    {
        return [$this->translator->trans('validation.issuer_nif.provider_mismatch', [], 'NowoVerifactuBundle')];
    }

    /**
     * The error returned when an issuer registry is configured and does not register the record's issuer NIF (1.11).
     *
     * @return list<string>
     */
    public function unregisteredIssuerErrors(): array
    {
        return [$this->translator->trans('validation.issuer_nif.not_registered', [], 'NowoVerifactuBundle')];
    }

    /**
     * The error returned when a record names its issuer differently from the issuer registry's profile of its NIF
     * (1.11, ZFS-M1).
     *
     * @return list<string>
     */
    public function issuerNameMismatchErrors(): array
    {
        return [$this->translator->trans('validation.issuer_name.profile_mismatch', [], 'NowoVerifactuBundle')];
    }

    /**
     * The error returned when the issuer registry's profile of the record's NIF has no name (1.11, ZFS-v-L1).
     *
     * @return list<string>
     */
    public function issuerProfileNameMissingErrors(): array
    {
        return [$this->translator->trans('validation.issuer_name.profile_missing', [], 'NowoVerifactuBundle')];
    }

    /**
     * Rules on recipients, rectification, operation date and tax lines (validations v1.2.2, §3.1.3).
     *
     * @return list<string> translation keys
     */
    private function altaFieldErrors(BillingRecord $record): array
    {
        $type       = CodeNormalizer::invoiceType($record->invoiceType);
        $rectifying = in_array($type, self::RECTIFYING_TYPES, true);
        $keys       = [];

        // §3.1.3 item 3: TipoRectificativa only, and (strict) always, on R1 – R5.
        $rectificationType = CodeNormalizer::rectificationType($record->rectificationType);
        if ($rectificationType !== '' && (!$rectifying || !in_array($rectificationType, [BillingRecord::RECTIFICATION_BY_SUBSTITUTION, BillingRecord::RECTIFICATION_BY_DIFFERENCES], true))) {
            $keys[] = 'validation.rectification_type.invalid';
        }
        if ($this->strict && $rectifying && $rectificationType === '') {
            $keys[] = 'validation.rectification_type.missing';
        }

        // Items 4 and 5: FacturasRectificadas on R1 – R5, FacturasSustituidas on F3.
        if ($record->rectifiedInvoices !== [] && !$rectifying) {
            $keys[] = 'validation.rectified_invoices.not_allowed';
        }
        if ($record->substitutedInvoices !== [] && $type !== 'F3') {
            $keys[] = 'validation.substituted_invoices.not_allowed';
        }
        foreach ([...$record->rectifiedInvoices, ...$record->substitutedInvoices] as $invoice) {
            if (!$this->taxIdValidator->isValid($invoice->issuerNif) || trim($invoice->invoiceSeriesNumber) === '' || !$this->isValidDate($invoice->issueDate)) {
                $keys[] = 'validation.invoice_reference.invalid';

                break;
            }
        }

        // Item 6: ImporteRectificacion with, and only with, TipoRectificativa S.
        $amount = $record->rectificationAmount;
        if (($rectificationType === BillingRecord::RECTIFICATION_BY_SUBSTITUTION) !== ($amount instanceof RectificationAmount)
            || ($amount instanceof RectificationAmount && (!$this->isValidAmount($amount->base) || !$this->isValidAmount($amount->tax) || ($amount->surcharge !== null && !$this->isValidAmount($amount->surcharge))))
        ) {
            $keys[] = 'validation.rectification_amount.invalid';
        }

        // Item 7: FechaOperacion is a real date.
        if ($record->operationDate !== null && !$this->isValidDate($record->operationDate)) {
            $keys[] = 'validation.operation_date.invalid';
        }

        // Item 13: Destinatarios required on F1, F3, R1 – R4 (strict), not allowed on F2 and R5.
        if ($record->recipients !== [] && in_array($type, self::WITHOUT_RECIPIENTS, true)) {
            $keys[] = 'validation.recipients.not_allowed';
        }
        if ($this->strict && $record->recipients === [] && !in_array($type, self::WITHOUT_RECIPIENTS, true)) {
            $keys[] = 'validation.recipients.missing';
        }
        foreach ($record->recipients as $recipient) {
            if (!$this->isValidRecipient($recipient)) {
                $keys[] = 'validation.recipient.invalid';

                break;
            }
        }

        $lineCounts = $this->lineCounts($record);
        foreach ($record->taxBreakdown as $breakdown) {
            $keys = [...$keys, ...$this->breakdownErrors($breakdown, $type), ...$this->amountErrors($breakdown, $record, $lineCounts)];
        }

        return array_values(array_unique($keys));
    }

    private function isValidRecipient(Recipient $recipient): bool
    {
        if (trim($recipient->name) === '') {
            return false;
        }
        if ($recipient->nif !== null) {
            return $recipient->foreignId === null && $this->taxIdValidator->isValid($recipient->nif);
        }

        $country = strtoupper(trim($recipient->countryCode ?? ''));

        return in_array($recipient->foreignIdType, self::FOREIGN_ID_TYPES, true)
            && trim((string) $recipient->foreignId) !== ''
            && ($country === '' ? $recipient->foreignIdType === Recipient::ID_TYPE_VAT_NUMBER : preg_match('/^[A-Z]{2}$/D', $country) === 1)
            // §3.1.3 item 13: with CodigoPais ES only IDType 03 (passport) or 07 (not registered); IDType 07 only with ES.
            && ($country !== 'ES' || in_array($recipient->foreignIdType, [Recipient::ID_TYPE_PASSPORT, Recipient::ID_TYPE_NOT_REGISTERED], true))
            && ($recipient->foreignIdType !== Recipient::ID_TYPE_NOT_REGISTERED || $country === 'ES');
    }

    /**
     * §15.4 – §15.6: one of CalificacionOperacion / OperacionExenta, a known ClaveRegimen, S2 with rate and tax 0 on
     * F1 / F3 / R1 – R4, no tax on N1, N2 and exempt lines.
     *
     * @return list<string> translation keys
     */
    private function breakdownErrors(TaxBreakdown $breakdown, string $invoiceType): array
    {
        $keys          = [];
        $qualification = strtoupper(trim($breakdown->qualification ?? ''));
        $exemption     = strtoupper(trim($breakdown->exemption ?? ''));

        if (($qualification !== '' && $exemption !== '')
            || ($qualification !== '' && !in_array($qualification, self::QUALIFICATIONS, true))
            || ($exemption !== '' && !in_array($exemption, self::EXEMPTIONS, true))
        ) {
            $keys[] = 'validation.tax_breakdown.qualification.invalid';
        }

        // §15.6: ClaveRegimen only for IVA (01 or no Impuesto), IPSI (02, keys 01 08 11 18 19 20) and IGIC (03).
        $taxType   = trim($breakdown->taxType);
        $regimeKey = $breakdown->regimeKey === null ? null : trim($breakdown->regimeKey);
        if ($regimeKey !== null && (!in_array($regimeKey, self::REGIME_KEYS, true)
            || !in_array($taxType, ['', '01', '02', '03'], true)
            || ($taxType === '02' && !in_array($regimeKey, self::IPSI_REGIME_KEYS, true)))
        ) {
            $keys[] = 'validation.tax_breakdown.regime_key.invalid';
        }

        // §15.5: under the general regime (ClaveRegimen 01) of IVA or IGIC, E2 / E3 (exports) are not allowed. The
        // effective key counts: the explicit one, or xml.default_regime_key where the generator applies it.
        $effectiveKey = $regimeKey ?? (in_array($taxType, ['', '01', '02', '03'], true) && $this->defaultRegimeKey !== null ? trim($this->defaultRegimeKey) : null);
        if ($effectiveKey === '01' && in_array($taxType, ['', '01', '03'], true) && in_array($exemption, ['E2', 'E3'], true)) {
            $keys[] = 'validation.tax_breakdown.exemption_regime.invalid';
        }

        if ($qualification === 'S2' && (!$this->isZero($breakdown->taxRate) || !$this->isZero($breakdown->taxAmount) || in_array($invoiceType, self::WITHOUT_RECIPIENTS, true))) {
            $keys[] = 'validation.tax_breakdown.reverse_charge.invalid';
        }

        if (($exemption !== '' || in_array($qualification, ['N1', 'N2'], true)) && trim($breakdown->taxAmount) !== '' && !$this->isZero($breakdown->taxAmount)) {
            $keys[] = 'validation.tax_breakdown.not_taxed.invalid';
        }

        return [...$keys, ...$this->surchargeErrors($breakdown, $taxType, $qualification, $exemption)];
    }

    /**
     * Recargo de equivalencia (1.11, SuministroInformacion.xsd DetalleType): TipoRecargoEquivalencia (Tipo2.2) and
     * CuotaRecargoEquivalencia (ImporteSgn12.2) together, only on a subject, non-exempt IVA line (S1, Impuesto 01 or
     * none). With `$strict`, the RE rate must be the one of the line's IVA rate (SURCHARGE_RATES).
     *
     * @return list<string> translation keys
     */
    private function surchargeErrors(TaxBreakdown $breakdown, string $taxType, string $qualification, string $exemption): array
    {
        $rate   = trim((string) $breakdown->surchargeRate);
        $amount = trim((string) $breakdown->surchargeAmount);
        if ($rate === '' && $amount === '') {
            return [];
        }
        if ($rate === '' || $amount === ''
            || $exemption !== '' || !in_array($qualification, ['', 'S1'], true) || !in_array($taxType, ['', '01'], true)
            || preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $rate) !== 1 || !$this->isValidAmount($amount)
        ) {
            return ['validation.tax_breakdown.surcharge.invalid'];
        }
        $pairs = self::SURCHARGE_RATES[$this->percentKey($breakdown->taxRate)] ?? [];
        if ($this->strict && !in_array($this->percentKey($rate), $pairs, true)) {
            return ['validation.tax_breakdown.surcharge.rate_mismatch'];
        }

        return [];
    }

    /**
     * 1.12: on S1 lines (no OperacionExenta), CuotaRepercutida and CuotaRecargoEquivalencia against base × rate, within
     * the tolerance, and with the sign of the base (AEAT errors 1142 and 1143). With `$strict` a failure refuses the
     * record, except where "Validaciones" v1.2.2 §15.7 does not validate the amount: "excepto si TipoRectificativa = "I"
     * o TipoFactura "R2", "R3"". Otherwise (and in those cases) it is logged as a warning. An S1 base, rate or amount
     * that is not an AEAT number (ImporteSgn12.2 / Tipo2.2) cannot be checked and fails the same way; empty values are
     * left to the other rules, except an empty TipoImpositivo, which strict mode refuses. S2, N1, N2 and exempt lines are not checked.
     *
     * @param array<int, int> $lineCounts invoice lines per rate in hundredths (lineCounts())
     *
     * @return list<string> translation keys
     */
    private function amountErrors(TaxBreakdown $breakdown, BillingRecord $record, array $lineCounts): array
    {
        $qualification = strtoupper(trim($breakdown->qualification ?? ''));
        if (trim($breakdown->exemption ?? '') !== '' || !in_array($qualification, ['', 'S1'], true)) {
            return [];
        }

        $refuse = $this->strict && !$this->isExemptFromAmountCheck($record);
        if (trim($breakdown->taxRate) === '') {
            // ZFU-v-I3: an S1 line without TipoImpositivo cannot be checked; strict refuses it, otherwise it is logged.
            $this->warn($refuse, 'Verifactu: Cuota check: CuotaRepercutida of invoice {invoice} cannot be checked: the S1 line has an empty TipoImpositivo.', ['field' => 'TipoImpositivo', 'invoice' => $record->invoiceSeriesNumber]);

            return $refuse ? ['validation.tax_breakdown.amount.unverifiable'] : [];
        }
        $tolerance = $this->toleranceFor($breakdown, $lineCounts);
        $keys      = [
            ...$this->amountCheck('CuotaRepercutida', 'tax_amount', $breakdown->taxBase, $breakdown->taxRate, $breakdown->taxAmount, $tolerance, $record, $refuse),
            ...$this->amountCheck('CuotaRecargoEquivalencia', 'surcharge_amount', $breakdown->taxBase, (string) $breakdown->surchargeRate, (string) $breakdown->surchargeAmount, $tolerance, $record, $refuse),
        ];

        return $refuse ? $keys : [];
    }

    /**
     * §15.7: the amount is not validated when TipoRectificativa is I (by differences) or TipoFactura is R2 or R3.
     */
    private function isExemptFromAmountCheck(BillingRecord $record): bool
    {
        return CodeNormalizer::rectificationType($record->rectificationType) === BillingRecord::RECTIFICATION_BY_DIFFERENCES
            || in_array(CodeNormalizer::invoiceType($record->invoiceType), ['R2', 'R3'], true);
    }

    /**
     * Invoice lines per tax rate (in hundredths), counted once per record. Every breakdown line with that rate gets the
     * whole count (two breakdowns with the same rate, e.g. under two ClaveRegimen, both count all its lines).
     *
     * @return array<int, int>
     */
    private function lineCounts(BillingRecord $record): array
    {
        $counts = [];
        if ($this->toleranceCents !== null) {
            return $counts;
        }
        foreach ($record->lines as $line) {
            $rate = $this->calculator->rateHundredths($line->taxRate);
            if ($rate !== null) {
                $counts[$rate] = ($counts[$rate] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * The tolerance of one breakdown line in cents: the configured one, or 1 cent per invoice line of the same rate (at
     * least 1 when the record has no such lines), never above the cap.
     *
     * @param array<int, int> $lineCounts
     */
    private function toleranceFor(TaxBreakdown $breakdown, array $lineCounts): int
    {
        if ($this->toleranceCents !== null) {
            return min($this->toleranceCents, $this->toleranceCapCents);
        }
        $rate = $this->calculator->rateHundredths($breakdown->taxRate);

        return min(max(1, $rate === null ? 0 : ($lineCounts[$rate] ?? 0)), $this->toleranceCapCents);
    }

    /**
     * One amount against base × rate: not an AEAT number, opposite sign to the base (1143), or more than the tolerance
     * away (1142). A failure that does not refuse the record is logged as a warning.
     *
     * @return list<string> translation keys
     */
    private function amountCheck(string $field, string $kind, string $base, string $rate, string $amount, int $tolerance, BillingRecord $record, bool $refuse): array
    {
        if ($base === '' || $rate === '' || $amount === '') {
            return [];
        }
        $context  = ['field' => $field, 'invoice' => $record->invoiceSeriesNumber];
        $expected = $this->calculator->expectedCents($base, $rate);
        $declared = $this->calculator->cents($amount);
        if ($expected === null || $declared === null) {
            $this->warn($refuse, 'Verifactu: Cuota check: {field} of invoice {invoice} cannot be checked: the base, rate or amount is not an AEAT number.', $context);

            return ['validation.tax_breakdown.amount.unverifiable'];
        }

        $keys      = [];
        $baseCents = (int) $this->calculator->cents($base);
        if (($baseCents > 0 && $declared < 0) || ($baseCents < 0 && $declared > 0)) {
            $this->warn($refuse, 'Verifactu: Cuota check: {field} of invoice {invoice} has the opposite sign to its base.', $context);
            $keys[] = 'validation.tax_breakdown.amount.sign_mismatch';
        }
        if (abs($declared - $expected) > $tolerance) {
            $this->warn($refuse, 'Verifactu: Cuota check: {field} of invoice {invoice} is {declared}, base × rate gives {expected} (tolerance {tolerance}).', [
                ...$context,
                'declared'  => TaxAmountCalculator::format($declared),
                'expected'  => TaxAmountCalculator::format($expected),
                'tolerance' => TaxAmountCalculator::format($tolerance),
            ]);
            $keys[] = 'validation.tax_breakdown.' . $kind . '.mismatch';
        }

        return $keys;
    }

    /**
     * Logs a failure that does not refuse the record (strict mode off, or §15.7 exempts it).
     *
     * @param array<string, string> $context
     */
    private function warn(bool $refuse, string $message, array $context): void
    {
        if (!$refuse) {
            $this->logger?->warning($message . ' Not refused (strict mode off, or not validated by the AEAT, §15.7).', $context);
        }
    }

    private function toleranceToCents(string $value, string $option): int
    {
        $cents = $this->calculator->cents(trim($value));
        if ($cents === null || $cents < 0) {
            throw new InvalidArgumentException(sprintf('nowo_verifactu.validation.%s must be a non-negative amount with up to 2 decimals, "%s" given.', $option, $value));
        }

        return $cents;
    }

    /**
     * A percentage as a two-decimal key ("5.2" and "5.20" are the same rate); '' when it is not a number.
     */
    private function percentKey(string $rate): string
    {
        $rate = trim($rate);

        return is_numeric($rate) ? number_format((float) $rate, 2, '.', '') : '';
    }

    private function isZero(string $amount): bool
    {
        return preg_match('/^[+-]?0*(\.0*)?$/D', trim($amount)) === 1 && trim($amount) !== '';
    }

    private function isValidDate(string $date): bool
    {
        $date = trim($date);
        if (!preg_match('/^(\d{2})-(\d{2})-(\d{4})$/D', $date, $parts)) {
            return false;
        }

        // A real calendar date (rejects 31-02-2026).
        return checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3]);
    }

    private function isValidAmount(string $amount): bool
    {
        // AEAT ImporteSgn12.2: optional sign, up to 12 integer digits and up to 2 decimals (no exponent, no spaces).
        return (bool) preg_match('/^-?\d{1,12}(\.\d{1,2})?$/D', trim($amount));
    }
}
