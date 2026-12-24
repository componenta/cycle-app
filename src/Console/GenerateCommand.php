<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Console;

use Componenta\Cycle\App\Internal\MigrationFiles;
use Componenta\Cycle\App\Internal\SchemaCompilation;
use Componenta\Cycle\App\Locator\EmbeddingLocator;
use Componenta\Cycle\App\Locator\EntityLocator;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Migrations\Migrator;
use Cycle\Schema\Generator\Migrations\GenerateMigrations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'db:generate',
    description: 'Generate migrations from entity definitions',
)]
final class GenerateCommand extends Command
{
    public function __construct(
        private readonly DatabaseProviderInterface $dbal,
        private readonly Migrator $migrator,
        private readonly EntityLocator $entityLocator,
        private readonly EmbeddingLocator $embeddingLocator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('run', 'r', InputOption::VALUE_NONE, 'Run generated migrations immediately');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $io->title('Generate Migrations');
        if (!MigrationFiles::configure($this->migrator, $this->dbal, $io)) {
            return Command::FAILURE;
        }

        if (MigrationFiles::pendingNames($this->migrator) !== []) {
            $io->error('Pending migrations. Run db:migrate before generating new migrations.');
            return Command::FAILURE;
        }

        $io->text('Analyzing entity definitions...');
        SchemaCompilation::compile(
            $this->dbal,
            $this->entityLocator,
            $this->embeddingLocator,
            migrations: new GenerateMigrations(
                $this->migrator->getRepository(),
                $this->migrator->getConfig(),
            ),
        );

        if (!MigrationFiles::validateRepository($this->migrator, $this->dbal, $io)) {
            return Command::FAILURE;
        }
        $migrations = MigrationFiles::pendingNames($this->migrator);
        $generated = count($migrations);

        if ($generated === 0) {
            $io->success('Schema is up to date. No migrations generated.');
            return Command::SUCCESS;
        }

        $io->success(sprintf('Generated %d migration(s).', $generated));

        foreach ($migrations as $name) {
            $io->writeln(sprintf('  <info>+</info> %s', $name));
        }

        if ($input->getOption('run')) {
            $io->newLine();
            $io->text('Running migrations...');

            $count = 0;
            while ($migration = $this->migrator->run()) {
                $io->writeln(sprintf(
                    '  <info>✓</info> %s',
                    $migration->getState()->getName(),
                ));
                $count++;
            }

            $io->newLine();
            $io->success(sprintf('Executed %d migration(s).', $count));
        }

        return Command::SUCCESS;
    }
}
