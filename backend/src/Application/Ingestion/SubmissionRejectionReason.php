<?php

declare(strict_types=1);

namespace AegisThread\Application\Ingestion;

/**
 * The closed set of submission rejections (R1) and their HTTP mappings:
 * unsupported_content_type → 415, document_too_large → 413,
 * empty_body → 400.
 */
enum SubmissionRejectionReason: string
{
    case UnsupportedContentType = 'unsupported_content_type';
    case DocumentTooLarge = 'document_too_large';
    case EmptyBody = 'empty_body';
}
