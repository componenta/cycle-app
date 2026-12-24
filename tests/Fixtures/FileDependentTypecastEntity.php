<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Tests\Fixtures;

use Attribute;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\ORM\SchemaInterface;
use Cycle\Schema\Registry;
use Cycle\Schema\SchemaModifierInterface;

#[Entity(role: 'file-dependent-typecast', table: 'file_dependent_typecast')]
#[FileDependentTypecastModifier]
final class FileDependentTypecastEntity
{
    #[Column(type: 'primary')]
    public int $id;

    #[Column(type: 'integer')]
    public int $value;
}

#[Attribute(Attribute::TARGET_CLASS)]
final class FileDependentTypecastModifier implements SchemaModifierInterface
{
    public function withRole(string $role): static { return clone $this; }
    public function compute(Registry $registry): void {}
    public function render(Registry $registry): void {}
    public function modifySchema(array &$schema): void
    {
        $prefix = '_';
        $schema[SchemaInterface::TYPECAST]['value'] = static fn (int $value): int =>
            \defined($prefix[0] . '_COMPILER_HALT_OFFSET__') ? $value : -1;
    }
}

__halt_compiler();
