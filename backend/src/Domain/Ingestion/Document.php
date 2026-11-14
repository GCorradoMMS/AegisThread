<?php

declare(strict_types=1);

namespace AegisThread\Domain\Ingestion;

/**
 * A document aggregate: source content plus ingestion state.
 *
 * Source content is authoritative (R4); extracted_text is a derived,
 * rebuildable artifact. NOT readonly (state transitions mutate it).
 *
 * Identity is assigned outside the domain — the constructor keeps every
 * identity required so a partially identified Document cannot exist (the
 * infrastructure factory generates UUIDv7 ids).
 */
final class Document
{
    /**
     * Size of record for metadata-only instances; null when the full
     * content is present (sizeBytes() derives from it).
     */
    private ?int $metadataSizeBytes = null;

    public function __construct(
        private string $id,
        private string $tenantId,
        private string $ownerUserId,
        private string $filename,
        private string $contentType,
        private string $sourceContent,
        private DocumentStatus $status = DocumentStatus::Pending,
        private ?IngestionReasonCode $reasonCode = null,
        private ?string $extractedText = null,
        private ?\DateTimeImmutable $createdAt = null,
        private ?\DateTimeImmutable $updatedAt = null,
    ) {
        $now = new \DateTimeImmutable();
        $this->createdAt ??= $now;
        $this->updatedAt ??= $now;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function tenantId(): string
    {
        return $this->tenantId;
    }

    public function ownerUserId(): string
    {
        return $this->ownerUserId;
    }

    public function filename(): string
    {
        return $this->filename;
    }

    public function contentType(): string
    {
        return $this->contentType;
    }

    /**
     * The authoritative source bytes (R4). Also what sizeBytes() reports.
     * Empty ONLY on metadata-only instances (restoreWithoutContent) —
     * call sizeBytes() for the true persisted size.
     */
    public function sourceContent(): string
    {
        return $this->sourceContent;
    }

    public function sizeBytes(): int
    {
        return $this->metadataSizeBytes ?? \strlen($this->sourceContent);
    }

    public function status(): DocumentStatus
    {
        return $this->status;
    }

    public function reasonCode(): ?IngestionReasonCode
    {
        return $this->reasonCode;
    }

    public function extractedText(): ?string
    {
        return $this->extractedText;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt ?? new \DateTimeImmutable();
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt ?? $this->createdAt();
    }

    /**
     * Hydration helper for infrastructure: reconstructs the aggregate from
     * persisted state (including timestamps) without re-stamping them.
     */
    public static function restore(
        string $id,
        string $tenantId,
        string $ownerUserId,
        string $filename,
        string $contentType,
        string $sourceContent,
        DocumentStatus $status,
        ?IngestionReasonCode $reasonCode,
        ?string $extractedText,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $id,
            tenantId: $tenantId,
            ownerUserId: $ownerUserId,
            filename: $filename,
            contentType: $contentType,
            sourceContent: $sourceContent,
            status: $status,
            reasonCode: $reasonCode,
            extractedText: $extractedText,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    /**
     * A metadata-only reconstruction: state fields as persisted, content
     * ABSENT (empty string). Used by metadata read paths that must not pay
     * the source-content hydration cost. The content is still in the
     * database; only this instance does not carry it. The persisted size
     * is carried explicitly so sizeBytes() stays truthful.
     */
    public static function restoreWithoutContent(
        string $id,
        string $tenantId,
        string $ownerUserId,
        string $filename,
        string $contentType,
        int $sizeBytes,
        DocumentStatus $status,
        ?IngestionReasonCode $reasonCode,
        ?string $extractedText,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
    ): self {
        $document = new self(
            id: $id,
            tenantId: $tenantId,
            ownerUserId: $ownerUserId,
            filename: $filename,
            contentType: $contentType,
            sourceContent: '',
            status: $status,
            reasonCode: $reasonCode,
            extractedText: $extractedText,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
        $document->metadataSizeBytes = $sizeBytes;

        return $document;
    }

    public function markProcessing(\DateTimeImmutable $at): void
    {
        $this->status = DocumentStatus::Processing;
        $this->updatedAt = $at;
    }

    public function complete(string $extractedText, \DateTimeImmutable $at): void
    {
        $this->status = DocumentStatus::Completed;
        $this->reasonCode = null;
        $this->extractedText = $extractedText;
        $this->updatedAt = $at;
    }

    public function fail(IngestionReasonCode $reasonCode, \DateTimeImmutable $at): void
    {
        $this->status = DocumentStatus::Failed;
        $this->reasonCode = $reasonCode;
        $this->updatedAt = $at;
    }
}
