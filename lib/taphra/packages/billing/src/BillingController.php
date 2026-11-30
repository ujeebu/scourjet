<?php
namespace Taphra\Billing;

use Taphra\Billing\Results\WebhookEvent;

/**
 * Webhook endpoint controller.
 *
 * Receives the raw POST body from the billing provider, verifies the signature,
 * parses the event, and fires a normalised Taphra Event so app code can react
 * without knowing anything about the provider.
 *
 * Create app/Controllers/BillingWebhookController.php:
 *
 *   class BillingWebhookController extends \Taphra\Billing\BillingController {
 *       public function webhook(?string $provider = null): string {
 *           return parent::webhook($provider);
 *       }
 *       protected function afterDispatch(WebhookEvent $event): void {
 *           // store event in DB, send Slack alert, etc.
 *       }
 *   }
 *
 * and route it in routes.yml:
 *   /billing/webhook:
 *     POST: BillingWebhook/webhook
 *   /billing/webhook/:provider:
 *     POST: BillingWebhook/webhook
 *
 * webhook() sets the HTTP status and returns the JSON body, so the router can
 * dispatch it. handle() returns the same response as an array, for calling
 * from your own code.
 *
 * Only providers listed in the billing config are accepted; any other name
 * gets a 400. Each event id is accepted once (see StripeProvider::parseWebhook());
 * a repeat gets a 200 with "duplicate": true and is not dispatched again.
 *
 * Webhooks are signed by the provider and carry no CSRF token, so CSRF
 * verification stays off for this controller.
 */
class BillingController extends BillingControllerBase
{
    /** @var bool  Webhooks are verified by signature, not by CSRF token. */
    protected $autoVerifyCsrf = false;

    /**
     * Router action: handle an inbound webhook POST, set the HTTP status and
     * Content-Type, and return the JSON body.
     *
     * @param  string|null $provider  Provider name from the route; null = default.
     */
    public function webhook(?string $provider = null): string
    {
        $response = $this->handle($provider);

        if (!headers_sent()) {
            http_response_code($response['status']);
            header('Content-Type: application/json');
        }

        return $response['body'];
    }

    /**
     * Handle an inbound webhook POST.
     *
     * Returns the response as an array (status code and JSON body) without
     * sending anything; webhook() is the router-facing action that sends it.
     *
     * @param  string|null  $provider  Provider name from the route; null = default.
     * @return array{status: int, body: string}
     */
    public function handle(?string $provider = null): array
    {
        $payload = $this->rawBody();

        try {
            $billingProvider = Billing::provider($provider);
            $signature       = $this->signatureHeader($billingProvider->getName());
            $event           = $billingProvider->parseWebhook($payload, $signature);
        } catch (BillingException $e) {
            if ($e->getProviderCode() === 'webhook_replayed') {
                // Already received: acknowledge so the provider stops retrying.
                return ['status' => 200, 'body' => (string) json_encode(['received' => true, 'duplicate' => true])];
            }
            // Unknown provider, invalid signature or parse failure: 400 stops retries.
            return ['status' => 400, 'body' => (string) json_encode(['error' => $e->getMessage()])];
        }

        try {
            $this->dispatchEvent($event);
            $this->afterDispatch($event);
        } catch (\Throwable $e) {
            // Let the provider's retry of this event through, then report the failure.
            if ($billingProvider instanceof AbstractBillingProvider) {
                $billingProvider->releaseWebhookEvent($event->id);
            }
            throw $e;
        }

        return ['status' => 200, 'body' => (string) json_encode(['received' => true])];
    }

    // ── Extension points ──────────────────────────────────────────────────────

    /**
     * Override to add post-dispatch logic (logging, DB recording, alerts).
     */
    protected function afterDispatch(WebhookEvent $event): void
    {
    }

    /**
     * The raw request body. php://input is used because providers sign the
     * raw body. Override to supply the body another way (tests, PSR-7).
     */
    protected function rawBody(): string
    {
        return (string) file_get_contents('php://input');
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function dispatchEvent(WebhookEvent $event): void
    {
        // Fire a normalised billing.* event via Taphra's Event bus when the
        // framework is installed; the package also works without it.
        if (class_exists('Taphra\\Event')) {
            \Taphra\Event::emit($event->type, $event);
        }
    }

    /**
     * The signature header value for a provider: Stripe-Signature for "stripe",
     * Paddle-Signature for "paddle", X-Billing-Signature for any other provider.
     * Empty when the header is missing.
     */
    private function signatureHeader(string $provider): string
    {
        return match ($provider) {
            'stripe'  => $_SERVER['HTTP_STRIPE_SIGNATURE']    ?? '',
            'paddle'  => $_SERVER['HTTP_PADDLE_SIGNATURE']    ?? '',
            default   => $_SERVER['HTTP_X_BILLING_SIGNATURE'] ?? '',
        };
    }
}
