<?php

declare(strict_types=1);

namespace AegisThread\Tests\Boundary;

use PHPUnit\Framework\TestCase;

/**
 * Architectural boundary: NO storage API admits an unscoped query
 * (ADR-0010, R12).
 *
 * Every method of the ingestion storage ports (documents, chunks, content)
 * MUST be tenant-scoped — either by a REQUIRED TenantId parameter or, for
 * the aggregate-write methods, by an aggregate whose type itself carries
 * the tenant (Document::tenantId()); a document cannot be written anywhere
 * but inside its own tenant. The two deliberate exceptions are asserted
 * for their sanctioned shapes:
 * - TenantRepository is the scoping unit's own repository — it cannot be
 *   tenant-scoped by itself; its allIds() returns identities only.
 * - AccessDenialRepository::add carries the (possibly null — R14) tenant
 *   inside the aggregate, not as a separate parameter.
 *
 * An unscoped storage method cannot exist without this test failing: the
 * row-level tenant-scoping guarantee starts at the type signature.
 */
final class TenantScopedStoragePortsTest extends TestCase
{
    /** Ports whose EVERY method must be tenant-scoped (see docblock). */
    private const FULLY_SCOPED_PORTS = [
        \AegisThread\Domain\Ingestion\DocumentRepository::class,
        \AegisThread\Domain\Ingestion\DocumentChunkRepository::class,
        \AegisThread\Domain\Ingestion\DocumentContentRepository::class,
    ];

    /** Aggregate types whose instances carry their own tenant scope. */
    private const TENANT_CARRYING_AGGREGATES = [
        \AegisThread\Domain\Ingestion\Document::class,
    ];

    public function testEveryIngestionStoragePortMethodIsTenantScoped(): void
    {
        $violations = [];

        foreach (self::FULLY_SCOPED_PORTS as $port) {
            self::assertTrue(\interface_exists($port), \sprintf('Port %s missing.', $port));

            foreach ((new \ReflectionClass($port))->getMethods() as $method) {
                if (!$this->isTenantScoped($method)) {
                    $violations[] = \sprintf('%s::%s() admits an unscoped call', $port, $method->getName());
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            \sprintf(
                "Storage ports must be tenant-scoped by signature (ADR-0010, R12). Violations:\n%s",
                \implode("\n", \array_map(static fn (string $v): string => '  - '.$v, $violations)),
            ),
        );
    }

    /**
     * A method is tenant-scoped when a parameter takes the TenantId, or a
     * parameter's declared class carries the tenant inside the aggregate
     * (asserted to really expose a tenantId() accessor below).
     */
    private function isTenantScoped(\ReflectionMethod $method): bool
    {
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            if (!$type instanceof \ReflectionNamedType) {
                continue;
            }

            if (\AegisThread\Domain\Tenant\TenantId::class === $type->getName()) {
                return true;
            }

            if (\in_array($type->getName(), self::TENANT_CARRYING_AGGREGATES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Belt for the aggregate-carrying rule above: every sanctioned
     * aggregate must expose a tenantId() accessor — otherwise the
     * scope-carrying shortcut would silently stop carrying a scope.
     */
    public function testTenantCarryingAggregatesExposeTheirTenant(): void
    {
        foreach (self::TENANT_CARRYING_AGGREGATES as $aggregate) {
            self::assertTrue(
                (new \ReflectionClass($aggregate))->hasMethod('tenantId'),
                \sprintf('%s must expose tenantId().', $aggregate),
            );
        }
    }

    public function testTenantRepositoryIsTheSoleSanctionedCrossingPort(): void
    {
        $reflection = new \ReflectionClass(\AegisThread\Domain\Tenant\TenantRepository::class);

        $methods = \array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        );
        \sort($methods);

        self::assertSame(['add', 'allIds', 'findById'], $methods);
    }

    public function testDenialRepositoryCarriesTheTenantInsideTheAggregate(): void
    {
        $reflection = new \ReflectionClass(\AegisThread\Domain\Access\AccessDenialRepository::class);

        $methods = $reflection->getMethods();

        self::assertCount(1, $methods, 'The denial port stays a single-method write port.');
        self::assertSame('add', $methods[0]->getName());

        $type = $methods[0]->getParameters()[0]->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame(\AegisThread\Domain\Access\AccessDenial::class, $type->getName());
    }
}
