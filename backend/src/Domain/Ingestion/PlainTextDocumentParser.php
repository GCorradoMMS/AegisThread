<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * The M2 parser: plain-text documents.
 *
 * Supported content types: text/plain (charset parameter ignored — bytes
 * are decoded as UTF-8). Malformed means: invalid UTF-8, or content
 * carrying NUL bytes (PostgreSQL TEXT cannot store them). Exception
 * messages carry byte positions and sizes only, never content (NF3).
 */
final class PlainTextDocumentParser implements DocumentTextParser
{
    private const SUPPORTED_CONTENT_TYPES = ['text/plain'];

    public function parse(string $sourceContent, string $contentType): string
    {
        $baseType = \strtolower(\trim(\explode(';', $contentType, 2)[0]));

        if (!\in_array($baseType, self::SUPPORTED_CONTENT_TYPES, true)) {
            throw new UnsupportedContentTypeException($baseType);
        }

        if (\str_contains($sourceContent, "\0")) {
            throw new DocumentMalformedException('NUL byte in text content');
        }

        if (!\preg_match('//u', $sourceContent)) {
            throw new DocumentMalformedException('content is not valid UTF-8');
        }

        return $sourceContent;
    }

    /** @return list<string> */
    public function supportedContentTypes(): array
    {
        return self::SUPPORTED_CONTENT_TYPES;
    }
}
