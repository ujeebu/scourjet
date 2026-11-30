<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

use PHPMailer\PHPMailer\PHPMailer as PHPMailerLib;
use Taphra\Queue\Queue;

/**
 * Fluent email builder wrapping PHPMailer 6.
 *
 * Configure once in `app/Config/app.yml` under the `email` key, then compose
 * and send:
 *
 *   $email = new Email();
 *   $email->to('alice@example.com', 'Alice')
 *         ->from('hello@example.com')
 *         ->subject('Welcome!')
 *         ->html('<h1>Hi Alice</h1>')
 *         ->send();
 *
 * ## Templates
 *
 *   // app/Views/Emails/welcome.tpl.php and welcome_text.tpl.php
 *   $email->htmlTemplate('welcome', ['name' => 'Alice'])
 *         ->textTemplate('welcome_text', ['name' => 'Alice'])
 *         ->send();
 *
 * ## Transport
 *
 *   $email->transport('smtp', [
 *       'host'     => 'smtp.example.com',
 *       'port'     => 587,
 *       'username' => 'user@example.com',
 *       'password' => 'secret',
 *       'secure'   => 'tls',
 *   ])->send();
 *
 * ## Queue
 *
 *   // Push to the queue.yml connection app.email.queueConnection (default:
 *   // "default"), channel app.email.queueName (default: "default").
 *   $email->to('bob@example.com')->subject('Hi')->html('<p>Hello</p>')->queue();
 *
 * The job holds the message as plain JSON data, signed with the app key
 * (APP_SECRET_KEY; without one queue() and the worker refuse); `queue:work`
 * rebuilds the email with Email::processQueue() and sends it. Attachments of
 * a queued email must be files in the attachments folder
 * (app.email.attachments_path, by default app/tmp/attachments).
 *
 * Every setter returns `$this` for method chaining.
 */
class Email extends TaphraObject
{
    /** @var int  PHPMailer debug level: 0=off, 1=client, 2=client+server. */
    public $debugMode = 0;

    /** @var PHPMailerLib  Underlying PHPMailer instance. */
    public $mailer = '';

    /** @var string  Content format: 'html', 'text', 'both', or 'unknown'. */
    public $format = 'unknown';

    /** @var string  Rendering source: 'content' (direct HTML/text) or 'template'. */
    public $renderFrom = 'content';

    /** @var array  Layout file names keyed by format. */
    public $layout = ['html' => '', 'text' => '', 'unknown' => ''];

    /** @var array  Template file names keyed by format. */
    public $template = ['html' => '', 'text' => '', 'unknown' => ''];

    /** @var array  Template variables keyed by format. */
    public $tplVars = ['html' => '', 'text' => '', 'unknown' => ''];

    /** @var array  Direct content variables keyed by format ('html', 'text'). */
    public $vars = ['html' => '', 'text' => ''];

    /** @var string  Rendered plain-text body. */
    public $text = '';

    /** @var string  Rendered HTML body. */
    public $html = '';

    /** @var array|false  Attachments as [name => path]. */
    public $attachments = false;

    /** @var string  Transport: 'mail', 'smtp', 'sendmail', or 'qmail'. */
    public $transport = 'mail';

    /** @var array  Transport-specific connection parameters. */
    public $transportParams = [];

    /** @var array|false  To addresses as [[email, name], ...]. */
    public $to = false;

    /** @var array|false  CC addresses as [[email, name], ...]. */
    public $cc = false;

    /** @var array|false  BCC addresses as [[email, name], ...]. */
    public $bcc = false;

    /** @var array|false  Reply-To addresses as [[email, name], ...]. */
    public $replyTo = false;

    /** @var string  Sender email address. */
    public $from = '';

    /** @var string  Sender display name. */
    public $fromName = '';

    /** @var string  MIME encoding: '8bit', '7bit', 'binary', 'base64', 'quoted-printable'. */
    public $encoding = '8bit';

    /** @var string  MIME character set. */
    public $charSet = 'UTF-8';

    /** @var string  Email subject line. */
    public $subject = '';

    /** @var array  Raw config array (from app.yml or constructor argument). */
    public $config = [];

    /** @var string  Theme name (appended to template/layout paths when set). */
    public $theme = '';

    /** @var bool  Keep the SMTP connection alive across multiple sends. */
    public $keepAlive = false;

    /** @var array  Additional custom headers as [name => value]. */
    public $headers = [];

    /** Version of the data queue() pushes; processQueue() refuses any other. */
    public const QUEUE_PAYLOAD_VERSION = 1;

    private const QUEUE_JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** The app key that signs queued emails ('' when the app has none: queueing is refused). */
    private static function queueKey(): string
    {
        $key = Config::get('app.key', '');
        return is_string($key) ? $key : '';
    }

    private const NO_KEY = 'the app has no key (app.key) to sign queued emails with. '
        . 'Set APP_SECRET_KEY in .env (php taphra key:generate writes a random one).';

    /**
     * The folder a queued email may attach files from: app.email.attachments_path
     * (relative to the app folder, or absolute), by default app/tmp/attachments.
     * It must be a folder inside the app (APP_PATH), not the app folder itself.
     */
    public static function attachmentsFolder(): string
    {
        $app        = defined('APP_PATH') ? rtrim((string) APP_PATH, '/\\') : '';
        $configured = Config::get('app.email.attachments_path', '');
        if (!is_string($configured) || $configured === '') {
            $tmp = defined('APP_TMP_PATH') ? rtrim((string) APP_TMP_PATH, '/\\') : $app . DIRECTORY_SEPARATOR . 'tmp';
            return $tmp . DIRECTORY_SEPARATOR . 'attachments';
        }
        if (preg_match('#^([/\\\\]|[A-Za-z]:[/\\\\])#', $configured)) {
            return $configured;
        }
        return $app . DIRECTORY_SEPARATOR . $configured;
    }

    /**
     * HMAC-SHA256 of a queued payload, keyed by app.key (domain-separated for
     * the email queue), so processQueue() only sends what queue() pushed.
     * '' when the app has no key.
     */
    private static function signQueuePayload(string $payload): string
    {
        $key = self::queueKey();
        return $key === '' ? '' : hash_hmac('sha256', $payload, 'taphra-email-queue|' . $key);
    }

    /**
     * Template var names a queued email may not use: View::render() keeps its
     * own state in these local variables (the file it includes, the output
     * mode), and every template var becomes a local variable there.
     */
    private const RESERVED_TEMPLATE_VARS = ['this', 'GLOBALS', 'viewFile', 'params', 'return', 'globalScope'];

    // ── Lifecycle ─────────────────────────────────────────────────────────────

    /**
     * Initialise the mailer from app.yml or a supplied config array.
     *
     * @param array|false $config Email config array, or false to load from app.yml.
     */
    public function __construct(array|bool $config = false)
    {
        if (!$config) {
            $config = Config::get('app.email');
            if (is_array($config) && !empty($config)) {
                $this->config($config);
            }
        }

        $this->mailer = new PHPMailerLib();

        if (!isset($this->config['transport'])) {
            $this->transport('mail');
        } else {
            $t               = $this->config['transport'];
            $transportParams = isset($this->config[$t]) ? $this->config[$t] : false;
            $this->transport($t, $transportParams);
        }
    }

    // ── Actions ───────────────────────────────────────────────────────────────

    /**
     * Render and send the email.
     *
     * @return true|string  True on success; PHPMailer error string on failure.
     */
    public function send()
    {
        $this->prepareForSend();

        if ($this->mailer->send()) {
            return true;
        }

        return $this->mailer->ErrorInfo;
    }

    /**
     * Push the email to the queue for background delivery.
     *
     * The job carries the message as plain data (see toQueuePayload()), never
     * a PHP object. The connection is a named connection of queue.yml
     * (`app.email.queueConnection` in app.yml, `default` when not set) and
     * the channel is `app.email.queueName` (`default` when not set), which a
     * plain `php taphra queue:work` processes. The worker calls
     * `Email::processQueue()`, which rebuilds the email and sends it with the
     * worker's own transport settings (app.yml), not the ones set here.
     *
     * @param  string|null $queueName   Channel; null reads `app.email.queueName`.
     * @param  string|null $connection  queue.yml connection; null reads `app.email.queueConnection`.
     * @return mixed                    Queue driver push() return value (usually the job ID).
     * @throws TaphraException  When the app has no key, an attachment is not a
     *                          file in the attachments folder, or the email
     *                          cannot be written as JSON.
     */
    public function queue(?string $queueName = null, ?string $connection = null)
    {
        if (self::queueKey() === '') {
            throw new TaphraException('Email::queue(): ' . self::NO_KEY);
        }
        try {
            $data = json_encode($this->toQueuePayload(), self::QUEUE_JSON_FLAGS);
        } catch (\JsonException $e) {
            throw new TaphraException(
                'Email::queue(): the email cannot be written as JSON (template vars must be strings, '
                . 'numbers, booleans, null or arrays of those): ' . $e->getMessage()
            );
        }
        $job = [
            'name'   => 'send_email',
            'type'   => 'job',
            'class'  => self::class,
            'method' => 'processQueue',
            // The data as JSON text, signed with the app key: the worker sends
            // only what this app queued.
            'params' => [$data, self::signQueuePayload($data)],
        ];
        $json = json_encode($job, self::QUEUE_JSON_FLAGS);

        $queueName  = $queueName ?? ((string) Config::get('app.email.queueName') ?: 'default');
        $connection = $connection ?? ((string) Config::get('app.email.queueConnection') ?: 'default');

        return Queue::connection($connection)->push($queueName, $json);
    }

    /**
     * Rebuild and send an email pushed by queue().
     *
     * Called by `queue:work` when processing an email job from the queue.
     * Anyone who can write to the queue backend could put a job there, so
     * the payload must carry the signature queue() made with the app key
     * (app.key; without one every payload is refused), and every payload is
     * checked as untrusted input (see fromQueuePayload()).
     *
     * @param  array|string $payload    The data of toQueuePayload(), or that data as JSON.
     * @param  string       $signature  The signature queue() added.
     * @return bool                     True once the email is sent.
     * @throws TaphraException  When the payload is refused or the email cannot be sent.
     */
    public static function processQueue(array|string $payload, string $signature = ''): bool
    {
        if (self::queueKey() === '') {
            throw new TaphraException('Queued email refused: ' . self::NO_KEY);
        }
        try {
            $signed = is_string($payload) ? $payload : json_encode($payload, self::QUEUE_JSON_FLAGS);
        } catch (\JsonException $e) {
            $signed = '';
        }
        if (!hash_equals(self::signQueuePayload($signed), $signature)) {
            throw new TaphraException('Queued email refused: the payload has no valid signature (app.key).');
        }
        $email  = self::fromQueuePayload($payload);
        $result = $email->send();
        if ($result !== true) {
            throw new TaphraException('Email::processQueue(): the email could not be sent: ' . $result);
        }
        return true;
    }

    /**
     * The email as plain data for the queue: what queue() pushes.
     *
     * Holds the recipients (to, cc, bcc, replyTo, each as email and name),
     * from, subject, the headers, the theme and the attachments (the real
     * path of each file, which must be in the attachments folder, see
     * attachmentsFolder(), and its name). It holds
     * either the html and text bodies, with their `{{ name }}` placeholders
     * already filled in, or the template and layout names and vars of each
     * format to render. Template vars travel as JSON: use strings, numbers,
     * booleans, null and arrays, as objects arrive as arrays.
     *
     * @return array
     * @throws TaphraException  When an attachment is not a file in the attachments folder.
     */
    public function toQueuePayload(): array
    {
        $payload = [
            'version'     => self::QUEUE_PAYLOAD_VERSION,
            'from'        => ['email' => (string) $this->from, 'name' => (string) $this->fromName],
            'to'          => self::addressesForQueue($this->to),
            'cc'          => self::addressesForQueue($this->cc),
            'bcc'         => self::addressesForQueue($this->bcc),
            'replyTo'     => self::addressesForQueue($this->replyTo),
            'subject'     => (string) $this->subject,
            'headers'     => [],
            'theme'       => (string) $this->theme,
            'attachments' => [],
        ];

        foreach ($this->headers as $name => $value) {
            $payload['headers'][] = ['name' => (string) $name, 'value' => (string) $value];
        }

        foreach (is_array($this->attachments) ? $this->attachments : [] as $name => $path) {
            $real = self::attachmentRealPath((string) $path, false);
            $payload['attachments'][] = [
                'path' => $real,
                // attach() without a name keys the file by its path.
                'name' => (string) $name === (string) $path ? basename($real) : (string) $name,
            ];
        }

        if ($this->renderFrom === 'template') {
            $formats = $this->format === 'both' ? ['html', 'text'] : [$this->format === 'unknown' ? 'html' : $this->format];
            $payload['templates'] = [];
            foreach ($formats as $f) {
                $vars = $this->getValueForFormat($this->tplVars, $f);
                self::assertTemplateVarNames(is_array($vars) ? $vars : []);
                $payload['templates'][$f] = [
                    'template' => (string) $this->getValueForFormat($this->template, $f),
                    'layout'   => (string) $this->getValueForFormat($this->layout, $f),
                    'vars'     => is_array($vars) ? $vars : null,
                ];
            }
        } else {
            $payload['html'] = $this->html !== '' ? $this->injectHtmlVars($this->html, $this->vars['html']) : '';
            $payload['text'] = $this->text !== '' ? (string) $this->injectVars($this->text, $this->vars['text']) : '';
        }

        return $payload;
    }

    /**
     * Build an email from queue data (see toQueuePayload()), without sending it.
     *
     * The data comes from the queue, so it is checked as untrusted input:
     * template, layout and theme names go through the same check as the
     * setters (no name may leave the app's email folders), template vars may
     * not use the names the view renderer uses itself, headers go through
     * header() (no line breaks), and each attachment must be an absolute path
     * to a real file in the attachments folder (see attachmentsFolder()), with
     * no `..` part, no symbolic link that leads outside and no .env name. Any
     * other shape is refused. The
     * transport comes from app.yml, as for `new Email()`.
     *
     * @param  array|string $payload  The data, or that data as JSON.
     * @return self
     * @throws TaphraException  When the payload is refused.
     */
    public static function fromQueuePayload(array|string $payload): self
    {
        if (is_string($payload)) {
            try {
                $payload = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new TaphraException('Queued email refused: the payload is not JSON.');
            }
            if (!is_array($payload)) {
                throw new TaphraException('Queued email refused: the payload is not a JSON object.');
            }
        }

        if (($payload['version'] ?? null) !== self::QUEUE_PAYLOAD_VERSION) {
            throw new TaphraException('Queued email refused: unsupported payload version.');
        }
        $common = ['version', 'from', 'to', 'cc', 'bcc', 'replyTo', 'subject', 'headers', 'theme', 'attachments'];
        if (array_key_exists('templates', $payload)) {
            self::queueEntry($payload, array_merge($common, ['templates']), 'the payload');
        } else {
            self::queueEntry($payload, array_merge($common, ['html', 'text']), 'the payload');
        }

        $email = new self();

        $from = self::queueEntry($payload['from'], ['email', 'name'], 'from');
        $email->from(self::queueLine($from['email'], 'from.email'), self::queueLine($from['name'], 'from.name'));

        foreach (['to', 'cc', 'bcc', 'replyTo'] as $key) {
            foreach (self::queueList($payload[$key], $key) as $r) {
                $r       = self::queueEntry($r, ['email', 'name'], $key);
                $address = self::queueLine($r['email'], "{$key}.email");
                if ($address === '') {
                    throw new TaphraException("Queued email refused: an empty address in {$key}.");
                }
                $email->$key($address, self::queueLine($r['name'], "{$key}.name"));
            }
        }

        $email->subject(self::queueString($payload['subject'], 'subject'));

        foreach (self::queueList($payload['headers'], 'headers') as $h) {
            $h = self::queueEntry($h, ['name', 'value'], 'headers');
            $email->header(self::queueString($h['name'], 'headers.name'), self::queueString($h['value'], 'headers.value'));
        }

        $email->theme(self::queueString($payload['theme'], 'theme'));

        foreach (self::queueList($payload['attachments'], 'attachments') as $a) {
            $a    = self::queueEntry($a, ['path', 'name'], 'attachments');
            $real = self::attachmentRealPath(self::queueString($a['path'], 'attachments.path'), true);
            $name = self::queueLine($a['name'], 'attachments.name');
            $email->attach($real, $name !== '' ? $name : basename($real));
        }

        if (array_key_exists('templates', $payload)) {
            $templates = $payload['templates'];
            if (!is_array($templates) || $templates === [] || array_diff(array_keys($templates), ['html', 'text'])) {
                throw new TaphraException('Queued email refused: templates must be keyed by html and/or text.');
            }
            foreach (['html', 'text'] as $f) {
                if (!array_key_exists($f, $templates)) {
                    continue;
                }
                $t    = self::queueEntry($templates[$f], ['template', 'layout', 'vars'], "templates.{$f}");
                $vars = $t['vars'];
                if ($vars !== null && !is_array($vars)) {
                    throw new TaphraException("Queued email refused: templates.{$f}.vars must be an object or null.");
                }
                self::assertTemplateVarNames($vars ?? []);
                $name   = self::queueString($t['template'], "templates.{$f}.template");
                $layout = self::queueString($t['layout'], "templates.{$f}.layout");
                if ($f === 'html') {
                    $email->htmlTemplate($name, $vars ?? false)->htmlLayout($layout);
                } else {
                    $email->textTemplate($name, $vars ?? false)->textLayout($layout);
                }
            }
        } else {
            $html = self::queueString($payload['html'], 'html');
            $text = self::queueString($payload['text'], 'text');
            if ($html !== '') {
                $email->html($html);
            }
            if ($text !== '') {
                $email->text($text);
            }
        }

        return $email;
    }

    // ── Addressing ────────────────────────────────────────────────────────────

    /**
     * Add a recipient.
     *
     * @param  string $to    Recipient email address.
     * @param  string $name  Recipient display name (optional).
     * @return static
     */
    public function &to(string $to, string $name = ''): self
    {
        if (!is_array($this->to)) {
            $this->to = [];
        }
        $this->to[] = [$to, $name];
        return $this;
    }

    /**
     * Clear all To recipients.
     *
     * @return static
     */
    public function &clearTo(): self
    {
        $this->to = [];
        $this->mailer->ClearAddresses();
        return $this;
    }

    /**
     * Set the sender address and optional display name.
     *
     * @param  string $from  Sender email address.
     * @param  string $name  Sender display name.
     * @return static
     */
    public function &from(string $from, string $name = ''): self
    {
        $this->from     = $from;
        $this->fromName = $name;
        return $this;
    }

    /**
     * Add a CC recipient.
     *
     * @param  string $cc    CC email address.
     * @param  string $name  Display name.
     * @return static
     */
    public function &cc(string $cc, string $name = ''): self
    {
        if (!is_array($this->cc)) {
            $this->cc = [];
        }
        $this->cc[] = [$cc, $name];
        return $this;
    }

    /**
     * Clear all CC recipients.
     *
     * @return static
     */
    public function &clearCc(): self
    {
        $this->cc = [];
        $this->mailer->clearCCs();
        return $this;
    }

    /**
     * Add a BCC recipient.
     *
     * @param  string $bcc   BCC email address.
     * @param  string $name  Display name.
     * @return static
     */
    public function &bcc(string $bcc, string $name = ''): self
    {
        if (!is_array($this->bcc)) {
            $this->bcc = [];
        }
        $this->bcc[] = [$bcc, $name];
        return $this;
    }

    /**
     * Clear all BCC recipients.
     *
     * @return static
     */
    public function &clearBcc(): self
    {
        $this->bcc = [];
        $this->mailer->clearBCCs();
        return $this;
    }

    /**
     * Add a Reply-To address.
     *
     * @param  string $replyTo  Reply-To email address.
     * @param  string $name     Display name.
     * @return static
     */
    public function &replyTo(string $replyTo, string $name = ''): self
    {
        if (!is_array($this->replyTo)) {
            $this->replyTo = [];
        }
        $this->replyTo[] = [$replyTo, $name];
        return $this;
    }

    /**
     * Clear all Reply-To addresses.
     *
     * @return static
     */
    public function &clearReplyTo(): self
    {
        $this->replyTo = [];
        $this->mailer->clearReplyTos();
        return $this;
    }

    // ── Subject / content ─────────────────────────────────────────────────────

    /**
     * Set the email subject line.
     *
     * @param  string $subject
     * @return static
     */
    public function &subject(string $subject): self
    {
        $this->subject = $subject;
        return $this;
    }

    /**
     * Set the plain-text body directly.
     *
     * The body is plain text, never run as PHP. `{{ name }}` placeholders
     * are replaced with the matching entry of $vars.
     *
     * @param  string      $text  Plain-text body content.
     * @param  array|false $vars  Values for `{{ name }}` placeholders.
     * @return static
     */
    public function &text(string $text, $vars = false): self
    {
        $this->renderFrom  = 'content';
        $this->text        = $text;
        $this->vars['text'] = $vars;
        return $this;
    }

    /**
     * Set the HTML body directly.
     *
     * The body is never run as PHP. `{{ name }}` placeholders are replaced
     * with the HTML-escaped entry of $vars (a SafeString value is inserted
     * as is). Escape any other untrusted text you concatenate into $html.
     *
     * @param  string      $html  HTML body content.
     * @param  array|false $vars  Values for `{{ name }}` placeholders.
     * @return static
     */
    public function &html(string $html, $vars = false): self
    {
        $this->renderFrom  = 'content';
        $this->html        = $html;
        $this->vars['html'] = $vars;
        return $this;
    }

    // ── Templates ─────────────────────────────────────────────────────────────

    /**
     * Set the template for the current format.
     *
     * Use `htmlTemplate()` / `textTemplate()` to target a specific format
     * explicitly. This method uses the current value of `$this->format`.
     *
     * @param  string      $template  Template file name (without extension).
     * @param  array|false $vars      Variables to pass to the template.
     * @return static
     */
    public function &template(string $template, $vars = false): self
    {
        self::assertTemplateName($template);
        $this->renderFrom               = 'template';
        $this->template[$this->format]  = $template;
        $this->tplVars[$this->format]   = $vars;
        return $this;
    }

    /**
     * Set the HTML body template.
     *
     * Automatically upgrades the format to 'both' when a text template was
     * already set.
     *
     * @param  string      $template  Template file name (without extension).
     * @param  array|false $vars      Variables to pass to the template.
     * @return static
     */
    public function &htmlTemplate(string $template, $vars = false): self
    {
        self::assertTemplateName($template);
        if ($this->format === 'unknown') {
            $this->format = 'html';
        } elseif ($this->format === 'text') {
            $this->format = 'both';
        }

        $this->renderFrom         = 'template';
        $this->template['html']   = $template;
        $this->tplVars['html']    = $vars;
        return $this;
    }

    /**
     * Set the plain-text body template.
     *
     * Automatically upgrades the format to 'both' when an HTML template was
     * already set.
     *
     * @param  string      $template  Template file name (without extension).
     * @param  array|false $vars      Variables to pass to the template.
     * @return static
     */
    public function &textTemplate(string $template, $vars = false): self
    {
        self::assertTemplateName($template);
        if ($this->format === 'unknown') {
            $this->format = 'text';
        } elseif ($this->format === 'html') {
            $this->format = 'both';
        }

        $this->renderFrom        = 'template';
        $this->template['text']  = $template;
        $this->tplVars['text']   = $vars;
        return $this;
    }

    /**
     * Set the layout for the current format.
     *
     * @param  string $layout  Layout file name (without extension).
     * @return static
     */
    public function &layout(string $layout): self
    {
        self::assertTemplateName($layout);
        $this->layout[$this->format] = $layout;
        return $this;
    }

    /**
     * Set the HTML layout.
     *
     * @param  string $layout  Layout file name (without extension).
     * @return static
     */
    public function &htmlLayout(string $layout): self
    {
        self::assertTemplateName($layout);
        if ($this->format === 'unknown') {
            $this->format = 'html';
        } elseif ($this->format === 'text') {
            $this->format = 'both';
        }
        $this->layout['html'] = $layout;
        return $this;
    }

    /**
     * Set the plain-text layout.
     *
     * @param  string $layout  Layout file name (without extension).
     * @return static
     */
    public function &textLayout(string $layout): self
    {
        self::assertTemplateName($layout);
        if ($this->format === 'unknown') {
            $this->format = 'text';
        } elseif ($this->format === 'html') {
            $this->format = 'both';
        }
        $this->layout['text'] = $layout;
        return $this;
    }

    // ── Transport / encoding ──────────────────────────────────────────────────

    /**
     * Set the mail transport and its connection parameters.
     *
     * @param  string      $transport  'mail', 'smtp', 'sendmail', or 'qmail'.
     * @param  array|false $params     Transport-specific settings (required for smtp).
     * @return static
     * @throws TaphraException  When smtp is selected without a host.
     */
    public function &transport(string $transport, $params = false): self
    {
        $this->transport = $transport;
        if (!$params && isset($this->transportParams[$transport])) {
            $params = $this->transportParams[$transport];
        }

        switch ($transport) {
            case 'smtp':
                if (empty($params)) {
                    throw new TaphraException('SMTP needs parameters provided');
                }
                $this->mailer->isSMTP();
                if (!isset($params['host'])) {
                    throw new TaphraException(
                        'SMTP config: no host entry found in yml file under smtp section'
                    );
                }
                $this->mailer->Host = $params['host'];
                if (isset($params['username']) && isset($params['password'])) {
                    $this->mailer->SMTPAuth = true;
                    $this->mailer->Username = $params['username'];
                    $this->mailer->Password = $params['password'];
                }
                if (isset($params['port'])) {
                    $this->mailer->Port = $params['port'];
                }
                if (isset($params['secure'])) {
                    $this->mailer->SMTPSecure = $params['secure'];
                }
                break;

            case 'mail':
                $this->mailer->isMail();
                break;

            case 'qmail':
                $this->mailer->isQmail();
                break;

            case 'sendmail':
                $this->mailer->isSendmail();
                if ($params) {
                    $this->mailer->Sendmail = $params;
                }
                break;
        }

        return $this;
    }

    /**
     * Set the MIME character set (default UTF-8).
     *
     * @param  string $charSet  MIME charset, e.g. 'UTF-8'.
     * @return static
     */
    public function &charSet(string $charSet): self
    {
        $this->charSet = $charSet;
        return $this;
    }

    /**
     * Set the MIME transfer encoding.
     *
     * @param  string $encoding  '8bit', '7bit', 'binary', 'base64', or 'quoted-printable'.
     * @return static
     */
    public function &encoding(string $encoding): self
    {
        $this->encoding = $encoding;
        return $this;
    }

    // ── Attachments / headers / options ───────────────────────────────────────

    /**
     * Attach a file to the email.
     *
     * @param  string $attachment  Absolute filesystem path to the file.
     * @param  string $name        Attachment filename shown to the recipient.
     * @return static
     */
    public function &attach(string $attachment, string $name = ''): self
    {
        if (!is_array($this->attachments)) {
            $this->attachments = [];
        }
        if ($name) {
            $this->attachments[$name] = $attachment;
        } else {
            $this->attachments[$attachment] = $attachment;
        }
        return $this;
    }

    /**
     * Remove all attachments.
     *
     * @return static
     */
    public function &clearAttachments(): self
    {
        $this->attachments = [];
        $this->mailer->clearAttachments();
        return $this;
    }

    /**
     * Add a custom email header.
     *
     * @param  string $header  Header name (e.g. 'X-Mailer').
     * @param  string $value   Header value.
     * @return static
     */
    public function &header(string $header, string $value): self
    {
        if (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $header)) {
            throw new TaphraException('Email header name is not valid: ' . json_encode($header));
        }
        if (preg_match('/[\r\n\0]/', $value)) {
            throw new TaphraException('Email header value must not contain line breaks: ' . $header);
        }
        $this->headers[$header] = $value;
        return $this;
    }

    /**
     * Set the active theme name.
     *
     * When set, template and layout file paths are suffixed with the theme name.
     *
     * @param  string $theme
     * @return static
     */
    public function &theme(string $theme): self
    {
        self::assertTemplateName($theme);
        $this->theme = $theme;
        return $this;
    }

    /**
     * Enable persistent SMTP keep-alive across multiple sends.
     *
     * Only relevant when transport is 'smtp'.
     *
     * @param  bool $bool  True to keep the connection open.
     * @return static
     */
    public function &keepAlive(bool $bool): self
    {
        $this->keepAlive = $bool;
        return $this;
    }

    /**
     * Apply a config array to this instance.
     *
     * @param  array $config  Config array (same shape as app.yml `email:` block).
     * @return static
     */
    public function &config(array $config): self
    {
        $this->config = $config;
        return $this;
    }

    /**
     * Return the underlying PHPMailer instance for advanced customisation.
     *
     * @return PHPMailerLib
     */
    public function getMailer(): PHPMailerLib
    {
        return $this->mailer;
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    /**
     * Reject a template, layout or theme name that could point outside the
     * app's own view folders. Names are relative paths such as `welcome` or
     * `auth/reset`: letters, digits, `_`, `-`, `.` and `/` between parts.
     * Never build a template name from user input.
     *
     * @throws TaphraException  When the name is not a plain relative path.
     */
    protected static function assertTemplateName(string $name): void
    {
        if ($name === '') {
            return;
        }
        if (!preg_match('#^[A-Za-z0-9_][A-Za-z0-9_.-]*(/[A-Za-z0-9_][A-Za-z0-9_.-]*)*$#', $name)
            || preg_match('#(^|/)\.\.(/|$)#', $name)
            || strpos($name, '..') !== false) {
            throw new TaphraException('Email template name is not a plain relative path: ' . json_encode($name));
        }
    }

    /**
     * Reject template vars of a queued email whose names would replace the
     * view renderer's own variables (see RESERVED_TEMPLATE_VARS).
     *
     * @throws TaphraException
     */
    protected static function assertTemplateVarNames(array $vars): void
    {
        foreach (array_keys($vars) as $key) {
            if (in_array((string) $key, self::RESERVED_TEMPLATE_VARS, true)) {
                throw new TaphraException('Queued email refused: template var name ' . json_encode((string) $key) . ' is reserved.');
            }
        }
    }

    /**
     * The real path of an attachment of a queued email, or an exception.
     *
     * The file must exist, be a regular file and, once every symbolic link is
     * resolved, sit in the attachments folder (attachmentsFolder(), a folder
     * inside the app). A path with a `..` part or a line break and a file
     * named .env (or .env.*) are refused outright. queue() resolves the paths
     * it is given (a relative path is read from the current folder); the
     * worker only accepts absolute paths.
     *
     * @param  string $path             Path as given to attach(), or as read from the queue.
     * @param  bool   $requireAbsolute  True for a path read from the queue.
     * @return string                   The real path.
     * @throws TaphraException  When the path is refused.
     */
    protected static function attachmentRealPath(string $path, bool $requireAbsolute): string
    {
        $shown = json_encode(substr($path, 0, 200), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($path === '' || preg_match('/[\0\r\n]/', $path)) {
            throw new TaphraException('Email attachment refused: the path is empty or has a line break.');
        }
        if (preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path)) {
            throw new TaphraException("Email attachment refused: the path {$shown} has a '..' part.");
        }
        if ($requireAbsolute && !preg_match('#^([/\\\\]|[A-Za-z]:[/\\\\])#', $path)) {
            throw new TaphraException("Email attachment refused: the path {$shown} is not absolute.");
        }
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw new TaphraException("Email attachment refused: {$shown} is not a file.");
        }
        if (preg_match('/^\.env(\.|$)/', basename($real))) {
            throw new TaphraException("Email attachment refused: {$shown} is an environment file.");
        }
        $folder = realpath(self::attachmentsFolder());
        $app    = defined('APP_PATH') ? realpath((string) APP_PATH) : false;
        $app    = $app === false ? '' : rtrim($app, '/\\');
        $shownFolder = json_encode(self::attachmentsFolder(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        // A filesystem root (an app copied to /) would allow every file.
        if ($folder === false || !is_dir($folder) || $app === '' || preg_match('#^[A-Za-z]:$#', $app)
            || strncmp($folder, $app . DIRECTORY_SEPARATOR, strlen($app) + 1) !== 0) {
            throw new TaphraException(
                "Email attachment refused: the attachments folder {$shownFolder} does not exist or is not a folder inside the app. "
                . 'Create it, or set app.email.attachments_path in app.yml to a folder inside the app.'
            );
        }
        if (strncmp($real, $folder . DIRECTORY_SEPARATOR, strlen($folder) + 1) === 0) {
            return $real;
        }
        throw new TaphraException(
            "Email attachment refused: {$shown} is not inside the attachments folder {$shownFolder}. "
            . 'A queued email can only attach files from that folder (app.email.attachments_path in app.yml).'
        );
    }

    /** @return array  $value when it is an object with exactly $keys, else an exception. */
    private static function queueEntry(mixed $value, array $keys, string $where): array
    {
        if (!is_array($value)) {
            throw new TaphraException("Queued email refused: {$where} must be an object.");
        }
        $got = array_map('strval', array_keys($value));
        sort($got);
        sort($keys);
        if ($got !== $keys) {
            throw new TaphraException("Queued email refused: {$where} must have exactly the keys " . implode(', ', $keys) . '.');
        }
        return $value;
    }

    /** @return array  $value when it is a list, else an exception. */
    private static function queueList(mixed $value, string $where): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new TaphraException("Queued email refused: {$where} must be a list.");
        }
        return $value;
    }

    /** $value when it is a string, else an exception. */
    private static function queueString(mixed $value, string $where): string
    {
        if (!is_string($value)) {
            throw new TaphraException("Queued email refused: {$where} must be a string.");
        }
        return $value;
    }

    /** $value when it is a string with no line break (an address, a name), else an exception. */
    private static function queueLine(mixed $value, string $where): string
    {
        $value = self::queueString($value, $where);
        if (preg_match('/[\r\n\0]/', $value)) {
            throw new TaphraException("Queued email refused: {$where} has a line break.");
        }
        return $value;
    }

    /**
     * Recipients as queue data: a list of ['email' => ..., 'name' => ...].
     *
     * @param  array|false $list  [[email, name], ...] as kept by to(), cc(), ...
     * @return array
     */
    private static function addressesForQueue(array|bool $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $r) {
            $out[] = ['email' => (string) ($r[0] ?? ''), 'name' => (string) ($r[1] ?? '')];
        }
        return $out;
    }

    /**
     * Populate the PHPMailer instance with all addresses, headers, and body.
     *
     * Called by `send()` immediately before `$this->mailer->send()`.
     */
    protected function prepareForSend(): void
    {
        $this->render();

        $this->mailer->Subject  = $this->subject;
        $this->mailer->From     = $this->from;
        $this->mailer->FromName = $this->fromName;

        if (!empty($this->to)) {
            foreach ($this->to as $r) {
                $this->mailer->addAddress($r[0], $r[1]);
            }
        }

        if (!empty($this->cc)) {
            foreach ($this->cc as $r) {
                $this->mailer->addCC($r[0], $r[1]);
            }
        }

        if (!empty($this->bcc)) {
            foreach ($this->bcc as $r) {
                $this->mailer->addBCC($r[0], $r[1]);
            }
        }

        if (!empty($this->replyTo)) {
            foreach ($this->replyTo as $r) {
                $this->mailer->addReplyTo($r[0], $r[1]);
            }
        }

        if (!empty($this->attachments)) {
            foreach ($this->attachments as $name => $path) {
                $this->mailer->addAttachment($path, $name);
            }
        }

        if (!empty($this->headers)) {
            foreach ($this->headers as $h => $val) {
                $this->mailer->addCustomHeader($h, $val);
            }
        }

        $this->mailer->SMTPKeepAlive = $this->keepAlive;
        $this->mailer->SMTPDebug     = $this->debugMode;
    }

    /**
     * Render the email body, building `$this->html` and/or `$this->text`.
     *
     * For template-based rendering, a temporary `Controller` renders each
     * format via `emailRender()` using the configured template and layout.
     *
     * For content-based rendering, `{{ name }}` placeholders are replaced by
     * `injectVars()` when vars were supplied (the content is never run as PHP).
     *
     * After rendering, `msgHTML()` is called with `$this->html` so PHPMailer
     * can parse `<img src="...">` tags. Pass a `$basedir` to `msgHTML()`'s
     * second parameter to auto-embed images at relative paths as inline
     * attachments; the current implementation always sends as linked URLs.
     */
    protected function render(): void
    {
        if ($this->renderFrom === 'template') {
            if ($this->format === 'unknown') {
                $this->format = 'html';
            }

            $formats = $this->format === 'both' ? ['html', 'text'] : [$this->format];

            $controller         = new Controller();
            $controller->name   = '';
            $controller->action = '';
            $controller->layout = 'defaultemail';
            $controller->helpers = '';

            foreach ($formats as $f) {
                $this->template[$f] = $this->getValueForFormat($this->template, $f);
                $this->layout[$f]   = $this->getValueForFormat($this->layout, $f);
                $this->tplVars[$f]  = $this->getValueForFormat($this->tplVars, $f);

                $content = $controller->emailRender(
                    $this->template[$f],
                    $this->layout[$f],
                    $this->tplVars[$f],
                    false
                );

                if ($f === 'html') {
                    $this->html = $content;
                } else {
                    $this->text = $content;
                }
            }
        } else {
            if ($this->html && $this->text) {
                $this->format = 'both';
                $this->html   = (string) $this->injectHtmlVars($this->html, $this->vars['html']);
                $this->text   = (string) $this->injectVars($this->text, $this->vars['text']);
            } elseif ($this->html) {
                $this->format = 'html';
                $this->html   = (string) $this->injectHtmlVars($this->html, $this->vars['html']);
            } else {
                $this->format = 'text';
                $this->text   = (string) $this->injectVars($this->text, $this->vars['text']);
            }
        }

        // Configure PHPMailer body; AltBody falls back to a plain-text strip when
        // no explicit text body was provided.
        $this->mailer->isHTML($this->format !== 'text');

        if ($this->format !== 'text') {
            $this->mailer->msgHTML($this->html);
            $this->mailer->AltBody = $this->text ?: TaphraString::simpleHtmlToText($this->html);
        }

        if ($this->format === 'text') {
            $this->mailer->Body = $this->text;
        }
    }

    /**
     * Replace `{{ name }}` placeholders in a body set with html()/text().
     *
     * The content is never run as PHP: it is plain text with placeholders.
     * A placeholder is a variable name (letters, digits, `_`) and may use dots
     * for nested arrays (`{{ user.name }}`). Placeholders without a matching
     * variable are left as they are. The substitution is a single pass, so a
     * value that itself contains `{{ x }}` is not expanded again.
     *
     * In an HTML body every value is HTML-escaped; wrap a value in
     * `SafeString` to insert trusted markup as is. Text bodies get raw values.
     *
     * Templates set with htmlTemplate()/textTemplate() are PHP files from the
     * app's own email folder and use their own variables instead.
     *
     * injectVars() is used for text bodies (raw values) and injectHtmlVars()
     * for HTML bodies (escaped values).
     *
     * @param  string      $content  Email body with `{{ name }}` placeholders.
     * @param  array|false $vars     Key => value pairs.
     * @return mixed                 The body (string) with the placeholders replaced.
     */
    protected function injectVars(string $content, array|bool $vars): mixed
    {
        return $this->substitutePlaceholders($content, $vars, false);
    }

    /**
     * Same as injectVars(), with every value HTML-escaped (SafeString as is).
     */
    protected function injectHtmlVars(string $content, array|bool $vars): string
    {
        return $this->substitutePlaceholders($content, $vars, true);
    }

    /**
     * Replace {{ name }} and {{ dotted.path }} placeholders with values from
     * $vars, HTML-escaped when $html is true (a SafeString is inserted as is).
     * true becomes '1', false and null become ''; a missing key, an array or
     * an object without __toString leaves the placeholder untouched. Nothing
     * is evaluated as PHP.
     *
     * @param array<string, mixed>|bool $vars
     */
    private function substitutePlaceholders(string $content, array|bool $vars, bool $html): string
    {
        if (!is_array($vars) || $vars === [] || strpos($content, '{{') === false) {
            return $content;
        }

        return (string) preg_replace_callback(
            '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)*)\s*\}\}/',
            static function (array $m) use ($vars, $html): string {
                $value = $vars;
                foreach (explode('.', $m[1]) as $part) {
                    if (is_array($value) && array_key_exists($part, $value)) {
                        $value = $value[$part];
                    } elseif (is_object($value) && !($value instanceof SafeString) && isset($value->$part)) {
                        $value = $value->$part;
                    } else {
                        return $m[0];
                    }
                }
                if ($value instanceof SafeString) {
                    return (string) $value;
                }
                if (is_bool($value)) {
                    $value = $value ? '1' : '';
                } elseif ($value === null) {
                    $value = '';
                } elseif (is_array($value) || (is_object($value) && !method_exists($value, '__toString'))) {
                    return $m[0];
                }
                $value = (string) $value;
                return $html ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $value;
            },
            $content
        );
    }

    /**
     * Look up a format-specific value from a keyed array.
     *
     * Tries the requested `$format` key first, then 'unknown', then the
     * opposite format ('html' ↔ 'text').
     *
     * @param  array  $array   Array keyed by format name.
     * @param  string $format  'html' or 'text'.
     * @return mixed
     */
    protected function getValueForFormat(array $array, string $format)
    {
        if ($array[$format]) {
            return $array[$format];
        }
        if ($array['unknown']) {
            return $array['unknown'];
        }
        $alt = ($format === 'html') ? 'text' : 'html';
        return $array[$alt];
    }
}
