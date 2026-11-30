<?php
namespace Taphra\Ai\Builder;

/**
 * Keeps every path the AI builder touches inside the project.
 *
 * Paths come from model output, so they are treated as hostile:
 *
 *   - absolute paths, drive letters, stream wrappers (php://, phar://),
 *     "~" and NUL or other control bytes are rejected;
 *   - "." and ".." segments are resolved lexically, and a path that climbs
 *     above the project root is rejected;
 *   - every existing component is checked for symbolic links, and a link
 *     that points outside the project (or nowhere) is rejected, so a link
 *     inside app/ cannot be used to write or read elsewhere;
 *   - directories that do not exist yet are fine: nothing is resolved with
 *     realpath() on a missing path;
 *   - containment is compared with a trailing separator, so a root of
 *     /srv/p never accepts /srv/p2;
 *   - Windows 8.3 short names (a '~' followed by a digit, as in GIT~1 or
 *     ENV~1) are refused, because they can name .git or .env;
 *   - ':' is refused in every segment (Windows alternate data streams such
 *     as ".env::$DATA" and drive-relative paths), and names are compared
 *     the way case-insensitive file systems see them: ignoring case and
 *     trailing dots and spaces, so ".ENV", ".git./config" and
 *     "app/TMP/ai_builds" are caught on macOS and Windows too.
 *
 * Writes are further limited to the app/ directory and may not touch the
 * build receipts (app/tmp/ai_builds) or the CLI script kept in app/ by some
 * projects (app/taphra). Reads and listings skip secrets
 * such as .env files and the .git directory.
 */
final class ProjectSandbox
{
    /** Directory (relative to the root) that builder writes must stay in. */
    public const WRITABLE_DIR = 'app';

    /** Relative directories the builder may never write to. */
    private const PROTECTED_WRITE_DIRS = ['app/tmp/ai_builds', 'app/taphra'];

    private string $root;

    /**
     * Use $projectRoot, resolved to its real path, as the root of the sandbox.
     *
     * @throws \InvalidArgumentException When it is not an existing directory
     */
    public function __construct(string $projectRoot)
    {
        $real = realpath($projectRoot);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException("Project root does not exist: {$projectRoot}");
        }
        $this->root = $real === DIRECTORY_SEPARATOR ? $real : rtrim($real, '/\\');
    }

    /** Real path of the project root, without a trailing separator. */
    public function root(): string
    {
        return $this->root;
    }

    /**
     * Normalise a relative path from model output.
     *
     * Returns the path with forward slashes and no "." or ".." segments
     * ('' means the project root itself).
     *
     * @throws SandboxViolation
     */
    public function normalise(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new SandboxViolation('Path contains a NUL byte.');
        }
        $path = trim($path, " \t");
        if ($path === '') {
            throw new SandboxViolation('Path is empty.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $path) || TerminalText::hasControlCharacters($path)) {
            throw new SandboxViolation('Path contains control characters.');
        }

        $p = str_replace('\\', '/', $path);

        if (str_starts_with($p, '/') || str_starts_with($p, '~')
            || preg_match('#^[A-Za-z]:#', $p) || str_contains($p, '://')) {
            throw new SandboxViolation(
                "Absolute paths are not allowed: {$path}. Use a path relative to the project root, such as app/Controllers/PostController.class.php."
            );
        }

        $segments = [];
        foreach (explode('/', $p) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if (str_contains($segment, ':')) {
                throw new SandboxViolation("Path segments may not contain ':': {$path}");
            }
            if (self::isShortName($segment)) {
                // GIT~1, ENV~1: Windows 8.3 names that can reach .git or .env.
                throw new SandboxViolation("Path segments may not contain '~' followed by a digit (Windows short names): {$path}");
            }
            if ($segment !== '..' && self::canonical($segment) === '') {
                // "...", ". ", ".. " and the like: Windows reads them as . or ..
                throw new SandboxViolation("Path segment is not allowed: {$segment}");
            }
            if ($segment === '..') {
                if ($segments === []) {
                    throw new SandboxViolation("Path leaves the project folder: {$path}");
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * Resolve a relative path for reading or listing.
     *
     * @return array{0:string,1:string}  [relative path, absolute path]
     * @throws SandboxViolation
     */
    public function resolveForRead(string $path): array
    {
        $rel = $this->normalise($path);
        if ($this->isSecret($rel)) {
            throw new SandboxViolation("Access to {$rel} is not allowed (it may contain secrets).");
        }
        return [$rel, $this->physical($rel)];
    }

    /**
     * Resolve a relative path for writing a file.
     *
     * The path must name a file under app/, every existing component must
     * stay inside app/ after following symbolic links, and the file itself
     * must not be a symbolic link.
     *
     * @return array{0:string,1:string}  [relative path, absolute path]
     * @throws SandboxViolation
     */
    public function resolveForWrite(string $path): array
    {
        $rel = $this->normalise($path);
        $dir = self::WRITABLE_DIR;

        if (!str_starts_with($rel, $dir . '/')) {
            throw new SandboxViolation("Files can only be written under {$dir}/. Got: {$path}");
        }
        $canonicalRel = self::canonicalPath($rel);
        foreach (self::PROTECTED_WRITE_DIRS as $protected) {
            if ($canonicalRel === $protected || str_starts_with($canonicalRel, $protected . '/')) {
                throw new SandboxViolation("Writing to {$protected}/ is not allowed.");
            }
        }
        if ($this->isSecret($rel)) {
            throw new SandboxViolation("Writing {$rel} is not allowed.");
        }

        $leaf = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_link($leaf)) {
            throw new SandboxViolation("Refusing to write through a symbolic link: {$rel}");
        }

        $abs     = $this->physical($rel);
        $appReal = $this->physical($dir);
        if (!self::isInside($abs, $appReal)) {
            throw new SandboxViolation("Path resolves outside {$dir}/: {$rel}");
        }
        if (is_dir($abs)) {
            throw new SandboxViolation("Path is a directory, not a file: {$rel}");
        }

        return [$rel, $abs];
    }

    /**
     * True when $arg, read as a path relative to the root (or absolute),
     * points outside the project. Arguments that do not look like paths
     * return false.
     */
    public function pathEscapes(string $arg): bool
    {
        if (str_contains($arg, "\0")) {
            return true;
        }
        if (str_starts_with($arg, '~')) {
            return true;
        }

        $p = str_replace('\\', '/', $arg);
        if (str_starts_with($p, '/')) {
            $candidate = $p;
        } elseif (str_contains($p, '/') || $p === '..') {
            $candidate = $this->root . '/' . $p;
        } else {
            return false;
        }

        // Lexical normalisation of the absolute candidate.
        $segments = [];
        foreach (explode('/', $candidate) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        $normalised = '/' . implode('/', $segments);
        $rootFwd    = str_replace('\\', '/', $this->root);

        if (!self::isInside($normalised, $rootFwd, '/')) {
            return true;
        }

        // Existing paths must also stay inside once symbolic links are followed.
        if (file_exists($normalised) || is_link($normalised)) {
            $real = realpath($normalised);
            if ($real === false || !self::isInside($real, $this->root)) {
                return true;
            }
        }

        return false;
    }

    /** Relative display form of an absolute path inside the root. */
    public function relative(string $abs): string
    {
        if ($abs === $this->root) {
            return '';
        }
        $prefix = $this->root . DIRECTORY_SEPARATOR;
        return str_starts_with($abs, $prefix)
            ? str_replace(DIRECTORY_SEPARATOR, '/', substr($abs, strlen($prefix)))
            : $abs;
    }

    /**
     * True for .env files and anything inside a .git directory, in any case
     * and with trailing dots or spaces (".ENV", ".git./config").
     */
    public function isSecret(string $rel): bool
    {
        foreach (explode('/', str_replace('\\', '/', $rel)) as $segment) {
            if (self::isSecretName($segment)) {
                return true;
            }
        }
        return false;
    }

    /** True for a segment that looks like a Windows 8.3 short name (GIT~1). */
    public static function isShortName(string $segment): bool
    {
        return preg_match('/~\d/', $segment) === 1;
    }

    /**
     * True when a command argument, read as a path, names a secret (.env*,
     * .git, in any case or spelling) or uses a Windows short name. Used for
     * command arguments, which are not resolved through the sandbox.
     */
    public function argumentNamesSecret(string $arg): bool
    {
        foreach (preg_split('#[/\\\\]#', $arg) ?: [] as $segment) {
            if ($segment !== '' && (self::isSecretName($segment) || self::isShortName($segment))) {
                return true;
            }
        }
        return false;
    }

    /** True when a single file or directory name is a secret (.env*, .git). */
    public static function isSecretName(string $name): bool
    {
        $c = self::canonical(explode(':', $name, 2)[0]);
        return $c === '.git' || preg_match('/^\.env(\..*)?$/', $c) === 1;
    }

    /**
     * A name as a case-insensitive file system compares it: lower case,
     * without trailing dots and spaces.
     */
    public static function canonical(string $segment): string
    {
        return rtrim(strtolower($segment), ' .');
    }

    /**
     * Every segment of a relative path in canonical form (see canonical()), so protected
     * directories are matched the way case-insensitive file systems see them.
     */
    private static function canonicalPath(string $rel): string
    {
        return implode('/', array_map([self::class, 'canonical'], explode('/', $rel)));
    }

    /** Containment check with a trailing separator. */
    public static function isInside(string $path, string $dir, string $sep = DIRECTORY_SEPARATOR): bool
    {
        if ($path === $dir) {
            return true;
        }
        $dir = rtrim($dir, $sep);
        return str_starts_with($path, $dir . $sep);
    }

    /**
     * Walk the relative path from the root one component at a time,
     * following symbolic links and checking each target stays inside.
     *
     * @throws SandboxViolation
     */
    private function physical(string $rel): string
    {
        $current = $this->root;
        if ($rel === '') {
            return $current;
        }

        $parts = explode('/', $rel);
        foreach ($parts as $i => $part) {
            $next = $current . DIRECTORY_SEPARATOR . $part;

            if (is_link($next)) {
                $target = realpath($next);
                if ($target === false) {
                    throw new SandboxViolation("Path goes through a broken symbolic link: {$rel}");
                }
                if (!self::isInside($target, $this->root)) {
                    throw new SandboxViolation("Path goes through a symbolic link that points outside the project: {$rel}");
                }
                $current = $target;
                continue;
            }

            if (!file_exists($next)) {
                // Nothing below a missing component can exist yet.
                $rest = array_slice($parts, $i);
                return $current . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $rest);
            }

            $current = $next;
        }

        return $current;
    }
}
