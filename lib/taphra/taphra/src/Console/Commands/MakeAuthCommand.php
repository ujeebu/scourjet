<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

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

    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold an AuthController with login, refresh, and logout actions')
            ->addOption('guard', 'g', InputOption::VALUE_OPTIONAL, 'Auth guard: jwt (default) or session', 'jwt');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_CTRL_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $guard    = strtolower((string) $input->getOption('guard'));
        $filename = APP_CTRL_PATH . DIRECTORY_SEPARATOR . 'AuthController.php';

        if (file_exists($filename)) {
            $output->writeln('<error>AuthController already exists: ' . $filename . '</error>');
            return Command::FAILURE;
        }

        $stub = $guard === 'session'
            ? $this->sessionStub()
            : $this->jwtStub();

        file_put_contents($filename, $stub);
        $output->writeln('<info>AuthController created:</info> ' . $filename);

        $output->writeln('');
        $output->writeln('<comment>Add these routes to app/Config/routes.yml:</comment>');
        $output->writeln('');

        if ($guard === 'session') {
            $output->writeln('  POST:');
            $output->writeln('    /auth/login:   auth/login');
            $output->writeln('    /auth/logout:  auth/logout');
            $output->writeln('');
            $output->writeln('<comment>Optional — add to your request lifecycle for remember-me support:</comment>');
            $output->writeln('  Auth::resumeFromRemember(fn($token) => /* look up token in DB */);');
        } else {
            $output->writeln('  POST:');
            $output->writeln('    /api/auth/login:    auth/login');
            $output->writeln('    /api/auth/refresh:  auth/refresh');
            $output->writeln('    /api/auth/logout:   auth/logout');
            $output->writeln('');
            $output->writeln('<comment>Set your JWT secret in the environment:</comment>');
            $output->writeln('  JWT_SECRET=your-secret-here');
            $output->writeln('');
            $output->writeln('<comment>Install firebase/php-jwt if not already present:</comment>');
            $output->writeln('  composer require firebase/php-jwt');
        }

        return Command::SUCCESS;
    }

    private function jwtStub(): string
    {
        return <<<'PHP'
<?php
use Taphra\Auth;
use Taphra\Auth\JwtAuth;
use Taphra\RateLimiter;
use Taphra\Request;

/**
 * Stateless JWT authentication.
 *
 * Login   POST /api/auth/login    { "email": "...", "password": "..." }
 * Refresh POST /api/auth/refresh  Authorization: Bearer <refresh_token>
 * Logout  POST /api/auth/logout   (client discards the token; no server state)
 *
 * Requires: composer require firebase/php-jwt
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
    // Rate limit: 10 attempts per IP per 15 minutes
    $limiter = RateLimiter::make('auth.login', 10, 900);
    if ($limiter->tooManyAttempts(Request::clientIP())) {
      return $this->apiError(429, 'Too many login attempts. Please try again later.');
    }

    $body  = json_decode(file_get_contents('php://input'), true) ?? [];
    $email = trim($body['email'] ?? '');
    $pass  = $body['password'] ?? '';

    if ($email === '' || $pass === '') {
      return $this->apiError(400, 'email and password are required.');
    }

    // TODO: replace with your real user lookup
    // $user = (new UserDataStore())->findOne(['email' => $email]);
    // if (!$user || !Auth::verifyPassword($pass, $user['password'])) {
    //   $limiter->hit(Request::clientIP());
    //   return $this->apiError(401, 'Invalid credentials.');
    // }
    // if (Auth::needsRehash($user['password'])) {
    //   (new UserDataStore())->save(['id' => $user['id'], 'password' => Auth::hashPassword($pass)]);
    // }
    $user = null; // placeholder — remove once user lookup is wired

    if (!$user) {
      $limiter->hit(Request::clientIP());
      return $this->apiError(401, 'Invalid credentials.');
    }

    $userArr = is_array($user) ? $user : $user->toArray();
    $secret  = $this->jwtSecret();
    $access  = (new JwtAuth(['secret' => $secret, 'ttl' => self::ACCESS_TTL]))
                   ->issue(array_merge($userArr, ['_type' => 'access']));
    $refresh = (new JwtAuth(['secret' => $secret, 'ttl' => self::REFRESH_TTL]))
                   ->issue(['sub' => $user['id'], '_type' => 'refresh']);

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

    $token = trim(substr($header, 7));

    try {
      $payload = (array) \Firebase\JWT\JWT::decode(
          $token,
          new \Firebase\JWT\Key($this->jwtSecret(), 'HS256')
      );
    } catch (\Throwable $e) {
      return $this->apiError(401, 'Invalid or expired refresh token.');
    }

    if (($payload['_type'] ?? '') !== 'refresh') {
      return $this->apiError(401, 'Provided token is not a refresh token.');
    }

    $access = (new JwtAuth(['secret' => $this->jwtSecret(), 'ttl' => self::ACCESS_TTL]))
                  ->issue(['id' => $payload['sub'], '_type' => 'access']);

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
    if ($secret === '') {
      throw new \RuntimeException('JWT_SECRET environment variable is not set.');
    }
    return $secret;
  }
}
PHP;
    }

    private function sessionStub(): string
    {
        return <<<'PHP'
<?php
use Taphra\Auth;
use Taphra\RateLimiter;
use Taphra\Request;

/**
 * Session-based authentication.
 *
 * Login  POST /auth/login   { "email": "...", "password": "..." }
 * Logout POST /auth/logout
 *
 * Optional: add remember-me by calling Auth::loginWithRemember() instead of
 * Auth::login(), and Auth::resumeFromRemember() near the top of your request
 * lifecycle (middleware or indexcommon.php).
 */
class AuthController extends AppController {

  /**
   * POST /auth/login
   */
  public function login() {
    // Reject cross-site form submissions
    $this->verifyCsrf();

    // Rate limit: 10 failed attempts per IP per 15 minutes
    $limiter = RateLimiter::make('auth.login', 10, 900);
    if ($limiter->tooManyAttempts(Request::clientIP())) {
      $this->set('error', 'Too many login attempts. Please try again later.');
      $this->autoRender = true;
      return;
    }

    $email = trim($_POST['email'] ?? '');
    $pass  = $_POST['password'] ?? '';

    if ($email === '' || $pass === '') {
      $this->set('error', 'Email and password are required.');
      $this->autoRender = true;
      return;
    }

    // TODO: replace with your real user lookup
    // $user = (new UserDataStore())->findOne(['email' => $email]);
    // if (!$user || !Auth::verifyPassword($pass, $user['password'])) {
    //   $limiter->hit(Request::clientIP());
    //   $this->set('error', 'Invalid credentials.');
    //   $this->autoRender = true;
    //   return;
    // }
    // // Upgrade hash cost if bcrypt parameters changed
    // if (Auth::needsRehash($user['password'])) {
    //   (new UserDataStore())->save(['id' => $user['id'], 'password' => Auth::hashPassword($pass)]);
    // }
    $user = null; // placeholder — remove once user lookup is wired

    if (!$user) {
      $limiter->hit(Request::clientIP());
      $this->set('error', 'Invalid credentials.');
      $this->autoRender = true;
      return;
    }

    // Accept both DataStoreRow objects and plain arrays
    Auth::login(is_array($user) ? $user : $user->toArray());

    $this->redirect('/dashboard');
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
}
