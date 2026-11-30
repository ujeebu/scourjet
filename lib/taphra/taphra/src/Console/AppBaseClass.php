<?php
namespace Taphra\Console;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * The app's own base classes that generated code extends.
 *
 * A fresh skeleton ships AppController only. A generator whose output extends
 * AppRestController or AppHelper first calls the matching method here, which
 * writes that class once, in the app's namespace, when the app does not have
 * it yet. The file is named <Class>.php so Composer's PSR-4 rule for the app
 * loads it straight away (no dump-autoload needed).
 */
final class AppBaseClass
{
    /**
     * Make sure the app has AppRestController (app/Controllers).
     *
     * @return string|bool  the path written, true when the app already has the class, false when it could not be written
     */
    public static function restController(OutputInterface $output): string|bool
    {
        $dir = defined('APP_CTRL_PATH') ? APP_CTRL_PATH : APP_PATH . DIRECTORY_SEPARATOR . 'Controllers';
        $ns  = self::namespaceFor('Controllers');

        return self::ensure($dir, $ns, 'AppRestController', <<<PHP
use Taphra\Auth\JwtMiddleware;
use Taphra\RestController;

/**
 * Base class for the app's JSON API controllers. Put behaviour shared by every
 * endpoint here (common error responses, access to the JWT payload).
 */
class AppRestController extends RestController
{
    /**
     * The payload of the token Taphra\Auth\JwtMiddleware verified for this
     * request, or null when no token was verified (the route has no JWT
     * middleware). Never read \$_REQUEST['_jwt']: a client can send it.
     *
     * @return array<string, mixed>|null
     */
    protected function jwtPayload(): ?array
    {
        return JwtMiddleware::payload();
    }

    /** The 'sub' claim of the JWT payload (the user id), or null. */
    protected function jwtUserId(): mixed
    {
        return \$this->jwtPayload()['sub'] ?? null;
    }
}

PHP, $output);
    }

    /**
     * Make sure the app has its base view helper (AppHelper for an app in app/).
     *
     * @return string|bool  the path written, true when the app already has the class, false when it could not be written
     */
    public static function helper(string $class, OutputInterface $output): string|bool
    {
        $dir = APP_PATH . DIRECTORY_SEPARATOR . 'Helpers';
        $ns  = self::namespaceFor('Helpers');

        return self::ensure($dir, $ns, $class, <<<PHP
use Taphra\ViewHelper;

/**
 * Base class for the app's view helpers. A helper listed in a controller's
 * \$helpers is available in its views as a variable (UiHelper as \$ui).
 */
class {$class} extends ViewHelper
{
}

PHP, $output);
    }

    /**
     * The app's namespace for a folder under the app (App\Controllers for
     * 'Controllers'), or '' when APP_NAMESPACE is undefined or empty.
     */
    private static function namespaceFor(string $folder): string
    {
        $ns = defined('APP_NAMESPACE') ? (string) APP_NAMESPACE : '';
        return $ns !== '' ? $ns . '\\' . $folder : '';
    }

    /** @return string|bool */
    private static function ensure(string $dir, string $namespace, string $class, string $body, OutputInterface $output): string|bool
    {
        foreach (["$class.php", "$class.class.php"] as $file) {
            if (is_file($dir . DIRECTORY_SEPARATOR . $file)) {
                return true;
            }
        }
        if (class_exists($namespace !== '' ? $namespace . '\\' . $class : $class)) {
            return true;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $output->writeln("<error>Could not create: $dir</error>");
            return false;
        }
        $path   = $dir . DIRECTORY_SEPARATOR . "$class.php";
        $source = "<?php\n" . ($namespace !== '' ? "namespace $namespace;\n\n" : '') . $body;
        if (file_put_contents($path, $source) === false) {
            $output->writeln("<error>Could not write: $path</error>");
            return false;
        }
        $output->writeln("<info>Created the base class:</info> $path");
        return $path;
    }
}
