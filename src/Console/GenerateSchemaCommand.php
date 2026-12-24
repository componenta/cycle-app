<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Console;

use Componenta\Cycle\App\Locator\EmbeddingLocator;
use Componenta\Cycle\App\Locator\EntityLocator;
use Componenta\Cycle\ConfigKey;
use Componenta\Cycle\App\SchemaCompiler;
use Componenta\Stdlib\Exception\FileWriteCleanupException;
use Componenta\Stdlib\Exception\FileWriteExceptionInterface;
use Componenta\Stdlib\FileWriteOptions;
use Componenta\Stdlib\FileWriter;
use Componenta\VarExport\VarExport;
use Cycle\Database\DatabaseProviderInterface;
use ErrorException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TypeError;

#[AsCommand(
    name: 'db:schema',
    description: 'Generate and cache ORM schema to file',
)]
final class GenerateSchemaCommand extends Command
{
    private readonly SchemaCompiler $compiler;

    public function __construct(
        DatabaseProviderInterface $dbal,
        private readonly EntityLocator $entityLocator,
        private readonly EmbeddingLocator $embeddingLocator,
    ) {
        $this->compiler = new SchemaCompiler($dbal);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'output',
                'o',
                InputOption::VALUE_REQUIRED,
                'Output file path',
                getcwd() . '/config/autoload/cycle.local.php'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $io->title('Generate ORM Schema');
        $io->text('Analyzing entity definitions...');

        $schema = $this->compiler->compile($this->entityLocator, $this->embeddingLocator);

        $outputPath = $input->getOption('output');
        if (!is_string($outputPath)) {
            throw new TypeError('Schema output path must be a string.');
        }
        $this->writeSchema($schema, $outputPath);

        $io->success(sprintf('Schema written to %s', $outputPath));

        $roles = array_keys($schema);
        $io->text(sprintf('Entities: %d', count($roles)));

        if ($output->isVerbose()) {
            $io->listing($roles);
        }

        return Command::SUCCESS;
    }

    /** @param array<array-key, mixed> $schema */
    private function writeSchema(array $schema, string $path): void
    {
        $strictTypes = true;
        $expression = VarExport::withDefaults(targetStrictTypes: $strictTypes)->export([
            ConfigKey::ROOT => [ConfigKey::SCHEMA => $schema],
        ]);
        $content = "<?php\n\ndeclare(strict_types=" . (int) $strictTypes . ");\n\n";
        $content .= "/**\n * Auto-generated Cycle ORM schema.\n";
        $content .= " * Generated at: " . date('Y-m-d H:i:s') . "\n";
        $content .= " */\n\nreturn " . $expression . ";\n";

        if (preg_match('~\A[a-z0-9+.-]+://~i', $path) === 1 || str_contains($path, "\0")) {
            $this->writeWithStreamWrapper($path, $content);
        } else {
            try {
                FileWriter::replaceAtomic($path, $content, new FileWriteOptions(directoryPermissions: 0o755));
            } catch (FileWriteExceptionInterface $failure) {
                $message = sprintf('Cannot publish schema "%s". %s', $path, $failure->getMessage());
                $primary = $failure instanceof FileWriteCleanupException ? $failure->writeFailure : $failure;
                for ($cause = $primary; $cause !== null; $cause = $cause->getPrevious()) {
                    if ($cause instanceof ErrorException) {
                        throw new ErrorException(
                            $message,
                            $cause->getCode(),
                            $cause->getSeverity(),
                            $cause->getFile(),
                            $cause->getLine(),
                            $failure instanceof FileWriteCleanupException ? $failure : $cause,
                        );
                    }
                }
                throw new RuntimeException($message, previous: $failure);
            }
        }

        if (function_exists('opcache_invalidate')) {
            set_error_handler(static fn (): bool => true);
            try {
                opcache_invalidate($path, true);
            } finally {
                restore_error_handler();
            }
        }
    }

    private function writeWithStreamWrapper(string $path, string $content): void
    {
        $directory = dirname($path);
        $temporary = null;
        $stream = null;
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
                throw new RuntimeException('Cannot create schema directory "' . $directory . '".');
            }
            $temporary = $directory . '/.' . basename($path) . '.' . bin2hex(random_bytes(12)) . '.tmp';
            $stream = fopen($temporary, 'xb');
            if ($stream === false || fwrite($stream, $content) !== strlen($content) || !fflush($stream)) {
                throw new RuntimeException('Cannot write complete schema "' . $path . '".');
            }
            fclose($stream);
            $stream = null;
            if (!rename($temporary, $path)) {
                throw new RuntimeException('Cannot publish schema "' . $path . '".');
            }
            $temporary = null;
        } finally {
            try {
                try {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                } finally {
                    if ($temporary !== null && is_file($temporary)) {
                        unlink($temporary);
                    }
                }
            } finally {
                restore_error_handler();
            }
        }
    }
}
