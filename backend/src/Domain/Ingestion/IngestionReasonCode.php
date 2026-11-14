<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * The closed, enumerated set of terminal ingestion failure reason codes
 * (R5): every terminal failure maps to exactly one machine-readable code.
 *
 * The database CHECK constraint enumerates exactly these values; the enum
 * is the single source of the set in code.
 */
enum IngestionReasonCode: string
{
    /** Zero bytes of content, or content that chunks to zero pieces. */
    case EmptyDocument = 'EMPTY_DOCUMENT';

    /** Content that the parser cannot decode (e.g. invalid UTF-8 for text). */
    case MalformedDocument = 'MALFORMED_DOCUMENT';

    /** A content type no M2 parser supports (defensive worker-side check). */
    case UnsupportedContentType = 'UNSUPPORTED_CONTENT_TYPE';

    /** Adapter, configuration, and schema dimension disagreement (R18). */
    case DimensionMismatch = 'DIMENSION_MISMATCH';
}
