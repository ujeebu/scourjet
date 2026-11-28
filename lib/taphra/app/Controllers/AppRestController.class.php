<?php
namespace App\Controllers;

use Taphra\RestController;

/**
 * Application base REST controller.
 *
 * All API controllers in this app should extend AppRestController.
 * Place shared API behaviour here (e.g. JWT payload access, common error responses).
 *
 * Example:
 *   class ApiUserController extends AppRestController {
 *       public function index() {
 *           return $this->json(['users' => []]);
 *       }
 *   }
 */
class AppRestController extends RestController {

  /**
   * Return the decoded JWT payload stored by JwtMiddleware, or null if not present.
   *
   * $_REQUEST['_jwt'] is set by JwtMiddleware — this is framework-internal
   * middleware-to-controller state, not user input, so direct $_REQUEST access
   * is intentional here.
   *
   * @return array|null
   */
  protected function jwtPayload(): ?array {
    return $_REQUEST['_jwt'] ?? null;
  }

  /**
   * Shorthand: return the 'sub' claim from the JWT payload, or null.
   *
   * @return mixed
   */
  protected function jwtUserId(): mixed {
    $payload = $this->jwtPayload();
    return $payload['sub'] ?? null;
  }

}
