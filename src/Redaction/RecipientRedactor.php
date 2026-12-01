<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Redaction;

use Nowo\VerifactuBundle\Model\AeatBatchResponse;
use Nowo\VerifactuBundle\Model\AeatRecordResponse;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\Recipient;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

use function array_chunk;
use function array_fill;
use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function ceil;
use function count;
use function explode;
use function html_entity_decode;
use function htmlspecialchars;
use function implode;
use function is_array;
use function is_string;
use function mb_convert_encoding;
use function mb_str_split;
use function mb_strlen;
use function mb_strtolower;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function str_contains;
use function str_ends_with;
use function strlen;
use function substr;
use function trim;
use function uksort;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;
use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * Removes the recipients' personal data (name, NIF, foreign id) of the given records from text before it reaches a
 * log, an event, a stored error or an exception message (1.11).
 *
 * The AEAT echoes field values in its fault strings and DescripcionErrorRegistro ("NIF: …, NOMBRE_RAZON: …"), and
 * libxml echoes them in XSD errors. Every recipient value of at least MIN_LENGTH characters is replaced by REDACTED,
 * and the match tolerates what an echo may do to it (ZFS-L3): any letter case, whitespace collapsed, added or removed,
 * accents stripped or written as combining marks (NFD), soft hyphens, character references (`&#233;`, `&#39;`,
 * `&amp;`) and a value truncated after TRUNCATED_SHARE of its characters (values of TRUNCATE_FROM characters or more).
 * The needles are compiled CHUNK at a time, once per call; a pattern that cannot run never falls back to exact
 * matching: the text it was applied to becomes REDACTED as a whole (fail closed, ZFS-v-M1). Not covered: values
 * rewritten in another order or with other separators (`12345678-Z`), and SOAP fault `<detail>` elements of raw
 * bodies.
 *
 * Free text (errors, failures, descriptions) is matched after its character references are decoded. A raw AEAT body
 * is changed only inside its DescripcionErrorRegistro and faultstring elements (ZFS-I3), so statuses, codes, CSV and the
 * issuer's own data stay byte for byte (the texts of those two elements are rewritten, decoded and re-escaped); an
 * element left open by a truncated body, or interrupted by malformed nesting, is redacted to the end of the body, and an
 * element of any size is redacted in place (ZFS-v3-L1). Values that fold to fewer than MIN_LENGTH
 * characters (soft hyphens, combining marks) are ignored. Stateless.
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

    /** Needles per compiled pattern. */
    private const CHUNK = 20;

    /** Raw AEAT body elements whose text may echo record values. */
    private const RAW_ELEMENTS = 'DescripcionErrorRegistro|faultstring';

    /**
     * Free text without the recipient values of the records.
     *
     * @param iterable<BillingRecord> $records
     */
    public function redact(string $text, iterable $records): string
    {
        return $this->replace($text, $this->patterns($records));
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
        return $this->replaceMany($texts, $this->patterns($records));
    }

    /**
     * A raw AEAT body with the recipient values removed from its DescripcionErrorRegistro and faultstring texts only
     * (re-escaped for XML when changed); everything else stays byte for byte.
     *
     * @param iterable<BillingRecord> $records
     */
    public function redactRaw(string $body, iterable $records): string
    {
        return $this->replaceRaw($body, $this->patterns($records));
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
        $needles = $this->patterns([$record]);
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
        $needles = $this->patterns($records);
        if ($needles === []) {
            return $response;
        }
        // Every description and the failure in one pass (ZFS-v-M1: each pattern runs once per answer, not per line).
        $texts    = [...array_map(static fn (AeatRecordResponse $line): string => (string) $line->errorDescription, $response->lines), (string) $response->failure];
        $redacted = $this->replaceMany($texts, $needles);

        return new AeatBatchResponse(
            $response->submissionStatus,
            array_map(static fn (AeatRecordResponse $line, int $index): AeatRecordResponse => new AeatRecordResponse(
                $line->issuerNif,
                $line->invoiceSeriesNumber,
                $line->issueDate,
                $line->operation,
                $line->status,
                $line->estadoRegistro,
                $line->errorCode,
                $line->errorDescription === null ? null : $redacted[$index],
                $line->duplicateRequestId,
                $line->duplicateStatus,
            ), $response->lines, array_keys($response->lines)),
            $response->csv,
            $response->waitSeconds,
            $response->failure === null ? null : $redacted[count($response->lines)],
            $response->httpStatus,
            $this->replaceRaw($response->rawResponse, $needles),
            $response->endpoint,
            $response->transportFailure,
            $response->faultCode,
            $response->faultErrorCode,
        );
    }

    /**
     * Free text: invalid UTF-8 replaced, character references decoded, soft hyphens and combining accents (NFD) removed,
     * then every pattern replaced. A pattern that cannot run fails closed: the whole text becomes REDACTED, never an
     * exact-match fallback (ZFS-v-M1).
     *
     * @param list<string> $patterns compiled once per call (patterns())
     */
    private function replace(string $text, array $patterns): string
    {
        return $this->replaceMany([$text], $patterns)[0];
    }

    /**
     * Several free texts in one pass: each is normalised (invalid UTF-8 replaced, character references decoded, NUL
     * bytes, soft hyphens and combining accents removed), they are joined with NUL bytes (no pattern matches one, so no
     * match spans two texts), every pattern runs once on the whole, and the result is split again. A pattern that cannot
     * run fails closed: every text becomes REDACTED, never an exact-match fallback (ZFS-v-M1).
     *
     * @param list<string> $texts
     * @param list<string> $patterns compiled once per call (patterns())
     *
     * @return list<string>
     */
    private function replaceMany(array $texts, array $patterns): array
    {
        if ($patterns === [] || $texts === []) {
            return $texts;
        }
        $normalised = [];
        foreach ($texts as $text) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
            $text = str_contains($text, '&') ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text;
            $text = @preg_replace('/[\x{0000}\x{00AD}\x{0300}-\x{036F}]/u', '', $text);
            // A fixed one-class pattern: only a PCRE resource failure could get here, and it fails closed.
            // @codeCoverageIgnoreStart
            if (!is_string($text)) {
                return array_fill(0, count($texts), self::REDACTED);
            }
            // @codeCoverageIgnoreEnd
            $normalised[] = $text;
        }
        $joined = implode("\0", $normalised);
        foreach ($patterns as $pattern) {
            $replaced = @preg_replace($pattern, self::REDACTED, $joined);
            if (!is_string($replaced)) {
                return array_fill(0, count($texts), self::REDACTED);
            }
            $joined = $replaced;
        }

        return explode("\0", $joined);
    }

    /**
     * @param list<string> $patterns
     */
    private function replaceRaw(string $body, array $patterns): string
    {
        if ($patterns === [] || $body === '') {
            return $body;
        }
        $elements = $this->rawElements($body);
        if ($elements === null) {
            // Fails closed; the pattern is fixed and small, so only a PCRE resource failure could get here.
            return self::REDACTED; // @codeCoverageIgnore
        }
        $texts    = array_map(static fn (array $element): string => html_entity_decode($element[2], ENT_QUOTES | ENT_XML1, 'UTF-8'), $elements);
        $redacted = $this->replaceMany($texts, $patterns);
        $result   = '';
        $offset   = 0;
        foreach ($elements as $i => [$start, $open, $inner, $close]) {
            $result .= substr($body, $offset, $start - $offset) . $open . ($redacted[$i] === $texts[$i] ? $inner : htmlspecialchars($redacted[$i], ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8')) . $close;
            $offset = $start + strlen($open) + strlen($inner) + strlen($close);
        }

        return $result . substr($body, $offset);
    }

    /**
     * The DescripcionErrorRegistro and faultstring elements of a raw body, in order, as [offset, opening tag, text,
     * closing tag ('' when unclosed)].
     *
     * One forward pass over the tags of these elements (found by one simple pattern, so no text, however long, is ever
     * matched byte by byte by PCRE: an element of any size fits the PCRE stack, with or without JIT, ZFS-v3-L1): an
     * element's text runs to its closing tag, to the next opening tag of its own kind, or (a body cut inside the
     * element) to the end of the body, so an unterminated tail is redacted too (ZFS-v2-L2) and unclosed tags never make
     * the scan quadratic (ZFS-v2-L3). An element interrupted by any other tag of these elements (nested, mismatched or
     * self-closing: malformed XML) also runs to the end of the body (ZFS-v3-I1), and so does an opening tag that cannot be
     * read. A self-closing element has no text and swallows nothing (ZFS-v-I4). A closing tag may have XML white space
     * (space, tab, CR, LF) before its ">" (ZFS-v4-I1, ZFU-I1). An element whose text holds a CDATA section, a comment or
     * a processing instruction, which could hide a closing tag, also runs to the end of the body (ZFS-v4-I2, ZFU-I2).
     *
     * @return list<array{int, string, string, string}>|null null when the pattern cannot run
     */
    private function rawElements(string $body): ?array
    {
        if (@preg_match_all('/<(\/?)(?:[\w.-]+:)?(' . self::RAW_ELEMENTS . ')(?![\w.:-])/', $body, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return null; // @codeCoverageIgnore
        }
        $elements = [];
        $count    = count($tags);
        for ($t = 0; $t < $count; ++$t) {
            [[, $start], [$slash], [$name]] = $tags[$t];
            if ($slash === '/') {
                // A closing tag outside an element: no text.
                continue;
            }
            if (preg_match('/\G<(?:[\w.-]+:)?' . $name . '(?:\s[^<>]*)?\/?>/', $body, $open, 0, $start) !== 1) {
                $elements[] = [$start, '', substr($body, $start), ''];

                break;
            }
            if (str_ends_with($open[0], '/>')) {
                continue;
            }
            $inner = $start + strlen($open[0]);
            $next  = $tags[$t + 1] ?? null;
            if ($next === null) {
                $elements[] = [$start, $open[0], substr($body, $inner), ''];

                break;
            }
            [[, $stop], [$nextSlash], [$nextName]] = $next;
            $text                                  = substr($body, $inner, $stop - $inner);
            if (str_contains($text, '<![CDATA[') || str_contains($text, '<!--') || str_contains($text, '<?')) {
                // A CDATA section, a comment or a processing instruction may hide a closing tag of its own (ZFS-v4-I2,
                // ZFU-I2): redact to the end.
                $elements[] = [$start, $open[0], substr($body, $inner), ''];

                break;
            }
            if ($nextName === $name && $nextSlash === '/' && preg_match('/\G<\/(?:[\w.-]+:)?' . $name . '[ \t\r\n]*>/', $body, $close, 0, $stop) === 1) {
                $elements[] = [$start, $open[0], $text, $close[0]];
                ++$t;

                continue;
            }
            if ($nextName === $name && $nextSlash === '' && preg_match('/\G<(?:[\w.-]+:)?' . $name . '(?:\s[^<>]*)?(?<!\/)>/', $body, $reopen, 0, $stop) === 1) {
                $elements[] = [$start, $open[0], $text, ''];

                continue;
            }
            $elements[] = [$start, $open[0], substr($body, $inner), ''];

            break;
        }

        return $elements;
    }

    /**
     * The tolerant patterns of the records' recipient values, CHUNK needles per pattern (one alternation of hundreds of
     * needles exceeds the PCRE limits and is slow), case-insensitive UTF-8.
     *
     * @param iterable<BillingRecord> $records
     *
     * @return list<string>
     */
    private function patterns(iterable $records): array
    {
        $needles = $this->needles($records);
        // Whole values first, in every chunk, then the truncated forms: a truncated prefix of one value ("Número 000…")
        // must never consume the start of another, whole value and leave its end behind.
        $patterns = [];
        foreach ([false, true] as $truncated) {
            $forms = array_values(array_filter(array_map(fn (string $needle): ?string => $this->needlePattern($needle, $truncated), $needles), is_string(...)));
            foreach (array_chunk($forms, self::CHUNK) as $chunk) {
                $patterns[] = '/' . implode('|', $chunk) . '/iu';
            }
        }

        return $patterns;
    }

    /**
     * The tolerant pattern of a whole value, or ($truncated) of a value cut after TRUNCATED_SHARE of its characters
     * (null for values shorter than TRUNCATE_FROM).
     */
    private function needlePattern(string $needle, bool $truncated): ?string
    {
        $units  = [];
        $space  = false;
        $folded = (string) preg_replace('/[\x{00AD}\x{0300}-\x{036F}]/u', '', mb_strtolower(html_entity_decode($needle, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        foreach (mb_str_split($folded) as $char) {
            if (trim($char) === '') {
                $space = true;

                continue;
            }
            $units[] = ($space && $units !== [] ? '\s*' : '') . $this->charPattern($char);
            $space   = false;
        }
        $count = count($units);
        // MIN_LENGTH applies to what is left after folding: a value made of soft hyphens or combining marks (or "á­",
        // which folds to "a") would otherwise redact every character of every text (ZFS-v2-L1).
        if ($count < self::MIN_LENGTH) {
            return null;
        }
        if (!$truncated) {
            return implode('', $units);
        }
        if ($count < self::TRUNCATE_FROM) {
            return null;
        }
        $mandatory = (int) ceil($count * self::TRUNCATED_SHARE);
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
