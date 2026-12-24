<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal Regenerate the schema after a migration or rollback. */
trait SchemaGenerationTrait
{
    private function handleSchemaGeneration(
        InputInterface $input,
        OutputInterface $output,
        SymfonyStyle $io,
    ): int {
        if ($input->getOption('no-schema')) {
            return Command::SUCCESS;
        }

        $shouldGenerate = $input->getOption('schema')
            || $io->confirm('Regenerate ORM schema?', true);

        if (!$shouldGenerate) {
            return Command::SUCCESS;
        }

        $application = $this->getApplication();

        if ($application === null) {
            $io->error('Cannot regenerate schema: application not available.');
            return Command::FAILURE;
        }

        if (!$application->has('db:schema')) {
            $io->error('Cannot regenerate schema: db:schema command not found.');
            return Command::FAILURE;
        }

        $io->newLine();

        return $application->find('db:schema')->run(
            new ArrayInput([]),
            $output,
        );
    }
}
