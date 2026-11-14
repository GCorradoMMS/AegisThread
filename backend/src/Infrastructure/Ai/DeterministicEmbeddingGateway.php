<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Ai;

use AegisThread\Application\Ingestion\IngestionSettings;
use AegisThread\Domain\Ai\EmbeddingGateway;
use AegisThread\Domain\Ai\EmbeddingRequest;
use AegisThread\Domain\Ai\EmbeddingResult;

/**
 * The M2 seam adapter (ADR-0008/ADR-0012): a DETERMINISTIC, provider-free
 * embedding source. Same text → same vector, always; the output dimension
 * is exactly the deployment-configured dimension (R18: adapter ==
 * configuration; the schema dimension is the pipeline's third check).
 *
 * Construction: SHA-256 serves as a keyed stream — the text seeds a
 * counter-mode hash expansion whose bytes map deterministically into
 * floats in [-1, 1]. This is a test/development adapter standing in for
 * the OQ-05 provider selection; it makes no model-quality claim (the
 * no-claims policy stays in force) and no provider SDK exists behind the
 * seam (R19/R21 non-goals).
 *
 * This is the ONLY EmbeddingGateway implementation in src/ while OQ-05
 * stays open — a real provider lands as a reviewed replacement behind the
 * unchanged seam.
 */
final class DeterministicEmbeddingGateway implements EmbeddingGateway
{
    public function __construct(
        private readonly IngestionSettings $settings,
    ) {
    }

    public function embed(EmbeddingRequest $request): EmbeddingResult
    {
        $dimension = $this->settings->embeddingDimension();
        $seed = hash('sha256', $request->text, true);

        $values = [];

        while (\count($values) < $dimension) {
            $seed = hash('sha256', $seed, true);
            $blocks = \str_split($seed, 8);

            foreach ($blocks as $block) {
                if (\count($values) >= $dimension) {
                    break;
                }

                // 8 bytes reinterpreted as a signed 64-bit integer (two's
                // complement), normalized by PHP_INT_MAX → float in [-1, 1].
                $hex = bin2hex($block);
                $high = hexdec(\substr($hex, 0, 8));
                $low = hexdec(\substr($hex, 8, 8));
                $integer = ($high << 32) | $low;
                $values[] = $integer / \PHP_INT_MAX;
            }
        }

        return new EmbeddingResult($values);
    }
}
