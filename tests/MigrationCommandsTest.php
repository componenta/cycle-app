<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Tests;

use Componenta\Cycle\App\Console\CreateCommand;
use Componenta\Cycle\App\Console\GenerateCommand;
use Componenta\Cycle\App\Console\MigrateCommand;
use Componenta\Cycle\App\Console\RollbackCommand;
use Componenta\Cycle\App\Console\StatusCommand;
use Componenta\Cycle\App\Console\SyncCommand;
use Componenta\Cycle\App\Locator\EmbeddingLocator;
use Componenta\Cycle\App\Locator\EntityLocator;
use Componenta\Cycle\App\SchemaCompiler;
use Componenta\Cycle\Mapper\LazyGhostMapper;
use Componenta\Tokenizer\ClassInfo;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\Annotated\Annotation\Table\Index;
use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\MySQL\TcpConnectionConfig;
use Cycle\Database\Config\MySQLDriverConfig;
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

function migrationDatabases(): DatabaseManager
{
    return new DatabaseManager(new DatabaseConfig([
        'aliases' => ['primary' => 'default'],
        'databases' => ['default' => ['connection' => 'sqlite']],
        'connections' => ['sqlite' => new SQLiteDriverConfig()],
    ]));
}

it('creates a discoverable migration and runs the CLI migration lifecycle against SQLite', function (): void {
    $directory = sys_get_temp_dir() . '/componenta-cycle-migrations-' . bin2hex(random_bytes(10));
    $config = new MigrationConfig([
        'directory' => $directory,
        'namespace' => 'Componenta\Cycle\App\Tests\LifecycleMigration',
    ]);
    $databases = migrationDatabases();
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
        new MigrateCommand($migrator, $databases),
        new RollbackCommand($migrator, $databases),
        new StatusCommand($migrator, $databases),
        new SyncCommand(),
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
        expect($run('db:generate'))->toContain('Generated 1 migration(s).');
        expect($run('db:status'))->toContain('Executed: 0', 'Pending: 1');

        $schema = (new SchemaCompiler($databases))->compile($entities, $embeddings);
        $item = $schema['migration-lifecycle-item'];
        expect($item[SchemaInterface::MAPPER])->toBe(LazyGhostMapper::class)
            ->and($item[SchemaInterface::TYPECAST]['id'])->toBe('int')
            ->and(glob($directory . '/*.php'))->toHaveCount(1)
            ->and($database->hasTable($table))->toBeFalse();

        $files = glob($directory . '/*.php');
        foreach (['db:sync', 'db:generate'] as $name) {
            $tester = new CommandTester($application->find($name));
            expect($tester->execute([], ['interactive' => false]))->toBe(Command::FAILURE)
                ->and($tester->getDisplay())->toContain('db:migrate')
                ->and(glob($directory . '/*.php'))->toBe($files)
                ->and($run('db:status'))->toContain('Executed: 0', 'Pending: 1');
        }

        expect($run('db:create', ['name' => 'Seed']))->toContain('Created migration');
        expect($run('db:status'))->toContain('seed', 'Executed: 0', 'Pending: 2');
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

it('leaves a pending manual migration untouched until explicitly applied', function (bool $mapped): void {
    $directory = sys_get_temp_dir() . '/componenta-cycle-pending-' . bin2hex(random_bytes(10));
    $config = new MigrationConfig(['directory' => $directory, 'namespace' => $mapped ? 'PendingMapped' : 'PendingEmpty']);
    $databases = migrationDatabases();
    $migrator = new Migrator($config, $databases, new FileRepository($config));
    $entities = new EntityLocator();
    if ($mapped) {
        $entities->handle(new ClassInfo(MigrationLifecycleItem::class));
    }
    $entities->finalize();
    $embeddings = new EmbeddingLocator();
    $embeddings->finalize();
    $generate = new CommandTester(new GenerateCommand($databases, $migrator, $entities, $embeddings));

    try {
        expect((new CommandTester(new CreateCommand($config)))->execute(['name' => 'RunJob']))->toBe(Command::SUCCESS)
            ->and($generate->execute(['--run' => true]))->toBe(Command::FAILURE)
            ->and($generate->getDisplay())->toContain('db:migrate')
            ->and(glob($directory . '/*.php'))->toHaveCount(1);
        $migrate = new CommandTester(new MigrateCommand($migrator, $databases));
        expect($migrate->execute(['--force' => true, '--no-schema' => true]))->toBe(Command::SUCCESS)
            ->and($migrate->getDisplay())->toContain('Executed 1 migration(s).')
            ->and($generate->execute(['--run' => true]))->toBe(Command::SUCCESS)
            ->and($databases->database()->hasTable('migration_lifecycle_items'))->toBe($mapped)
            ->and(glob($directory . '/*.php'))->toHaveCount($mapped ? 2 : 1);
    } finally {
        foreach (glob($directory . '/*.php') ?: [] as $migration) {
            chmod($migration, 0o600);
            unlink($migration);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
})->with(['new entity' => true, 'unchanged schema' => false]);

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
            ->and(preg_replace('/\s+/', ' ', $this->createCommand->getDisplay()))->toContain('reserved by PHP')
            ->and(is_dir($this->migrationDirectory))->toBeFalse();
    })->with(['Class', 'Int', 'Self']);

    it('checks the journal length after converting a class name to snake case', function (): void {
        $atLimit = 'Add' . str_repeat('X', 94);

        expect($this->createCommand->execute(['name' => $atLimit . 'a']))->toBe(Command::FAILURE)
            ->and($this->createCommand->getDisplay())->toContain('191')
            ->and(is_dir($this->migrationDirectory))->toBeFalse();

        expect($this->createCommand->execute(['name' => $atLimit]))->toBe(Command::SUCCESS)
            ->and(glob($this->migrationDirectory . '/*.php'))->toHaveCount(1);
    });

    it('rejects oversized vendor migration names before configuring the journal', function (): void {
        $vendor = $this->migrationDirectory . '/vendor';
        mkdir($vendor, recursive: true);
        $file = $vendor . '/20261222.010203_0_' . str_repeat('a', 192) . '.php';
        file_put_contents($file, <<<'PHP'
            <?php
            namespace LengthBoundary;
            final class Imported extends \Cycle\Migrations\Migration {
                public function up(): void { throw new \LogicException('unexpected up'); }
                public function down(): void { throw new \LogicException('unexpected down'); }
            }
            PHP);
        try {
            $config = new MigrationConfig(['directory' => $this->migrationDirectory, 'vendorDirectories' => [$vendor]]);
            $databases = migrationDatabases();
            $migrator = new Migrator($config, $databases, new FileRepository($config));
            foreach ([
                new StatusCommand($migrator, $databases),
                new MigrateCommand($migrator, $databases),
                new RollbackCommand($migrator, $databases),
                new GenerateCommand($databases, $migrator, new EntityLocator(), new EmbeddingLocator()),
            ] as $command) {
                $tester = new CommandTester($command);
                expect($tester->execute([], ['interactive' => false]))->toBe(Command::FAILURE)
                    ->and($tester->getDisplay())->toContain('191')
                    ->and($databases->database()->hasTable($config->getTable()))->toBeFalse();
            }
        } finally {
            unlink($file);
            rmdir($vendor);
        }
    });

    it('rejects a migration class already declared in an earlier file regardless of case', function (): void {
        expect($this->createCommand->execute(['name' => 'AddSeed']))->toBe(Command::SUCCESS);
        $original = glob($this->migrationDirectory . '/*.php')[0];
        $earlier = $this->migrationDirectory . '/20210101.000001_0_add_seed.php';
        rename($original, $earlier);
        $contents = file_get_contents($earlier);

        foreach (['AddSeed', 'Addseed'] as $name) {
            expect($this->createCommand->execute(['name' => $name]))->toBe(Command::FAILURE)
                ->and($this->createCommand->getDisplay())->toContain('AddSeed')
                ->and(glob($this->migrationDirectory . '/*.php'))->toBe([$earlier])
                ->and(file_get_contents($earlier))->toBe($contents);
        }
    });

    it('checks vendor migrations by qualified class name without executing the files', function (): void {
        $vendor = $this->migrationDirectory . '/vendor';
        mkdir($vendor, recursive: true);
        $file = $vendor . '/20210101.000001_0_another_name.php';
        file_put_contents($file, '<?php namespace Shared; throw new \LogicException(); class AddSeed {}');
        try {
            foreach (['shared' => Command::FAILURE, 'Other' => Command::SUCCESS] as $namespace => $expected) {
                $tester = new CommandTester(new CreateCommand(new MigrationConfig([
                    'directory' => $this->migrationDirectory,
                    'vendorDirectories' => [$vendor],
                    'namespace' => $namespace,
                ])));
                expect($tester->execute(['name' => 'AddSeed']))->toBe($expected);
            }
            expect(glob($this->migrationDirectory . '/*.php'))->toHaveCount(1);
        } finally {
            unlink($file);
            rmdir($vendor);
        }
    });

    it('rejects existing duplicate classes before configuring the database', function (): void {
        expect($this->createCommand->execute(['name' => 'DuplicateSeed']))->toBe(Command::SUCCESS);
        $original = glob($this->migrationDirectory . '/*.php')[0];
        copy($original, $this->migrationDirectory . '/20210101.000001_0_older.php');
        $config = new MigrationConfig(['directory' => $this->migrationDirectory]);
        $databases = migrationDatabases();
        $migrator = new Migrator($config, $databases, new FileRepository($config));

        foreach ([
            new MigrateCommand($migrator, $databases),
            new RollbackCommand($migrator, $databases),
            new StatusCommand($migrator, $databases),
            new GenerateCommand($databases, $migrator, new EntityLocator(), new EmbeddingLocator()),
        ] as $command) {
            $tester = new CommandTester($command);
            expect($tester->execute([], ['interactive' => false]))->toBe(Command::FAILURE)
                ->and($tester->getDisplay())->toContain('DuplicateSeed')
                ->and($databases->database()->hasTable($config->getTable()))->toBeFalse();
        }
    });

    it('rejects a shared migration journal key before applying or rolling back either class', function (): void {
        mkdir($this->migrationDirectory);
        $config = new MigrationConfig(['directory' => $this->migrationDirectory]);
        $databases = migrationDatabases();
        $migrator = new Migrator($config, $databases, new FileRepository($config));
        foreach (['FirstSeed', 'SecondSeed'] as $chunk => $class) {
            $database = $chunk === 0 ? '' : "protected const DATABASE = 'primary';";
            file_put_contents($this->migrationDirectory . "/20261221.000001_{$chunk}_seed.php", <<<PHP
                <?php
                namespace AuditJournal;
                final class $class extends \Cycle\Migrations\Migration {
                    $database
                    public function up(): void { throw new \LogicException('unexpected up'); }
                    public function down(): void { throw new \LogicException('unexpected down'); }
                }
                PHP);
        }
        foreach ([
            new StatusCommand($migrator, $databases),
            new MigrateCommand($migrator, $databases),
            new RollbackCommand($migrator, $databases),
            new GenerateCommand($databases, $migrator, new EntityLocator(), new EmbeddingLocator()),
        ] as $command) {
            $tester = new CommandTester($command);
            expect($tester->execute([], ['interactive' => false]))->toBe(Command::FAILURE)
                ->and($tester->getDisplay())->toContain('seed', 'FirstSeed', 'SecondSeed')
                ->and($databases->database()->hasTable($config->getTable()))->toBeFalse();
        }

        $separate = new DatabaseManager(new DatabaseConfig([
            'databases' => ['default' => ['connection' => 'one'], 'primary' => ['connection' => 'two']],
            'connections' => ['one' => new SQLiteDriverConfig(), 'two' => new SQLiteDriverConfig()],
        ]));
        $migrator = new Migrator($config, $separate, new FileRepository($config));
        $status = new CommandTester(new StatusCommand($migrator, $separate));
        expect($status->execute([]))->toBe(Command::SUCCESS)
            ->and($separate->database()->hasTable($config->getTable()))->toBeTrue()
            ->and($separate->database('primary')->hasTable($config->getTable()))->toBeTrue();
    });

    it('respects the MySQL journal column collation before migrating or rolling back', function (
        string $collation,
        string $secondName,
        bool $conflict,
    ): void {
        if (getenv('CYCLE_TEST_DB_DRIVER') !== 'mysql') {
            \PHPUnit\Framework\Assert::markTestSkipped('Requires a disposable MySQL test database.');
        }

        $prefix = 'test_' . bin2hex(random_bytes(6)) . '_';
        $connection = new TcpConnectionConfig(
            database: getenv('CYCLE_TEST_DB_NAME'),
            host: getenv('CYCLE_TEST_DB_HOST') ?: '127.0.0.1',
            port: getenv('CYCLE_TEST_DB_PORT') ?: 3306,
            charset: 'utf8mb4',
            user: getenv('CYCLE_TEST_DB_USER') ?: 'root',
            password: getenv('CYCLE_TEST_DB_PASSWORD') ?: null,
        );
        $databases = new DatabaseManager(new DatabaseConfig([
            'databases' => ['default' => ['connection' => 'mysql', 'prefix' => $prefix]],
            'connections' => ['mysql' => new MySQLDriverConfig($connection)],
        ]));
        $db = $databases->database();
        $config = new MigrationConfig(['directory' => $this->migrationDirectory]);
        $migrator = new Migrator($config, $databases, new FileRepository($config));
        $journal = $prefix . $config->getTable();
        mkdir($this->migrationDirectory);
        $write = function (int $chunk, string $name) use ($prefix): void {
            $path = $this->migrationDirectory . "/20261222.010203_{$chunk}_$name.php";
            file_put_contents($path, <<<PHP
                <?php
                namespace $prefix;
                final class Part$chunk extends \Cycle\Migrations\Migration {
                    public function up(): void {}
                    public function down(): void {}
                }
                PHP);
        };
        $flags = ['--force' => true, '--no-schema' => true];
        $apply = new CommandTester(new MigrateCommand($migrator, $databases));
        $rollback = new CommandTester(new RollbackCommand($migrator, $databases));
        $status = new CommandTester(new StatusCommand($migrator, $databases));
        $write(0, 'seed');
        try {
            expect($apply->execute($flags))->toBe(Command::SUCCESS);
            $db->execute("ALTER TABLE $journal MODIFY migration VARCHAR(191) CHARACTER SET utf8mb4 COLLATE $collation NOT NULL");
            $write(1, $secondName);
            if ($conflict) {
                foreach ([$status, $apply, $rollback] as $tester) {
                    expect($tester->execute($tester === $status ? [] : $flags))->toBe(Command::FAILURE)
                        ->and($tester->getDisplay())->toContain('Part0', 'Part1');
                }
                expect($db->table($config->getTable())->count())->toBe(1);
            } else {
                expect($apply->execute($flags))->toBe(Command::SUCCESS)
                    ->and($db->table($config->getTable())->count())->toBe(2)
                    ->and($rollback->execute(['--all' => true] + $flags))->toBe(Command::SUCCESS)
                    ->and($db->table($config->getTable())->count())->toBe(0);
            }
        } finally {
            $db->execute("DROP TABLE IF EXISTS $journal");
        }
    })->with([
        'case insensitive' => ['utf8mb4_general_ci', 'Seed', true],
        'accent insensitive' => ['utf8mb4_general_ci', 'séed', true],
        'case sensitive' => ['utf8mb4_bin', 'Seed', false],
    ]);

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
