<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * Splits extracted text into deterministic chunks (the second pipeline
 * step).
 *
 * Deterministic is a REQUIREMENT, not a style: redelivery (R9) and the
 * rebuild path (R17) must produce equivalent chunk sets from the same
 * text.
 */
interface Chunker
{
    /**
     * @return list<string> non-empty chunk texts, in order; positions are
     *                      implied by the list index
     */
    public function chunk(string $text): array;
}
