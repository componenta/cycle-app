<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Console;

use Componenta\Cycle\App\Internal\MigrationFiles;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Migrations\Migrator;
use Cycle\Migrations\State;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'db:migrate',
    description: 'Execute pending database migrations',
)]
final class MigrateCommand extends Command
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
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Force execution without confirmation in production',
            )
            ->addOption(
                'one',
                '1',
                InputOption::VALUE_NONE,
                'Execute only one migration',
            )
            ->addOption(
                'schema',
                's',
                InputOption::VALUE_NONE,
                'Regenerate ORM schema after migration',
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

        $pending = MigrationFiles::pendingNames($this->migrator);

        if ($pending === []) {
            $io->success('Nothing to migrate.');
            return Command::SUCCESS;
        }

        $io->title('Database Migration');
        $io->text(sprintf('Found <info>%d</info> pending migration(s):', count($pending)));
        $io->listing($pending);

        if (!$input->getOption('force') && !$io->confirm('Continue?', true)) {
            $io->warning('Migration cancelled.');
            return Command::SUCCESS;
        }

        $count = 0;

        do {
            $migration = $this->migrator->run();

            if ($migration === null) {
                break;
            }

            $state = $migration->getState();
            $io->writeln(sprintf(
                '  <info>✓</info> %s <comment>(%s)</comment>',
                $state->getName(),
                $this->formatStatus($state),
            ));

            $count++;
        } while (!$input->getOption('one'));

        $io->newLine();
        $io->success(sprintf('Executed %d migration(s).', $count));

        return $this->handleSchemaGeneration($input, $output, $io);
    }

    private function formatStatus(State $state): string
    {
        return match ($state->getStatus()) {
            State::STATUS_PENDING => 'pending',
            State::STATUS_EXECUTED => 'executed',
            default => 'unknown',
        };
    }
}
