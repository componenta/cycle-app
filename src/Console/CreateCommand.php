<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Console;

use Componenta\Cycle\App\Internal\MigrationFiles;
use Componenta\Stdlib\Exception\FileWriteDestinationExistsException;
use Componenta\Stdlib\Exception\FileWriteExceptionInterface;
use Componenta\Stdlib\FileWriteOptions;
use Componenta\Stdlib\FileWriter;
use Cycle\Migrations\Config\MigrationConfig;
use ParseError;
use PhpToken;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'db:create',
    description: 'Create a new empty migration file',
)]
final class CreateCommand extends Command
{
    /** Zend reserves these class names during compilation, including names accepted by TOKEN_PARSE. */
    private const array RESERVED_CLASS_NAMES = [
        'array', 'bool', 'callable', 'false', 'float', 'int', 'iterable', 'mixed',
        'never', 'null', 'object', 'parent', 'self', 'static', 'string', 'true', 'void',
    ];

    public function __construct(
        private readonly MigrationConfig $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'name',
                InputArgument::REQUIRED,
                'Migration name (PascalCase, e.g., CreatePostsTable)',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var string $name */
        $name = $input->getArgument('name');

        if (!preg_match('/\A[A-Z][a-zA-Z0-9]+\z/', $name)) {
            $io->error('Migration name must be PascalCase (e.g., CreatePostsTable)');
            return Command::FAILURE;
        }
        if (!self::canDeclareClass($name)) {
            $io->error('Migration name is reserved by PHP.');
            return Command::FAILURE;
        }

        $journalName = $this->toSnakeCase($name);
        if (!MigrationFiles::validateName($journalName, $io)) {
            return Command::FAILURE;
        }

        $timestamp = date('Ymd.His');
        $className = $name;
        $fileName = sprintf('%s_0_%s.php', $timestamp, $journalName);
        $directory = $this->config->getDirectory();
        $filePath = rtrim($directory === '' ? '.' : $directory, '/') . '/' . $fileName;

        $namespace = $this->config->getNamespace() ?: 'Migration';
        if (!MigrationFiles::validate($this->config, $io, $namespace . '\\' . $className)) {
            return Command::FAILURE;
        }

        $content = $this->generateMigrationContent($namespace, $className);

        $permissions = DIRECTORY_SEPARATOR === '/' ? 0o666 & ~umask() : null;
        try {
            FileWriter::create($filePath, $content, new FileWriteOptions(
                permissions: $permissions,
                directoryPermissions: 0o755,
            ));
        } catch (FileWriteDestinationExistsException) {
            $io->error(sprintf('Migration file already exists: %s', $fileName));
            return Command::FAILURE;
        } catch (FileWriteExceptionInterface $failure) {
            $io->error(sprintf('Cannot create migration %s. %s', $fileName, $failure->getMessage()));
            return Command::FAILURE;
        }

        $io->success(sprintf('Created migration: %s', $fileName));
        $io->text(sprintf('Path: <comment>%s</comment>', $filePath));

        return Command::SUCCESS;
    }

    private static function canDeclareClass(string $name): bool
    {
        if (in_array(strtolower($name), self::RESERVED_CLASS_NAMES, true)) {
            return false;
        }

        try {
            PhpToken::tokenize('<?php final class ' . $name . ' {}', TOKEN_PARSE);
        } catch (ParseError) {
            return false;
        }

        return true;
    }

    private function generateMigrationContent(string $namespace, string $className): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

final class $className extends \\Cycle\\Migrations\\Migration
{
    protected const string DATABASE = 'default';

    public function up(): void
    {
        // \$this->table('example')
        //     ->addColumn('id', 'primary')
        //     ->addColumn('name', 'string', ['size' => 255])
        //     ->create();
    }

    public function down(): void
    {
        // \$this->table('example')->drop();
    }
}

PHP;
    }

    private function toSnakeCase(string $input): string
    {
        $result = preg_replace('/(?<!^)[A-Z]/', '_$0', $input);
        if ($result === null) {
            throw new RuntimeException('Cannot normalize migration name.');
        }

        return strtolower($result);
    }
}
