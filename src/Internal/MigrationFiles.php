<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Internal;

use Componenta\Tokenizer\Tokenizer;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseProviderInterface;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\Migrations\FileRepository;
use Cycle\Migrations\Migrator;
use Cycle\Migrations\State;
use RuntimeException;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal Check PHP class identities before the repository loads any migration. */
final class MigrationFiles
{
    private function __construct() {}

    public static function validateName(string $name, SymfonyStyle $io): bool
    {
        // Cycle Migrations declares migration VARCHAR(191). Count characters, not UTF-8 bytes.
        if (preg_match('/\A.{0,191}\z/us', $name) !== 1) {
            $io->error('Migration journal names must be valid UTF-8 and at most 191 characters long.');
            return false;
        }

        return true;
    }

    public static function configure(Migrator $migrator, DatabaseProviderInterface $dbal, SymfonyStyle $io): bool
    {
        if (!self::validateRepository($migrator, $dbal, $io)) {
            return false;
        }

        $migrator->configure();
        return true;
    }

    public static function validateRepository(Migrator $migrator, DatabaseProviderInterface $dbal, SymfonyStyle $io): bool
    {
        $repository = $migrator->getRepository();
        if ($repository instanceof FileRepository && !self::validate($migrator->getConfig(), $io)) {
            return false;
        }

        // The journal uses the creation time and name per database. Chunk numbers
        // order files, but neither the chunk nor the PHP class is part of that key.
        $journals = [];
        $entries = [];
        foreach ($repository->getMigrations() as $migration) {
            $state = $migration->getState();
            $database = $dbal->database($migration->getDatabase());
            // Aliases can point to the same writer. Prefixes isolate journals on it.
            $journal = spl_object_id($database->getDriver(DatabaseInterface::WRITE)) . ':' . $database->getPrefix();
            $created = $state->getTimeCreated()->format('Y-m-d H:i:s');
            $name = $state->getName();
            if (!self::validateName($name, $io)) {
                return false;
            }
            $journals[$journal] = $database;
            $entries[$journal][$created][] = $migration;
        }

        foreach ($journals as $journal => $database) {
            $mysql = null;
            foreach ($entries[$journal] as $created => $migrations) {
                if (count($migrations) === 1) {
                    continue;
                }
                $names = [];
                foreach ($migrations as $migration) {
                    $names[] = $migration->getState()->getName();
                }
                $pair = self::duplicate($names);
                if ($pair === null && $database->getType() === 'MySQL') {
                    $mysql ??= new MySQLJournal(
                        $database->getDriver(DatabaseInterface::WRITE),
                        $database->getPrefix() . $migrator->getConfig()->getTable(),
                    );
                    $pair = $mysql->duplicate($names);
                }
                if ($pair === null) {
                    continue;
                }
                [$first, $second] = $pair;
                $io->error([
                    'Duplicate migration journal key: ' . $names[$first],
                    $database->getName() . ', ' . $created,
                    $migrations[$first]::class,
                    $migrations[$second]::class,
                ]);
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<string> $names
     * @return array{int, int}|null
     */
    private static function duplicate(array $names): ?array
    {
        $seen = [];
        foreach ($names as $i => $name) {
            if (isset($seen[$name])) {
                return [$seen[$name], $i];
            }
            $seen[$name] = $i;
        }
        return null;
    }

    /**
     * Generation changes the files on disk between reads.
     *
     * @phpstan-impure
     * @return list<string>
     */
    public static function pendingNames(Migrator $migrator): array
    {
        $pending = [];
        foreach ($migrator->getMigrations() as $migration) {
            $state = $migration->getState();
            if ($state->getStatus() === State::STATUS_PENDING) {
                $pending[] = $state->getName();
            }
        }

        return $pending;
    }

    public static function validate(MigrationConfig $config, SymfonyStyle $io, ?string $candidate = null): bool
    {
        $seen = $candidate === null ? [] : [strtolower($candidate) => true];
        $tokenizer = new Tokenizer();

        foreach ([$config->getDirectory(), ...$config->getVendorDirectories()] as $directory) {
            if (!is_string($directory)) {
                throw new RuntimeException('Invalid migration directory.');
            }
            $files = glob(($directory === '' ? '.' : $directory) . '/*.php', GLOB_NOSORT);
            if ($files === false) {
                throw new RuntimeException('Cannot list migrations in ' . $directory);
            }
            foreach ($files as $file) {
                $source = file_get_contents($file);
                if ($source === false) {
                    throw new RuntimeException('Cannot read migration ' . $file);
                }
                foreach ($tokenizer->parse($source, Tokenizer::SEARCH_CLASSES) as $class) {
                    $key = strtolower($class->fullyQualifiedName);
                    if (isset($seen[$key])) {
                        $io->error('Duplicate migration class ' . $class->fullyQualifiedName);
                        return false;
                    }
                    $seen[$key] = true;
                }
            }
        }

        return true;
    }
}
