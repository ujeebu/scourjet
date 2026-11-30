<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\AppBaseClass;

/**
 * `php taphra make:auth [--guard=jwt|session]`
 *
 * Scaffolds an AuthController with login / refresh / logout actions.
 * The JWT guard generates a stateless token-based controller;
 * the session guard generates a classic session-based one.
 */
#[AsCommand(name: 'make:auth')]
class MakeAuthCommand extends Command
{
    protected static $defaultName = 'make:auth';

    /**
     * Declare the --guard option: jwt (default) or session.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold an AuthController with login, refresh, and logout actions')
            ->addOption('guard', 'g', InputOption::VALUE_OPTIONAL, 'Auth guard: jwt (default) or session', 'jwt');
    }

    /**
     * Write AuthController.php in APP_CTRL_PATH for the chosen guard and print the
     * routes to add. The jwt guard first makes AppRestController when the app lacks
     * it; the session guard also writes Views/auth/login.tpl.php when it does not
     * exist. Fails when an AuthController already exists; an unknown guard returns
     * INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_CTRL_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $guard = strtolower((string) $input->getOption('guard'));
        if (!in_array($guard, ['jwt', 'session'], true)) {
            $output->writeln('<error>Unknown guard "' . $guard . '". Use --guard=jwt or --guard=session.</error>');
            return Command::INVALID;
        }
        $filename = APP_CTRL_PATH . DIRECTORY_SEPARATOR . 'AuthController.php';

        foreach ([$filename, APP_CTRL_PATH . DIRECTORY_SEPARATOR . 'AuthController.class.php'] as $existing) {
            if (file_exists($existing)) {
                $output->writeln('<error>AuthController already exists: ' . $existing . '</error>');
                return Command::FAILURE;
            }
        }

        // The JWT controller extends AppRestController, which a fresh app lacks.
        if ($guard === 'jwt' && AppBaseClass::restController($output) === false) {
            return Command::FAILURE;
        }

        $ns     = defined('APP_NAMESPACE') ? (string) APP_NAMESPACE : '';
        $nsDecl = $ns !== '' ? "namespace {$ns}\\Controllers;\n\n" : '';
        $stub   = $guard === 'session' ? $this->sessionStub() : $this->jwtStub();

        file_put_contents($filename, "<?php\n" . $nsDecl . $stub);
        $output->writeln('<info>AuthController created:</info> ' . $filename);

        if ($guard === 'session' && defined('APP_VIEW_PATH')) {
            $viewDir  = APP_VIEW_PATH . DIRECTORY_SEPARATOR . 'auth';
            $viewFile = $viewDir . DIRECTORY_SEPARATOR . 'login.tpl.php';
            if (!is_file($viewFile) && (is_dir($viewDir) || @mkdir($viewDir, 0755, true))) {
                file_put_contents($viewFile, $this->loginView());
                $output->writeln('<info>Login form created:</info> ' . $viewFile);
            }
        }

        $output->writeln('');
        $output->writeln('<comment>Add these routes to app/Config/routes.yml (merge into the method sections you already have):</comment>');
        $output->writeln('');

        if ($guard === 'session') {
            $output->writeln('  GET:');
            $output->writeln('    /auth/login:   auth/login');
            $output->writeln('  POST:');
            $output->writeln('    /auth/login:   auth/login');
            $output->writeln('    /auth/logout:  auth/logout');
            $output->writeln('');
            $output->writeln('<comment>Optional: add to your request lifecycle for remember-me support:</comment>');
            $output->writeln('  Auth::resumeFromRemember(fn($token) => /* look up token in DB */);');
        } else {
            $output->writeln('  POST:');
            $output->writeln('    /api/auth/login:    auth/login');
            $output->writeln('    /api/auth/refresh:  auth/refresh');
            $output->writeln('    /api/auth/logout:   auth/logout');
            $output->writeln('');
            $output->writeln('<comment>JwtMiddleware takes access tokens only: exclude /api/auth/login and /api/auth/refresh from it.</comment>');
            $output->writeln('');
            $output->writeln('<comment>Set your JWT secret (at least 32 bytes) in the environment:</comment>');
            $output->writeln('  JWT_SECRET=$(php -r "echo bin2hex(random_bytes(32));")');
        }

        return Command::SUCCESS;
    }

    /**
     * Body of the JWT AuthController (no opening tag or namespace): a rate-limited
     * login that returns access and refresh tokens, refresh from a refresh token,
     * and a stateless logout.
     */
    private function jwtStub(): string
    {
        return <<<'PHP'
use Taphra\Auth;
use Taphra\Auth\Jwt;
use Taphra\RateLimiter;
use Taphra\Request;

/**
 * Stateless JWT authentication (Taphra\Auth\Jwt, no extra package needed).
 *
 * Login   POST /api/auth/login    { "email": "...", "password": "..." }
 * Refresh POST /api/auth/refresh  Authorization: Bearer <refresh_token>
 * Logout  POST /api/auth/logout   (client discards the token; no server state)
 *
 * Protect API routes with Taphra\Auth\JwtMiddleware (same JWT_SECRET); the
 * user id is then $this->jwtUserId(). The middleware takes access tokens
 * only, so leave /api/auth/login and /api/auth/refresh out of it (its
 * $exclude list): refresh() checks the refresh token itself.
 */
class AuthController extends AppRestController {

  /** Seconds until the access token expires */
  const ACCESS_TTL  = 900;    // 15 minutes

  /** Seconds until the refresh token expires */
  const REFRESH_TTL = 604800; // 7 days

  // -------------------------------------------------------------------------

  /**
   * POST /api/auth/login
   * Body: { "email": "user@example.com", "password": "secret" }
   */
  public function login() {
    // Rate limit: 10 attempts per IP per 15 minutes (a successful login
    // starts the count again). attempt() counts and checks in one step, so
    // parallel requests cannot all pass before one is counted.
    $limiter = RateLimiter::make('auth.login', 10, 900);
    if (!$limiter->attempt(Request::clientIP())) {
      return $this->apiError(429, 'Too many login attempts. Please try again later.');
    }

    $body  = json_decode((string) file_get_contents('php://input'), true);
    $body  = is_array($body) ? $body : [];
    $email = trim((string) ($body['email'] ?? ''));
    $pass  = (string) ($body['password'] ?? '');

    if ($email === '' || $pass === '') {
      return $this->apiError(400, 'email and password are required.');
    }

    // TODO: replace with your real user lookup
    // $user = UserDataStore::firstWhere(['email' => $email]);
    $user = null; // placeholder: remove once the user lookup is wired

    // Without a user the password is checked against a dummy hash, so the
    // answer takes as long as for a real account (the timing does not tell
    // which emails exist).
    if (!Auth::verifyPassword($pass, $user['password'] ?? null) || !$user) {
      return $this->apiError(401, 'Invalid credentials.');
    }
    // if (Auth::needsRehash($user['password'])) {
    //   (new UserDataStore())->save(['id' => $user['id'], 'password' => Auth::hashPassword($pass)]);
    // }
    $limiter->clear(Request::clientIP());

    // Only the claims the API needs: never the whole row (it holds the
    // password hash, and a JWT payload is readable by anyone).
    $secret  = $this->jwtSecret();
    $access  = Jwt::encode(['sub' => $user['id'], Jwt::USE_CLAIM => Jwt::ACCESS], $secret, self::ACCESS_TTL);
    $refresh = Jwt::encode(['sub' => $user['id'], Jwt::USE_CLAIM => Jwt::REFRESH], $secret, self::REFRESH_TTL);

    return $this->json([
      'access_token'  => $access,
      'refresh_token' => $refresh,
      'token_type'    => 'Bearer',
      'expires_in'    => self::ACCESS_TTL,
    ]);
  }

  // -------------------------------------------------------------------------

  /**
   * POST /api/auth/refresh
   * Header: Authorization: Bearer <refresh_token>
   */
  public function refresh() {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (strncmp($header, 'Bearer ', 7) !== 0) {
      return $this->apiError(401, 'Refresh token missing.');
    }

    try {
      $payload = Jwt::decode(trim(substr($header, 7)), $this->jwtSecret());
    } catch (\InvalidArgumentException | \RuntimeException $e) {
      return $this->apiError(401, 'Invalid or expired refresh token.');
    }

    // Only a refresh token; JwtMiddleware refuses refresh tokens everywhere else.
    if (!Jwt::isRefreshToken($payload) || !isset($payload['sub'])) {
      return $this->apiError(401, 'Provided token is not a refresh token.');
    }

    $access = Jwt::encode(['sub' => $payload['sub'], Jwt::USE_CLAIM => Jwt::ACCESS], $this->jwtSecret(), self::ACCESS_TTL);

    return $this->json([
      'access_token' => $access,
      'token_type'   => 'Bearer',
      'expires_in'   => self::ACCESS_TTL,
    ]);
  }

  // -------------------------------------------------------------------------

  /**
   * POST /api/auth/logout
   *
   * With stateless JWTs the server has nothing to invalidate. The client
   * simply discards both tokens. For server-side revocation, store a token
   * blacklist in Redis keyed by the 'jti' claim with a TTL equal to the
   * token's remaining lifetime.
   */
  public function logout() {
    return $this->noContent();
  }

  // -------------------------------------------------------------------------

  private function jwtSecret(): string {
    $secret = getenv('JWT_SECRET') ?: '';
    if (strlen($secret) < Jwt::MIN_SECRET_BYTES) {
      throw new \RuntimeException('Set JWT_SECRET in the environment (at least ' . Jwt::MIN_SECRET_BYTES . ' bytes).');
    }
    return $secret;
  }
}

PHP;
    }

    /**
     * Body of the session AuthController (no opening tag or namespace): login shows
     * the form on GET and signs in on POST, logout signs out.
     */
    private function sessionStub(): string
    {
        return <<<'PHP'
use Taphra\Auth;
use Taphra\RateLimiter;
use Taphra\Request;

/**
 * Session-based authentication.
 *
 * Form   GET  /auth/login   (Views/auth/login.tpl.php)
 * Login  POST /auth/login   email + password + the CSRF token
 * Logout POST /auth/logout
 *
 * AppController checks the CSRF token on every POST.
 *
 * Optional: add remember-me by calling Auth::loginWithRemember() instead of
 * Auth::login(), and Auth::resumeFromRemember() near the top of your request
 * lifecycle (middleware or indexcommon.php).
 */
class AuthController extends AppController {

  /**
   * GET /auth/login shows the form; POST /auth/login signs in.
   */
  public function login() {
    $this->error      = '';
    $this->autoRender = true;
    if (Request::requestMethod() !== 'POST') {
      return;
    }

    // Rate limit: 10 attempts per IP per 15 minutes (a successful login
    // starts the count again). attempt() counts and checks in one step, so
    // parallel requests cannot all pass before one is counted.
    $limiter = RateLimiter::make('auth.login', 10, 900);
    if (!$limiter->attempt(Request::clientIP())) {
      $this->error = 'Too many login attempts. Please try again later.';
      return;
    }

    $email = trim((string) ($_POST['email'] ?? ''));
    $pass  = (string) ($_POST['password'] ?? '');

    if ($email === '' || $pass === '') {
      $this->error = 'Email and password are required.';
      return;
    }

    // TODO: replace with your real user lookup
    // $user = UserDataStore::firstWhere(['email' => $email]);
    $user = null; // placeholder: remove once the user lookup is wired

    // Without a user the password is checked against a dummy hash, so the
    // answer takes as long as for a real account (the timing does not tell
    // which emails exist).
    if (!Auth::verifyPassword($pass, $user['password'] ?? null) || !$user) {
      $this->error = 'Invalid credentials.';
      return;
    }
    // // Upgrade hash cost if bcrypt parameters changed
    // if (Auth::needsRehash($user['password'])) {
    //   (new UserDataStore())->save(['id' => $user['id'], 'password' => Auth::hashPassword($pass)]);
    // }
    $limiter->clear(Request::clientIP());

    // Accept both DataStoreRow objects and plain arrays; keep the password
    // hash out of the session.
    $row = is_array($user) ? $user : $user->toArray();
    unset($row['password']);
    Auth::login($row);

    $this->redirect('/');
  }

  /**
   * POST /auth/logout
   */
  public function logout() {
    Auth::logout();
    Auth::forgetRemember();  // safe no-op if remember-me was never used
    $this->redirect('/');
  }
}

PHP;
    }

    /**
     * Template of the sign-in form (Views/auth/login.tpl.php), with the CSRF field.
     */
    private function loginView(): string
    {
        return <<<'PHP'
<h1>Sign in</h1>
<?php if ($error !== ''): ?>
  <p class="error"><?= e($error) ?></p>
<?php endif; ?>
<form method="post" action="/auth/login">
  <?= $this->csrf() ?>
  <label>Email <input type="email" name="email" required></label>
  <label>Password <input type="password" name="password" required></label>
  <button type="submit">Sign in</button>
</form>

PHP;
    }
}
