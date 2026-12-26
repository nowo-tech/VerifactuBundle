<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Signer;

/**
 * Signs billing record XML with an enveloped XML-DSig signature for No-Veri*Factu systems (plain XML-DSig, not full
 * XAdES).
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
interface BillingRecordSignerInterface
{
    /**
     * Returns XML with an enveloped XML-DSig signature appended to the record root element.
     */
    public function sign(string $xml): string;
}
