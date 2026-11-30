<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Exception;

use InvalidArgumentException;

/**
 * The AEAT certificate returned for an issuer NIF does not identify that issuer (nor the certificate holder its
 * IssuerProfile declares), or the issuer is not registered: nothing was signed nor sent (1.11, issuer registry only).
 *
 * The message names no NIF and no certificate field. It extends InvalidArgumentException like the other refusals of
 * the SOAP client and the signer; the batch submitter puts the claimed records back, untouched.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class IssuerCertificateMismatchException extends InvalidArgumentException
{
    public const REASON_WRONG_HOLDER   = 'wrong_holder';
    public const REASON_UNKNOWN_ISSUER = 'unknown_issuer';
    public const REASON_UNREADABLE     = 'unreadable';

    /**
     * Creates the refusal for one of the REASON_* values.
     */
    public function __construct(public readonly string $reason = self::REASON_WRONG_HOLDER)
    {
        parent::__construct(match ($reason) {
            self::REASON_UNKNOWN_ISSUER => 'The issuer of the record is not registered in the issuer registry: nothing was signed nor sent.',
            self::REASON_UNREADABLE     => 'The AEAT certificate of the issuer could not be read to check its holder: nothing was signed nor sent.',
            default                     => 'The AEAT certificate returned for the issuer does not identify that issuer (nor its declared certificate holder): nothing was signed nor sent.',
        });
    }
}
