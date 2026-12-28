<?php

declare(strict_types=1);

namespace MacroLLM\Message;

/**
 * A citation attached to part of an {@see InternalResponse}'s content, so far only produced by
 * Anthropic's document citations (odd/tasks/model-capabilities.md S3/L3). `$contentStart`/`$contentEnd`
 * locate the text block this citation was attached to within the response's concatenated content
 * (response content = concatenation of text blocks); the citation itself may additionally narrow that
 * to a char/page/block range of the SOURCE document via the optional fields below. Unknown or
 * provider-specific fields are kept in `$raw`.
 */
final class Citation
{
    public function __construct(
        public readonly string $type, // char_location|page_location|content_block_location|web_search_result_location|search_result_location
        public readonly int $contentStart,
        public readonly int $contentEnd,
        public readonly ?string $citedText = null,
        public readonly ?int $documentIndex = null,
        public readonly ?string $documentTitle = null,
        public readonly ?int $startCharIndex = null,
        public readonly ?int $endCharIndex = null,
        public readonly ?int $startPageNumber = null,
        public readonly ?int $endPageNumber = null,
        public readonly ?int $startBlockIndex = null,
        public readonly ?int $endBlockIndex = null,
        public readonly ?string $url = null,
        public readonly ?string $title = null,
        public readonly array $raw = [],
    ) {}

    /** @param array<string, mixed> $raw */
    public static function fromAnthropic(array $raw, int $contentStart, int $contentEnd): self
    {
        return new self(
            type: $raw['type'] ?? 'unknown',
            contentStart: $contentStart,
            contentEnd: $contentEnd,
            citedText: $raw['cited_text'] ?? null,
            documentIndex: $raw['document_index'] ?? null,
            documentTitle: $raw['document_title'] ?? null,
            startCharIndex: $raw['start_char_index'] ?? null,
            endCharIndex: $raw['end_char_index'] ?? null,
            startPageNumber: $raw['start_page_number'] ?? null,
            endPageNumber: $raw['end_page_number'] ?? null,
            startBlockIndex: $raw['start_block_index'] ?? null,
            endBlockIndex: $raw['end_block_index'] ?? null,
            url: $raw['url'] ?? null,
            title: $raw['title'] ?? null,
            raw: $raw,
        );
    }
}
