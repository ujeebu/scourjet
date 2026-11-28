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
 * Register in routes.yml:
 *   /billing/webhook:
 *     POST: BillingWebhook/handle
 *
 * Or for a named provider:
 *   /billing/webhook/stripe:
 *     POST: BillingWebhook/handle
 *   /billing/webhook/paddle:
 *     POST: BillingWebhook/handle
 *
 * The controller reads the provider name from the route parameter 'provider'
 * (if present) or falls back to the default provider.
 *
 * Extend this controller to add custom logic before/after event dispatch:
 *
 *   class BillingWebhookController extends \Taphra\Billing\BillingController {
 *       protected function afterDispatch(WebhookEvent $event): void {
 *           // store event in DB, send Slack alert, etc.
 *       }
 *   }
 *
 * For the skeleton `app/Controllers/BillingWebhookController.php` run:
 *   php taphra make:billing webhook
 */
class BillingController
{
    /**
     * Handle an inbound webhook POST.
     *
     * Returns a plain HTTP response (string body + status code).
     * In a full Taphra app this method is called by the router and its return
     * value is echoed; you can also call it from a RestController action.
     *
     * @param  string|null  $provider  Provider name from the route; null = default.
     * @return array{status: int, body: string}
     */
    public function handle(?string $provider = null): array
    {
        $payload   = $this->rawBody();
        $signature = $this->signatureHeader($provider ?? Billing::defaultProvider());

        try {
            $event = Billing::parseWebhook($payload, $signature, $provider);
        } catch (BillingException $e) {
            // Signature invalid or parse failure — return 400 to stop retries.
            return ['status' => 400, 'body' => json_encode(['error' => $e->getMessage()])];
        }

        $this->dispatchEvent($event);
        $this->afterDispatch($event);

        return ['status' => 200, 'body' => json_encode(['received' => true])];
    }

    // ── Extension points ──────────────────────────────────────────────────────

    /**
     * Override to add post-dispatch logic (logging, DB recording, alerts).
     */
    protected function afterDispatch(WebhookEvent $event): void
    {
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function dispatchEvent(WebhookEvent $event): void
    {
        // Fire a normalised billing.* event via Taphra's Event bus if available.
        if (class_exists('\\Taphra\\Event')) {
            \Taphra\Event::emit($event->type, $event);
        }
    }

    private function rawBody(): string
    {
        // php://input is safe because Stripe signs the RAW body.
        return (string) file_get_contents('php://input');
    }

    private function signatureHeader(string $provider): string
    {
        return match ($provider) {
            'stripe'  => $_SERVER['HTTP_STRIPE_SIGNATURE']    ?? '',
            'paddle'  => $_SERVER['HTTP_PADDLE_SIGNATURE']    ?? '',
            default   => $_SERVER['HTTP_X_BILLING_SIGNATURE'] ?? '',
        };
    }
}
