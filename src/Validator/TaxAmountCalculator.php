<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Validator;

use function abs;
use function bcdiv;
use function bcmod;
use function bcmul;
use function extension_loaded;
use function intdiv;
use function ltrim;
use function preg_match;
use function str_pad;
use function substr;

use const STR_PAD_LEFT;

/**
 * Exact tax arithmetic for the strict amount check (1.12): `round_half_up(base × rate / 100, 2)` in integer cents, never
 * through float.
 *
 * Amounts are AEAT ImporteSgn12.2 strings (optional "+" or "-", up to 12 integer digits, an optional dot with up to 2
 * decimals, so "99." is valid) and rates Tipo2.2 percentages (up to 3 integer digits, same decimals), as the XSD says.
 * Surrounding white space or NUL is not trimmed: the value is refused (ZFU-v-I2). The base keeps its sign (rectifying
 * records may be negative)
 * and halves round away from zero, so a negative base gives the mirror of the positive one.
 *
 * With the bcmath extension the product is computed with bcmath; without it, with integers split so that no
 * intermediate value exceeds PHP_INT_MAX (12 + 2 digits of base times 5 digits of rate would). Both give the same
 * result.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class TaxAmountCalculator
{
    /** SuministroInformacion.xsd ImporteSgn12.2Type: (\+|-)?\d{1,12}(\.\d{0,2})? */
    private const AMOUNT_PATTERN = '/^([+-]?)(\d{1,12})(?:\.(\d{0,2}))?$/D';

    /** SuministroInformacion.xsd Tipo2.2Type: \d{1,3}(\.\d{0,2})? */
    private const RATE_PATTERN = '/^(\d{1,3})(?:\.(\d{0,2}))?$/D';

    private readonly bool $useBcMath;

    /**
     * @param bool|null $useBcMath null = bcmath when the extension is loaded
     */
    public function __construct(?bool $useBcMath = null)
    {
        $this->useBcMath = $useBcMath ?? extension_loaded('bcmath');
    }

    /**
     * Whether this calculator multiplies with bcmath.
     */
    public function usesBcMath(): bool
    {
        return $this->useBcMath;
    }

    /**
     * An ImporteSgn12.2 amount in cents ("-12.3" → -1230); null when it is not one.
     */
    public function cents(string $amount): ?int
    {
        if (preg_match(self::AMOUNT_PATTERN, $amount, $parts) !== 1) {
            return null;
        }
        $cents = (int) ($parts[2] . str_pad($parts[3] ?? '', 2, '0'));

        return $parts[1] === '-' ? -$cents : $cents;
    }

    /**
     * A Tipo2.2 percentage in hundredths of a percent ("5.2" → 520); null when it is not one.
     */
    public function rateHundredths(string $rate): ?int
    {
        if (preg_match(self::RATE_PATTERN, $rate, $parts) !== 1) {
            return null;
        }

        return (int) ($parts[1] . str_pad($parts[2] ?? '', 2, '0'));
    }

    /**
     * `round_half_up(base × rate / 100, 2)` in cents, the sign of the base kept; null when either value is not an AEAT
     * amount or percentage.
     */
    public function expectedCents(string $base, string $rate): ?int
    {
        $baseCents  = $this->cents($base);
        $hundredths = $this->rateHundredths($rate);
        if ($baseCents === null || $hundredths === null) {
            return null;
        }

        // cents × hundredths / 10000 = (base × rate / 100) in cents.
        return $this->useBcMath ? $this->bcRound($baseCents, $hundredths) : $this->intRound($baseCents, $hundredths);
    }

    /**
     * Cents as an amount string ("-1230" → "-12.30").
     */
    public static function format(int $cents): string
    {
        $digits = str_pad((string) abs($cents), 3, '0', STR_PAD_LEFT);

        return ($cents < 0 ? '-' : '') . substr($digits, 0, -2) . '.' . substr($digits, -2);
    }

    private function bcRound(int $baseCents, int $hundredths): int
    {
        $product   = bcmul((string) $baseCents, (string) $hundredths, 0);
        $quotient  = bcdiv($product, '10000', 0);
        $remainder = (int) ltrim(bcmod($product, '10000', 0), '-');
        $result    = (int) $quotient;
        if ($remainder >= 5000) {
            $result += $baseCents < 0 ? -1 : 1;
        }

        return $result;
    }

    private function intRound(int $baseCents, int $hundredths): int
    {
        // |base| < 10^14 and rate < 10^5 overflow PHP_INT_MAX together: split the base at 10^4 first.
        $high      = intdiv($baseCents, 10000);
        $low       = $baseCents % 10000;
        $result    = $high * $hundredths + intdiv($low * $hundredths, 10000);
        $remainder = abs(($low * $hundredths) % 10000);
        if ($remainder >= 5000) {
            $result += $baseCents < 0 ? -1 : 1;
        }

        return $result;
    }
}
