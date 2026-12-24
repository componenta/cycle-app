<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Console;

use Componenta\Cycle\App\Internal\MigrationFiles;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Migrations\Migrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'db:rollback',
    description: 'Rollback last executed migration(s)',
)]
final class RollbackCommand extends Command
{
    use SchemaGenerationTrait;

    public function __construct(
        private readonly Migrator $migrator,
        private readonly DatabaseProviderInterface $dbal,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'all',
                'a',
                InputOption::VALUE_NONE,
                'Rollback all executed migrations',
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Force execution without confirmation',
            )
            ->addOption(
                'schema',
                's',
                InputOption::VALUE_NONE,
                'Regenerate ORM schema after rollback',
            )
            ->addOption(
                'no-schema',
                null,
                InputOption::VALUE_NONE,
                'Skip schema regeneration prompt',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!MigrationFiles::configure($this->migrator, $this->dbal, $io)) {
            return Command::FAILURE;
        }

        $io->title('Database Rollback');

        if (!$input->getOption('force')) {
            $warning = $input->getOption('all')
                ? 'This will rollback ALL migrations. Are you sure?'
                : 'This will rollback the last migration. Continue?';

            if (!$io->confirm($warning, false)) {
                $io->warning('Rollback cancelled.');
                return Command::SUCCESS;
            }
        }

        $count = 0;

        do {
            $migration = $this->migrator->rollback();

            if ($migration === null) {
                break;
            }

            $io->writeln(sprintf(
                '  <info>✓</info> Rolled back: <comment>%s</comment>',
                $migration->getState()->getName(),
            ));

            $count++;
        } while ($input->getOption('all'));

        $io->newLine();

        if ($count === 0) {
            $io->warning('Nothing to rollback.');
            return Command::SUCCESS;
        }

        $io->success(sprintf('Rolled back %d migration(s).', $count));
        return $this->handleSchemaGeneration($input, $output, $io);
    }
}
