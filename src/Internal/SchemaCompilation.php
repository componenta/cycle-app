<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Internal;

use Componenta\Cycle\Mapper\LazyGhostMapper;
use Cycle\Annotated;
use Cycle\Annotated\Locator\EmbeddingLocatorInterface;
use Cycle\Annotated\Locator\EntityLocatorInterface;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\ORM\SchemaInterface;
use Cycle\Schema;
use Cycle\Schema\Generator\Migrations\GenerateMigrations;

/** @internal Shared schema compilation steps for discovery and CLI commands. */
final class SchemaCompilation
{
    private function __construct() {}

    /** @return array<array-key, mixed> */
    public static function compile(
        DatabaseProviderInterface $databases,
        EntityLocatorInterface $entities,
        EmbeddingLocatorInterface $embeddings,
        ?GenerateMigrations $migrations = null,
    ): array {
        $defaults = (new Schema\Defaults())->merge([
            SchemaInterface::MAPPER => LazyGhostMapper::class,
        ]);
        $registry = new Schema\Registry($databases, $defaults);
        $generators = [
            new Annotated\Embeddings($embeddings),
            new Annotated\Entities($entities),
            new Annotated\TableInheritance(),
            new Annotated\MergeColumns(),
            new Schema\Generator\ResetTables(),
            new Schema\Generator\GenerateRelations(),
            new Schema\Generator\GenerateModifiers(),
            new Schema\Generator\ValidateEntities(),
            new Schema\Generator\RenderTables(),
            new Schema\Generator\RenderRelations(),
            new Schema\Generator\RenderModifiers(),
            new Schema\Generator\ForeignKeys(),
            new Annotated\MergeIndexes(),
        ];
        if ($migrations !== null) {
            $generators[] = $migrations;
        }
        $generators[] = new Schema\Generator\GenerateTypecast();

        return (new Schema\Compiler())->compile($registry, $generators);
    }
}
