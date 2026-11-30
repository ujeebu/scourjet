<?php
namespace Taphra\Ai\Builder;

/**
 * Finds the project's own `taphra` CLI script.
 *
 * A project keeps its CLI either at the project root (`taphra`) or inside
 * the app directory (`app/taphra`). A directory named `taphra` (the
 * framework source in a monorepo checkout) is never mistaken for it.
 */
final class ProjectCli
{
    /** Candidate locations, relative to the project root, in lookup order. */
    public const CANDIDATES = ['taphra', 'app/taphra'];

    /** Absolute path of the CLI script, or null when the project has none. */
    public static function locate(string $projectRoot): ?string
    {
        foreach (self::CANDIDATES as $candidate) {
            $path = rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $candidate);
            if (is_file($path)) {
                return realpath($path) ?: $path;
            }
        }
        return null;
    }

    /**
     * Argument array and working directory for running a CLI command.
     *
     * The working directory is the folder that holds the script, so scripts
     * that load their bootstrap with a relative path keep working.
     *
     * @param  string[] $args
     * @return array{argv:string[], cwd:string}|null
     */
    public static function command(string $projectRoot, array $args): ?array
    {
        $script = self::locate($projectRoot);
        if ($script === null) {
            return null;
        }
        return [
            'argv' => array_merge([PHP_BINARY, $script], array_values($args)),
            'cwd'  => dirname($script),
        ];
    }
}
