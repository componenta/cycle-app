<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function unlink(string $path): bool
    {
        // Simulate a failed cleanup only for the temporary publication file.
        return !str_starts_with(basename($path), '.componenta-write-') && \unlink($path);
    }
}

namespace Componenta\Cycle\App\Tests {
    use Componenta\Cycle\App\Console\GenerateSchemaCommand;
    use Componenta\Cycle\App\Locator\EmbeddingLocator;
    use Componenta\Cycle\App\Locator\EntityLocator;
    use Componenta\Stdlib\Exception\FileWriteCleanupException;
    use Cycle\Database\DatabaseInterface;
    use Cycle\Database\DatabaseProviderInterface;
    use Symfony\Component\Console\Tester\CommandTester;

    require $argv[1];

    $entities = new EntityLocator();
    $entities->finalize();
    $embeddings = new EmbeddingLocator();
    $embeddings->finalize();
    $databases = new class implements DatabaseProviderInterface {
        public function database(?string $database = null): DatabaseInterface
        {
            throw new \LogicException('Empty discovery must not access a database.');
        }
    };
    $command = new CommandTester(new GenerateSchemaCommand($databases, $entities, $embeddings));

    try {
        $command->execute(['--output' => $argv[2]]);
        throw new \LogicException('The destination should reject publication.');
    } catch (\RuntimeException|\ErrorException $failure) {
        $details = $failure->getPrevious();
        echo json_encode([
            'message' => $failure->getMessage(),
            'write' => $details instanceof FileWriteCleanupException ? $details->writeFailure->getMessage() : null,
            'cleanup' => $details instanceof FileWriteCleanupException ? $details->getPrevious()?->getMessage() : null,
        ], JSON_THROW_ON_ERROR);
    }
}
