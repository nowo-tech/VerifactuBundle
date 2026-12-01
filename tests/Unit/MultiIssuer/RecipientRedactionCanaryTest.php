<?php

declare(strict_types=1);

namespace Nowo\VerifactuBundle\Tests\Unit\MultiIssuer;

use ArrayObject;
use Nowo\VerifactuBundle\Client\AeatResponseParser;
use Nowo\VerifactuBundle\Model\AeatBatchResponse;
use Nowo\VerifactuBundle\Model\BatchSubmissionResult;
use Nowo\VerifactuBundle\Model\BillingRecord;
use Nowo\VerifactuBundle\Model\Recipient;
use Nowo\VerifactuBundle\Model\RecordSubmissionStatus;
use Nowo\VerifactuBundle\Model\RecordType;
use Nowo\VerifactuBundle\Redaction\RecipientRedactor;
use Nowo\VerifactuBundle\Repository\InMemoryBillingRecordStore;
use Nowo\VerifactuBundle\Repository\InMemoryHashChainRepository;
use Nowo\VerifactuBundle\Service\BillingRecordBatchSubmitter;
use Nowo\VerifactuBundle\Submission\CacheFlowControl;
use Nowo\VerifactuBundle\Tests\Support\MultiIssuerFixtures;
use Nowo\VerifactuBundle\Tests\Support\RecordingAeatSubmissionClient;
use Nowo\VerifactuBundle\Tests\Support\RecordingLogger;
use Nowo\VerifactuBundle\Tests\Support\ScriptedBatchClient;
use Nowo\VerifactuBundle\Tests\Support\TwoIssuerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Throwable;

use function ini_get;
use function sprintf;

use const ENT_XML1;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;
use const STDERR;

/**
 * 1.11 canary: a recipient's name, NIF and foreign id never reach a log line, an event's text, a stored error, a
 * returned error or an exception message, even when the AEAT (or libxml) echoes them back.
 *
 * @author Nowo.tech
 * @copyright 2026 Nowo.tech
 */
final class RecipientRedactionCanaryTest extends TestCase
{
    private const CANARY_NAME = 'Canary Zx81 & Söhne';
    private const CANARY_NIF  = '10000003V';
    private const CANARY_ID   = 'CANARYPASSPORTZX81X';

    /** @var list<object> */
    private array $events = [];

    private RecordingLogger $logger;

    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->logger     = new RecordingLogger();
        $this->dispatcher = new EventDispatcher();
        foreach (['nowo_verifactu.after_aeat_submission', 'nowo_verifactu.after_record_submission', 'nowo_verifactu.record_submission_failed', 'nowo_verifactu.issuer_submission_paused', 'nowo_verifactu.issuer_submission_stalled'] as $name) {
            $this->dispatcher->addListener($name, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    public function testSingleSubmissionAnswerIsRedacted(): void
    {
        $echo   = 'Codigo[1104]. NIF: ' . self::CANARY_NIF . '. NOMBRE_RAZON: ' . self::CANARY_NAME;
        $client = new RecordingAeatSubmissionClient(new ArrayObject(), ['success' => false, 'errors' => [$echo], 'raw_response' => '<env:Fault><faultstring>' . htmlspecialchars($echo, ENT_XML1) . '</faultstring></env:Fault>']);
        $result = MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), client: $client, dispatcher: $this->dispatcher, logger: $this->logger)
            ->process($this->record('C-1', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF)), submitToAeat: true);

        self::assertSame(['Codigo[1104]. NIF: [redacted]. NOMBRE_RAZON: [redacted]'], ($result['submission'] ?? [])['errors'] ?? null);
        $this->assertNoCanary([$result['submission'] ?? null, $this->logger->records, $this->eventTexts()]);
        self::assertCount(1, $this->events);
    }

    public function testXsdErrorsAreRedacted(): void
    {
        // An IDOtro id longer than the XSD allows: libxml quotes the value in its error.
        $long   = self::CANARY_ID . 'TOOLONGFORTHEXSD';
        $result = MultiIssuerFixtures::processor(new InMemoryHashChainRepository(), logger: $this->logger)
            ->process($this->record('C-2', Recipient::withForeignId(self::CANARY_NAME, Recipient::ID_TYPE_PASSPORT, $long, 'FR')));

        self::assertNotSame([], $result['errors']);
        foreach ($result['errors'] as $error) {
            self::assertStringNotContainsString($long, $error);
        }
    }

    public function testBatchLineDescriptionsAreRedacted(): void
    {
        [$heads, $store] = $this->chained();
        $client          = new ScriptedBatchClient(
            // A per-record refusal whose description echoes the recipient.
            static fn (array $records): AeatBatchResponse => new AeatBatchResponse(AeatBatchResponse::ENVIO_PARTIALLY_CORRECT, [
                ScriptedBatchClient::line($records[0], RecordSubmissionStatus::Rejected, 1104, 'NIF ' . self::CANARY_NIF . ' de ' . mb_strtoupper(self::CANARY_NAME)),
                ScriptedBatchClient::line($records[1], RecordSubmissionStatus::Accepted),
            ], 'CSV-1', 0, rawResponse: '<tikR:DescripcionErrorRegistro>NIF ' . self::CANARY_NIF . '</tikR:DescripcionErrorRegistro>'),
        );
        $result = $this->submitter($store, $client, $heads)->submitPending(TwoIssuerRegistry::ISSUER_A);

        self::assertSame(BatchSubmissionResult::STATE_SENT, $result->state);
        $response = $result->response;
        self::assertInstanceOf(AeatBatchResponse::class, $response);
        self::assertSame('NIF [redacted] de [redacted]', $response->lines[0]->errorDescription);
        self::assertNotSame([], $this->events);
        $this->assertNoCanary([$this->logger->records, $this->eventTexts(), $this->storedErrors($store), [$response->failure, $response->rawResponse]]);
    }

    public function testBatchFaultTextsAreRedactedEverywhere(): void
    {
        [$heads, $store] = $this->chained();
        $echo            = static fn (string $code): AeatBatchResponse => (new AeatResponseParser())->parse(
            '<env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/"><env:Body><env:Fault><faultcode>env:Client</faultcode>'
            . '<faultstring>Codigo[' . $code . '].Destinatario ' . htmlspecialchars(self::CANARY_NAME, ENT_XML1) . ' NIF ' . self::CANARY_NIF . ' ID ' . self::CANARY_ID . '</faultstring></env:Fault></env:Body></env:Envelope>',
            500,
        );
        // A record fault (the record sent alone is failed at once), then an issuer fault (the issuer is paused).
        $submitter = $this->submitter($store, new ScriptedBatchClient(static fn (): AeatBatchResponse => $echo('4102'), static fn (): AeatBatchResponse => $echo('4104')), $heads, 1);
        $results   = [$submitter->submitPending(TwoIssuerRegistry::ISSUER_A), $submitter->submitPending(TwoIssuerRegistry::ISSUER_A)];

        self::assertSame([BatchSubmissionResult::STATE_FAILED, BatchSubmissionResult::STATE_PAUSED], array_map(static fn (BatchSubmissionResult $r): string => $r->state, $results));
        self::assertNotSame([], array_filter($this->storedErrors($store)));
        self::assertCount(2, $this->events);
        self::assertStringContainsString('[redacted]', (string) $results[0]->response?->failure);
        $this->assertNoCanary([$this->logger->records, $this->eventTexts(), $this->storedErrors($store), array_map(static fn (BatchSubmissionResult $r): array => [$r->response?->failure, $r->response?->rawResponse], $results)]);
    }

    /**
     * Two stored, pending records of issuer A, each with a canary recipient.
     *
     * @return array{InMemoryHashChainRepository, InMemoryBillingRecordStore}
     */
    private function chained(): array
    {
        $heads = new InMemoryHashChainRepository();
        $store = new InMemoryBillingRecordStore();
        // Each record has both canary recipients: whichever record a request carries, the AEAT may echo all three values.
        $recipients = [Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF), Recipient::withForeignId(self::CANARY_NAME, Recipient::ID_TYPE_PASSPORT, self::CANARY_ID, 'FR')];
        $batch      = MultiIssuerFixtures::processor($heads, store: $store)->processBatch([
            new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_A, 'B-1', '09-07-2026', 'F1', '21.00', '121.00', '', operationDescription: 'Canary', recipients: $recipients),
            new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_A, 'B-2', '09-07-2026', 'F1', '21.00', '121.00', '', operationDescription: 'Canary', recipients: $recipients),
        ]);
        self::assertSame([], $batch['errors']);

        return [$heads, $store];
    }

    private function submitter(InMemoryBillingRecordStore $store, ScriptedBatchClient $client, InMemoryHashChainRepository $heads, int $batchSize = 1000): BillingRecordBatchSubmitter
    {
        return new BillingRecordBatchSubmitter($store, $client, $heads, $this->dispatcher, new CacheFlowControl(new ArrayAdapter()), new MockClock('2026-07-09 10:00:00'), $this->logger, batchSize: $batchSize, defaultWait: 0, maxAttempts: 1);
    }

    /**
     * @return list<?string>
     */
    private function storedErrors(InMemoryBillingRecordStore $store): array
    {
        return array_map(static fn ($stored): ?string => $stored->submissionError, iterator_to_array($store->findByIssuer(TwoIssuerRegistry::ISSUER_A), false));
    }

    public function testEchoVariantsAreRedacted(): void
    {
        $redactor = new RecipientRedactor();
        $name     = "Canary O'Brien Zx81 & Söhne Élan";
        $record   = $this->record('V-1', Recipient::withNif($name, self::CANARY_NIF));

        foreach ([
            'collapsed whitespace' => "Canary  O'Brien\tZx81 &   Söhne Élan",
            'removed whitespace'   => "CanaryO'BrienZx81&SöhneÉlan",
            'references'           => 'Canary O&#39;Brien Zx81 &amp; S&#246;hne &#201;lan',
            'stripped accents'     => "CANARY O'BRIEN ZX81 & SOHNE ELAN",
            'typographic quote'    => 'Canary O’Brien Zx81 & Söhne Élan',
            'truncated'            => "Canary O'Brien Zx81 & Sö",
            'combining accents'    => "Canary O'Brien Zx81 & So\u{0308}hne E\u{0301}lan",
            'soft hyphens'         => "Ca\u{00AD}nary O'Bri\u{00AD}en Zx81 & Söhne Élan",
        ] as $case => $echo) {
            $redacted = $redactor->redact('Destinatario: ' . $echo . '.', [$record]);
            self::assertStringStartsWith('Destinatario: [redacted]', $redacted, $case);
            self::assertStringNotContainsStringIgnoringCase('Brien', $redacted, $case);
        }
        // A short, unrelated prefix is not a truncated echo.
        self::assertSame('Canary only', $redactor->redact('Canary only', [$record]));
    }

    public function testRawBodiesChangeOnlyInsideFreeTextElements(): void
    {
        $redactor = new RecipientRedactor();
        // A recipient named like an AEAT token: the status must survive (ZFS-I3).
        $record = $this->record('W-1', Recipient::withNif('Correcto', self::CANARY_NIF));
        $body   = '<tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro><tikR:DescripcionErrorRegistro>Destinatario Correcto &amp; NIF ' . self::CANARY_NIF . '</tikR:DescripcionErrorRegistro><faultstring a="1">ok</faultstring>';

        self::assertSame('<tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro><tikR:DescripcionErrorRegistro>Destinatario [redacted] &amp; NIF [redacted]</tikR:DescripcionErrorRegistro><faultstring a="1">ok</faultstring>', $redactor->redactRaw($body, [$record]));
        self::assertSame('<x>' . self::CANARY_NIF . '</x>', $redactor->redactRaw('<x>' . self::CANARY_NIF . '</x>', [$record]));
        // A self-closing element has no text and does not swallow its siblings (ZFS-v-I4).
        $selfClosing = '<DescripcionErrorRegistro /><tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro><faultstring>NIF ' . self::CANARY_NIF . '</faultstring>';
        self::assertSame('<DescripcionErrorRegistro /><tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro><faultstring>NIF [redacted]</faultstring>', $redactor->redactRaw($selfClosing, [$record]));
        self::assertSame('', $redactor->redactRaw('', [$record]));
    }

    public function testThousandRecipientsAreRedactedQuickly(): void
    {
        // ZFS-v-M1: a 1000-record batch, every line echoing its recipient in upper case without accents.
        $records = [];
        $lines   = [];
        $raw     = '';
        for ($i = 1; $i <= 1000; ++$i) {
            $name      = sprintf('Destinatário Número %04d Sociedade Lda', $i);
            $record    = new BillingRecord(RecordType::Alta, TwoIssuerRegistry::ISSUER_A, 'K-' . $i, '09-07-2026', 'F1', '21.00', '121.00', '2026-07-09T10:00:00+02:00', recipients: [Recipient::withForeignId($name, Recipient::ID_TYPE_PASSPORT, sprintf('PASS%06dZX', $i), 'PT')]);
            $echo      = 'Destinatario ' . mb_strtoupper(strtr($name, ['á' => 'a', 'ú' => 'u'])) . ' ID ' . sprintf('PASS%06dZX', $i);
            $records[] = $record;
            $lines[]   = ScriptedBatchClient::line($record, RecordSubmissionStatus::Rejected, 1104, $echo);
            $raw .= '<tikR:DescripcionErrorRegistro>' . htmlspecialchars($echo, ENT_XML1) . '</tikR:DescripcionErrorRegistro>';
        }
        $response = new AeatBatchResponse(AeatBatchResponse::ENVIO_INCORRECT, $lines, null, 60, rawResponse: $raw);

        $started  = microtime(true);
        $redacted = (new RecipientRedactor())->redactBatchResponse($response, $records);
        $elapsed  = microtime(true) - $started;

        self::assertLessThan(5.0, $elapsed, sprintf('Redacting 1000 recipients took %.2f s', $elapsed));
        fwrite(STDERR, sprintf("[redaction] 1000 recipients, 1000 lines + raw body: %.3f s\n", $elapsed));
        foreach ($redacted->lines as $line) {
            self::assertSame('Destinatario [redacted] ID [redacted]', $line->errorDescription);
        }
        self::assertStringNotContainsStringIgnoringCase('SOCIEDADE', $redacted->rawResponse);
        self::assertStringNotContainsString('PASS', $redacted->rawResponse);
    }

    public function testAPatternThatCannotRunFailsClosed(): void
    {
        // A value no other test uses, so its pattern is compiled here, after JIT is off and the match limit is tiny.
        $record = $this->record('F-1', Recipient::withNif('Failclosed ' . bin2hex(random_bytes(6)), self::CANARY_NIF));
        $limits = [ini_get('pcre.backtrack_limit'), ini_get('pcre.jit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            self::assertSame(RecipientRedactor::REDACTED, (new RecipientRedactor())->redact(str_repeat('Failclosed ', 50), [$record]));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limits[0]);
            ini_set('pcre.jit', (string) $limits[1]);
        }
    }

    public function testValuesThatFoldToAlmostNothingAreIgnored(): void
    {
        // ZFS-v2-L1: soft hyphens, combining marks, and "á" + soft hyphen (folds to "a") must not redact everything.
        $redactor = new RecipientRedactor();
        $text     = 'Respuesta de la AEAT: la factura tiene un error en el bloque Desglose.';
        foreach (["\u{00AD}\u{00AD}\u{00AD}", "\u{0301}\u{0301}\u{0301}", "á\u{00AD}", "a\u{0301}\u{00AD}b"] as $name) {
            $record = $this->record('Z-1', new Recipient($name, null, Recipient::ID_TYPE_PASSPORT, "\u{0300}\u{0300}\u{0300}", 'FR'));
            self::assertSame($text, $redactor->redact($text, [$record]), bin2hex($name));
            self::assertSame('<faultstring>' . $text . '</faultstring>', $redactor->redactRaw('<faultstring>' . $text . '</faultstring>', [$record]));
        }
    }

    public function testTruncatedRawBodiesAreRedactedToTheirEnd(): void
    {
        // ZFS-v2-L2: a body cut inside the element still loses the recipient's name.
        $redactor = new RecipientRedactor();
        $record   = $this->record('T-1', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF));
        foreach (['<tikR:DescripcionErrorRegistro>Destinatario ' . htmlspecialchars(self::CANARY_NAME, ENT_XML1), '<env:Fault><faultstring>NIF ' . self::CANARY_NIF . ' de Canary Zx81'] as $body) {
            $redacted = $redactor->redactRaw($body, [$record]);
            self::assertStringContainsString('[redacted]', $redacted);
            self::assertStringNotContainsString(self::CANARY_NIF, $redacted);
            self::assertStringNotContainsStringIgnoringCase('Zx81', $redacted);
        }
        // An unclosed element ends at the next element: the following one keeps its own closing tag.
        self::assertSame('<faultstring>NIF [redacted] <faultstring>ok</faultstring>', $redactor->redactRaw('<faultstring>NIF ' . self::CANARY_NIF . ' <faultstring>ok</faultstring>', [$record]));
    }

    public function testUnclosedTagsAreScannedInLinearTime(): void
    {
        // ZFS-v2-L3: 20,000 unclosed tags.
        $record  = $this->record('U-1', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF));
        $body    = str_repeat('<faultstring>x ', 20000) . self::CANARY_NIF;
        $started = microtime(true);
        $result  = (new RecipientRedactor())->redactRaw($body, [$record]);
        $elapsed = microtime(true) - $started;

        self::assertLessThan(5.0, $elapsed, sprintf('20,000 unclosed tags took %.2f s', $elapsed));
        self::assertStringEndsWith('[redacted]', $result);
        fwrite(STDERR, sprintf("[redaction] 20,000 unclosed tags: %.3f s\n", $elapsed));
    }

    public function testRawElementsOfAnySizeFitThePcreStack(): void
    {
        // ZFS-v3-L1: a 1 MB element (plain text, or dense with unrelated tags) is redacted, not failed closed as a whole,
        // with and without JIT; the statuses around it survive.
        $record = $this->record('S-1', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF));
        $status = '<tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro>';
        $jit    = ini_get('pcre.jit');
        try {
            foreach (['0', '1'] as $mode) {
                ini_set('pcre.jit', $mode);
                foreach (['plain' => str_repeat('x', 1_000_000), 'tags' => str_repeat('a<b>', 250_000)] as $kind => $fill) {
                    $body    = $status . '<faultstring>NIF ' . self::CANARY_NIF . ' ' . $fill . ' Canary Zx81</faultstring>' . $status;
                    $started = microtime(true);
                    $result  = (new RecipientRedactor())->redactRaw($body, [$record]);
                    $elapsed = microtime(true) - $started;

                    self::assertLessThan(2.0, $elapsed, sprintf('1 MB %s element, pcre.jit=%s, took %.2f s', $kind, $mode, $elapsed));
                    self::assertStringStartsWith($status . '<faultstring>NIF [redacted] ', $result, $kind . ' jit=' . $mode);
                    self::assertStringEndsWith(' [redacted]</faultstring>' . $status, $result, $kind . ' jit=' . $mode);
                    self::assertStringNotContainsString(self::CANARY_NIF, $result);
                    fwrite(STDERR, sprintf("[redaction] 1 MB %s element, pcre.jit=%s: %.3f s\n", $kind, $mode, $elapsed));
                }
            }
        } finally {
            ini_set('pcre.jit', (string) $jit);
        }
    }

    public function testClosingTagsMayHaveWhiteSpaceBeforeTheBracket(): void
    {
        // ZFS-v4-I1: a valid "</faultstring >" ends the element; the statuses after it survive.
        $redactor = new RecipientRedactor();
        $record   = $this->record('W-2', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF));
        $status   = '<tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro><tikR:CSV>A-B12</tikR:CSV>';
        foreach (['</faultstring >', "</env:faultstring\n\t>", "</faultstring\r\n>", '</tikR:DescripcionErrorRegistro  >'] as $close) {
            $open   = str_contains($close, 'Descripcion') ? '<tikR:DescripcionErrorRegistro>' : '<faultstring>';
            $result = $redactor->redactRaw($open . 'NIF ' . self::CANARY_NIF . $close . $status, [$record]);

            self::assertSame($open . 'NIF [redacted]' . $close . $status, $result, $close);
        }
    }

    public function testOnlyXmlWhiteSpaceMayPrecedeTheClosingBracket(): void
    {
        // ZFU-I1: a form feed or vertical tab is not XML white space: the element runs to the end of the body.
        $redactor = new RecipientRedactor();
        $record   = $this->record('W-3', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF));
        foreach (["\f", "\v"] as $space) {
            $result = $redactor->redactRaw('<faultstring>a</faultstring' . $space . '> NIF ' . self::CANARY_NIF . '<tikR:EstadoRegistro>Correcto</tikR:EstadoRegistro>', [$record]);

            self::assertStringStartsWith('<faultstring>a', $result);
            self::assertStringNotContainsString(self::CANARY_NIF, $result);
            self::assertStringNotContainsString('<tikR:EstadoRegistro>', $result);
        }
    }

    public function testCdataAndCommentsInsideAnElementAreRedactedToTheEnd(): void
    {
        // ZFS-v4-I2: a CDATA section or a comment may hide a closing tag; the rest of the body is redacted.
        $redactor = new RecipientRedactor();
        $record   = $this->record('C-1', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF));
        foreach ([
            '<faultstring>a <![CDATA[x</faultstring>NIF ' . self::CANARY_NIF . ']]></faultstring><x>ok</x>',
            '<tikR:DescripcionErrorRegistro>a <!-- </tikR:DescripcionErrorRegistro> -->NIF ' . self::CANARY_NIF . '</tikR:DescripcionErrorRegistro>',
            '<faultstring>a <![CDATA[NIF ' . self::CANARY_NIF . ']]><faultstring>b</faultstring>',
            '<faultstring>a <!--x--> NIF ' . self::CANARY_NIF . '</faultstring>',
            // ZFU-I2: a processing instruction hiding a closing tag.
            '<faultstring>a <?pi </faultstring>NIF ' . self::CANARY_NIF . ' ?></faultstring><x>ok</x>',
        ] as $body) {
            $result = $redactor->redactRaw($body, [$record]);

            self::assertStringNotContainsString(self::CANARY_NIF, $result, $body);
            self::assertStringContainsString('[redacted]', $result, $body);
            self::assertStringNotContainsString('</faultstring><x>ok</x>', $result, $body);
        }
        // Outside the redacted elements CDATA and comments change nothing.
        self::assertSame('<!-- c --><faultstring>NIF [redacted]</faultstring><![CDATA[x]]>', $redactor->redactRaw('<!-- c --><faultstring>NIF ' . self::CANARY_NIF . '</faultstring><![CDATA[x]]>', [$record]));
    }

    public function testMalformedNestingIsRedactedToTheEnd(): void
    {
        // ZFS-v3-I1: an unclosed element interrupted by a nested, mismatched or self-closing tag of these elements
        // (malformed XML) is redacted to the end of the body; a new element of its own kind still ends it.
        $redactor = new RecipientRedactor();
        $record   = $this->record('N-1', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF));
        foreach (['<DescripcionErrorRegistro>b</DescripcionErrorRegistro>', '<DescripcionErrorRegistro/>', '</DescripcionErrorRegistro>', '<faultstring/>', '</tikR:faultstring x>'] as $inner) {
            $result = $redactor->redactRaw('<x>ok</x><faultstring>a ' . $inner . ' NIF ' . self::CANARY_NIF . '</faultstring><x>' . self::CANARY_NIF . '</x>', [$record]);

            self::assertStringStartsWith('<x>ok</x><faultstring>a ', $result, $inner);
            self::assertStringNotContainsString(self::CANARY_NIF, $result, $inner);
        }
        self::assertSame('<faultstring>NIF [redacted] <faultstring>ok</faultstring><x>z</x>', $redactor->redactRaw('<faultstring>NIF ' . self::CANARY_NIF . ' <faultstring>ok</faultstring><x>z</x>', [$record]));
        // An opening tag that cannot be read (a "<" inside it) is redacted to the end too; a stray closing tag, other
        // names and a self-closing element swallow nothing.
        self::assertSame('<x>ok</x>&lt;faultstring a="&lt;b&gt;"&gt;NIF [redacted]', $redactor->redactRaw('<x>ok</x><faultstring a="<b>">NIF ' . self::CANARY_NIF, [$record]));
        $other = '</faultstring><faultstring-x>' . self::CANARY_NIF . '</faultstring-x><faultstring/><x>' . self::CANARY_NIF . '</x>';
        self::assertSame($other, $redactor->redactRaw($other, [$record]));
    }

    public function testRedactorKeepsShortValuesAndTextWithoutRecipients(): void
    {
        $redactor = new RecipientRedactor();
        $record   = $this->record('R-1', new Recipient('Al', '12'));

        self::assertSame('Al 12 stays', $redactor->redact('Al 12 stays', [$record]));
        self::assertSame(['x'], $redactor->redactAll(['x'], [$this->record('R-2')]));
        self::assertSame(['errors' => ['x']], $redactor->redactSubmission(['errors' => ['x']], $this->record('R-3')));
        $response = AeatBatchResponse::failed('no answer');
        self::assertSame($response, $redactor->redactBatchResponse($response, [$this->record('R-4')]));
        // Numeric ids are redacted too (they become integer array keys internally).
        self::assertSame('id [redacted]', $redactor->redact('id 123456789', [$this->record('R-5', Recipient::withForeignId('Name', '03', '123456789', 'FR'))]));
        // Not valid UTF-8: the invalid byte is replaced, the value is still redacted.
        self::assertSame('bad ? [redacted]', $redactor->redact("bad \xff " . self::CANARY_NIF, [$this->record('R-7', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF))]));
        self::assertSame(['errors' => ['[redacted]', 42]], $redactor->redactSubmission(['errors' => [self::CANARY_NIF, 42]], $this->record('R-8', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF))));
        self::assertSame(['errors' => 'kept', 'raw_response' => 7], $redactor->redactSubmission(['errors' => 'kept', 'raw_response' => 7], $this->record('R-6', Recipient::withNif(self::CANARY_NAME, self::CANARY_NIF))));
    }

    private function record(string $number, ?Recipient $recipient = null): BillingRecord
    {
        return MultiIssuerFixtures::record(TwoIssuerRegistry::ISSUER_A, $number, $recipient);
    }

    /**
     * The text-carrying fields of every captured event (the record itself is the payload by design).
     *
     * @return list<mixed>
     */
    private function eventTexts(): array
    {
        $texts = [];
        foreach ($this->events as $event) {
            if (method_exists($event, 'getSubmission')) {
                $texts[] = $event->getSubmission();
            }
            foreach (['failure', 'reason'] as $property) {
                if (property_exists($event, $property)) {
                    $texts[] = $event->{$property};
                }
            }
            if (property_exists($event, 'response') && $event->response instanceof AeatBatchResponse) {
                $texts[] = [$event->response->failure, $event->response->rawResponse, array_map(static fn ($l) => $l->errorDescription, $event->response->lines)];
            }
            if (property_exists($event, 'stored')) {
                $texts[] = $event->stored->submissionError;
            }
            if (property_exists($event, 'outcome')) {
                $texts[] = $event->outcome->errorDescription;
            }
        }

        return $texts;
    }

    /**
     * @param list<mixed> $haystacks
     */
    private function assertNoCanary(array $haystacks): void
    {
        try {
            $dump = json_encode($haystacks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (Throwable $exception) {
            self::fail($exception->getMessage());
        }
        foreach ([self::CANARY_NAME, htmlspecialchars(self::CANARY_NAME, ENT_XML1), mb_strtoupper(self::CANARY_NAME), self::CANARY_NIF, self::CANARY_ID] as $canary) {
            self::assertStringNotContainsStringIgnoringCase($canary, $dump, 'Recipient data leaked: ' . $canary);
        }
    }
}
