<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\Model;

use Nowo\VerifactuBundle\Generator\BillingRecordXmlGenerator;
use Nowo\VerifactuBundle\Generator\HashChainGenerator;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\CodeNormalizer;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Model\RectificationAmount;
use Nowo\VerifactuBundle\Model\RectifiedInvoice;
use PHPUnit\Framework\TestCase;

/**
 * ZFU-v-I1: validator, XML generator and hash chain normalise TipoFactura and TipoRectificativa the same way.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class CodeNormalizerTest extends TestCase
{
    public function testCodesAreTrimmedAndUpperCased(): void
    {
        self::assertSame('F1', CodeNormalizer::invoiceType(' f1 '));
        self::assertSame('R4', CodeNormalizer::invoiceType('R4'));
        self::assertSame('S', CodeNormalizer::rectificationType(' s'));
        self::assertSame('I', CodeNormalizer::rectificationType('I'));
        self::assertSame('', CodeNormalizer::rectificationType(null));
        self::assertSame('', CodeNormalizer::rectificationType('  '));
    }

    public function testTheGeneratorWritesTheNormalisedCodesAndTheHashAgrees(): void
    {
        $raw        = $this->record(' r1 ', ' s ');
        $normalised = $this->record('R1', 'S');

        $xml = (new BillingRecordXmlGenerator())->generate($raw, ['name' => 'Demo SL'], ['manufacturer_name' => 'N', 'manufacturer_nif' => '89890001K', 'name' => 'V', 'id' => '01', 'version' => '1'], ['number' => '001']);
        self::assertStringContainsString('<TipoFactura>R1</TipoFactura>', $xml);
        self::assertStringContainsString('<TipoRectificativa>S</TipoRectificativa>', $xml);

        // The fingerprint the AEAT recomputes from the XML equals the one computed from the raw record.
        $hash = new HashChainGenerator();
        self::assertSame($hash->computeHash($normalised), $hash->computeHash($raw));
    }

    private function record(string $type, string $rectification): BillingRecord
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
            rectificationType: $rectification,
            rectifiedInvoices: [new RectifiedInvoice('89890001K', 'S-1', '09-07-2026')],
            rectificationAmount: new RectificationAmount('100.00', '21.00'),
        );
    }
}
