<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\Generator;

use Nowo\VerifactuBundle\Generator\HashChainGenerator;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\RecordType;
use PHPUnit\Framework\TestCase;

/**
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class HashChainGeneratorTest extends TestCase
{
    private HashChainGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new HashChainGenerator();
    }

    public function testBuildAltaInputStringMatchesAeatExample(): void
    {
        $record = $this->createAltaRecord();

        self::assertSame(
            'IDEmisorFactura=89890001K&NumSerieFactura=12345678/G33&FechaExpedicionFactura=01-01-2024&TipoFactura=F1&CuotaTotal=12.35&ImporteTotal=123.45&Huella=&FechaHoraHusoGenRegistro=2024-01-01T19:20:30+01:00',
            $this->generator->buildInputString($record),
        );
    }

    public function testComputeHashMatchesAeatExample(): void
    {
        $record = $this->createAltaRecord();

        self::assertSame(
            '3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60',
            $this->generator->computeHash($record),
        );
    }

    public function testVerifyHashReturnsTrueForValidHash(): void
    {
        $record = $this->createAltaRecord();

        self::assertTrue(
            $this->generator->verifyHash($record, '3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60'),
        );
    }

    public function testVerifyChainLinkDetectsMismatch(): void
    {
        $record = $this->createAltaRecord()->withHash('ABC', 'PREVIOUS');

        self::assertFalse($this->generator->verifyChainLink($record, 'OTHER'));
        self::assertTrue($this->generator->verifyChainLink($record, 'PREVIOUS'));
    }

    public function testVerifyChainLinkAcceptsEmptyPreviousHashForFirstRecord(): void
    {
        $record = $this->createAltaRecord();

        self::assertTrue($this->generator->verifyChainLink($record, null));
    }

    public function testBuildInputStringUsesCanonicalTwoDecimalAmounts(): void
    {
        $record = new BillingRecord(
            RecordType::Alta,
            '89890001K',
            'FAC-001',
            '09-07-2026',
            'F1',
            '21.000000',
            '121.000000',
            '2026-07-09T16:00:00+02:00',
        );

        self::assertStringContainsString('CuotaTotal=21.00&ImporteTotal=121.00', $this->generator->buildInputString($record));
    }

    public function testBuildAnulacionInputStringUsesReducedFieldSet(): void
    {
        $record = new BillingRecord(
            RecordType::Anulacion,
            '89890001K',
            'FAC-001',
            '09-07-2026',
            'F1',
            '21.00',
            '121.00',
            '2026-07-09T16:00:00+02:00',
            previousHash: 'PREVIOUSHASH',
        );

        self::assertSame(
            'IDEmisorFacturaAnulada=89890001K&NumSerieFacturaAnulada=FAC-001&FechaExpedicionFacturaAnulada=09-07-2026&Huella=PREVIOUSHASH&FechaHoraHusoGenRegistro=2026-07-09T16:00:00+02:00',
            $this->generator->buildInputString($record),
        );
    }

    public function testComputeHashMatchesAeatSecondAltaExample(): void
    {
        $record = new BillingRecord(
            RecordType::Alta,
            '89890001K',
            '12345679/G34',
            '01-01-2024',
            'F1',
            '12.35',
            '123.45',
            '2024-01-01T19:20:35+01:00',
            previousHash: '3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60',
        );

        self::assertSame(
            'F7B94CFD8924EDFF273501B01EE5153E4CE8F259766F88CF6ACB8935802A2B97',
            $this->generator->computeHash($record),
        );
    }

    /**
     * Official AEAT test vector (hash specification v0.1.2, §6.3: anulación with previous record).
     */
    public function testComputeHashMatchesAeatAnulacionExample(): void
    {
        $record = new BillingRecord(
            RecordType::Anulacion,
            '89890001K',
            '12345679/G34',
            '01-01-2024',
            'F1',
            '12.35',
            '123.45',
            '2024-01-01T19:20:40+01:00',
            previousHash: 'F7B94CFD8924EDFF273501B01EE5153E4CE8F259766F88CF6ACB8935802A2B97',
        );

        self::assertSame(
            'IDEmisorFacturaAnulada=89890001K&NumSerieFacturaAnulada=12345679/G34&FechaExpedicionFacturaAnulada=01-01-2024&Huella=F7B94CFD8924EDFF273501B01EE5153E4CE8F259766F88CF6ACB8935802A2B97&FechaHoraHusoGenRegistro=2024-01-01T19:20:40+01:00',
            $this->generator->buildInputString($record),
        );
        self::assertSame(
            '177547C0D57AC74748561D054A9CEC14B4C4EA23D1BEFD6F2E69E3A388F90C68',
            $this->generator->computeHash($record),
        );
    }

    public function testBuildInputStringDoesNotRoundLargeAmountsThroughFloat(): void
    {
        $record = new BillingRecord(
            RecordType::Alta,
            '89890001K',
            'FAC-001',
            '09-07-2026',
            'F1',
            '-0012.50',
            '999999999999.99',
            '2026-07-09T16:00:00+02:00',
        );

        self::assertStringContainsString('CuotaTotal=-12.50&ImporteTotal=999999999999.99', $this->generator->buildInputString($record));
    }

    public function testTrailingZerosDoNotChangeTheHash(): void
    {
        $short = new BillingRecord(RecordType::Alta, '89890001K', 'FAC-001', '09-07-2026', 'F1', '21', '123.1', '2026-07-09T16:00:00+02:00');
        $long  = new BillingRecord(RecordType::Alta, '89890001K', 'FAC-001', '09-07-2026', 'F1', '21.00', '123.10', '2026-07-09T16:00:00+02:00');

        self::assertSame($this->generator->computeHash($short), $this->generator->computeHash($long));
    }

    public function testBuildInputStringKeepsEmptyAmountsUntouched(): void
    {
        $record = new BillingRecord(
            RecordType::Alta,
            '89890001K',
            'FAC-001',
            '09-07-2026',
            'F1',
            '',
            '',
            '2026-07-09T16:00:00+02:00',
        );

        self::assertStringContainsString('CuotaTotal=&ImporteTotal=', $this->generator->buildInputString($record));
    }

    public function testBuildInputStringKeepsNonNumericAmountsUntouched(): void
    {
        $record = new BillingRecord(
            RecordType::Alta,
            '89890001K',
            'FAC-001',
            '09-07-2026',
            'F1',
            '1e3',
            'pending',
            '2026-07-09T16:00:00+02:00',
        );

        self::assertStringContainsString('CuotaTotal=1e3&ImporteTotal=pending', $this->generator->buildInputString($record));
    }

    private function createAltaRecord(): BillingRecord
    {
        return new BillingRecord(
            RecordType::Alta,
            '89890001K',
            '12345678/G33',
            '01-01-2024',
            'F1',
            '12.35',
            '123.45',
            '2024-01-01T19:20:30+01:00',
        );
    }

    public function testVerifyHashAcceptsTheTrimmedOnlyTipoFacturaOf1120(): void
    {
        // ZFU-v2-L2: 1.12.0 hashed TipoFactura trimmed but not upper-cased; a record chained that way must still verify.
        $record      = new BillingRecord(RecordType::Alta, '89890001K', 'A-1', '01-01-2024', ' f1', '12.30', '123.40', '2024-01-01T19:20:30+01:00');
        $legacy      = 'IDEmisorFactura=89890001K&NumSerieFactura=A-1&FechaExpedicionFactura=01-01-2024&TipoFactura=f1&CuotaTotal=12.30&ImporteTotal=123.40&Huella=&FechaHoraHusoGenRegistro=2024-01-01T19:20:30+01:00';
        $legacyZeros = str_replace(['12.30', '123.40'], ['12.3', '123.4'], $legacy);

        self::assertTrue($this->generator->verifyHash($record, strtoupper(hash('sha256', $legacy))));
        self::assertTrue($this->generator->verifyHash($record, strtoupper(hash('sha256', $legacyZeros))));
        self::assertTrue($this->generator->verifyHash($record, $this->generator->computeHash($record)));
        self::assertFalse($this->generator->verifyHash($record, strtoupper(hash('sha256', 'other'))));
    }

    public function testVerifyHashAcceptsTheHashOfVersionsBefore15WithoutTrailingZeros(): void
    {
        $record = new BillingRecord(RecordType::Alta, '89890001K', 'FAC-001', '09-07-2026', 'F1', '21.00', '121.30', '2026-07-09T16:00:00+02:00');
        $legacy = strtoupper(hash('sha256', 'IDEmisorFactura=89890001K&NumSerieFactura=FAC-001&FechaExpedicionFactura=09-07-2026&TipoFactura=F1&CuotaTotal=21&ImporteTotal=121.3&Huella=&FechaHoraHusoGenRegistro=2026-07-09T16:00:00+02:00'));

        self::assertNotSame($legacy, $this->generator->computeHash($record));
        self::assertTrue($this->generator->verifyHash($record, strtolower($legacy)));
        self::assertTrue($this->generator->verifyHash($record, $this->generator->computeHash($record)));
        self::assertFalse($this->generator->verifyHash($record, str_repeat('A', 64)));
    }

    public function testVerifyHashOfAnAnulacionHasNoAmountFallback(): void
    {
        $record = new BillingRecord(RecordType::Anulacion, '89890001K', 'FAC-001', '09-07-2026', 'F1', '21.00', '121.30', '2026-07-09T16:00:00+02:00');

        self::assertTrue($this->generator->verifyHash($record, $this->generator->computeHash($record)));
        self::assertFalse($this->generator->verifyHash($record, str_repeat('B', 64)));
    }
}
