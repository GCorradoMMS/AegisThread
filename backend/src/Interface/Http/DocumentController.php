<?php

declare(strict_types=1);

namespace AegisThread\Interface\Http;

use AegisThread\Application\Ingestion\CurrentActor;
use AegisThread\Application\Ingestion\DeleteDocument;
use AegisThread\Application\Ingestion\DocumentAccessDeniedException;
use AegisThread\Application\Ingestion\DocumentAccessGuard;
use AegisThread\Application\Ingestion\GetDocument;
use AegisThread\Application\Ingestion\GetDocumentArtifacts;
use AegisThread\Application\Ingestion\IngestionSettings;
use AegisThread\Application\Ingestion\ListOwnedDocuments;
use AegisThread\Application\Ingestion\SubmissionRejectedException;
use AegisThread\Application\Ingestion\SubmissionRejectionReason;
use AegisThread\Application\Ingestion\SubmitDocument;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The M2 document HTTP surface — transport mapping only, no business
 * logic.
 *
 * Contracts:
 * - POST /api/documents: raw request bytes are the document body; 202
 *   {documentId, status:"pending"} on acceptance (the pipeline runs
 *   asynchronously, R2). Defined rejections map to static error bodies:
 *   415 unsupported content type, 413 oversize, 400 empty body — content
 *   never echoes (R1).
 * - GET /api/documents: the actor's own documents.
 * - GET /api/documents/{documentId}: ingestion state (NF4), reason codes
 *   visible (R5).
 * - GET /api/documents/{documentId}/artifacts: derived artifacts (R4,
 *   R17).
 * - DELETE /api/documents/{documentId}: 204; delete-wins (R11), cascade
 *   (R15).
 * - Every unresolvable or denied access is a 404 whose denial record was
 *   persisted FIRST (R14); the body is static and reveals nothing about
 *   the target.
 * - Cache-Control: no-store on every response (Symfony's header bag
 *   renders it as 'no-store, private').
 *
 * Identity: provisional via the documented X-Aegis-User header through
 * the CurrentActor port — no security-baseline claims (OQ-16 open).
 */
#[AsController]
final class DocumentController extends AbstractController
{
    private const ERROR_NOT_FOUND = [
        'code' => 'not_found',
        'message' => 'the requested document is not available',
    ];

    public function __construct(
        private readonly CurrentActor $actor,
        private readonly SubmitDocument $submitDocument,
        private readonly GetDocument $getDocument,
        private readonly GetDocumentArtifacts $getDocumentArtifacts,
        private readonly ListOwnedDocuments $listOwnedDocuments,
        private readonly DeleteDocument $deleteDocument,
        private readonly DocumentAccessGuard $accessGuard,
        private readonly IngestionSettings $ingestionSettings,
    ) {
    }

    #[Route('/api/documents', name: 'api_document_submit', methods: ['POST'])]
    public function submit(Request $request): JsonResponse
    {
        try {
            // Identity gate BEFORE acceptance: an unresolvable actor is a
            // recorded denial (R14), never an anonymous submission.
            $actor = $this->accessGuard->requireActor($this->actor->actor(), 'document.submit');

            // Declared-size preflight: reject a Content-Length over the
            // configured limit BEFORE reading/buffering the body. The
            // authoritative check (against the actual bytes) stays in
            // SubmitDocument; this only avoids fully buffering bodies the
            // limit will reject anyway.
            $contentLength = $request->headers->get('Content-Length');

            if (null !== $contentLength && (int) $contentLength > $this->ingestionSettings->maxDocumentBytes()) {
                return $this->rejectionResponse(SubmissionRejectionReason::DocumentTooLarge);
            }

            $result = ($this->submitDocument)(
                $actor,
                (string) $request->headers->get('X-Aegis-Filename', 'document'),
                (string) $request->headers->get('Content-Type', ''),
                (string) $request->getContent(),
            );
        } catch (SubmissionRejectedException $rejection) {
            return $this->rejectionResponse($rejection->reason);
        } catch (DocumentAccessDeniedException) {
            return $this->notFoundResponse();
        }

        return new JsonResponse($result, Response::HTTP_ACCEPTED, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/documents', name: 'api_document_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        try {
            $documents = ($this->listOwnedDocuments)($this->actor->actor());
        } catch (DocumentAccessDeniedException) {
            return $this->notFoundResponse();
        }

        return new JsonResponse($documents, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/documents/{documentId}', name: 'api_document_show', methods: ['GET'])]
    public function show(string $documentId): JsonResponse
    {
        try {
            $view = ($this->getDocument)($this->actor->actor(), $documentId);
        } catch (DocumentAccessDeniedException) {
            return $this->notFoundResponse();
        }

        return new JsonResponse($view, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/documents/{documentId}/artifacts', name: 'api_document_artifacts', methods: ['GET'])]
    public function artifacts(string $documentId): JsonResponse
    {
        try {
            $view = ($this->getDocumentArtifacts)($this->actor->actor(), $documentId);
        } catch (DocumentAccessDeniedException) {
            return $this->notFoundResponse();
        }

        return new JsonResponse($view, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/documents/{documentId}', name: 'api_document_delete', methods: ['DELETE'])]
    public function delete(string $documentId): Response
    {
        try {
            ($this->deleteDocument)($this->actor->actor(), $documentId);
        } catch (DocumentAccessDeniedException) {
            return $this->notFoundResponse();
        }

        return new Response(status: Response::HTTP_NO_CONTENT, headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * The defined rejection mapping (R1): static bodies, content never
     * echoes.
     */
    private function rejectionResponse(SubmissionRejectionReason $reason): JsonResponse
    {
        [$status, $code, $message] = match ($reason) {
            SubmissionRejectionReason::UnsupportedContentType => [
                Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
                'unsupported_content_type',
                'the submitted content type is not supported',
            ],
            SubmissionRejectionReason::DocumentTooLarge => [
                Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
                'document_too_large',
                'the submitted document exceeds the configured size limit',
            ],
            SubmissionRejectionReason::EmptyBody => [
                Response::HTTP_BAD_REQUEST,
                'empty_body',
                'the submitted document body is empty',
            ],
        };

        return new JsonResponse(
            ['error' => ['code' => $code, 'message' => $message]],
            $status,
            ['Cache-Control' => 'no-store'],
        );
    }

    private function notFoundResponse(): JsonResponse
    {
        return new JsonResponse(
            ['error' => self::ERROR_NOT_FOUND],
            Response::HTTP_NOT_FOUND,
            ['Cache-Control' => 'no-store'],
        );
    }
}
