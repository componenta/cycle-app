<?php

// Intentionally use the default weak typing mode of a PHP source file.
namespace Componenta\Cycle\App\Tests\Fixtures;

use Attribute;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\ORM\SchemaInterface;
use Cycle\Schema\Registry;
use Cycle\Schema\SchemaModifierInterface;

#[Entity(role: 'coercive-typecast', table: 'coercive_typecast')]
#[CoerciveTypecastModifier]
final class CoerciveTypecastEntity
{
    #[Column(type: 'primary')]
    public int $id;

    #[Column(type: 'integer')]
    public int $value;
}

#[Attribute(Attribute::TARGET_CLASS)]
final class CoerciveTypecastModifier implements SchemaModifierInterface
{
    public function withRole(string $role): static { return clone $this; }
    public function compute(Registry $registry): void {}
    public function render(Registry $registry): void {}

    public function modifySchema(array &$schema): void
    {
        $schema[SchemaInterface::TYPECAST]['value'] = static fn (int $value): int => $value;
    }
}
