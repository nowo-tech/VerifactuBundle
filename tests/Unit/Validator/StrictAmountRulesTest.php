<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\Validator;

use InvalidArgumentException;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\InvoiceLine;
use Nowo\VerifactuBundle\Model\Recipient;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Model\RectificationAmount;
use Nowo\VerifactuBundle\Model\RectifiedInvoice;
use Nowo\VerifactuBundle\Model\TaxBreakdown;
use Nowo\VerifactuBundle\Tests\Support\RecordingLogger;
use Nowo\VerifactuBundle\Validator\AeatBusinessRulesValidator;
use Nowo\VerifactuBundle\Validator\SpanishTaxIdValidator;
use Nowo\VerifactuBundle\Validator\TaxAmountCalculator;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Translation\IdentityTranslator;

use function array_column;

/**
 * 1.12: CuotaRepercutida and CuotaRecargoEquivalencia against base × rate (AEAT Validaciones v1.2.2 §15.7, error 1142).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class StrictAmountRulesTest extends TestCase
{
    private const TAX_MISMATCH       = 'validation.tax_breakdown.tax_amount.mismatch';
    private const SURCHARGE_MISMATCH = 'validation.tax_breakdown.surcharge_amount.mismatch';
    private const SIGN_MISMATCH      = 'validation.tax_breakdown.amount.sign_mismatch';
    private const UNVERIFIABLE       = 'validation.tax_breakdown.amount.unverifiable';

    public function testExactAmountsPass(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100.00', '21.00')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21.00', '0.50', '0.11', qualification: 'S1')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '21', surchargeRate: '5.2', surchargeAmount: '5.20')])));
    }

    public function testTheDefaultToleranceIsOneCentPerBreakdownLine(): void
    {
        $validator = $this->validator();

        // 0.50 × 21 % = 0.105 → 0.11 (half up): 0.10 and 0.12 are one cent away, 0.09 and 0.13 two.
        foreach (['0.10', '0.12'] as $amount) {
            self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '0.50', $amount)])), $amount);
        }
        foreach (['0.09', '0.13'] as $amount) {
            self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '0.50', $amount)])), $amount);
        }
        // 0.47 × 21 % = 0.0987 → 0.10, below the half.
        self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '0.47', '0.12')])));
    }

    public function testTheDefaultToleranceGrowsWithTheInvoiceLinesOfTheSameRate(): void
    {
        $validator = $this->validator();
        $lines     = [
            new InvoiceLine('a', '1', '0.335', '21', '0.07', '0.41'),
            new InvoiceLine('b', '1', '0.335', '21.00', '0.07', '0.41'),
            new InvoiceLine('c', '1', '0.33', '21', '0.07', '0.40'),
            new InvoiceLine('other rate', '1', '10', '10', '1.00', '11.00'),
            new InvoiceLine('no rate', '1', '10', '', '0', '10.00'),
        ];
        // Three 21 % lines rounded one by one: 1.00 × 21 % = 0.21, declared 0.24 (three cents away) passes, 0.25 does not.
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '1.00', '0.24')], $lines)));
        self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '1.00', '0.25')], $lines)));
        // A breakdown rate that is not a percentage counts no line, and its amount cannot be checked: refused (ZFU-L2).
        self::assertSame([self::UNVERIFIABLE], $validator->validate($this->record([new TaxBreakdown('01', 'x', '1.00', '0.25')], $lines)));
        // Two breakdowns with the same rate (e.g. two ClaveRegimen) both get the three lines.
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '1.00', '0.24', '01'), new TaxBreakdown('01', '21', '1.00', '0.18', '18')], $lines)));
    }

    public function testNegativeBasesKeepTheirSign(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '-100.00', '-21.00')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '-0.50', '-0.11', surchargeRate: '5.2', surchargeAmount: '-0.03')])));
        self::assertSame([self::SIGN_MISMATCH, self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '-100.00', '21.00')])));
        self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '-0.50', '-0.13')])));
    }

    public function testAmountsMustHaveTheSignOfTheBase(): void
    {
        // AEAT error 1143: within the tolerance, but of the opposite sign (0.01 × 21 % = 0.00).
        $validator = $this->validator();

        self::assertSame([self::SIGN_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '0.01', '-0.01')])));
        self::assertSame([self::SIGN_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '-0.01', '0.01')])));
        self::assertSame([self::SIGN_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '0.01', '0.00', surchargeRate: '5.2', surchargeAmount: '-0.01')])));
        // Zero has no sign.
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '0.00', '0.00')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '0.01', '0.00')])));
        // Exempt by §15.7 (TipoRectificativa I): only warned.
        self::assertSame([], $validator->validate($this->rectifying([new TaxBreakdown('01', '21', '-0.01', '0.01')])));
    }

    public function testXsdNumberFormatsAreChecked(): void
    {
        // ZFU-L2: SuministroInformacion.xsd allows "+" and a trailing dot (ImporteSgn12.2Type, Tipo2.2Type), not ".5".
        $validator = $this->validator();

        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21.', '+100', '+21.')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100.', '21.00')])));
        self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21.', '+99.00', '+21.00')])));
        foreach ([['.5', '21', '0.11'], ['0.50', '.5', '0.00'], ['0.50', '21', '.11'], ['1e3', '21', '210.00'], ['100', '21', '21.001']] as [$base, $rate, $amount]) {
            self::assertSame([self::UNVERIFIABLE], $validator->validate($this->record([new TaxBreakdown('01', $rate, $base, $amount)])), $base . ' ' . $rate . ' ' . $amount);
        }
        self::assertSame(['validation.tax_breakdown.surcharge.invalid', self::UNVERIFIABLE], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '21.00', surchargeRate: '5.2', surchargeAmount: '5,20')])));

        // Outside strict mode an unverifiable value is only logged.
        $logger  = new RecordingLogger();
        $lenient = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), logger: $logger);
        self::assertSame([], $lenient->validate($this->record([new TaxBreakdown('01', '21', '1e3', '210.00')])));
        self::assertSame([['field' => 'CuotaRepercutida', 'invoice' => 'S-1']], array_column($logger->records, 'context'));
    }

    public function testValuesWithSurroundingWhiteSpaceOrNulAreUnverifiable(): void
    {
        // ZFU-v-I2: no silent trim; the value is refused in strict mode.
        $validator = $this->validator();
        foreach ([[' 100.00', '21', '21.00'], ['100.00', '21 ', '21.00'], ['100.00', '21', "21.00\0"], ['100.00', '21', "21.00\n"]] as [$base, $rate, $amount]) {
            self::assertSame([self::UNVERIFIABLE], $validator->validate($this->record([new TaxBreakdown('01', $rate, $base, $amount)])), (string) json_encode([$base, $rate, $amount]));
        }
    }

    public function testAnEmptyRateOnAnS1LineIsRefusedInStrictModeAndLoggedOtherwise(): void
    {
        // ZFU-v-I3.
        $validator = $this->validator();
        self::assertSame([self::UNVERIFIABLE], $validator->validate($this->record([new TaxBreakdown('01', '', '100.00', '21.00')])));
        self::assertSame([self::UNVERIFIABLE], $validator->validate($this->record([new TaxBreakdown('01', '  ', '100.00', '21.00', qualification: 'S1')])));
        // Not S1 or exempt: unchanged.
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '', '100.00', '0.00', qualification: 'N1')])));
        // §15.7 exceptions are only warned about.
        self::assertSame([], $validator->validate($this->rectifying([new TaxBreakdown('01', '', '-100.00', '-21.00')])));

        $logger  = new RecordingLogger();
        $lenient = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), logger: $logger);
        self::assertSame([], $lenient->validate($this->record([new TaxBreakdown('01', '', '100.00', '21.00')])));
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame(['field' => 'TipoImpositivo', 'invoice' => 'S-1'], $logger->records[0]['context']);
    }

    public function testTheLogMessagesKeepALiteralSearchablePrefix(): void
    {
        // ZFU-v-I4: the UPGRADING hint searches for the literal text, which must not depend on PSR-3 interpolation.
        $logger  = new RecordingLogger();
        $lenient = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), logger: $logger);
        $lenient->validate($this->record([new TaxBreakdown('01', '21', '100', '20.00'), new TaxBreakdown('01', '21', '100', '-21.00'), new TaxBreakdown('01', 'x', '100', '21.00'), new TaxBreakdown('01', '', '100', '21.00')]));

        self::assertCount(5, $logger->records);
        foreach ($logger->records as $entry) {
            self::assertStringStartsWith('Verifactu: Cuota check: ', $entry['message']);
        }
    }

    public function testOnlyTheRectificationsTheAeatDoesNotValidateAreWarnedAbout(): void
    {
        // ZFU-L1, §15.7: "deberá validarse (excepto si TipoRectificativa = "I" o TipoFactura "R2","R3")".
        $logger    = new RecordingLogger();
        $validator = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), true, logger: $logger);
        $wrong     = [new TaxBreakdown('01', '21', '-100.00', '-20.00')];

        foreach (['R1', 'R4', 'R5'] as $type) {
            self::assertSame([self::TAX_MISMATCH], $validator->validate($this->rectifying($wrong, $type, BillingRecord::RECTIFICATION_BY_SUBSTITUTION)), $type . ' S');
        }
        self::assertSame([], $logger->records);

        foreach ([['R1', 'I'], ['R4', 'I'], ['R5', 'I'], ['R2', 'S'], ['R3', 'S'], ['R2', 'I']] as [$type, $rectification]) {
            self::assertSame([], $validator->validate($this->rectifying($wrong, $type, $rectification)), $type . ' ' . $rectification);
        }
        self::assertCount(6, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame(['field' => 'CuotaRepercutida', 'invoice' => 'R-1', 'declared' => '-20.00', 'expected' => '-21.00', 'tolerance' => '0.01'], $logger->records[0]['context']);

        self::assertSame([], $validator->validate($this->rectifying([new TaxBreakdown('01', '21', '-100.00', '-21.00')], 'R1', 'S')));
    }

    public function testSurchargeLinesAreChecked(): void
    {
        $validator = $this->validator();

        // 100 × 1.4 % = 1.40; 33.33 × 0.5 % = 0.16665 → 0.17.
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '10', '100', '10.00', surchargeRate: '1.4', surchargeAmount: '1.40')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '4', '33.33', '1.33', surchargeRate: '0.5', surchargeAmount: '0.17')])));
        self::assertSame([self::SURCHARGE_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '21.00', surchargeRate: '5.2', surchargeAmount: '5.30')])));
        self::assertSame([self::TAX_MISMATCH, self::SURCHARGE_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '20.00', surchargeRate: '5.2', surchargeAmount: '5.00')])));
    }

    public function testReverseChargeNotSubjectAndExemptLinesAreNotChecked(): void
    {
        $validator = $this->validator();

        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '0', '100', '0', qualification: 'S2')], invoiceType: 'F1')));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '0', qualification: 'N1')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '', qualification: 'N2')])));
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '0', exemption: 'E1')])));
        // An S1 line without amount is left to the other rules; without rate it is refused (ZFU-v-I3).
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '')])));
        self::assertSame([self::UNVERIFIABLE], $validator->validate($this->record([new TaxBreakdown('01', '', '100', '')])));
    }

    public function testOutsideStrictModeADifferenceIsOnlyLogged(): void
    {
        $logger    = new RecordingLogger();
        $validator = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), logger: $logger);

        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '20.00', surchargeRate: '5.2', surchargeAmount: '5.20')])));
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
        self::assertSame(['field' => 'CuotaRepercutida', 'invoice' => 'S-1', 'declared' => '20.00', 'expected' => '21.00', 'tolerance' => '0.01'], $logger->records[0]['context']);

        // Matching amounts log nothing; without a logger nothing fails.
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '21.00')])));
        self::assertCount(1, $logger->records);
        self::assertSame([], (new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator()))->validate($this->record([new TaxBreakdown('01', '21', '100', '1.00')])));
    }

    public function testStrictModeRefusesWithoutLogging(): void
    {
        $logger    = new RecordingLogger();
        $validator = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), true, logger: $logger);

        self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '20.00')])));
        self::assertSame([], $logger->records);
    }

    public function testAConfiguredToleranceIsCappedByTheAeatMargin(): void
    {
        $fixed = $this->validator('0.05');
        self::assertSame([], $fixed->validate($this->record([new TaxBreakdown('01', '21', '100', '21.05')])));
        self::assertSame([self::TAX_MISMATCH], $fixed->validate($this->record([new TaxBreakdown('01', '21', '100', '21.06')])));

        // 20.00 € configured, the default cap (AEAT ±10.00 €, §15.7) wins.
        $wide = $this->validator('20.00');
        self::assertSame([], $wide->validate($this->record([new TaxBreakdown('01', '21', '100', '31.00')])));
        self::assertSame([self::TAX_MISMATCH], $wide->validate($this->record([new TaxBreakdown('01', '21', '100', '31.01')])));

        // A cap of 0 makes the default tolerance exact.
        $exact = $this->validator(null, '0');
        self::assertSame([], $exact->validate($this->record([new TaxBreakdown('01', '21', '0.50', '0.11')])));
        self::assertSame([self::TAX_MISMATCH], $exact->validate($this->record([new TaxBreakdown('01', '21', '0.50', '0.10')])));
    }

    public function testPaddedToleranceConfigurationValuesAreTrimmed(): void
    {
        // ZFU-v2-L1: Configuration accepts padded values, so the validator must too.
        $validator = $this->validator('0.05 ', "10.00\n");
        self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '21.05')])));
        self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '100', '21.06')])));
        self::assertSame([], $this->validator("\t0.05")->validate($this->record([new TaxBreakdown('01', '21', '100', '21.05')])));
    }

    public function testInvalidTolerancesAreRefused(): void
    {
        foreach ([['-0.01', '10.00'], ['0.001', '10.00'], [null, 'ten'], [null, '-1'], [null, '10.01'], ['0.05', '1000']] as [$tolerance, $cap]) {
            try {
                $this->validator($tolerance, $cap);
                self::fail('Accepted ' . $tolerance . ' / ' . $cap);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('nowo_verifactu.validation.amount_tolerance', $exception->getMessage());
            }
        }
    }

    #[RequiresPhpExtension('bcmath')]
    public function testTheBcMathPathGivesTheSameVerdicts(): void
    {
        foreach ([true, false] as $bcmath) {
            $validator = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), true, calculator: new TaxAmountCalculator($bcmath));

            self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '999999999999.99', '210000000000.00')])));
            self::assertSame([self::TAX_MISMATCH], $validator->validate($this->record([new TaxBreakdown('01', '21', '999999999999.99', '209999999999.97')])));
            self::assertSame([], $validator->validate($this->record([new TaxBreakdown('01', '21', '-12345.50', '-2592.56')])));
        }
    }

    private function validator(?string $tolerance = null, string $cap = AeatBusinessRulesValidator::AEAT_AMOUNT_MARGIN): AeatBusinessRulesValidator
    {
        return new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), true, null, $tolerance, $cap);
    }

    /**
     * A simplified invoice (F2: no recipients needed in strict mode).
     *
     * @param list<TaxBreakdown> $breakdown
     * @param list<InvoiceLine> $lines
     */
    private function record(array $breakdown, array $lines = [], string $invoiceType = 'F2'): BillingRecord
    {
        return new BillingRecord(RecordType::Alta, '89890001K', 'S-1', '09-07-2026', $invoiceType, '21.00', '121.00', '2026-07-09T16:00:00+02:00', $lines, $breakdown, recipients: $invoiceType === 'F2' ? [] : [Recipient::withNif('Cliente', '89890001K')]);
    }

    /**
     * A rectifying invoice (R5 by differences by default, negative amounts); R1 – R4 get a recipient, S an
     * ImporteRectificacion.
     *
     * @param list<TaxBreakdown> $breakdown
     */
    private function rectifying(array $breakdown, string $type = 'R5', string $rectification = BillingRecord::RECTIFICATION_BY_DIFFERENCES): BillingRecord
    {
        return new BillingRecord(
            RecordType::Alta,
            '89890001K',
            'R-1',
            '10-07-2026',
            $type,
            '-21.00',
            '-121.00',
            '2026-07-10T16:00:00+02:00',
            [],
            $breakdown,
            recipients: $type === 'R5' ? [] : [Recipient::withNif('Cliente', '89890001K')],
            rectificationType: $rectification,
            rectifiedInvoices: [new RectifiedInvoice('89890001K', 'S-1', '09-07-2026')],
            rectificationAmount: $rectification === BillingRecord::RECTIFICATION_BY_SUBSTITUTION ? new RectificationAmount('100.00', '21.00') : null,
        );
    }
}
