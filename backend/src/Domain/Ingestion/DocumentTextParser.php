<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * Parses document source bytes into extracted text (the first pipeline
 * step). Implementations define which content types they support and what
 * "malformed" means for them.
 */
interface DocumentTextParser
{
    /**
     * The content types this parser accepts (submission-time validation
     * rejects everything else with 415; the pipeline re-checks defensively).
     *
     * @return list<string>
     */
    public function supportedContentTypes(): array;

    /**
     * @throws UnsupportedContentTypeException when the content type has no
     *                                         parser
     * @throws DocumentMalformedException      when the bytes cannot be
     *                                         decoded to text
     */
    public function parse(string $sourceContent, string $contentType): string;
}
