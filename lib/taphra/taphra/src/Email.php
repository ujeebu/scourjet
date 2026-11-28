<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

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
 *         ->from('hello@myapp.com')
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
 *   // Push to the queue channel configured in app.yml (app.email.queueName).
 *   $email->to('bob@example.com')->subject('Hi')->html('<p>Hello</p>')->queue();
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
     * Push the serialized email to the queue for background delivery.
     *
     * The queue channel is read from `app.email.queueName` in app.yml.
     * `queue:work` will call `Email::processQueue()` to deserialize and send.
     *
     * @return mixed  Queue driver push() return value.
     */
    public function queue()
    {
        $queue = new Queue();
        $job   = [
            'name'   => 'send_email',
            'type'   => 'job',
            'class'  => 'Email',
            'method' => 'processQueue',
            'params' => [serialize($this)],
        ];
        return $queue->push(Config::get('app.email.queueName'), json_encode($job));
    }

    /**
     * Deserialize and send a queued email object.
     *
     * Called by `queue:work` when processing an email job from the queue.
     *
     * @param  string $serializedEmailObj  Serialized Email instance.
     * @return true|string                 True on success; error string or false on failure.
     */
    public static function processQueue(string $serializedEmailObj)
    {
        $emailObj = @unserialize($serializedEmailObj, ['allowed_classes' => [self::class]]);
        if ($emailObj) {
            return $emailObj->send();
        }
        return wa_err('processQueue: could not unserialize email object');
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
     * @param  string      $text  Plain-text body content.
     * @param  array|false $vars  Variables to inject via `injectVars()`.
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
     * @param  string      $html  HTML body content.
     * @param  array|false $vars  Variables to inject via `injectVars()`.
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
                $this->mailer->headerLine($h, $val);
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
     * For content-based rendering, variable injection via `injectVars()` is
     * applied when vars were supplied.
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
                $this->html   = $this->injectVars($this->html, $this->vars['html']);
                $this->text   = $this->injectVars($this->text, $this->vars['text']);
            } elseif ($this->html) {
                $this->format = 'html';
                $this->html   = $this->injectVars($this->html, $this->vars['html']);
            } else {
                $this->format = 'text';
                $this->text   = $this->injectVars($this->text, $this->vars['text']);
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
     * Inject template variables into a content string via PHP eval.
     *
     * Variables in the `$vars` array are extracted as local variables and
     * the content is evaluated as a PHP template (i.e. `<?= $name ?>` syntax).
     *
     * @param  string      $content  Email body containing PHP template tags.
     * @param  array|false $vars     Key → value pairs to extract.
     * @return mixed                 Rendered output.
     */
    protected function injectVars(string $content, array|bool $vars): mixed
    {
        if (is_array($vars)) {
            foreach ($vars as $k => $v) {
                $$k = $v;
            }
        }
        return eval("?> $content <?php ");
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
