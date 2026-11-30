<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Redaction;

use Nowo\VerifactuBundle\Model\AeatBatchResponse;
use Nowo\VerifactuBundle\Model\AeatRecordResponse;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\Recipient;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

use function array_keys;
use function array_map;
use function htmlspecialchars;
use function implode;
use function is_array;
use function is_string;
use function mb_strlen;
use function preg_quote;
use function preg_replace;
use function str_ireplace;
use function strlen;
use function trim;
use function uksort;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * Removes the recipients' personal data (name, NIF, foreign id) of the given records from free text before it reaches
 * a log, an event, a stored error or an exception message (1.11).
 *
 * The AEAT echoes field values in its fault strings and DescripcionErrorRegistro ("NIF: …, NOMBRE_RAZON: …"), and
 * libxml echoes them in XSD errors. Every occurrence of a recipient value of at least MIN_LENGTH characters, as is or
 * XML-escaped, is replaced by REDACTED, case-insensitively. The issuer's own data, codes, CSV and hashes stay. Stateless.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
#[AsAlias(id: self::SERVICE_NAME, public: true)]
final class RecipientRedactor
{
    public const SERVICE_NAME = 'nowo_verifactu.redaction.recipient_redactor';

    public const REDACTED = '[redacted]';

    /** Shorter values are not redacted (they would destroy unrelated text). */
    public const MIN_LENGTH = 3;

    /**
     * The text without the recipient values of the records.
     *
     * @param iterable<BillingRecord> $records
     */
    public function redact(string $text, iterable $records): string
    {
        return $this->replace($text, $this->needles($records));
    }

    /**
     * Each string of the list without the recipient values of the records.
     *
     * @param list<string> $texts
     * @param iterable<BillingRecord> $records
     *
     * @return list<string>
     */
    public function redactAll(array $texts, iterable $records): array
    {
        $needles = $this->needles($records);

        return $needles === [] ? $texts : array_map(fn (string $text): string => $this->replace($text, $needles), $texts);
    }

    /**
     * Replaces every needle, case-insensitively in UTF-8 (so "Söhne" also matches "SÖHNE"); text that is not valid
     * UTF-8 falls back to a byte-wise, ASCII case-insensitive replacement.
     *
     * @param list<string> $needles longest first
     */
    private function replace(string $text, array $needles): string
    {
        if ($needles === [] || $text === '') {
            return $text;
        }
        $pattern  = '/' . implode('|', array_map(static fn (string $needle): string => preg_quote($needle, '/'), $needles)) . '/iu';
        $replaced = @preg_replace($pattern, self::REDACTED, $text);

        return is_string($replaced) ? $replaced : str_ireplace($needles, self::REDACTED, $text);
    }

    /**
     * A single-record AEAT answer (process(..., submitToAeat: true)) with its `errors` and `raw_response` redacted.
     *
     * @param array<string, mixed> $submission
     *
     * @return array<string, mixed>
     */
    public function redactSubmission(array $submission, BillingRecord $record): array
    {
        if ($this->needles([$record]) === []) {
            return $submission;
        }
        if (is_array($submission['errors'] ?? null)) {
            $submission['errors'] = array_map(fn (mixed $error): mixed => is_string($error) ? $this->redact($error, [$record]) : $error, $submission['errors']);
        }
        if (is_string($submission['raw_response'] ?? null)) {
            $submission['raw_response'] = $this->redact($submission['raw_response'], [$record]);
        }

        return $submission;
    }

    /**
     * A batch answer with its failure, the per-record descriptions and the raw body redacted (codes, states and CSV
     * unchanged).
     *
     * @param list<BillingRecord> $records
     */
    public function redactBatchResponse(AeatBatchResponse $response, array $records): AeatBatchResponse
    {
        if ($this->needles($records) === []) {
            return $response;
        }

        return new AeatBatchResponse(
            $response->submissionStatus,
            array_map(fn (AeatRecordResponse $line): AeatRecordResponse => new AeatRecordResponse(
                $line->issuerNif,
                $line->invoiceSeriesNumber,
                $line->issueDate,
                $line->operation,
                $line->status,
                $line->estadoRegistro,
                $line->errorCode,
                $line->errorDescription === null ? null : $this->redact($line->errorDescription, $records),
                $line->duplicateRequestId,
                $line->duplicateStatus,
            ), $response->lines),
            $response->csv,
            $response->waitSeconds,
            $response->failure === null ? null : $this->redact($response->failure, $records),
            $response->httpStatus,
            $this->redact($response->rawResponse, $records),
            $response->endpoint,
            $response->transportFailure,
            $response->faultCode,
            $response->faultErrorCode,
        );
    }

    /**
     * The values to remove, longest first (so a name is removed before a shorter value it contains), each also in its
     * XML-escaped form.
     *
     * @param iterable<BillingRecord> $records
     *
     * @return list<string>
     */
    private function needles(iterable $records): array
    {
        $needles = [];
        foreach ($records as $record) {
            foreach ($record->recipients as $recipient) {
                foreach ($this->values($recipient) as $value) {
                    $value = trim($value);
                    if (mb_strlen($value) < self::MIN_LENGTH) {
                        continue;
                    }
                    $needles[$value]                                                                    = true;
                    $needles[htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')] = true;
                }
            }
        }
        // Numeric values become integer keys: compare and return them as strings.
        uksort($needles, static fn (int|string $a, int|string $b): int => strlen((string) $b) <=> strlen((string) $a));

        return array_map('strval', array_keys($needles));
    }

    /**
     * @return list<string>
     */
    private function values(Recipient $recipient): array
    {
        return [$recipient->name, (string) $recipient->nif, (string) $recipient->foreignId];
    }
}
