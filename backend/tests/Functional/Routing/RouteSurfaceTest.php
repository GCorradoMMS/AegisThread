<?php

declare(strict_types=1);

namespace AegisThread\Tests\Functional\Routing;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The application-owned route surface is EXACTLY the diagnostic endpoints
 * plus the M2 document surface: any additional application route would
 * silently widen the unauthenticated HTTP surface. Reviewed contract
 * change, M2 (2026-11-01): the five document routes join the surface.
 * Framework-internal underscore-prefixed debug routes (e.g.
 * _preview_error) are out of scope here — they are excluded from the
 * assertion by construction, not asserted absent.
 *
 * Boots the kernel in the test environment; no database involved.
 */
final class RouteSurfaceTest extends KernelTestCase
{
    public function testApplicationRoutesAreExactlyTheDiagnosticsAndTheDocumentSurface(): void
    {
        $names = \array_keys(self::getContainer()->get('router')->getRouteCollection()->all());
        \sort($names);

        $applicationRoutes = \array_values(\array_filter(
            $names,
            static fn (string $name): bool => !\str_starts_with($name, '_'),
        ));

        self::assertSame([
            'api_configuration',
            'api_document_artifacts',
            'api_document_delete',
            'api_document_list',
            'api_document_show',
            'api_document_submit',
            'api_health',
        ], $applicationRoutes);
    }
}
