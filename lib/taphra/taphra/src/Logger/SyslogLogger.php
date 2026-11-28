<?php
namespace Taphra\Logger;

use Taphra\Config;
use Taphra\Logger;

/**
 * Syslog-backed logger.
 *
 * Writes structured JSON log entries via PHP's `syslog()`. Works out-of-the-box
 * in any container or Linux host where logs are forwarded to a centralized
 * collector (journald, rsyslog → Elasticsearch, Loki, Papertrail, Datadog, etc.)
 *
 * ## Configuration (app.yml)
 *
 *   logging:
 *     method: syslog
 *     syslog:
 *       ident:    myapp       # program name shown in syslog (default: 'taphra')
 *       facility: local0      # syslog facility (default: 'user')
 *
 * ## Supported facility strings
 *
 *   user, local0 … local7, daemon, syslog
 *
 * ## Docker / container usage
 *
 * In a container, syslog output is captured by the container runtime and
 * forwarded to whatever log driver is configured (`json-file`, `journald`,
 * `fluentd`, `awslogs`, etc.). No extra configuration is needed in the app.
 *
 * ## Monolog bridge (for advanced aggregation)
 *
 * Since Taphra implements PSR-3 via `Psr3FileLogger`, you can drop in
 * Monolog and route to any handler without changing app code:
 *
 *   // In bootstrap or a service provider:
 *   $monolog = new \Monolog\Logger('app');
 *   $monolog->pushHandler(new \Monolog\Handler\ElasticsearchHandler($client));
 *
 *   // Bind it to the container and use via PSR-3:
 *   $container->instance('logger', $monolog);
 *
 * Or extend `AbstractLogger` to write directly to any destination.
 */
class SyslogLogger extends AbstractLogger
{
    /** @var array<string, static>  Instances keyed by ident. */
    private static $instances = [];

    /** @var string  Program name shown in syslog (the `ident` argument). */
    private $ident;

    /** @var int  Syslog facility constant (e.g. LOG_USER, LOG_LOCAL0). */
    private $facility;

    /** @var bool  Whether openlog() has been called for this instance. */
    private $opened = false;

    /**
     * @param string $ident    Program identifier (shown in syslog output).
     * @param int    $facility Syslog facility constant.
     */
    private function __construct(string $ident, int $facility)
    {
        $this->ident    = $ident;
        $this->facility = $facility;
    }

    /**
     * Return (or create) the singleton SyslogLogger for a given ident.
     *
     * The ident defaults to the `app.logging.syslog.ident` config value,
     * falling back to `'taphra'`. The facility is resolved from
     * `app.logging.syslog.facility` (a string like `'user'` or `'local0'`).
     *
     * @param  string $logName  Used as the syslog ident when no config is set.
     * @return static
     */
    public static function &getInstance(string $logName = 'app'): self
    {
        $ident    = Config::get('app.logging.syslog.ident', $logName);
        $facStr   = Config::get('app.logging.syslog.facility', 'user');
        $facility = self::resolveFacility($facStr);

        $key = $ident . '.' . $facStr;
        if (empty(self::$instances[$key])) {
            self::$instances[$key] = new self($ident, $facility);
        }
        return self::$instances[$key];
    }

    /**
     * Write a log entry via syslog().
     *
     * Opens the syslog connection on first write (LOG_ODELAY | LOG_PID).
     * The `$this->type` property is set by `AbstractLogger::prepareLine()`
     * before `write()` is called, so priority mapping is accurate.
     *
     * @param  string $message  JSON-encoded log line from prepare().
     * @return bool
     */
    public function write(string $message): bool
    {
        if (!$this->opened) {
            openlog($this->ident, LOG_ODELAY | LOG_PID, $this->facility);
            $this->opened = true;
        }
        return syslog($this->toPriority($this->type), $message);
    }

    /**
     * Close the syslog connection on destruction.
     */
    public function __destruct()
    {
        if ($this->opened) {
            closelog();
        }
    }

    // ── Internal helpers ──────────────────────────────────────────────────────

    /**
     * Map a Taphra log type to a syslog priority constant.
     *
     * @param  string $type  One of Logger::TYPE_* constants.
     * @return int           LOG_ERR, LOG_WARNING, etc.
     */
    private function toPriority(string $type): int
    {
        switch ($type) {
            case Logger::TYPE_ERROR:   return LOG_ERR;
            case Logger::TYPE_WARNING: return LOG_WARNING;
            case Logger::TYPE_NOTICE:  return LOG_NOTICE;
            case Logger::TYPE_DEBUG:   return LOG_DEBUG;
            default:                   return LOG_INFO;   // TYPE_MESSAGE
        }
    }

    /**
     * Convert a facility name string to the corresponding PHP constant.
     *
     * @param  string $name  e.g. 'user', 'local0' … 'local7', 'daemon', 'syslog'
     * @return int
     */
    private static function resolveFacility(string $name): int
    {
        $map = [
            'user'   => LOG_USER,
            'daemon' => LOG_DAEMON,
            'syslog' => LOG_SYSLOG,
            'local0' => LOG_LOCAL0,
            'local1' => LOG_LOCAL1,
            'local2' => LOG_LOCAL2,
            'local3' => LOG_LOCAL3,
            'local4' => LOG_LOCAL4,
            'local5' => LOG_LOCAL5,
            'local6' => LOG_LOCAL6,
            'local7' => LOG_LOCAL7,
        ];
        return $map[strtolower($name)] ?? LOG_USER;
    }
}
