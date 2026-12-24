<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Tests;

use Componenta\Cycle\App\Console\MigrateCommand;
use Componenta\Cycle\App\Console\RollbackCommand;
use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseManager;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\Migrations\Migration;
use Cycle\Migrations\Migrator;
use Cycle\Migrations\RepositoryInterface;
use Cycle\Migrations\State;
use DateTimeImmutable;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function (): void {
    $migration = new class extends Migration {
        public function up(): void {}
        public function down(): void {}
    };
    $repository = $this->createStub(RepositoryInterface::class);
    $repository->method('getMigrations')->willReturn([
        $migration->withState(new State('sample', new DateTimeImmutable('2026-01-01'))),
    ]);
    $databases = new DatabaseManager(new DatabaseConfig([
        'databases' => ['default' => ['connection' => 'sqlite']],
        'connections' => ['sqlite' => new SQLiteDriverConfig()],
    ]));
    $migrator = new Migrator(new MigrationConfig([]), $databases, $repository);
    $this->commands = [new MigrateCommand($migrator, $databases), new RollbackCommand($migrator, $databases)];
});

it('regenerates schema only after a migration or rollback according to flags and confirmation', function (
    array $options,
    array $answers,
    int $expectedRuns,
    int $schemaStatus = Command::FAILURE,
): void {
    $calls = [];
    $schema = (new Command('db:schema'))->setCode(static function (InputInterface $input, OutputInterface $output) use (&$calls, $schemaStatus): int {
        $calls[] = [$input, $output];
        return $schemaStatus;
    });
    $application = new Application();
    $application->addCommands([$schema, ...$this->commands]);

    foreach ($this->commands as $command) {
        $calls = [];
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        expect($tester->execute(['--force' => true] + $options))->toBe($expectedRuns ? $schemaStatus : Command::SUCCESS)
            ->and(str_contains($tester->getDisplay(), 'Regenerate ORM schema?'))->toBe($answers !== [])
            ->and($calls)->toHaveCount($expectedRuns);

        foreach ($calls as [$input, $output]) {
            expect($input)->toBeInstanceOf(ArrayInput::class)
                ->and((string) $input)->toBe('')
                ->and($output)->toBe($tester->getOutput());
        }

        // Repeating the operation has no migrations left, even with an explicit request.
        expect($tester->execute(['--force' => true, '--schema' => true]))->toBe(Command::SUCCESS)
            ->and($calls)->toHaveCount($expectedRuns);
    }
})->with([
    'explicit request' => [['--schema' => true], [], 1],
    'successful regeneration' => [['--schema' => true], [], 1, Command::SUCCESS],
    'preserves the schema exit code' => [['--schema' => true], [], 1, Command::INVALID],
    'explicit skip' => [['--no-schema' => true], [], 0],
    'skip wins' => [['--schema' => true, '--no-schema' => true], [], 0],
    'confirmed' => [[], ['yes'], 1],
    'default confirmation' => [[], [''], 1],
    'declined' => [[], ['no'], 0],
]);

it('fails when requested schema regeneration is unavailable', function (bool $attached, string $warning): void {
    if ($attached) {
        $application = new Application();
        $application->addCommands($this->commands);
    }

    foreach ($this->commands as $command) {
        $tester = new CommandTester($command);
        expect($tester->execute(['--force' => true, '--schema' => true]))->toBe(Command::FAILURE)
            ->and(preg_replace('/\s+/', ' ', $tester->getDisplay()))->toContain($warning);
    }
})->with([
    'standalone command' => [false, 'Cannot regenerate schema: application not available.'],
    'missing command' => [true, 'Cannot regenerate schema: db:schema command not found.'],
]);
