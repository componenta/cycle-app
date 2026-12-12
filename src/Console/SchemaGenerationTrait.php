<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Console;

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
    ): void {
        if ($input->getOption('no-schema')) {
            return;
        }

        $shouldGenerate = $input->getOption('schema')
            || $io->confirm('Regenerate ORM schema?', true);

        if (!$shouldGenerate) {
            return;
        }

        $application = $this->getApplication();

        if ($application === null) {
            $io->warning('Cannot regenerate schema: application not available.');
            return;
        }

        if (!$application->has('db:schema')) {
            $io->warning('Cannot regenerate schema: db:schema command not found.');
            return;
        }

        $io->newLine();

        $application->find('db:schema')->run(
            new ArrayInput([]),
            $output,
        );
    }
}
