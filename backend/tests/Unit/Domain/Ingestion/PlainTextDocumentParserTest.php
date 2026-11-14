<?php

declare(strict_types=1);

namespace AegisThread\Tests\Unit\Domain\Ingestion;

use AegisThread\Domain\Ingestion\DocumentMalformedException;
use AegisThread\Domain\Ingestion\PlainTextDocumentParser;
use AegisThread\Domain\Ingestion\UnsupportedContentTypeException;
use PHPUnit\Framework\TestCase;

final class PlainTextDocumentParserTest extends TestCase
{
    public function testTextPlainPassesThrough(): void
    {
        $parser = new PlainTextDocumentParser();

        self::assertSame('document body', $parser->parse('document body', 'text/plain'));
    }

    public function testContentTypeParametersAreIgnored(): void
    {
        $parser = new PlainTextDocumentParser();

        self::assertSame('body', $parser->parse('body', 'text/plain; charset=utf-8'));
    }

    public function testEmptyContentIsNotAnErrorHere(): void
    {
        // The empty-document terminal reason (EMPTY_DOCUMENT) is a
        // pipeline decision, not a parser decision.
        $parser = new PlainTextDocumentParser();

        self::assertSame('', $parser->parse('', 'text/plain'));
    }

    public function testUnsupportedContentTypeIsRejected(): void
    {
        $parser = new PlainTextDocumentParser();

        try {
            $parser->parse('{"a":1}', 'application/json');
            self::fail('Expected UnsupportedContentTypeException.');
        } catch (UnsupportedContentTypeException $e) {
            self::assertStringContainsString('application/json', $e->getMessage());
            self::assertStringNotContainsString('{"a":1}', $e->getMessage(), 'Exception messages must never carry content (NF3).');
        }
    }

    public function testNulByteIsMalformed(): void
    {
        $parser = new PlainTextDocumentParser();

        try {
            $parser->parse("ok\0no", 'text/plain');
            self::fail('Expected DocumentMalformedException.');
        } catch (DocumentMalformedException $e) {
            self::assertStringNotContainsString("ok\0no", $e->getMessage(), 'Exception messages must never carry content (NF3).');
        }
    }

    public function testInvalidUtf8IsMalformed(): void
    {
        $parser = new PlainTextDocumentParser();

        $invalid = "\xff\xfe binary garbage";

        try {
            $parser->parse($invalid, 'text/plain');
            self::fail('Expected DocumentMalformedException.');
        } catch (DocumentMalformedException $e) {
            self::assertStringNotContainsString($invalid, $e->getMessage(), 'Exception messages must never carry content (NF3).');
        }
    }

    public function testSupportedContentTypesList(): void
    {
        self::assertSame(['text/plain'], (new PlainTextDocumentParser())->supportedContentTypes());
    }
}
