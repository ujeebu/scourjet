<?php
namespace App\Lib\Net;

/**
 * The http, https, ftp and ftps stream wrappers while the network guard is on (NoNetwork::install):
 * a URL opened with file_get_contents, fopen, copy or file() is asked of the guard first. A local
 * one (a test's own server) is opened by PHP's own wrapper and read through this one; any other
 * is refused (NetworkRefused) before a connection is made. Registered as a URL wrapper, so
 * allow_url_fopen=0 still refuses them all.
 *
 * PHP's own wrapper fills $http_response_header in its caller's scope, which a wrapper in between
 * cannot: read a local response's headers with http_get_last_response_headers() (PHP 8.4).
 */
final class NoNetworkStream
{
    public const SCHEMES = ['http', 'https', 'ftp', 'ftps'];

    /** @var resource|null set by PHP: the context the caller passed */
    public $context;
    /** @var resource|null PHP's own stream, for a local URL */
    private $inner = null;

    public static function register(): void
    {
        foreach (self::SCHEMES as $scheme) {
            if (!in_array($scheme, stream_get_wrappers(), true)) { continue; }   // https without openssl
            stream_wrapper_unregister($scheme);
            stream_wrapper_register($scheme, self::class, STREAM_IS_URL);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $scheme = strtolower((string) parse_url($path, PHP_URL_SCHEME));
        NoNetwork::check($path, 'a stream (' . $scheme . '://)');
        // Local: PHP's own wrapper opens it, put back for this one open.
        stream_wrapper_restore($scheme);
        try {
            $inner = is_resource($this->context) ? fopen($path, $mode, false, $this->context) : fopen($path, $mode);
        } finally {
            stream_wrapper_unregister($scheme);
            stream_wrapper_register($scheme, self::class, STREAM_IS_URL);
        }
        if ($inner === false) { return false; }
        $this->inner = $inner;
        return true;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->inner, $count);
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->inner, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->inner);
    }

    public function stream_flush(): bool
    {
        return fflush($this->inner);
    }

    public function stream_close(): void
    {
        if (is_resource($this->inner)) { fclose($this->inner); }
        $this->inner = null;
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->inner);
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    /** @return resource|false */
    public function stream_cast(int $castAs)
    {
        return $this->inner ?? false;
    }

    /** PHP's own http wrapper answers no stat either: only the guard's question is added. @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        NoNetwork::check($path, 'a stream (' . strtolower((string) parse_url($path, PHP_URL_SCHEME)) . '://)');
        return false;
    }
}
