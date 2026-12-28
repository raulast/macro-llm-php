<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Provider;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MacroLLM\Config\ProviderConfig;
use MacroLLM\Exception\StructuredOutputUnsupportedException;
use MacroLLM\Exception\UnsupportedMediaException;
use MacroLLM\Message\Citation;
use MacroLLM\Message\ContentPart;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\InternalRequest;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\MediaPolicy;
use MacroLLM\Message\ResponseFormat;
use MacroLLM\Provider\AnthropicProvider;
use MacroLLM\Provider\CohereProvider;
use MacroLLM\Provider\GeminiProvider;
use MacroLLM\Provider\OllamaProvider;
use MacroLLM\Provider\OpenAIProvider;
use MacroLLM\Tests\TestCase;

/**
 * T3/S3: document (PDF) content parts and Anthropic document citations.
 */
class DocumentCitationsTest extends TestCase
{
    private const PDF_BYTES = "%PDF-1.4\n%fake pdf body for sniffing";

    private function anthropic(): AnthropicProvider
    {
        return new AnthropicProvider(new ProviderConfig(apiKey: 'sk-ant-test', defaultModel: 'claude-sonnet-4-5'));
    }

    private function mockPolicy(array $queue): MediaPolicy
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        return MediaPolicy::default()
            ->withHttpHandlerFactory(fn () => $stack)
            ->withDnsResolver(fn () => ['93.184.216.34']);
    }

    // ── MediaFile PDF sniffing ───────────────────────────────────────────────

    public function test_media_file_sniffs_pdf_magic_bytes(): void
    {
        $sniffed = MediaFile::from(base64_encode(self::PDF_BYTES));
        $this->assertSame('application/pdf', $sniffed->mimeType());
    }

    public function test_media_file_recognises_pdf_extension(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'doc') . '.pdf';
        file_put_contents($tmp, self::PDF_BYTES);

        $media = MediaFile::fromPath($tmp);

        $this->assertSame('application/pdf', $media->mimeType());
        unlink($tmp);
    }

    // ── Anthropic: document payload shapes ───────────────────────────────────

    public function test_anthropic_document_base64_payload_shape(): void
    {
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::text('Summarize this'),
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf')),
            ),
        ]);

        $content = $this->anthropic()->toPayload($request)['messages'][0]['content'];

        $this->assertSame([
            'type' => 'document',
            'source' => [
                'type' => 'base64',
                'media_type' => 'application/pdf',
                'data' => base64_encode(self::PDF_BYTES),
            ],
        ], $content[1]);
    }

    public function test_anthropic_document_path_payload_shape(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'doc') . '.pdf';
        file_put_contents($tmp, self::PDF_BYTES);

        $request = new InternalRequest([
            InternalMessage::userWithParts(ContentPart::document(MediaFile::fromPath($tmp))),
        ]);

        $content = $this->anthropic()->toPayload($request)['messages'][0]['content'];

        $this->assertSame('document', $content[0]['type']);
        $this->assertSame('base64', $content[0]['source']['type']);
        $this->assertSame('application/pdf', $content[0]['source']['media_type']);
        $this->assertSame(base64_encode(self::PDF_BYTES), $content[0]['source']['data']);
        unlink($tmp);
    }

    public function test_anthropic_document_url_payload_shape(): void
    {
        $request = new InternalRequest([
            InternalMessage::userWithParts(ContentPart::document(MediaFile::fromUrl('https://example.com/doc.pdf', 'application/pdf'))),
        ]);

        $content = $this->anthropic()->toPayload($request)['messages'][0]['content'];

        $this->assertSame([
            'type' => 'document',
            'source' => ['type' => 'url', 'url' => 'https://example.com/doc.pdf'],
        ], $content[0]);
    }

    public function test_anthropic_document_with_citations_enabled_on_wire(): void
    {
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf'), citations: true),
            ),
        ]);

        $content = $this->anthropic()->toPayload($request)['messages'][0]['content'];

        $this->assertSame(['enabled' => true], $content[0]['citations']);
    }

    public function test_anthropic_document_without_citations_has_no_citations_field_on_wire(): void
    {
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf')),
            ),
        ]);

        $content = $this->anthropic()->toPayload($request)['messages'][0]['content'];

        $this->assertArrayNotHasKey('citations', $content[0]);
    }

    public function test_anthropic_rejects_non_pdf_document_before_sending(): void
    {
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode('not a pdf'), 'text/plain')),
            ),
        ]);

        $this->expectException(UnsupportedMediaException::class);
        $this->anthropic()->toPayload($request);
    }

    public function test_anthropic_rejects_citations_combined_with_structured_output(): void
    {
        $request = new InternalRequest(
            [
                InternalMessage::userWithParts(
                    ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf'), citations: true),
                ),
            ],
            responseFormat: ResponseFormat::jsonSchema('answer', ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']]),
        );

        $this->expectException(StructuredOutputUnsupportedException::class);
        $this->anthropic()->toPayload($request);
    }

    // ── Anthropic: non-stream citation parsing ────────────────────────────────

    public function test_anthropic_parses_char_location_citation_with_exact_offsets(): void
    {
        $fixture = [
            'content' => [
                ['type' => 'text', 'text' => 'Intro, no citation here. '],
                [
                    'type' => 'text',
                    'text' => 'The sky is blue.',
                    'citations' => [[
                        'type' => 'char_location',
                        'cited_text' => 'sky is blue',
                        'document_index' => 0,
                        'document_title' => 'Doc A',
                        'start_char_index' => 10,
                        'end_char_index' => 21,
                    ]],
                ],
            ],
            'stop_reason' => 'end_turn',
        ];

        $response = $this->anthropic()->toResponse($fixture);

        $this->assertSame('Intro, no citation here. The sky is blue.', $response->content);
        $this->assertCount(1, $response->citations);
        $citation = $response->citations[0];
        $this->assertInstanceOf(Citation::class, $citation);
        $this->assertSame('char_location', $citation->type);
        $this->assertSame(25, $citation->contentStart);
        $this->assertSame(41, $citation->contentEnd);
        $this->assertSame('sky is blue', $citation->citedText);
        $this->assertSame(0, $citation->documentIndex);
        $this->assertSame('Doc A', $citation->documentTitle);
        $this->assertSame(10, $citation->startCharIndex);
        $this->assertSame(21, $citation->endCharIndex);
    }

    public function test_anthropic_parses_page_location_citation_with_exact_offsets(): void
    {
        $fixture = [
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Cited from page 3.',
                    'citations' => [[
                        'type' => 'page_location',
                        'cited_text' => 'page 3 content',
                        'document_index' => 1,
                        'document_title' => 'Doc B',
                        'start_page_number' => 3,
                        'end_page_number' => 4,
                    ]],
                ],
            ],
            'stop_reason' => 'end_turn',
        ];

        $response = $this->anthropic()->toResponse($fixture);

        $this->assertCount(1, $response->citations);
        $citation = $response->citations[0];
        $this->assertSame('page_location', $citation->type);
        $this->assertSame(0, $citation->contentStart);
        $this->assertSame(18, $citation->contentEnd);
        $this->assertSame(3, $citation->startPageNumber);
        $this->assertSame(4, $citation->endPageNumber);
        $this->assertSame(1, $citation->documentIndex);
    }

    // ── Anthropic: stream citations_delta assembly ────────────────────────────

    public function test_anthropic_stream_assembles_citations_delta_into_block_offsets(): void
    {
        $provider = $this->anthropic();

        $startEvent = $provider->parseStreamEvent(
            'data: ' . json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]),
            0,
        );
        $this->assertSame(0, $startEvent->textBlockIndex);

        $delta1 = $provider->parseStreamEvent(
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'The sky is blue.']]),
            1,
        );
        $this->assertSame('The sky is blue.', $delta1->delta);
        $this->assertSame(0, $delta1->textBlockIndex);

        $citationEvent = $provider->parseStreamEvent(
            'data: ' . json_encode([
                'type' => 'content_block_delta',
                'index' => 0,
                'delta' => ['type' => 'citations_delta', 'citation' => [
                    'type' => 'char_location',
                    'cited_text' => 'sky is blue',
                    'document_index' => 0,
                    'start_char_index' => 4,
                    'end_char_index' => 15,
                ]],
            ]),
            2,
        );
        $this->assertSame('', $citationEvent->delta);
        $this->assertSame(0, $citationEvent->citationFragment['blockIndex']);
        $this->assertSame('char_location', $citationEvent->citationFragment['citation']['type']);

        // Simulate MacroLLM::stream()'s single-pass reassembly over the collected chunks.
        $chunks = [$startEvent, $delta1, $citationEvent];
        $blockStart = [];
        $blockEnd = [];
        $fragments = [];
        $running = 0;
        foreach ($chunks as $c) {
            if ($c->textBlockIndex !== null && !isset($blockStart[$c->textBlockIndex])) {
                $blockStart[$c->textBlockIndex] = $running;
            }
            $running += strlen($c->delta);
            if ($c->textBlockIndex !== null) {
                $blockEnd[$c->textBlockIndex] = $running;
            }
            if ($c->citationFragment !== null) {
                $fragments[] = $c->citationFragment;
            }
        }

        $this->assertSame(0, $blockStart[0]);
        $this->assertSame(16, $blockEnd[0]);

        $citation = Citation::fromAnthropic($fragments[0]['citation'], $blockStart[0], $blockEnd[0]);
        $this->assertSame(0, $citation->contentStart);
        $this->assertSame(16, $citation->contentEnd);
        $this->assertSame('sky is blue', $citation->citedText);
    }

    // ── OpenAI: file part exact JSON ────────────────────────────────────────

    public function test_openai_document_base64_produces_file_data_url(): void
    {
        $provider = new OpenAIProvider(new ProviderConfig(apiKey: 'sk-test', defaultModel: 'gpt-4o'));
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf')),
            ),
        ]);

        $content = $provider->toPayload($request)['messages'][0]['content'];

        $this->assertSame([
            'type' => 'file',
            'file' => [
                'filename' => 'file.pdf',
                'file_data' => 'data:application/pdf;base64,' . base64_encode(self::PDF_BYTES),
            ],
        ], $content[0]);
    }

    public function test_openai_document_url_is_fetched_locally_before_sending(): void
    {
        $provider = new OpenAIProvider(new ProviderConfig(apiKey: 'sk-test', defaultModel: 'gpt-4o'));
        $policy = $this->mockPolicy([new Response(200, ['Content-Type' => 'application/pdf'], self::PDF_BYTES)]);

        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromUrl('https://example.com/doc.pdf', policy: $policy)),
            ),
        ]);

        $content = $provider->toPayload($request)['messages'][0]['content'];

        $this->assertSame('file', $content[0]['type']);
        $this->assertSame('data:application/pdf;base64,' . base64_encode(self::PDF_BYTES), $content[0]['file']['file_data']);
    }

    public function test_openai_document_citations_unsupported(): void
    {
        $provider = new OpenAIProvider(new ProviderConfig(apiKey: 'sk-test', defaultModel: 'gpt-4o'));
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf'), citations: true),
            ),
        ]);

        $this->expectException(UnsupportedMediaException::class);
        $provider->toPayload($request);
    }

    // ── Ollama / other OpenAI-compatible: rejection with zero requests ────────

    public function test_ollama_rejects_document_part_before_sending(): void
    {
        $provider = new OllamaProvider(new ProviderConfig(apiKey: null, defaultModel: 'qwen3:0.6b'));
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf')),
            ),
        ]);

        $this->expectException(UnsupportedMediaException::class);
        $this->expectExceptionMessage('does not support document input');
        // toPayload() throws before any network call is made — there is no HTTP client involved here at all,
        // so "zero requests" is structural, not merely observed.
        $provider->toPayload($request);
    }

    // ── Gemini: inlineData for PDF ────────────────────────────────────────────

    public function test_gemini_document_uses_inline_data_with_pdf_mime(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'g-test', defaultModel: 'gemini-2.5-flash'));
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf')),
            ),
        ]);

        $parts = $provider->toPayload($request)['contents'][0]['parts'];

        $this->assertSame([
            'inlineData' => ['mimeType' => 'application/pdf', 'data' => base64_encode(self::PDF_BYTES)],
        ], $parts[0]);
    }

    public function test_gemini_document_citations_unsupported(): void
    {
        $provider = new GeminiProvider(new ProviderConfig(apiKey: 'g-test', defaultModel: 'gemini-2.5-flash'));
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf'), citations: true),
            ),
        ]);

        $this->expectException(UnsupportedMediaException::class);
        $provider->toPayload($request);
    }

    // ── Cohere: rejection ──────────────────────────────────────────────────

    public function test_cohere_rejects_document_part(): void
    {
        $provider = new CohereProvider(new ProviderConfig(apiKey: 'cohere-key', defaultModel: 'command-r-plus'));
        $request = new InternalRequest([
            InternalMessage::userWithParts(
                ContentPart::document(MediaFile::fromBase64(base64_encode(self::PDF_BYTES), 'application/pdf')),
            ),
        ]);

        $this->expectException(UnsupportedMediaException::class);
        $provider->toPayload($request);
    }
}
