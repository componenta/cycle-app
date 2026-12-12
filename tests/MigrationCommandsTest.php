<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Tests;

use Componenta\Cycle\App\Console\CreateCommand;
use Componenta\Cycle\App\Console\GenerateCommand;
use Componenta\Cycle\App\Console\MigrateCommand;
use Componenta\Cycle\App\Console\RollbackCommand;
use Componenta\Cycle\App\Console\StatusCommand;
use Componenta\Cycle\App\Locator\EmbeddingLocator;
use Componenta\Cycle\App\Locator\EntityLocator;
use Componenta\Cycle\App\SchemaCompiler;
use Componenta\Cycle\Mapper\LazyGhostMapper;
use Componenta\Tokenizer\ClassInfo;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\Annotated\Annotation\Table\Index;
use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseManager;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\Migrations\FileRepository;
use Cycle\Migrations\Migrator;
use Cycle\ORM\SchemaInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

it('creates a discoverable migration and runs the CLI migration lifecycle against SQLite', function (): void {
    $directory = sys_get_temp_dir() . '/componenta-cycle-migrations-' . bin2hex(random_bytes(10));
    $config = new MigrationConfig([
        'directory' => $directory,
        'namespace' => 'Componenta\Cycle\App\Tests\LifecycleMigration',
    ]);
    $databases = new DatabaseManager(new DatabaseConfig([
        'databases' => ['default' => ['connection' => 'sqlite']],
        'connections' => ['sqlite' => new SQLiteDriverConfig()],
    ]));
    $migrator = new Migrator($config, $databases, new FileRepository($config));
    $entities = new EntityLocator();
    $entities->handle(new ClassInfo(MigrationLifecycleItem::class));
    $entities->finalize();
    $embeddings = new EmbeddingLocator();
    $embeddings->finalize();
    $application = new Application();
    $application->addCommands([
        new CreateCommand($config),
        new GenerateCommand($databases, $migrator, $entities, $embeddings),
        new MigrateCommand($migrator),
        new RollbackCommand($migrator),
        new StatusCommand($migrator),
    ]);
    $run = static function (string $name, array $arguments = []) use ($application): string {
        $command = new CommandTester($application->find($name));
        $code = $command->execute($arguments, ['interactive' => false]);
        $output = $command->getDisplay();
        expect($code)->toBe(Command::SUCCESS, $output);

        return $output;
    };
    $database = $databases->database();
    $table = 'migration_lifecycle_items';

    try {
        expect($run('db:create', ['name' => 'Seed']))->toContain('Created migration');
        expect($run('db:status'))->toContain('seed', 'Executed: 0', 'Pending: 1');

        $schema = (new SchemaCompiler($databases))->compile($entities, $embeddings);
        $item = $schema['migration-lifecycle-item'];
        expect($item[SchemaInterface::MAPPER])->toBe(LazyGhostMapper::class)
            ->and($item[SchemaInterface::TYPECAST]['id'])->toBe('int')
            ->and(glob($directory . '/*.php'))->toHaveCount(1)
            ->and($database->hasTable($table))->toBeFalse();

        expect($run('db:generate'))->toContain('Generated 1 migration(s).');
        expect($run('db:status'))->toContain('Executed: 0', 'Pending: 2');
        expect($database->hasTable($table))->toBeFalse();

        expect($run('db:migrate', ['--force' => true, '--one' => true, '--no-schema' => true]))
            ->toContain('Executed 1 migration(s).');
        expect($run('db:status'))->toContain('Executed: 1', 'Pending: 1');
        expect($run('db:migrate', ['--force' => true, '--no-schema' => true]))
            ->toContain('Executed 1 migration(s).');
        expect($database->hasTable($table))->toBeTrue()
            ->and($database->table($table)->hasIndex(['code']))->toBeTrue();
        expect($run('db:status'))->toContain('Executed: 2', 'Pending: 0');
        expect($run('db:migrate', ['--force' => true, '--no-schema' => true]))->toContain('Nothing to migrate.');

        expect($run('db:rollback', ['--all' => true]))->toContain('Rollback cancelled.');
        expect($database->hasTable($table))->toBeTrue();
        expect($run('db:rollback', ['--all' => true, '--force' => true, '--no-schema' => true]))
            ->toContain('Rolled back 2 migration(s).');
        expect($database->hasTable($table))->toBeFalse();
        expect($run('db:status'))->toContain('Executed: 0', 'Pending: 2');
    } finally {
        foreach (glob($directory . '/*.php') ?: [] as $migration) {
            chmod($migration, 0o600);
            unlink($migration);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});

it('reports an unsuccessful migration write without changing the blocking file', function (): void {
    $directory = tempnam(sys_get_temp_dir(), 'componenta-migrations-');
    file_put_contents($directory, 'keep this file');
    $command = new CommandTester(new CreateCommand(new MigrationConfig(['directory' => $directory])));

    set_error_handler(static fn (): bool => true, E_WARNING);
    try {
        expect($command->execute(['name' => 'Seed']))->toBe(Command::FAILURE);
        expect($command->getDisplay())->toContain('Cannot create migration')->not->toContain('Created migration');
        expect(file_get_contents($directory))->toBe('keep this file');
    } finally {
        restore_error_handler();
        unlink($directory);
    }
});

describe('migration class names', function (): void {
    beforeEach(function (): void {
        $this->migrationDirectory = sys_get_temp_dir() . '/componenta-cycle-migration-name-' . bin2hex(random_bytes(10));
        $config = new MigrationConfig(['directory' => $this->migrationDirectory]);
        $this->createCommand = new CommandTester(new CreateCommand($config));
    });

    afterEach(function (): void {
        foreach (glob($this->migrationDirectory . '/*.php') ?: [] as $migration) {
            unlink($migration);
        }
        if (is_dir($this->migrationDirectory)) {
            rmdir($this->migrationDirectory);
        }
    });

    it('rejects reserved PHP migration class names before publishing a file', function (string $name): void {
        expect($this->createCommand->execute(['name' => $name]))->toBe(Command::FAILURE)
            ->and($this->createCommand->getDisplay())->toContain('reserved by PHP')
            ->and(is_dir($this->migrationDirectory))->toBeFalse();
    })->with(['Class', 'Int', 'Self']);

    it('creates lintable migrations for legal PascalCase names', function (string $name, string $suffix): void {
        expect($this->createCommand->execute(['name' => $name]))->toBe(Command::SUCCESS);
        $files = glob($this->migrationDirectory . '/*.php') ?: [];
        expect($files)->toHaveCount(1)
            ->and(basename($files[0]))->toEndWith($suffix);

        $lint = new Process([PHP_BINARY, '-n', '-l', $files[0]]);
        $lint->run();
        expect($lint->getExitCode())->toBe(0, $lint->getErrorOutput() . $lint->getOutput());
    })->with([
        'base class short name' => ['Migration', '_0_migration.php'],
        'legal contextual keyword' => ['Enum', '_0_enum.php'],
    ]);
});

it('uses the native creation permissions for migration files', function (): void {
    $directory = sys_get_temp_dir() . '/componenta-cycle-migration-mode-' . bin2hex(random_bytes(10));
    mkdir($directory);
    $native = $directory . '/native-mode';
    $previousMask = umask(0o027);

    try {
        file_put_contents($native, 'reference');
        $command = new CommandTester(new CreateCommand(new MigrationConfig(['directory' => $directory])));
        expect($command->execute(['name' => 'Seed']))->toBe(Command::SUCCESS);
        $files = glob($directory . '/*.php') ?: [];
        expect($files)->toHaveCount(1);
        expect(fileperms($files[0]) & 0o777)->toBe(fileperms($native) & 0o777);
    } finally {
        umask($previousMask);
        foreach (glob($directory . '/*.php') ?: [] as $migration) {
            unlink($migration);
        }
        if (is_file($native)) {
            unlink($native);
        }
        rmdir($directory);
    }
});

#[Entity(role: 'migration-lifecycle-item', table: 'migration_lifecycle_items')]
#[Index(columns: ['code'])]
final class MigrationLifecycleItem
{
    #[Column(type: 'primary')]
    public int $id;

    #[Column(type: 'string')]
    public string $code;
}
