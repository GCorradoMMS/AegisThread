<?php

declare(strict_types=1);

namespace AegisThread\Tests\Boundary;

use PHPUnit\Framework\TestCase;

/**
 * Seam exclusivity (ADR-0008 provider-neutrality): each AI seam has
 * EXACTLY the adapter set the milestone claims — no second implementation
 * may appear behind a seam without a reviewed decision, and the seams
 * without consumers stay implementation-free.
 *
 * - EmbeddingGateway (OQ-05 open): exactly the deterministic adapter —
 *   a real provider lands as a reviewed replacement behind the seam.
 * - ModelGateway (OQ-05 open): NO implementation yet (M3 seam).
 * - OhttpTransport (OQ-03/OQ-08/OQ-15 open): NO implementation yet
 *   (M5 seam; the library API may appear exclusively behind it).
 *
 * The scan is token-based over src/ (tests doubles excluded by design:
 * test doubles do not count as seam implementations).
 *
 * Scanner scope (extended 2026-11-08, N2 review; previously the scanner
 * missed grouped imports, sub-interfaces, and enum implementations):
 * the resolution layer understands —
 *   - plain `use A\B\C;` imports AND grouped `use A\B\{C, D as E};`
 *     imports (aliases included; `use function`/`use const` statements
 *     are skipped entirely — they never provide class names),
 *   - named class, interface, and ENUM declarations at top nesting
 *     depth (an enum may implement a seam like any class),
 *   - the implements lists of classes/enums AND the extends lists of
 *     interfaces, transitively: a class implementing an interface that
 *     EXTENDS a seam is an implementation of the seam (cycle-safe
 *     closure walk),
 *   - implements lists BELOW top nesting depth (the anonymous-class
 *     shape `new class implements ...`) are not attributed to any named
 *     declaration, but their interface names are collected and the
 *     guard test FAILS when one names a seam — an anonymous adapter is
 *     still a second implementation and must be a named, reviewed one.
 * Attribution is depth-correct: an implements/extends list attaches to
 * the nearest preceding declaration at the SAME nesting depth, so an
 * anonymous class cannot masquerade as its enclosing class's interface
 * set.
 *
 * Remaining, documented limits (a token scan is a guard net, not a full
 * parser): declarations nested below top depth (e.g. inside an `if`
 * block) are not attributed; an implements list nested below top depth
 * that names a NON-seam interface is recorded but not attributed
 * anywhere. Both shapes are exotic for adapter declarations in this
 * codebase; anything string/comment/heredoc shaped cannot produce
 * declarations at all because the scan runs on real tokens.
 */
final class SeamExclusivityTest extends TestCase
{
    /** interface FQCN => the exact adapter FQCN set src/ may provide. */
    private const EXCLUSIVE_IMPLEMENTATIONS = [
        'AegisThread\Domain\Ai\EmbeddingGateway' => [
            'AegisThread\Infrastructure\Ai\DeterministicEmbeddingGateway',
        ],
        'AegisThread\Domain\Ai\ModelGateway' => [],
        'AegisThread\Domain\Ohttp\OhttpTransport' => [],
    ];

    public function testEmbeddingGatewayHasExactlyTheDeterministicAdapter(): void
    {
        $this->assertExclusiveImplementations('AegisThread\Domain\Ai\EmbeddingGateway');
    }

    public function testModelGatewayHasNoImplementationYet(): void
    {
        $this->assertExclusiveImplementations('AegisThread\Domain\Ai\ModelGateway');
    }

    public function testOhttpTransportHasNoImplementationYet(): void
    {
        $this->assertExclusiveImplementations('AegisThread\Domain\Ohttp\OhttpTransport');
    }

    /**
     * No anonymous class may implement a seam: below-top-depth implements
     * lists are collected precisely so this shape fails LOUDLY instead of
     * silently evading the exclusivity guard.
     */
    public function testNoAnonymousClassImplementsASeam(): void
    {
        self::assertSame(
            [],
            $this->anonymousSeamImplementationsIn(
                $this->projectDir().'/src',
                \array_keys(self::EXCLUSIVE_IMPLEMENTATIONS),
            ),
            'An anonymous class implementing a seam is still a second implementation — name and review it.',
        );
    }

    /**
     * N2 self-test (2026-11-08 review): the resolution layer must see the
     * shapes it previously missed — grouped use imports (with aliases),
     * sub-interfaces (implementing an interface that EXTENDS a seam), and
     * enum implementations. Synthetic fixtures in a throwaway directory;
     * no src/ code is involved.
     */
    public function testScannerHandlesGroupedImportsSubInterfacesAndEnums(): void
    {
        $fixtureDir = sys_get_temp_dir().'/aegisthread-seam-scanner-'.bin2hex(\random_bytes(4));
        \mkdir($fixtureDir, 0o775, true);

        try {
            \file_put_contents($fixtureDir.'/GroupedConsumer.php', self::fixtureGroupedConsumer());
            \file_put_contents($fixtureDir.'/Inheritance.php', self::fixtureInheritance());
            \file_put_contents($fixtureDir.'/AnonymousMember.php', self::fixtureAnonymousMember());

            $table = $this->symbolTableIn($fixtureDir);
            \ksort($table);

            self::assertSame([
                'Fixture\EnumImplementor' => [
                    'kind' => 'enum',
                    'interfaces' => ['AegisThread\Domain\Ai\ModelGateway'],
                ],
                // Grouped use import: BOTH seams resolve (one aliased).
                'Fixture\GroupedConsumer' => [
                    'kind' => 'class',
                    'interfaces' => [
                        'AegisThread\Domain\Ai\EmbeddingGateway',
                        'AegisThread\Domain\Ai\ModelGateway',
                    ],
                ],
                // Sub-interface: the extends list resolves to the seam FQCN.
                'Fixture\SeamChild' => [
                    'kind' => 'interface',
                    'interfaces' => ['AegisThread\Domain\Ohttp\OhttpTransport'],
                ],
                'Fixture\SubImplementor' => [
                    'kind' => 'class',
                    'interfaces' => ['Fixture\SeamChild'],
                ],
                // Depth-correct attribution: the anonymous member must
                // NOT be attributed to the enclosing class.
                'Fixture\WithAnonymousMember' => [
                    'kind' => 'class',
                    'interfaces' => [],
                ],
            ], $table);

            // The transitive closure: implementing a sub-interface of a
            // seam counts as implementing the seam.
            self::assertTrue(
                $this->implementsInterface('Fixture\SubImplementor', 'AegisThread\Domain\Ohttp\OhttpTransport', $table),
                'A class implementing an interface extending a seam implements the seam.',
            );
            self::assertTrue(
                $this->implementsInterface('Fixture\EnumImplementor', 'AegisThread\Domain\Ai\ModelGateway', $table),
                'An enum implementing a seam implements the seam.',
            );
            self::assertFalse(
                $this->implementsInterface('Fixture\GroupedConsumer', 'AegisThread\Domain\Ohttp\OhttpTransport', $table),
                'Unrelated implementations must not resolve to the seam.',
            );

            // The anonymous implementation is caught by the loud
            // anonymous-implementation guard, not silently missed.
            self::assertSame(
                ['AegisThread\Domain\Ohttp\OhttpTransport'],
                $this->anonymousSeamImplementationsIn($fixtureDir, ['AegisThread\Domain\Ohttp\OhttpTransport']),
            );
        } finally {
            foreach (['GroupedConsumer.php', 'Inheritance.php', 'AnonymousMember.php'] as $name) {
                if (\is_file($fixtureDir.'/'.$name)) {
                    \unlink($fixtureDir.'/'.$name);
                }
            }

            if (\is_dir($fixtureDir)) {
                \rmdir($fixtureDir);
            }
        }
    }

    private function assertExclusiveImplementations(string $interface): void
    {
        $implementers = $this->classesImplementing($interface);

        self::assertSame(
            self::EXCLUSIVE_IMPLEMENTATIONS[$interface],
            $implementers,
            \sprintf(
                'The %s seam must have exactly the claimed adapter set in src/ '
                .'(direct implementations and implementations through sub-interface extends).',
                $interface,
            ),
        );
    }

    private static function fixtureGroupedConsumer(): string
    {
        return <<<'PHP'
<?php

namespace Fixture;

use AegisThread\Domain\Ai\{EmbeddingGateway, ModelGateway as Mg};

final class GroupedConsumer implements EmbeddingGateway, Mg
{
}
PHP;
    }

    private static function fixtureInheritance(): string
    {
        return <<<'PHP'
<?php

namespace Fixture;

interface SeamChild extends \AegisThread\Domain\Ohttp\OhttpTransport
{
}

final class SubImplementor implements SeamChild
{
}

enum EnumImplementor implements \AegisThread\Domain\Ai\ModelGateway
{
    case Only;
}
PHP;
    }

    private static function fixtureAnonymousMember(): string
    {
        return <<<'PHP'
<?php

namespace Fixture;

final class WithAnonymousMember
{
    public function make(): object
    {
        return new class implements \AegisThread\Domain\Ohttp\OhttpTransport {};
    }
}
PHP;
    }

    /**
     * Every named declaration in the directory, merged across files:
     * FQCN => kind + implemented/extended interface FQCNs.
     *
     * @return array<string, array{kind: string, interfaces: list<string>}>
     */
    private function symbolTableIn(string $dir): array
    {
        $table = [];

        foreach ($this->phpFilesIn($dir) as $file) {
            $table = \array_merge($table, $this->scanFile($file->getPathname())['declarations']);
        }

        return $table;
    }

    /**
     * The interface FQCNs named by implements lists BELOW top nesting
     * depth across the directory's files (the anonymous-class shape),
     * intersected with $seamFqcns, sorted.
     *
     * @param list<string> $seamFqcns
     *
     * @return list<string>
     */
    private function anonymousSeamImplementationsIn(string $dir, array $seamFqcns): array
    {
        $hits = [];

        foreach ($this->phpFilesIn($dir) as $file) {
            foreach ($this->scanFile($file->getPathname())['anonymousImplements'] as $resolved) {
                if (\in_array($resolved, $seamFqcns, true)) {
                    $hits[] = $resolved;
                }
            }
        }

        \sort($hits);

        return $hits;
    }

    /**
     * True when the class/enum $declarationFqn implements $interfaceFqn —
     * directly or through a chain of interface extends (sub-interfaces).
     * The walk is cycle-safe (an extends cycle terminates via $visited).
     *
     * @param array<string, array{kind: string, interfaces: list<string>}> $table
     */
    private function implementsInterface(string $declarationFqn, string $interfaceFqn, array $table): bool
    {
        $record = $table[$declarationFqn] ?? null;

        if (null === $record) {
            return false;
        }

        $visited = [];
        $queue = $record['interfaces'];

        while ([] !== $queue) {
            $current = \array_shift($queue);

            if ($current === $interfaceFqn) {
                return true;
            }

            if (isset($visited[$current])) {
                continue;
            }

            $visited[$current] = true;

            $parent = $table[$current] ?? null;

            if (null !== $parent && 'interface' === $parent['kind']) {
                foreach ($parent['interfaces'] as $extended) {
                    $queue[] = $extended;
                }
            }
        }

        return false;
    }

    /**
     * Every class/enum FQCN in src/ implementing the interface (directly
     * or through sub-interface extends), sorted.
     *
     * @return list<string>
     */
    private function classesImplementing(string $interface): array
    {
        $table = $this->symbolTableIn($this->projectDir().'/src');
        $found = [];

        foreach ($table as $fqn => $record) {
            if ('interface' !== $record['kind'] && $this->implementsInterface($fqn, $interface, $table)) {
                $found[] = $fqn;
            }
        }

        \sort($found);

        return $found;
    }

    private function projectDir(): string
    {
        // tests/Boundary/<this file> → backend root
        return dirname(__DIR__, 2);
    }

    /**
     * @return list<\SplFileInfo>
     */
    private function phpFilesIn(string $dir): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && 'php' === $file->getExtension()) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * One parse pass over the file, feeding both consumers: the named
     * declaration table and the below-top-depth (anonymous) implements
     * list.
     *
     * @return array{declarations: array<string, array{kind: string, interfaces: list<string>}>, anonymousImplements: list<string>}
     */
    private function scanFile(string $path): array
    {
        $contents = \file_get_contents($path);

        if (false === $contents) {
            return ['declarations' => [], 'anonymousImplements' => []];
        }

        $tokens = \token_get_all($contents);
        $namespace = '';
        /** @var array<string, string> $imports alias => FQCN */
        $imports = [];
        // Token index => declaration record, in token order; implements/
        // extends attribution appends to the MOST RECENT declaration at
        // the SAME nesting depth (the list always follows its declaration
        // before any body brace).
        /** @var array<int, array{fqn: string, kind: string, interfaces: list<string>}> $declarations */
        $declarations = [];
        $anonymousImplements = [];
        $depth = 0;

        for ($i = 0, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];

            if (\is_array($token)) {
                [$id, $text] = $token;

                if (\T_NAMESPACE === $id) {
                    $namespace = $this->nameAt($tokens, $i);
                } elseif (\T_USE === $id && 0 === $depth) {
                    $i = $this->collectUseImports($tokens, $i, $imports);

                    continue;
                } elseif ((\T_CLASS === $id || \T_INTERFACE === $id || \T_ENUM === $id)
                    && 0 === $depth
                    && $this->isDeclarationAt($tokens, $i)) {
                    $name = $this->nameAt($tokens, $i);

                    if ('' !== $name) {
                        $declarations[$i] = [
                            'fqn' => $this->resolve($name, $namespace, $imports),
                            'kind' => \T_CLASS === $id ? 'class' : (\T_INTERFACE === $id ? 'interface' : 'enum'),
                            'interfaces' => [],
                        ];
                    }
                } elseif (\T_IMPLEMENTS === $id || \T_EXTENDS === $id) {
                    $owner = $this->nearestDeclarationIndex(\array_keys($declarations), $i, $depth);

                    if (null !== $owner) {
                        $record = $declarations[$owner];

                        // implements belongs to classes/enums; an extends
                        // LIST belongs to interfaces. A class's single
                        // extends (its parent class) is not an interface
                        // link.
                        $relevant = \T_IMPLEMENTS === $id
                            ? 'interface' !== $record['kind']
                            : 'interface' === $record['kind'];

                        if ($relevant) {
                            foreach ($this->nameListAt($tokens, $i) as $raw) {
                                $record['interfaces'][] = $this->resolve($raw, $namespace, $imports);
                            }

                            $declarations[$owner] = $record;
                        }
                    } elseif (0 !== $depth && \T_IMPLEMENTS === $id) {
                        // An implements list below top depth belongs to an
                        // ANONYMOUS class: collect its interface names so
                        // the guard can fail loudly on a seam — never
                        // silently miss a second implementation.
                        foreach ($this->nameListAt($tokens, $i) as $raw) {
                            $anonymousImplements[] = $this->resolve($raw, $namespace, $imports);
                        }
                    }
                }

                if (\T_CURLY_OPEN === $id || \T_DOLLAR_OPEN_CURLY_BRACES === $id) {
                    ++$depth;
                }

                continue;
            }

            if ('{' === $token) {
                ++$depth;
            } elseif ('}' === $token) {
                $depth = \max(0, $depth - 1);
            }
        }

        $table = [];

        foreach ($declarations as $record) {
            $table[$record['fqn']] = [
                'kind' => $record['kind'],
                'interfaces' => $record['interfaces'],
            ];
        }

        return ['declarations' => $table, 'anonymousImplements' => $anonymousImplements];
    }

    /**
     * The declaration token index nearest BEFORE $index at $depth. Only
     * top-depth declarations are recorded, so an implements/extends list
     * below top depth (anonymous classes) has no owner.
     *
     * @param list<int> $declarationIndexes
     */
    private function nearestDeclarationIndex(array $declarationIndexes, int $index, int $depth): ?int
    {
        if (0 !== $depth) {
            return null;
        }

        $nearest = null;

        foreach ($declarationIndexes as $declarationIndex) {
            if ($declarationIndex < $index && (null === $nearest || $declarationIndex > $nearest)) {
                $nearest = $declarationIndex;
            }
        }

        return $nearest;
    }

    /**
     * Collects the CLASS imports of the use statement starting at $index
     * (its T_USE token), covering the plain shape (`use A\B\C;`) and the
     * grouped shape (`use A\B\{C, D as E};`), aliases included. `use
     * function`/`use const` statements are skipped entirely. Returns the
     * token index the outer scan resumes from: the T_USE index for
     * skipped/plain statements (their remaining tokens are inert to the
     * scan) and the group-closing '}' index for grouped ones (the caller
     * then handles the inert ';').
     *
     * @param list<array{int, string}|string> $tokens
     * @param array<string, string>           $imports alias => FQCN, mutated by reference
     */
    private function collectUseImports(array $tokens, int $index, array &$imports): int
    {
        $n = \count($tokens);
        $cursor = $index + 1;

        // Function/const imports never provide class names — plain or
        // grouped (`use function A\B\{g, h};`) — skip the statement.
        if ($cursor < $n && \is_array($tokens[$cursor])
            && \in_array($tokens[$cursor][0], [\T_FUNCTION, \T_CONST], true)) {
            return $index;
        }

        $rawName = $this->nameAt($tokens, $index);

        // The '{' of the grouped form (or ';', which ends the plain
        // form). nameAt leaves a trailing separator before the '{'.
        $groupBraceIndex = null;

        for ($i = $cursor; $i < $n; ++$i) {
            $token = $tokens[$i];

            if (!\is_array($token) && ('{' === $token || ';' === $token)) {
                if ('{' === $token) {
                    $groupBraceIndex = $i;
                }

                break;
            }
        }

        if (null === $groupBraceIndex) {
            $this->registerImport($imports, '', \rtrim($rawName, '\\'), null);

            return $index;
        }

        $prefix = \rtrim($rawName, '\\');
        $entryName = '';
        $entryAlias = null;
        $pendingAlias = false;
        $resumeIndex = $index;

        for ($i = $groupBraceIndex + 1; $i < $n; ++$i) {
            $token = $tokens[$i];

            if (\is_string($token)) {
                if ('}' === $token || '{' === $token) {
                    // '}' closes the group ('{' cannot occur in a valid
                    // one); the outer scan resumes here.
                    $resumeIndex = $i;

                    break;
                }

                if (',' === $token) {
                    $this->registerImport($imports, $prefix, $entryName, $entryAlias);
                    $entryName = '';
                    $entryAlias = null;
                    $pendingAlias = false;

                    continue;
                }

                break; // malformed; resume scanning normally
            }

            [$id, $text] = $token;

            if (\T_WHITESPACE === $id) {
                continue;
            }

            if (\T_AS === $id) {
                $pendingAlias = true;

                continue;
            }

            $isNamePart = \T_STRING === $id
                || \T_NS_SEPARATOR === $id
                || \T_NAME_QUALIFIED === $id
                || \T_NAME_FULLY_QUALIFIED === $id;

            if (!$isNamePart) {
                break; // malformed; resume scanning normally
            }

            if ($pendingAlias) {
                $entryAlias = $text;
                $pendingAlias = false;

                continue;
            }

            $entryName .= $text;
        }

        // The entry between the last ',' and '}' (an empty name from a
        // trailing comma is ignored by registerImport).
        $this->registerImport($imports, $prefix, $entryName, $entryAlias);

        return $resumeIndex;
    }

    /**
     * Registers one class import: alias => FQCN. A grouped entry composes
     * its FQCN from the statement prefix; a plain import IS the FQCN. An
     * explicit `as` alias wins over the name's own last segment.
     *
     * @param array<string, string> $imports mutated by reference
     */
    private function registerImport(array &$imports, string $prefix, string $name, ?string $alias): void
    {
        if ('' === $name) {
            return;
        }

        $fqn = ('' === $prefix ? '' : $prefix.'\\').$name;

        if (null === $alias) {
            $parts = \explode('\\', $name);
            $alias = $parts[\count($parts) - 1];
        }

        $imports[$alias] = $fqn;
    }

    /**
     * True when the T_CLASS/T_INTERFACE/T_ENUM token at $index opens a
     * named declaration (not `::class` or an anonymous class).
     *
     * @param list<array{int, string}|string> $tokens
     */
    private function isDeclarationAt(array $tokens, int $index): bool
    {
        // `::class` constant fetch: previous meaningful token is the
        // double colon.
        for ($i = $index - 1; $i >= 0; --$i) {
            $token = $tokens[$i];

            if (\is_array($token) && \T_WHITESPACE === $token[0]) {
                continue;
            }

            if (\is_string($token) && ':' === $token) {
                return false;
            }

            break;
        }

        // Anonymous class: the next meaningful token is '(' (constructor
        // argument list) instead of a name.
        for ($i = $index + 1, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];

            if (\is_array($token) && \T_WHITESPACE === $token[0]) {
                continue;
            }

            return \is_array($token) && \T_STRING === $token[0];
        }

        return false;
    }

    /**
     * The name sequence starting after $index (a class name, or the
     * imported symbol of a use/namespace statement). Stops at the first
     * non-name token.
     *
     * @param list<array{int, string}|string> $tokens
     */
    private function nameAt(array $tokens, int $index): string
    {
        $name = '';

        for ($i = $index + 1, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];

            if (\is_string($token)) {
                break;
            }

            [$id, $text] = $token;

            if (\T_WHITESPACE === $id) {
                if ('' !== $name) {
                    break;
                }

                continue;
            }

            $isNamePart = \T_STRING === $id
                || \T_NS_SEPARATOR === $id
                || \T_NAME_QUALIFIED === $id
                || \T_NAME_FULLY_QUALIFIED === $id;

            if (!$isNamePart) {
                break;
            }

            $name .= $text;
        }

        return \trim($name);
    }

    /**
     * The comma-separated name list after an T_IMPLEMENTS/T_EXTENDS
     * token, up to the declaration body brace.
     *
     * @param list<array{int, string}|string> $tokens
     *
     * @return list<string>
     */
    private function nameListAt(array $tokens, int $index): array
    {
        $names = [];
        $current = '';

        for ($i = $index + 1, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];

            if (\is_string($token)) {
                if ('{' === $token) {
                    break;
                }

                if (',' === $token) {
                    if ('' !== $current) {
                        $names[] = $current;
                        $current = '';
                    }

                    continue;
                }

                break;
            }

            [$id, $text] = $token;

            if (\T_WHITESPACE === $id) {
                continue;
            }

            $isNamePart = \T_STRING === $id
                || \T_NS_SEPARATOR === $id
                || \T_NAME_QUALIFIED === $id
                || \T_NAME_FULLY_QUALIFIED === $id;

            if (!$isNamePart) {
                break;
            }

            $current .= $text;
        }

        if ('' !== $current) {
            $names[] = $current;
        }

        return $names;
    }

    /**
     * @param array<string, string> $imports alias => FQCN
     */
    private function resolve(string $name, string $namespace, array $imports): string
    {
        if (\str_starts_with($name, '\\')) {
            return \substr($name, 1);
        }

        if (isset($imports[$name])) {
            return $imports[$name];
        }

        return ('' === $namespace ? '' : $namespace.'\\').$name;
    }
}
