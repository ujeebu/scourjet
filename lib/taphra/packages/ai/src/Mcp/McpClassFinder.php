<?php
namespace Taphra\Ai\Mcp;

/**
 * Finds MCP capability classes in a directory tree.
 *
 * Scans every `.php` file (including `.class.php`), reads the namespace and
 * class names with the PHP tokenizer, loads each class through the normal
 * autoloader (falling back to a temporary loader for files in the scanned
 * tree), and returns the concrete classes that declare #[McpTool],
 * #[McpResource] or #[McpPrompt] methods, or that extend one of the given
 * base classes. Works for namespaced (PSR-4) and global (classmap) classes.
 */
final class McpClassFinder
{
    /** @var string[] Notes about files or classes that could not be loaded. */
    private array $problems = [];

    /**
     * @param string[] $baseClasses concrete subclasses of these are included
     *                              even without attributes of their own
     * @return list<class-string>
     */
    public function find(string $directory, array $baseClasses = []): array
    {
        $this->problems = [];
        if (!is_dir($directory)) {
            return [];
        }

        $map = self::classMap($directory);

        $candidates = [];
        foreach ($map as $class => $file) {
            $source = @file_get_contents($file);
            if ($source !== false && str_contains($source, 'Mcp')) {
                $candidates[$file][] = $class;
            }
        }
        ksort($candidates);

        $loader = static function (string $class) use ($map): void {
            $file = $map[$class] ?? $map[ltrim($class, '\\')] ?? null;
            if ($file !== null) {
                self::requireQuietly($file);
            }
        };
        spl_autoload_register($loader);

        $found = [];
        try {
            foreach ($candidates as $file => $classes) {
                foreach ($classes as $class) {
                    try {
                        if (!class_exists($class)) {
                            continue;
                        }
                    } catch (\Throwable $e) {
                        $this->problems[] = "Could not load {$class} from {$file}: " . $e->getMessage();
                        continue;
                    }

                    $ref = new \ReflectionClass($class);
                    if ($ref->isAbstract() || $ref->isInterface() || $ref->isTrait()) {
                        continue;
                    }
                    if ($ref->getFileName() !== false && realpath($ref->getFileName()) !== realpath($file)) {
                        // Same class name declared elsewhere and already loaded.
                        continue;
                    }
                    if (self::hasMcpMethods($ref) || self::extendsAny($ref, $baseClasses)) {
                        $found[] = $ref->getName();
                    }
                }
            }
        } finally {
            spl_autoload_unregister($loader);
        }

        return array_values(array_unique($found));
    }

    /**
     * Create one instance per class (constructor without required arguments).
     *
     * @param list<class-string> $classes
     * @return list<object>
     */
    public function instantiate(array $classes): array
    {
        $out = [];
        foreach ($classes as $class) {
            try {
                $ctor = (new \ReflectionClass($class))->getConstructor();
                if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                    $this->problems[] = "Skipped {$class}: its constructor needs arguments.";
                    continue;
                }
                ob_start();
                try {
                    $out[] = new $class();
                } finally {
                    ob_end_clean();
                }
            } catch (\Throwable $e) {
                $this->problems[] = "Could not create {$class}: " . $e->getMessage();
            }
        }
        return $out;
    }

    /** @return string[] */
    public function problems(): array
    {
        return $this->problems;
    }

    /**
     * Map of fully qualified class name => file for every PHP file under
     * $directory, in a stable order.
     *
     * @return array<string, string>
     */
    public static function classMap(string $directory): array
    {
        $files = [];
        $iter  = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iter as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        $map = [];
        foreach ($files as $file) {
            foreach (self::classesInFile($file) as $class) {
                $map[$class] ??= $file;
            }
        }
        return $map;
    }

    /**
     * Fully qualified names of the classes declared in a PHP file.
     *
     * @return list<string>
     */
    public static function classesInFile(string $file): array
    {
        $source = @file_get_contents($file);
        if ($source === false || !str_contains($source, 'class')) {
            return [];
        }

        try {
            $tokens = token_get_all($source);
        } catch (\Throwable $e) {
            return [];
        }

        $namespace = '';
        $classes   = [];
        $count     = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t)) {
                continue;
            }

            if ($t[0] === T_NAMESPACE) {
                $namespace = '';
                for ($j = $i + 1; $j < $count; $j++) {
                    $n = $tokens[$j];
                    if (is_array($n) && in_array($n[0], [T_NAME_QUALIFIED, T_STRING], true)) {
                        $namespace .= $n[1];
                    } elseif ($n === ';' || $n === '{') {
                        break;
                    }
                }
                continue;
            }

            if ($t[0] === T_CLASS) {
                // Skip "::class" and anonymous classes ("new class").
                $prev = self::previousSignificant($tokens, $i);
                if ($prev !== null && (($prev === T_DOUBLE_COLON) || ($prev === T_NEW))) {
                    continue;
                }
                for ($j = $i + 1; $j < $count; $j++) {
                    $n = $tokens[$j];
                    if (is_array($n) && $n[0] === T_WHITESPACE) {
                        continue;
                    }
                    if (is_array($n) && $n[0] === T_STRING) {
                        $classes[] = ($namespace !== '' ? $namespace . '\\' : '') . $n[1];
                    }
                    break;
                }
            }
        }

        return $classes;
    }

    /**
     * The token id (or the character) of the nearest token before $i that is not whitespace, a
     * comment or an attribute opener; null at the start of the file. Lets classesInFile() skip
     * "::class" and "new class".
     */
    private static function previousSignificant(array $tokens, int $i): int|string|null
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            $p = $tokens[$j];
            if (is_array($p) && in_array($p[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (is_array($p) && $p[0] === T_ATTRIBUTE) {
                continue;
            }
            return is_array($p) ? $p[0] : $p;
        }
        return null;
    }

    /**
     * Whether the class has a public, non-static method marked #[McpTool], #[McpResource] or
     * #[McpPrompt].
     */
    private static function hasMcpMethods(\ReflectionClass $ref): bool
    {
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isStatic() && McpAnnotation::hasMcpAttribute($method)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the class is a subclass of one of $baseClasses (non-string entries are ignored).
     */
    private static function extendsAny(\ReflectionClass $ref, array $baseClasses): bool
    {
        foreach ($baseClasses as $base) {
            if (is_string($base) && $ref->isSubclassOf($base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * require_once a file and drop anything it prints, so stray output cannot get into the
     * stdio server's protocol stream. Exceptions from the file are not caught.
     */
    private static function requireQuietly(string $file): void
    {
        ob_start();
        try {
            require_once $file;
        } finally {
            ob_end_clean();
        }
    }
}
