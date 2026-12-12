<?php

declare(strict_types=1);

namespace Componenta\Cycle\App;

use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Cycle\App\Internal\SchemaCompilation;
use Componenta\Cycle\App\Locator\EmbeddingLocator;
use Componenta\Cycle\App\Locator\EntityLocator;
use Cycle\Annotated\Locator\EmbeddingLocatorInterface;
use Cycle\Annotated\Locator\EntityLocatorInterface;
use Cycle\Database\DatabaseProviderInterface;

/** Compiles ORM metadata; never runs database synchronization or migrations. */
final readonly class SchemaCompiler
{
    public function __construct(private DatabaseProviderInterface $databases) {}

    /** @return array<array-key, mixed> */
    public function compile(
        EntityLocatorInterface $entities,
        EmbeddingLocatorInterface $embeddings,
    ): array {
        return SchemaCompilation::compile($this->databases, $entities, $embeddings);
    }

    /**
     * Build from current source without running application discovery bootloaders.
     *
     * @return array<array-key, mixed>
     */
    public function fromClasses(ClassIteratorInterface $classes): array
    {
        $entities = new EntityLocator();
        $embeddings = new EmbeddingLocator();

        foreach ($classes as $class) {
            $entities->handle($class);
            $embeddings->handle($class);
        }

        $entities->finalize();
        $embeddings->finalize();

        return $this->compile($entities, $embeddings);
    }
}
