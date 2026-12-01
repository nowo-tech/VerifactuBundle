<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\Validator;

use Nowo\VerifactuBundle\Validator\TaxAmountCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

use function extension_loaded;

/**
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class TaxAmountCalculatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function products(): iterable
    {
        yield 'exact' => ['100.00', '21', 2100];
        yield 'negative base' => ['-100', '21.00', -2100];
        yield 'half rounds up' => ['0.50', '21', 11];
        yield 'negative half' => ['-0.50', '21', -11];
        yield 'below half' => ['0.47', '21', 10];
        yield 'half from high part' => ['12345.50', '21', 259256];
        yield 'surcharge' => ['-1234.56', '5.2', -6420];
        yield 'small rate' => ['99.99', '0.26', 26];
        yield 'zero rate' => ['1000', '0', 0];
        yield 'largest values' => ['999999999999.99', '999.99', 999989999999990];
        yield 'largest negative' => ['-999999999999.99', '999.99', -999989999999990];
        yield 'twelve-digit base' => ['123456789012.35', '21', 2592592569259];
    }

    #[DataProvider('products')]
    public function testIntegerPathRoundsHalfUpWithoutFloat(string $base, string $rate, int $cents): void
    {
        self::assertSame($cents, (new TaxAmountCalculator(false))->expectedCents($base, $rate));
    }

    #[DataProvider('products')]
    #[RequiresPhpExtension('bcmath')]
    public function testBcMathPathGivesTheSameResult(string $base, string $rate, int $cents): void
    {
        $calculator = new TaxAmountCalculator(true);

        self::assertTrue($calculator->usesBcMath());
        self::assertSame($cents, $calculator->expectedCents($base, $rate));
    }

    public function testDefaultsToBcMathWhenLoaded(): void
    {
        self::assertSame(extension_loaded('bcmath'), (new TaxAmountCalculator())->usesBcMath());
        self::assertFalse((new TaxAmountCalculator(false))->usesBcMath());
    }

    public function testValuesThatAreNotAeatAmountsOrRatesGiveNull(): void
    {
        $calculator = new TaxAmountCalculator(false);

        foreach (['1e3', '12.345', '', ' ', '.5', '+-1', '1,00', '1234567890123'] as $amount) {
            self::assertNull($calculator->cents($amount), $amount);
            self::assertNull($calculator->expectedCents($amount, '21'), $amount);
        }
        foreach (['-5', '+21', '.5', '1000', '21.005', 'abc', ''] as $rate) {
            self::assertNull($calculator->rateHundredths($rate), $rate);
            self::assertNull($calculator->expectedCents('100', $rate), $rate);
        }
        self::assertSame(-1230, $calculator->cents('-12.3'));
        self::assertSame(520, $calculator->rateHundredths('5.2'));
        // ZFU-L2: the XSD allows a leading "+" and a trailing dot.
        self::assertSame(9900, $calculator->cents('+99.00'));
        self::assertSame(9900, $calculator->cents('99.'));
        self::assertSame(-9900, $calculator->cents('-99.'));
        self::assertSame(2100, $calculator->rateHundredths('21.'));
        self::assertSame(2100, $calculator->expectedCents('+100.', '21.'));
    }

    public function testSurroundingWhiteSpaceAndNulAreRefusedNotTrimmed(): void
    {
        // ZFU-v-I2: the calculator no longer trims.
        foreach ([true, false] as $bcMath) {
            $calculator = new TaxAmountCalculator($bcMath);
            foreach ([' 12.30', '12.30 ', "12.30\n", "\t12.30", "12.30\0", "\0", ' -12.3 '] as $value) {
                self::assertNull($calculator->cents($value), (string) json_encode($value));
                self::assertNull($calculator->rateHundredths($value), (string) json_encode($value));
                self::assertNull($calculator->expectedCents($value, '21'), (string) json_encode($value));
                self::assertNull($calculator->expectedCents('100', $value), (string) json_encode($value));
            }
        }
    }

    public function testFormat(): void
    {
        self::assertSame('0.00', TaxAmountCalculator::format(0));
        self::assertSame('0.05', TaxAmountCalculator::format(5));
        self::assertSame('-0.05', TaxAmountCalculator::format(-5));
        self::assertSame('-12.30', TaxAmountCalculator::format(-1230));
        self::assertSame('1234.56', TaxAmountCalculator::format(123456));
    }
}
