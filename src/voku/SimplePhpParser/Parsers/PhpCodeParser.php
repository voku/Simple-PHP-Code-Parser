<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers;

use FilesystemIterator;
use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\Parser\Php8;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\SimplePhpParser\Model\BasePHPElement;
use voku\SimplePhpParser\Model\PHPFileInfo;
use voku\SimplePhpParser\Model\PHPInterface;
use voku\SimplePhpParser\Parsers\Helper\BodySkippingLexer;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;
use voku\SimplePhpParser\Parsers\Helper\ParserErrorHandler;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\Helper\Utils;
use voku\SimplePhpParser\Parsers\Visitors\AstPreparationVisitor;
use voku\SimplePhpParser\Parsers\Visitors\ASTVisitor;
use voku\SimplePhpParser\Parsers\Visitors\ModelAstPreparation;

final class PhpCodeParser
{
    /**
     * @internal
     */
    private const CACHE_KEY_HELPER = 'simple-php-code-parser-v8-';

    /**
     * Fork/process overhead was still a net loss below this boundary in the
     * #128 GitHub Actions proof. Sixteen real parser source files were 1.21x
     * faster while preserving exact normalized output.
     */
    private const PARALLEL_PARSE_MIN_FILES = 16;

    /**
     * Keep worker fan-out bounded even on very large hosts.
     */
    private const PARALLEL_PARSE_MAX_WORKERS = 8;

    /**
     * The #128 threshold sweep only became useful once each worker had enough
     * parse/model work to amortize fork and IPC overhead.
     */
    private const PARALLEL_PARSE_MIN_FILES_PER_WORKER = 4;

    /**
     * @param string              $code
     * @param string[]            $autoloaderProjectPaths
     * @param ParserOptions|null  $options
     *
     * @return \voku\SimplePhpParser\Parsers\Helper\ParserContainer
     */
    public static function getFromString(
        string $code,
        array $autoloaderProjectPaths = [],
        ?ParserOptions $options = null
    ): ParserContainer {
        self::loadAutoloaderProjectPaths($autoloaderProjectPaths);

        $cacheKey = self::CACHE_KEY_HELPER . \hash('sha256', $code);

        return self::parsePhpCodes(
            [
                $cacheKey => [
                    'content'  => $code,
                    'fileName' => null,
                ],
            ],
            $options,
            null
        );
    }

    /**
     * Parse one existing file into the public model container.
     *
     * Unlike getPhpFiles(), this entry point never interprets a missing path
     * as raw PHP source.
     *
     * @param string[] $autoloaderProjectPaths
     * @param string[] $fileExtensions
     *
     * @throws \InvalidArgumentException when $fileName is not an existing file
     */
    public static function getFromFile(
        string $fileName,
        array $autoloaderProjectPaths = [],
        array $fileExtensions = [],
        ?ParserOptions $options = null
    ): ParserContainer {
        if (!\is_file($fileName)) {
            throw new \InvalidArgumentException('Expected an existing file: ' . $fileName);
        }

        return self::getPhpFiles(
            $fileName,
            $autoloaderProjectPaths,
            [],
            $fileExtensions,
            $options
        );
    }

    /**
     * Parse one existing directory into the public model container.
     *
     * Unlike getPhpFiles(), this entry point never interprets a missing path
     * as raw PHP source.
     *
     * @param string[] $autoloaderProjectPaths
     * @param string[] $pathExcludeRegex
     * @param string[] $fileExtensions
     *
     * @throws \InvalidArgumentException when $directory is not an existing directory
     */
    public static function getFromDirectory(
        string $directory,
        array $autoloaderProjectPaths = [],
        array $pathExcludeRegex = [],
        array $fileExtensions = [],
        ?ParserOptions $options = null
    ): ParserContainer {
        if (!\is_dir($directory)) {
            throw new \InvalidArgumentException('Expected an existing directory: ' . $directory);
        }

        return self::getPhpFiles(
            $directory,
            $autoloaderProjectPaths,
            $pathExcludeRegex,
            $fileExtensions,
            $options
        );
    }

    /**
     * Parse PHP source into the names-resolved AST used internally to build
     * the public model layer.
     *
     * The returned nodes retain php-parser's location attributes and have a
     * `parent` attribute. NameResolver also preserves aliases as
     * `originalName` attributes while replacing resolvable names with their
     * fully-qualified form. This is an escape hatch for consumers that need
     * syntax not represented by the compact model layer.
     *
     * @return array<int, \PhpParser\Node>
     *
     * @throws \RuntimeException when the source cannot be parsed
     */
    public static function getAstFromString(string $code): array
    {
        $errorHandler = new ParserErrorHandler();
        $parsedCode = self::parseAst($code, $errorHandler);

        if ($parsedCode === null || $errorHandler->getErrors() !== []) {
            throw new \RuntimeException(self::formatParseErrors($errorHandler));
        }

        self::resolveAst($parsedCode, $errorHandler);

        if ($errorHandler->getErrors() !== []) {
            throw new \RuntimeException(self::formatParseErrors($errorHandler));
        }

        return $parsedCode;
    }

    /**
     * Parse one PHP file into the names-resolved AST used internally to build
     * the public model layer.
     *
     * @return array<int, \PhpParser\Node>
     *
     * @throws \RuntimeException when the file cannot be read or parsed
     */
    public static function getAstFromFile(string $fileName): array
    {
        $code = \file_get_contents($fileName);
        if ($code === false) {
            $lastError = \error_get_last();
            throw new \RuntimeException('Could not read file: ' . $fileName . ($lastError !== null ? ' (' . $lastError['message'] . ')' : ''));
        }

        return self::getAstFromString($code);
    }

    /**
     * Return compact namespace, import, and declare metadata for one source
     * string without forcing callers to walk the raw AST.
     */
    public static function getFileInfoFromString(string $code): PHPFileInfo
    {
        return PHPFileInfo::fromAst(self::getAstFromString($code));
    }

    /**
     * Return compact namespace, import, and declare metadata for one PHP
     * file without forcing callers to walk the raw AST.
     *
     * @throws \RuntimeException when the file cannot be read or parsed
     */
    public static function getFileInfoFromFile(string $fileName): PHPFileInfo
    {
        $code = \file_get_contents($fileName);
        if ($code === false) {
            $lastError = \error_get_last();
            throw new \RuntimeException('Could not read file: ' . $fileName . ($lastError !== null ? ' (' . $lastError['message'] . ')' : ''));
        }

        return PHPFileInfo::fromAst(self::getAstFromString($code), $fileName);
    }

    /**
     * @param string   $className
     * @param string[] $autoloaderProjectPaths
     *
     * @phpstan-param class-string $className
     *
     * @return \voku\SimplePhpParser\Parsers\Helper\ParserContainer
     */
    public static function getFromClassName(
        string $className,
        array $autoloaderProjectPaths = []
    ): ParserContainer {
        $reflectionClass = Utils::createClassReflectionInstance($className);

        return self::getPhpFiles(
            (string) $reflectionClass->getFileName(),
            $autoloaderProjectPaths
        );
    }

    /**
     * Legacy mixed-input entry point.
     *
     * Existing files and directories are parsed as paths. Any other string is
     * treated as raw PHP source for backwards compatibility. New callers should
     * prefer getFromString(), getFromFile(), or getFromDirectory() so that the
     * intended input mode is explicit.
     *
     * @param string             $pathOrCode
     * @param string[]           $autoloaderProjectPaths
     * @param string[]           $pathExcludeRegex
     * @param string[]           $fileExtensions
     * @param ParserOptions|null $options                how much of the model is filled in from
     *                                                   the running runtime; reflection-enriched
     *                                                   by default
     *
     * @return \voku\SimplePhpParser\Parsers\Helper\ParserContainer
     */
    public static function getPhpFiles(
        string $pathOrCode,
        array $autoloaderProjectPaths = [],
        array $pathExcludeRegex = [],
        array $fileExtensions = [],
        ?ParserOptions $options = null
    ): ParserContainer {
        self::loadAutoloaderProjectPaths($autoloaderProjectPaths);

        $phpCodes = self::getCode(
            $pathOrCode,
            $pathExcludeRegex,
            $fileExtensions
        );

        $pathTmp = null;
        if (\is_file($pathOrCode)) {
            $pathTmp = \realpath(\pathinfo($pathOrCode, \PATHINFO_DIRNAME));
        } elseif (\is_dir($pathOrCode)) {
            $pathTmp = \realpath($pathOrCode);
        }

        return self::parsePhpCodes(
            $phpCodes,
            $options,
            $pathTmp === false ? null : $pathTmp
        );
    }

    /**
     * Parse sufficiently large AST-only inputs in bounded worker processes.
     *
     * Workers stop after parse/name-resolution/file-local model extraction.
     * The caller then performs the existing cross-file interface/inheritdoc
     * finalisation once against the merged canonical ParserContainer.
     *
     * Any unavailable runtime capability or worker/IPC failure leaves the target
     * container untouched and returns false so the canonical sequential path can
     * retry the complete input.
     *
     * @param array<string, array{content: string, fileName: null|string}> $phpCodes
     */
    private static function processPhpCodesInParallel(
        array $phpCodes,
        ParserContainer $parserContainer,
        ParserOptions $options
    ): bool {
        if (!$options->parallelParsing || $options->reflectionEnrichment) {
            return false;
        }

        $fileCount = \count($phpCodes);
        if (
            $fileCount < self::PARALLEL_PARSE_MIN_FILES
            || !self::supportsParallelRuntime()
        ) {
            return false;
        }

        $cpuCores = Utils::getCpuCores();
        if ($cpuCores < 2) {
            return false;
        }

        /** @var int<1, max> $workerCount */
        $workerCount = \min(
            self::PARALLEL_PARSE_MAX_WORKERS,
            $cpuCores,
            \max(
                1,
                \intdiv($fileCount, self::PARALLEL_PARSE_MIN_FILES_PER_WORKER)
            )
        );
        $partitions = self::partitionPhpCodes($phpCodes, $workerCount);
        $fileOrder = [];
        foreach ($phpCodes as $codeAndFileName) {
            if ($codeAndFileName['fileName'] !== null) {
                $fileOrder[$codeAndFileName['fileName']] = \count($fileOrder);
            }
        }
        $inputOrder = \array_flip(\array_keys($phpCodes));

        try {
            $suffix = \bin2hex(\random_bytes(8));
        } catch (\Throwable) {
            return false;
        }

        $temporaryDirectory = \rtrim(\sys_get_temp_dir(), \DIRECTORY_SEPARATOR)
            . \DIRECTORY_SEPARATOR
            . 'simple-php-code-parser-'
            . \getmypid()
            . '-'
            . $suffix;

        if (!\mkdir($temporaryDirectory, 0700) && !\is_dir($temporaryDirectory)) {
            return false;
        }

        /**
         * @var list<array{pid: int, resultFile: string}> $workers
         */
        $workers = [];
        $launchFailed = false;

        try {
            foreach ($partitions as $index => $partition) {
                $resultFile = $temporaryDirectory . \DIRECTORY_SEPARATOR . 'worker-' . $index . '.ser';
                $pid = \pcntl_fork();

                if ($pid === -1) {
                    $launchFailed = true;

                    break;
                }

                if ($pid === 0) {
                    try {
                        $workerContainer = new ParserContainer($options);
                        $workerVisitor = new ASTVisitor($workerContainer);
                        $errors = [];
                        $positions = [];

                        foreach ($partition as $key => $codeAndFileName) {
                            $response = self::process(
                                $codeAndFileName['content'],
                                $codeAndFileName['fileName'],
                                $workerContainer,
                                $workerVisitor
                            );

                            if ($response instanceof ParserErrorHandler) {
                                $errors[$inputOrder[$key]] = $response;
                            }

                            $workerContainer->recordFirstPositions($positions, $inputOrder[$key]);
                        }

                        $payload = \serialize([
                            'container' => $workerContainer,
                            'errors'    => $errors,
                            'positions' => $positions,
                        ]);
                        \file_put_contents($resultFile, $payload, \LOCK_EX);
                    } catch (\Throwable) {
                        // The parent validates the result file and falls back to
                        // the canonical sequential path when it is absent or invalid.
                    }

                    self::terminateWorkerWithoutShutdown();
                }

                $workers[] = [
                    'pid'        => $pid,
                    'resultFile' => $resultFile,
                ];
            }

            $workersTerminated = !$launchFailed;
            foreach ($workers as $worker) {
                $status = self::waitForWorker($worker['pid']);

                if (
                    $status === null
                    || !\pcntl_wifsignaled($status)
                    || \pcntl_wtermsig($status) !== \SIGKILL
                ) {
                    $workersTerminated = false;
                }
            }

            if (!$workersTerminated || \count($workers) !== \count($partitions)) {
                return false;
            }

            /**
             * @var list<array{
             *     container: ParserContainer,
             *     errors: array<int, ParserErrorHandler>,
             *     positions: array<string, array<array-key, array{int, int}>>
             * }> $workerResults
             */
            $workerResults = [];

            foreach ($workers as $worker) {
                $payload = \file_get_contents($worker['resultFile']);
                if (!\is_string($payload) || $payload === '') {
                    return false;
                }

                $decoded = \unserialize($payload, ['allowed_classes' => true]);
                if (
                    !\is_array($decoded)
                    || !isset($decoded['container'], $decoded['errors'], $decoded['positions'])
                    || !$decoded['container'] instanceof ParserContainer
                    || !\is_array($decoded['errors'])
                    || !\is_array($decoded['positions'])
                ) {
                    return false;
                }

                foreach ($decoded['errors'] as $error) {
                    if (!$error instanceof ParserErrorHandler) {
                        return false;
                    }
                }

                /** @var array{container: ParserContainer, errors: array<int, ParserErrorHandler>, positions: array<string, array<array-key, array{int, int}>>} $decoded */
                $workerResults[] = $decoded;
            }

            $errors = [];
            foreach ($workerResults as $workerResult) {
                $errors += $workerResult['errors'];
            }

            \ksort($errors);
            foreach ($errors as $error) {
                $parserContainer->setParseError($error);
            }

            $parserContainer->mergeWorkerResults(
                \array_column($workerResults, 'container'),
                \array_column($workerResults, 'positions'),
                $fileOrder
            );
            self::rebindParserContainerModels($parserContainer);

            return true;
        } finally {
            foreach ($workers as $worker) {
                if (\is_file($worker['resultFile'])) {
                    \unlink($worker['resultFile']);
                }
            }

            if (\is_dir($temporaryDirectory)) {
                \rmdir($temporaryDirectory);
            }
        }
    }

    /**
     * The worker implementation is CLI-only and requires the complete pcntl
     * process lifecycle API. function_exists() also respects disabled functions,
     * unlike extension_loaded('pcntl').
     */
    private static function supportsParallelRuntime(): bool
    {
        return \PHP_SAPI === 'cli'
            && \function_exists('pcntl_fork')
            && \function_exists('pcntl_waitpid')
            && \function_exists('pcntl_get_last_error')
            && \function_exists('pcntl_wifsignaled')
            && \function_exists('pcntl_wtermsig')
            && \function_exists('posix_getpid')
            && \function_exists('posix_kill')
            && \defined('PCNTL_EINTR')
            && \defined('SIGKILL');
    }

    /**
     * Distribute larger source strings across workers instead of balancing only
     * by file count. The source is already in memory, so strlen() is a cheap
     * proxy for parser work and avoids an additional filesystem stat.
     *
     * Files are sorted by size and striped across partitions so every worker
     * receives a mix of larger and smaller inputs. The original input order is
     * restored inside each partition before parsing.
     *
     * @param array<string, array{content: string, fileName: null|string}> $phpCodes
     * @param int<1, max>                                                  $workerCount
     *
     * @return list<array<string, array{content: string, fileName: null|string}>>
     */
    private static function partitionPhpCodes(array $phpCodes, int $workerCount): array
    {
        $originalOrder = \array_flip(\array_keys($phpCodes));

        \uasort(
            $phpCodes,
            static fn (array $left, array $right): int => \strlen($right['content']) <=> \strlen($left['content'])
        );

        $partitions = \array_fill(0, $workerCount, []);
        $index = 0;
        foreach ($phpCodes as $key => $codeAndFileName) {
            $partitions[$index % $workerCount][$key] = $codeAndFileName;
            ++$index;
        }

        foreach ($partitions as &$partition) {
            \uksort(
                $partition,
                static fn (string $left, string $right): int => $originalOrder[$left] <=> $originalOrder[$right]
            );
        }
        unset($partition);

        return $partitions;
    }

    /**
     * Wait until one worker has definitely reached a terminal state.
     *
     * Signals handled by the parent may interrupt waitpid(). In that case retry
     * instead of starting cleanup while the child can still be running.
     */
    private static function waitForWorker(int $pid): ?int
    {
        do {
            $status = 0;
            $waitedPid = \pcntl_waitpid($pid, $status);
        } while (
            $waitedPid === -1
            && \pcntl_get_last_error() === \PCNTL_EINTR
        );

        return $waitedPid === $pid ? $status : null;
    }

    /**
     * End a forked worker without executing shutdown functions or destructors
     * inherited from the caller.
     *
     * @return never
     */
    private static function terminateWorkerWithoutShutdown(): never
    {
        \posix_kill(\posix_getpid(), \SIGKILL);

        // SIGKILL cannot be caught or ignored. This is only a type-safety
        // fallback for runtimes that unexpectedly fail to deliver it.
        while (true) {
            \usleep(1_000_000);
        }
    }

    /**
     * Worker models reference their worker-local ParserContainer after
     * deserialization. Rebind every nested model to the canonical aggregate
     * container before cross-file finalisation.
     */
    private static function rebindParserContainerModels(ParserContainer $parserContainer): void
    {
        /** @var \SplObjectStorage<BasePHPElement, null> $seen */
        $seen = new \SplObjectStorage();

        foreach ([
            $parserContainer->getTraits(),
            $parserContainer->getClasses(),
            $parserContainer->getInterfaces(),
            $parserContainer->getEnums(),
            $parserContainer->getConstants(),
            $parserContainer->getFunctions(),
        ] as $models) {
            self::rebindParserContainerValue($models, $parserContainer, $seen);
        }
    }

    /**
     * @param mixed $value
     * @param \SplObjectStorage<BasePHPElement, null> $seen
     */
    private static function rebindParserContainerValue(
        mixed $value,
        ParserContainer $parserContainer,
        \SplObjectStorage $seen
    ): void {
        if (\is_array($value)) {
            foreach ($value as $item) {
                self::rebindParserContainerValue($item, $parserContainer, $seen);
            }

            return;
        }

        if (!$value instanceof BasePHPElement || $seen->offsetExists($value)) {
            return;
        }

        $seen->offsetSet($value);
        $value->parserContainer = $parserContainer;

        foreach (\get_object_vars($value) as $property => $propertyValue) {
            if ($property === 'parserContainer') {
                continue;
            }

            self::rebindParserContainerValue($propertyValue, $parserContainer, $seen);
        }
    }

    /**
     * @param string                                               $phpCode
     * @param string|null                                          $fileName
     * @param \voku\SimplePhpParser\Parsers\Helper\ParserContainer $parserContainer
     * @param \voku\SimplePhpParser\Parsers\Visitors\ASTVisitor    $visitor
     *
     * @return \voku\SimplePhpParser\Parsers\Helper\ParserContainer|\voku\SimplePhpParser\Parsers\Helper\ParserErrorHandler
     */
    public static function process(
        string $phpCode,
        ?string $fileName,
        ParserContainer $parserContainer,
        ASTVisitor $visitor
    ) {
        $errorHandler = new ParserErrorHandler($fileName);

        $parsedCode = self::parseDeclarations($phpCode, $parserContainer->options())
            ?? self::parseAst($phpCode, $errorHandler);

        if ($parsedCode === null) {
            return $errorHandler;
        }

        // Pass 1: ASTVisitor reads class members eagerly when it enters a class-like
        // node, so all names have to be resolved before model extraction.
        $preparation = new ModelAstPreparation(new NameResolver($errorHandler, ['preserveOriginalNames' => false]));

        $visitor->fileName = $fileName;

        try {
            $preparation->prepare($parsedCode, $phpCode);

            // Pass 2: extract model objects from the already-resolved AST. Only the
            // nodes recorded during pass 1 can matter, so no second tree walk.
            $unreadable = [];
            foreach ($preparation->getCandidates() as $candidate) {
                // Constants are attached by class name, which another declaration can share.
                $owner = $candidate instanceof Node\Const_ ? $candidate->getAttribute('parent')?->getAttribute('parent') : null;
                if ($owner !== null && isset($unreadable[\spl_object_id($owner)])) {
                    continue;
                }

                try {
                    $visitor->enterNode($candidate);
                } catch (\Throwable $exception) {
                    // One unreadable declaration must not cost the models of all other files.
                    $unreadable[\spl_object_id($candidate)] = true;
                    $errorHandler->handleError(self::createModelError($exception, $candidate));
                }
            }
        } catch (\Throwable $exception) {
            $errorHandler->handleError(self::createModelError($exception));
        } finally {
            $preparation->releaseParentLinks();
        }

        // The parser recovers from many syntax errors. The models of such a partial
        // AST are kept, but the caller has to learn that the source was broken.
        return $errorHandler->hasErrors() ? $errorHandler : $parserContainer;
    }

    private static function createModelError(\Throwable $exception, ?Node $node = null): Error
    {
        $isParserError = $exception instanceof Error;
        $line = $isParserError ? $exception->getStartLine() : ($node?->getStartLine() ?? -1);

        return new Error(
            'Could not read the declaration: '
                . ($isParserError ? $exception->getRawMessage() : $exception::class . ': ' . $exception->getMessage()),
            $line > 0 ? ['startLine' => $line] : []
        );
    }

    /**
     * Parse without the function bodies the models cannot learn anything from.
     *
     * @return array<int, \PhpParser\Node>|null null if only a complete parse gives the right result
     */
    private static function parseDeclarations(string $phpCode, ParserOptions $options): ?array
    {
        // Before PHP 8.2, the code inside of functions decides whether a class is autoloaded.
        if (\PHP_VERSION_ID < 80200 && $options->reflectionEnrichment) {
            return null;
        }

        if (!BodySkippingLexer::acceptsSource($phpCode)) {
            return null;
        }

        static $parser = null;
        if ($parser === null) {
            $version = PhpVersion::getNewestSupported();
            // php-parser 4 expects options here, but acceptsSource() has returned false for it.
            // @phpstan-ignore argument.type, argument.type
            $parser = new Php8(new BodySkippingLexer($version), $version);
        }

        $errorHandler = new Collecting();
        $parsedCode = self::parseAndForget($parser, $phpCode, $errorHandler);

        // Errors are always reported from the complete source.
        return $errorHandler->hasErrors() ? null : $parsedCode;
    }

    /**
     * @return array<int, \PhpParser\Node>|null
     */
    private static function parseAst(string $phpCode, ParserErrorHandler $errorHandler): ?array
    {
        // Building a parser includes building its token map, which costs more than
        // parsing a small file. Parsers carry no state from one parse() to the next.
        static $parser = null;
        $parser ??= (new ParserFactory())->createForNewestSupportedVersion();

        return self::parseAndForget($parser, $phpCode, $errorHandler);
    }

    /**
     * @return array<int, \PhpParser\Node>|null
     */
    private static function parseAndForget(Parser $parser, string $phpCode, Collecting $errorHandler): ?array
    {
        try {
            return $parser->parse($phpCode, $errorHandler);
        } finally {
            // The parser keeps the tokens of its last input alive, which take about
            // a hundred times the size of the source. Replace them with nothing.
            $parser->parse('', new Collecting());
        }
    }

    /**
     * @param array<int, \PhpParser\Node> $parsedCode
     *
     * @phpstan-impure it reports parse errors through $errorHandler
     */
    private static function resolveAst(array $parsedCode, ParserErrorHandler $errorHandler): void
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new AstPreparationVisitor());
        $traverser->addVisitor(new NameResolver($errorHandler, ['preserveOriginalNames' => true]));
        $traverser->traverse($parsedCode);
    }

    private static function formatParseErrors(ParserErrorHandler $errorHandler): string
    {
        $messages = [];
        foreach ($errorHandler->getErrors() as $error) {
            $messages[] = $error->getMessage();
        }

        return $messages === [] ? 'Could not parse PHP code.' : \implode("\n", $messages);
    }

    /**
     * @param string[] $autoloaderProjectPaths
     */
    private static function loadAutoloaderProjectPaths(array $autoloaderProjectPaths): void
    {
        // Push a disposable handler so restore_error_handler() below will only
        // pop this one entry, leaving any pre-existing handlers (e.g. PHPUnit's)
        // intact on the stack.
        \set_error_handler(null);
        try {
            foreach ($autoloaderProjectPaths as $projectPath) {
                if (\file_exists($projectPath) && \is_file($projectPath)) {
                    require_once $projectPath;
                } elseif (\file_exists($projectPath . '/vendor/autoload.php')) {
                    require_once $projectPath . '/vendor/autoload.php';
                } elseif (\file_exists($projectPath . '/../vendor/autoload.php')) {
                    require_once $projectPath . '/../vendor/autoload.php';
                }
            }
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @param array<string, array{content: string, fileName: null|string}> $phpCodes
     */
    private static function parsePhpCodes(
        array $phpCodes,
        ?ParserOptions $options,
        ?string $pathTmp
    ): ParserContainer {
        $options ??= ParserOptions::default();

        $parserContainer = new ParserContainer($options);
        $visitor = new ASTVisitor($parserContainer);

        if (!self::processPhpCodesInParallel($phpCodes, $parserContainer, $options)) {
            foreach ($phpCodes as $codeAndFileName) {
                $response = self::process(
                    $codeAndFileName['content'],
                    $codeAndFileName['fileName'],
                    $parserContainer,
                    $visitor
                );

                if ($response instanceof ParserErrorHandler) {
                    $parserContainer->setParseError($response);
                }
            }
        }

        $interfaces = $parserContainer->getInterfaces();
        foreach ($interfaces as &$interface) {
            $interface->parentInterfaces = $visitor->combineParentInterfaces($interface);
        }
        unset($interface);

        $classesTmp = $parserContainer->getClasses();
        foreach ($classesTmp as $classTmp) {
            $classTmp->interfaces = Utils::flattenArray(
                $visitor->combineImplementedInterfaces($classTmp),
                false
            );

            self::mergeInheritdocData(
                $classTmp,
                $classesTmp,
                $interfaces,
                $parserContainer
            );
        }

        if ($pathTmp) {
            $classesTmp2 = &$parserContainer->getClassesByReference();
            foreach ($classesTmp2 as $classKey => $classTmp2) {
                foreach ($classTmp2->constants as $constantKey => $constant) {
                    if ($constant->file && !self::isInsidePath($constant->file, $pathTmp)) {
                        unset($classTmp2->constants[$constantKey]);
                    }
                }

                foreach ($classTmp2->properties as $propertyKey => $property) {
                    if ($property->file && !self::isInsidePath($property->file, $pathTmp)) {
                        unset($classTmp2->properties[$propertyKey]);
                    }
                }

                foreach ($classTmp2->methods as $methodKey => $method) {
                    if ($method->file && !self::isInsidePath($method->file, $pathTmp)) {
                        unset($classTmp2->methods[$methodKey]);
                    }
                }

                if ($classTmp2->file && !self::isInsidePath($classTmp2->file, $pathTmp)) {
                    unset($classesTmp2[$classKey]);
                }
            }
        }

        return $parserContainer;
    }

    private static function isInsidePath(string $file, string $directory): bool
    {
        // Compare with the trailing separator, otherwise "/lib" also covers "/lib2".
        return \str_starts_with($file, \rtrim($directory, '/\\') . \DIRECTORY_SEPARATOR);
    }

    /**
     * @param string   $pathOrCode
     * @param string[] $pathExcludeRegex
     * @param string[] $fileExtensions
     *
     * @return array
     *
     * @psalm-return array<string, array{content: string, fileName: null|string}>
     */
    private static function getCode(
        string $pathOrCode,
        array $pathExcludeRegex = [],
        array $fileExtensions = []
    ): array {
        // init
        $phpCodes = [];
        /** @var SplFileInfo[] $phpFileIterators */
        $phpFileIterators = [];

        // fallback
        if (\count($fileExtensions) === 0) {
            $fileExtensions = ['.php'];
        }

        if (\is_file($pathOrCode)) {
            $phpFileIterators = [new SplFileInfo($pathOrCode)];
        } elseif (\is_dir($pathOrCode)) {
            $phpFileIterators = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($pathOrCode, FilesystemIterator::SKIP_DOTS)
            );
        } else {
            $cacheKey = self::CACHE_KEY_HELPER . \hash('sha256', $pathOrCode);

            $phpCodes[$cacheKey]['content'] = $pathOrCode;
            $phpCodes[$cacheKey]['fileName'] = null;
        }

        $phpFileArray = [];
        foreach ($phpFileIterators as $fileOrCode) {
            $path = $fileOrCode->getRealPath();
            if (!$path) {
                continue;
            }

            $fileExtensionFound = false;
            foreach ($fileExtensions as $fileExtension) {
                if (\substr($path, -\strlen($fileExtension)) === $fileExtension) {
                    $fileExtensionFound = true;

                    break;
                }
            }
            if ($fileExtensionFound === false) {
                continue;
            }

            foreach ($pathExcludeRegex as $regex) {
                if (\preg_match($regex, $path)) {
                    continue 2;
                }
            }

            $phpFileArray[self::CACHE_KEY_HELPER . \hash('sha256', $path)] = $path;
        }

        // The filesystem returns the files in any order, but the order decides which one of several declarations wins.
        \asort($phpFileArray, \SORT_STRING);

        foreach ($phpFileArray as $cacheKey => $path) {
            $content = \file_get_contents($path);
            if ($content === false) {
                $lastError = \error_get_last();
                throw new \RuntimeException('Could not read file: ' . $path . ($lastError !== null ? ' (' . $lastError['message'] . ')' : ''));
            }

            $phpCodes[$cacheKey]['content'] = $content;
            $phpCodes[$cacheKey]['fileName'] = $path;
        }

        return $phpCodes;
    }

    /**
     * @param \voku\SimplePhpParser\Model\PHPClass   $class
     * @param \voku\SimplePhpParser\Model\PHPClass[] $classes
     * @param PHPInterface[]                         $interfaces
     * @param ParserContainer                        $parserContainer
     */
    private static function mergeInheritdocData(
        \voku\SimplePhpParser\Model\PHPClass $class,
        array $classes,
        array $interfaces,
        ParserContainer $parserContainer
    ): void {
        foreach ($class->properties as &$property) {
            if (!$class->parentClass) {
                break;
            }

            if (!$property->is_inheritdoc) {
                continue;
            }

            if (
                !isset($classes[$class->parentClass])
                &&
                $parserContainer->options()->reflectionEnrichment
                &&
                \class_exists($class->parentClass, true)
            ) {
                $reflectionClassTmp = Utils::createClassReflectionInstance($class->parentClass);
                $classTmp = (new \voku\SimplePhpParser\Model\PHPClass($parserContainer))->readObjectFromReflection($reflectionClassTmp);
                if ($classTmp->name) {
                    $classes[$classTmp->name] = $classTmp;
                }
            }

            if (!isset($classes[$class->parentClass])) {
                continue;
            }

            if (!isset($classes[$class->parentClass]->properties[$property->name])) {
                continue;
            }

            $parentMethod = $classes[$class->parentClass]->properties[$property->name];
            self::mergeMissingTypeFields($property, $parentMethod);
        }
        unset($property);

        foreach ($class->methods as &$method) {
            if (!$method->is_inheritdoc) {
                continue;
            }

            foreach ($class->interfaces as $interfaceStr) {
                if (
                    !isset($interfaces[$interfaceStr])
                    &&
                    $parserContainer->options()->reflectionEnrichment
                    &&
                    \interface_exists($interfaceStr, true)
                ) {
                    $reflectionInterfaceTmp = Utils::createClassReflectionInstance($interfaceStr);
                    $interfaceTmp = (new PHPInterface($parserContainer))->readObjectFromReflection($reflectionInterfaceTmp);
                    if ($interfaceTmp->name) {
                        $interfaces[$interfaceTmp->name] = $interfaceTmp;
                    }
                }

                if (!isset($interfaces[$interfaceStr])) {
                    continue;
                }

                if (!isset($interfaces[$interfaceStr]->methods[$method->name])) {
                    continue;
                }

                $interfaceMethod = $interfaces[$interfaceStr]->methods[$method->name];

                self::mergeMissingTypeFields($method, $interfaceMethod);
                $method->parameters = self::mergeMissingParameterTypeFields($method->parameters, $interfaceMethod->parameters);
            }

            if ($class->parentClass === null) {
                continue;
            }

            if (!isset($classes[$class->parentClass])) {
                continue;
            }

            if (!isset($classes[$class->parentClass]->methods[$method->name])) {
                continue;
            }

            $parentMethod = $classes[$class->parentClass]->methods[$method->name];

            self::mergeMissingTypeFields($method, $parentMethod);
            $method->parameters = self::mergeMissingParameterTypeFields($method->parameters, $parentMethod->parameters);
        }
    }

    private static function mergeMissingTypeFields(object $target, object $source): void
    {
        foreach (\array_keys(\get_object_vars($target)) as $key) {
            if (\stripos($key, 'type') === false) {
                continue;
            }

            if ($target->{$key} === null && $source->{$key} !== null) {
                $target->{$key} = $source->{$key};
            }
        }
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPParameter> $targetParameters
     * @param array<string, \voku\SimplePhpParser\Model\PHPParameter> $sourceParameters
     *
     * @return array<string, \voku\SimplePhpParser\Model\PHPParameter>
     */
    private static function mergeMissingParameterTypeFields(array $targetParameters, array $sourceParameters): array
    {
        $sourceParameters = \array_values($sourceParameters);

        $position = 0;
        foreach ($targetParameters as $parameterName => $parameter) {
            $sourceParameter = $sourceParameters[$position] ?? null;
            ++$position;

            if ($sourceParameter === null) {
                continue;
            }

            self::mergeMissingTypeFields($parameter, $sourceParameter);
            $targetParameters[$parameterName] = $parameter;
        }

        return $targetParameters;
    }
}
