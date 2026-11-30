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
use function array_slice;
use function ceil;
use function count;
use function html_entity_decode;
use function htmlspecialchars;
use function implode;
use function is_array;
use function is_string;
use function mb_str_split;
use function mb_strlen;
use function mb_strtolower;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function str_ireplace;
use function strlen;
use function trim;
use function uksort;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * Removes the recipients' personal data (name, NIF, foreign id) of the given records from text before it reaches a
 * log, an event, a stored error or an exception message (1.11).
 *
 * The AEAT echoes field values in its fault strings and DescripcionErrorRegistro ("NIF: …, NOMBRE_RAZON: …"), and
 * libxml echoes them in XSD errors. Every recipient value of at least MIN_LENGTH characters is replaced by REDACTED,
 * and the match tolerates what an echo may do to it (ZFS-L3): any letter case, whitespace collapsed, added or removed,
 * accents stripped, character references (`&#233;`, `&#39;`, `&amp;`) and a value truncated after TRUNCATED_SHARE of
 * its characters (values of TRUNCATE_FROM characters or more).
 *
 * Free text (errors, failures, descriptions) is matched after its character references are decoded. A raw AEAT body
 * is changed only inside its DescripcionErrorRegistro and faultstring elements (ZFS-I3), so statuses, codes, CSV and the
 * issuer's own data stay byte for byte. Stateless.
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

    /** Values at least this long are also redacted when truncated. */
    public const TRUNCATE_FROM = 12;

    /** Share of a long value that must be present for a truncated echo to be redacted. */
    public const TRUNCATED_SHARE = 0.6;

    /** Accent-free letter => the accented forms an echo may carry instead (lower case; matching is case-insensitive). */
    private const VARIANTS = [
        'a' => 'àáâãäåā', 'c' => 'çćč', 'e' => 'èéêëēěę', 'i' => 'ìíîïī', 'n' => 'ñń', 'o' => 'òóôõöøō',
        'u' => 'ùúûüū', 'y' => 'ýÿ', 's' => 'šś', 'z' => 'žźż',
    ];

    /** Apostrophe-like characters, all matched by any of them. */
    private const APOSTROPHES = "'’`´";

    /** Raw AEAT body elements whose text may echo record values. */
    private const RAW_ELEMENTS = 'DescripcionErrorRegistro|faultstring';

    /**
     * Free text without the recipient values of the records.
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
     * A raw AEAT body with the recipient values removed from its DescripcionErrorRegistro and faultstring texts only
     * (re-escaped for XML when changed); everything else stays byte for byte.
     *
     * @param iterable<BillingRecord> $records
     */
    public function redactRaw(string $body, iterable $records): string
    {
        return $this->replaceRaw($body, $this->needles($records));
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
        $needles = $this->needles([$record]);
        if ($needles === []) {
            return $submission;
        }
        if (is_array($submission['errors'] ?? null)) {
            $submission['errors'] = array_map(fn (mixed $error): mixed => is_string($error) ? $this->replace($error, $needles) : $error, $submission['errors']);
        }
        if (is_string($submission['raw_response'] ?? null)) {
            $submission['raw_response'] = $this->replaceRaw($submission['raw_response'], $needles);
        }

        return $submission;
    }

    /**
     * A batch answer with its failure, the per-record descriptions and the raw body's free-text elements redacted
     * (codes, states and CSV unchanged).
     *
     * @param list<BillingRecord> $records
     */
    public function redactBatchResponse(AeatBatchResponse $response, array $records): AeatBatchResponse
    {
        $needles = $this->needles($records);
        if ($needles === []) {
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
                $line->errorDescription === null ? null : $this->replace($line->errorDescription, $needles),
                $line->duplicateRequestId,
                $line->duplicateStatus,
            ), $response->lines),
            $response->csv,
            $response->waitSeconds,
            $response->failure === null ? null : $this->replace($response->failure, $needles),
            $response->httpStatus,
            $this->replaceRaw($response->rawResponse, $needles),
            $response->endpoint,
            $response->transportFailure,
            $response->faultCode,
            $response->faultErrorCode,
        );
    }

    /**
     * Free text: character references decoded, then every tolerant needle pattern replaced. Text that is not valid UTF-8
     * falls back to a byte-wise, ASCII case-insensitive replacement of the exact values.
     *
     * @param list<string> $needles longest first
     */
    private function replace(string $text, array $needles): string
    {
        if ($needles === [] || $text === '') {
            return $text;
        }
        $decoded  = str_contains($text, '&') ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text;
        $replaced = @preg_replace($this->pattern($needles), self::REDACTED, $decoded);

        return is_string($replaced) ? $replaced : str_ireplace($needles, self::REDACTED, $text);
    }

    /**
     * @param list<string> $needles
     */
    private function replaceRaw(string $body, array $needles): string
    {
        if ($needles === [] || $body === '') {
            return $body;
        }
        $result = @preg_replace_callback(
            '/(<(?:[\w.-]+:)?(' . self::RAW_ELEMENTS . ')(?:\s[^>]*)?>)(.*?)(<\/(?:[\w.-]+:)?\2>)/s',
            function (array $match) use ($needles): string {
                $text     = html_entity_decode($match[3], ENT_QUOTES | ENT_XML1, 'UTF-8');
                $redacted = $this->replace($text, $needles);

                return $match[1] . ($redacted === $text ? $match[3] : htmlspecialchars($redacted, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8')) . $match[4];
            },
            $body,
        );

        return is_string($result) ? $result : $body;
    }

    /**
     * One case-insensitive UTF-8 pattern for all needles, each tolerant to whitespace, accents, apostrophes and (long
     * values) truncation.
     *
     * @param list<string> $needles
     */
    private function pattern(array $needles): string
    {
        return '/' . implode('|', array_map(fn (string $needle): string => $this->needlePattern($needle), $needles)) . '/iu';
    }

    private function needlePattern(string $needle): string
    {
        $units = [];
        $space = false;
        foreach (mb_str_split(mb_strtolower(html_entity_decode($needle, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) as $char) {
            if (trim($char) === '') {
                $space = true;

                continue;
            }
            $units[] = ($space && $units !== [] ? '\s*' : '') . $this->charPattern($char);
            $space   = false;
        }
        $count     = count($units);
        $mandatory = $count >= self::TRUNCATE_FROM ? (int) ceil($count * self::TRUNCATED_SHARE) : $count;
        $pattern   = implode('', array_slice($units, 0, $mandatory));
        $optional  = '';
        for ($i = $count - 1; $i >= $mandatory; --$i) {
            $optional = '(?:' . $units[$i] . $optional . ')?';
        }

        return $pattern . $optional;
    }

    /**
     * A character, its accented forms (or its accent-free letter) and, for an apostrophe, any apostrophe.
     */
    private function charPattern(string $char): string
    {
        if (str_contains(self::APOSTROPHES, $char)) {
            return '[' . preg_quote(self::APOSTROPHES, '/') . ']';
        }
        foreach (self::VARIANTS as $base => $variants) {
            if ($char === $base || str_contains($variants, $char)) {
                return '[' . $base . $variants . ']';
            }
        }

        return preg_quote($char, '/');
    }

    /**
     * The values to remove, longest first (so a name is removed before a shorter value it contains).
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
                    if (mb_strlen($value) >= self::MIN_LENGTH) {
                        $needles[$value] = true;
                    }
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
