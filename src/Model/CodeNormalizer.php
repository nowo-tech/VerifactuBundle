<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Model;

use function strtoupper;
use function trim;

/**
 * The one place that normalises the AEAT code fields TipoFactura and TipoRectificativa (trimmed, upper-case), so the
 * business-rules validator, the XML generator and the hash chain all read a record the same way (ZFU-v-I1).
 *
 * @internal not part of the public API; may change in a patch release
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class CodeNormalizer
{
    /**
     * TipoFactura ("f1 " → "F1").
     */
    public static function invoiceType(string $invoiceType): string
    {
        return strtoupper(trim($invoiceType));
    }

    /**
     * TipoRectificativa ("s " → "S"); '' when the record has none.
     */
    public static function rectificationType(?string $rectificationType): string
    {
        return $rectificationType === null ? '' : strtoupper(trim($rectificationType));
    }
}
