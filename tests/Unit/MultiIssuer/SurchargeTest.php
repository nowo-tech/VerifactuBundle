<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\MultiIssuer;

use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Model\TaxBreakdown;
use Nowo\VerifactuBundle\Repository\InMemoryHashChainRepository;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use Nowo\VerifactuBundle\Validator\AeatBusinessRulesValidator;
use Nowo\VerifactuBundle\Validator\SpanishTaxIdValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * 1.11 recargo de equivalencia: TipoRecargoEquivalencia / CuotaRecargoEquivalencia per DetalleDesglose, in the XSD
 * order, validated (both or neither, only on S1 IVA lines, formats, and with strict the rate of the IVA rate).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class SurchargeTest extends TestCase
{
    public function testSurchargeIsRenderedInSchemaOrderAndPassesTheXsd(): void
    {
        $record = $this->record([
            new TaxBreakdown('01', '21.00', '100.00', '21.00', '01', 'S1', null, '5.20', '5.20'),
            new TaxBreakdown('01', '10.00', '50.00', '5.00', '01', null, null, '1.4', '0.70'),
            new TaxBreakdown('01', '4.00', '10.00', '0.40'),
        ], '32.30', '192.30');

        $result = MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), strict: true)->process($record);

        self::assertSame([], $result['errors']);
        $xml = (string) $result['record']->xml;
        self::assertStringContainsString("<CuotaRepercutida>21.00</CuotaRepercutida>\n      <TipoRecargoEquivalencia>5.20</TipoRecargoEquivalencia>\n      <CuotaRecargoEquivalencia>5.20</CuotaRecargoEquivalencia>", $xml);
        self::assertStringContainsString('<TipoRecargoEquivalencia>1.4</TipoRecargoEquivalencia>', $xml);
        self::assertSame(2, substr_count($xml, '<TipoRecargoEquivalencia>'));
    }

    /**
     * @return iterable<string, array{TaxBreakdown, bool, list<string>}>
     */
    public static function breakdowns(): iterable
    {
        yield 'none' => [new TaxBreakdown('01', '21.00', '100.00', '21.00'), true, []];
        yield 'paired rate, strict' => [new TaxBreakdown('', '21', '100.00', '21.00', null, null, null, '1.75', '1.75'), true, []];
        yield 'rate only' => [new TaxBreakdown('01', '21.00', '100.00', '21.00', null, null, null, '5.2'), false, ['validation.tax_breakdown.surcharge.invalid']];
        yield 'amount only' => [new TaxBreakdown('01', '21.00', '100.00', '21.00', null, null, null, null, '5.20'), false, ['validation.tax_breakdown.surcharge.invalid']];
        yield 'reverse charge' => [new TaxBreakdown('01', '0', '100.00', '0', null, 'S2', null, '5.2', '5.20'), false, ['validation.tax_breakdown.surcharge.invalid']];
        yield 'exempt' => [new TaxBreakdown('01', '0', '100.00', '0', null, null, 'E1', '5.2', '5.20'), false, ['validation.tax_breakdown.surcharge.invalid']];
        yield 'IGIC' => [new TaxBreakdown('03', '7.00', '100.00', '7.00', null, null, null, '5.2', '5.20'), false, ['validation.tax_breakdown.surcharge.invalid']];
        yield 'rate format' => [new TaxBreakdown('01', '21.00', '100.00', '21.00', null, null, null, '5.205', '5.20'), false, ['validation.tax_breakdown.surcharge.invalid']];
        yield 'amount format' => [new TaxBreakdown('01', '21.00', '100.00', '21.00', null, null, null, '5.2', '5,20'), false, ['validation.tax_breakdown.surcharge.invalid']];
        yield 'mismatch, not strict' => [new TaxBreakdown('01', '21.00', '100.00', '21.00', null, null, null, '1.4', '1.40'), false, []];
        yield 'mismatch, strict' => [new TaxBreakdown('01', '21.00', '100.00', '21.00', null, null, null, '1.4', '1.40'), true, ['validation.tax_breakdown.surcharge.rate_mismatch']];
        yield 'unknown IVA rate, strict' => [new TaxBreakdown('01', '15.00', '100.00', '15.00', null, null, null, '1.4', '1.40'), true, ['validation.tax_breakdown.surcharge.rate_mismatch']];
        yield 'non-numeric IVA rate, strict' => [new TaxBreakdown('01', 'abc', '100.00', '15.00', null, null, null, '0', '0.00'), true, ['validation.tax_breakdown.surcharge.rate_mismatch']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('breakdowns')]
    public function testValidation(TaxBreakdown $breakdown, bool $strict, array $expected): void
    {
        $validator = new AeatBusinessRulesValidator(new SpanishTaxIdValidator(), new IdentityTranslator(), $strict);
        $errors    = $validator->validate($this->record([$breakdown], '26.20', '126.20', '2026-07-09T10:00:00+02:00'));

        self::assertSame($expected, array_values(array_filter($errors, static fn (string $error): bool => str_contains($error, 'surcharge'))));
    }

    /**
     * @param list<TaxBreakdown> $breakdown
     */
    private function record(array $breakdown, string $tax, string $total, string $generatedAt = ''): BillingRecord
    {
        return new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_A, 'RE-1', '09-07-2026', 'F2', $tax, $total, $generatedAt, taxBreakdown: $breakdown, operationDescription: 'Recargo');
    }
}
