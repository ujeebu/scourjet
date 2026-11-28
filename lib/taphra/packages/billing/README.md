# taphra/billing

Provider-agnostic billing layer for the Taphra framework. v1 ships with Stripe support. Adding Paddle, Braintree, or any other provider requires only a single class and a config entry — no changes to application code.

---

## Requirements

- PHP 8.2+
- `taphra/db` (SQL abstraction — included automatically via Composer)
- `taphra/taphra` (core framework) — **optional**, only needed for `BillingServiceProvider`
- Stripe: no SDK required — communicates directly with the Stripe REST API over cURL

The package is standalone. The provider abstraction, result objects, Stripe provider, DataStores, facade, and webhook controller all work with only `taphra/db`. `BillingServiceProvider` is the one file that ties into the full framework.

---

## Installation

```bash
composer require taphra/billing
```

Add the service provider to `app/Config/app.yml`:

```yaml
all:
  providers:
    - Taphra\Billing\BillingServiceProvider
```

Run the migration to create the billing tables:

```bash
php taphra billing:migrate
```

---

## Standalone bootstrap

When using `taphra/billing` without the full Taphra framework, call `Billing::configure()` once before any billing operations:

```php
use Taphra\Billing\Billing;

Billing::configure([
    'default_provider' => 'stripe',
    'providers' => [
        'stripe' => [
            'secret_key'     => $_ENV['STRIPE_SECRET_KEY'],
            'webhook_secret' => $_ENV['STRIPE_WEBHOOK_SECRET'],
        ],
    ],
]);

$customer = Billing::createCustomer(['email' => 'alice@example.com']);
```

`${ENV_VAR}` placeholders in values are still resolved against `getenv()` / `$_ENV`. For more control, inject a pre-built manager directly:

```php
Billing::setManager(new BillingManager($myConfig));
```

---

## Configuration (framework mode)

Copy the sample config to `app/Config/billing.yml` (already created by the package). Set your credentials via environment variables:

```yaml
default_provider: stripe

providers:
  stripe:
    driver: stripe
    secret_key: "${STRIPE_SECRET_KEY}"
    webhook_secret: "${STRIPE_WEBHOOK_SECRET}"
    # api_version: "2024-06-20"   # optional — pin to a specific Stripe API version
    # timeout: 30                  # optional — cURL timeout in seconds
```

Set the environment variables in your server config, `.env` file, or shell:

```bash
STRIPE_SECRET_KEY=sk_live_...
STRIPE_WEBHOOK_SECRET=whsec_...
```

Use `sk_test_*` keys in development and staging.

---

## Basic usage

### Static facade

```php
use Taphra\Billing\Billing;

// Customers
$customer = Billing::createCustomer(['email' => 'alice@example.com', 'name' => 'Alice']);
$customer = Billing::getCustomer('cus_xxx');

// Subscriptions
$sub = Billing::createSubscription($customer->id, 'price_monthly');
$sub = Billing::createSubscription($customer->id, 'price_pro', ['trial_days' => 14]);
$sub = Billing::cancelSubscription($sub->id);               // cancels at period end
$sub = Billing::cancelSubscription($sub->id, atPeriodEnd: false); // immediate

// One-time charges (amount in smallest currency unit — cents for USD)
$charge = Billing::charge($customer->id, 2999, 'usd', ['description' => 'Add-on fee']);
$refund = Billing::refund($charge->id);         // full refund
$refund = Billing::refund($charge->id, 1000);   // partial refund ($10.00)

// Payment methods
$methods = Billing::listPaymentMethods($customer->id);
Billing::attachPaymentMethod($customer->id, 'pm_xxx');
```

### Provider-specific access

```php
// Explicitly name the provider (useful when you have more than one configured)
$customer = Billing::provider('stripe')->createCustomer(['email' => 'bob@example.com']);

// Hosted billing portal (Stripe only in v1)
$url = Billing::provider()->billingPortalUrl($customer->id, 'https://yourapp.com/account');

// Hosted checkout
$url = Billing::provider()->checkoutUrl($customer->id, 'price_monthly', [
    'success_url' => 'https://yourapp.com/billing/success',
    'cancel_url'  => 'https://yourapp.com/billing/cancel',
    'trial_days'  => 14,
]);
```

---

## Billable trait

Apply the `Billable` trait to any DataStore-backed model to add billing capabilities directly on the model.

```php
// app/DataStores/UserDataStore.php
use Taphra\Billing\Billable;

class UserDataStore extends DataStore
{
    use Billable;

    public $connection = 'main';
    public $objectName = 'users';
}
```

```php
$user = UserDataStore::findById($id);

// Create or retrieve the Stripe customer for this user
$customer = $user->createOrGetBillingCustomer();

// Subscribe
$sub = $user->subscribe('price_monthly');
$sub = $user->subscribe('price_pro', ['trial_days' => 14]);

// Check status
$user->subscribed();   // bool — active or trialing
$user->onTrial();      // bool
$sub = $user->activeSubscription();  // raw billing_subscriptions row or null

// Cancel
$user->cancelSubscription();                   // at period end (default)
$user->cancelSubscription(atPeriodEnd: false); // immediately

// Charge
$charge = $user->charge(999, 'usd', ['description' => 'Extra feature']);

// Payment methods
$methods = $user->paymentMethods();  // PaymentMethodResult[]

// Get the provider-assigned customer ID
$customerId = $user->billingProviderId(); // e.g. "cus_xxx"
```

### Overriding column names

The trait reads `id`, `email`, and `name` by default. Override if your model uses different column names:

```php
class UserDataStore extends DataStore
{
    use Billable;

    protected function billableId(): int       { return (int) $this->getRow()['user_id']; }
    protected function billableEmail(): string  { return (string) $this->getRow()['contact_email']; }
    protected function billableName(): string   { return (string) $this->getRow()['full_name']; }
}
```

### Using a dedicated billing database connection

If your app runs billing tables on a separate connection, override `billingConnectionName()`:

```php
class UserDataStore extends DataStore
{
    use Billable;

    protected function billingConnectionName(): string { return 'billing'; }
}
```

Or set it globally in `billing.yml`:

```yaml
connection: billing
```

---

## Webhooks

### 1. Register the route

Add to `app/Config/routes.yml`:

```yaml
/billing/webhook:
  POST: BillingWebhook/handle
```

### 2. Create the controller

```php
// app/Controllers/BillingWebhookController.php
namespace App\Controllers;

use Taphra\Billing\BillingController;
use Taphra\Billing\Results\WebhookEvent;

class BillingWebhookController extends BillingController
{
    protected function afterDispatch(WebhookEvent $event): void
    {
        // Optional: log every event to your database
        // WebhookLogDataStore::record($event);
    }
}
```

The base `BillingController::handle()` verifies the Stripe signature, parses the event, and fires `Event::emit('billing.subscription.created', $event)` (or whichever normalised type matches).

### 3. Listen for events

Register listeners anywhere — a ServiceProvider's `boot()` is the conventional place:

```php
use Taphra\Event;
use Taphra\Billing\Results\WebhookEvent;
use Taphra\Billing\Results\SubscriptionResult;

Event::on('billing.subscription.created', function (WebhookEvent $event) {
    /** @var SubscriptionResult $sub */
    $sub = $event->object;
    // activate features for $sub->customerId
});

Event::on('billing.subscription.canceled', function (WebhookEvent $event) {
    // revoke access
});

Event::on('billing.charge.succeeded', function (WebhookEvent $event) {
    // send receipt email
});

Event::on('billing.invoice.payment_failed', function (WebhookEvent $event) {
    // notify user of failed payment
});
```

### Normalised event types

| Normalised (`billing.*`)             | Stripe event                          |
|--------------------------------------|---------------------------------------|
| `billing.subscription.created`      | `customer.subscription.created`       |
| `billing.subscription.updated`      | `customer.subscription.updated`       |
| `billing.subscription.canceled`     | `customer.subscription.deleted`       |
| `billing.subscription.trial_ending` | `customer.subscription.trial_will_end`|
| `billing.charge.succeeded`          | `payment_intent.succeeded`            |
| `billing.charge.failed`             | `payment_intent.payment_failed`       |
| `billing.charge.refunded`           | `charge.refunded`                     |
| `billing.payment_method.attached`   | `payment_method.attached`             |
| `billing.payment_method.detached`   | `payment_method.detached`             |
| `billing.invoice.payment_succeeded` | `invoice.payment_succeeded`           |
| `billing.invoice.payment_failed`    | `invoice.payment_failed`              |
| `billing.unknown`                   | *(any unmapped Stripe event)*         |

Print the full map at any time:

```bash
php taphra billing:webhooks
```

---

## Result objects

All provider methods return immutable `readonly` value objects. Use `->toArray()` to serialize.

### `CustomerResult`
```
$res->id          // "cus_xxx"
$res->email
$res->name
$res->provider    // "stripe"
$res->raw         // full provider response array
```

### `SubscriptionResult`
```
$res->id
$res->customerId
$res->planId
$res->status              // active | trialing | past_due | canceled | incomplete | paused
$res->currentPeriodStart  // Unix timestamp or null
$res->currentPeriodEnd    // Unix timestamp or null
$res->trialEnd            // Unix timestamp or null
$res->canceledAt          // Unix timestamp or null
$res->isActive()          // true when active or trialing
$res->onTrial()           // true when trialing
$res->isCanceled()
```

### `ChargeResult`
```
$res->id
$res->customerId
$res->amount      // in smallest unit (e.g. cents)
$res->currency    // "usd"
$res->status      // succeeded | pending | failed | refunded
$res->description
$res->createdAt   // Unix timestamp
$res->succeeded()
$res->amountFormatted()  // "9.99"
```

### `PaymentMethodResult`
```
$res->id
$res->customerId
$res->type        // "card"
$res->last4
$res->brand       // "visa", "mastercard", etc.
$res->expMonth
$res->expYear
$res->isDefault
$res->isExpired()
```

### `WebhookEvent`
```
$event->id
$event->type          // normalised "billing.*" name
$event->providerType  // raw Stripe event name
$event->object        // SubscriptionResult | ChargeResult | PaymentMethodResult | null
$event->raw           // full provider payload
$event->provider      // "stripe"
$event->createdAt     // Unix timestamp
```

---

## CLI commands

```bash
# Create billing tables (run once after installation or after deploy to a new DB)
php taphra billing:migrate

# Re-sync subscription statuses from the provider (after webhook outage, initial import, etc.)
php taphra billing:sync
php taphra billing:sync --provider=stripe
php taphra billing:sync --dry-run        # preview without writing

# Print the normalised event map with example listener code
php taphra billing:webhooks
```

---

## Testing

Use `NullProvider` in tests — no HTTP calls, no API keys, instant deterministic stubs.

```php
use Taphra\Billing\Billing;
use Taphra\Billing\BillingManager;

protected function setUp(): void
{
    $manager = new BillingManager([
        'default_provider' => 'null',
        'providers'        => ['null' => ['driver' => 'null']],
    ]);
    Billing::setManager($manager);
}

protected function tearDown(): void
{
    Billing::reset();
}

public function testUserSubscribes(): void
{
    $sub = Billing::createSubscription('cus_test', 'price_monthly');
    $this->assertSame('active', $sub->status);
}
```

---

## Adding a new provider

To add Paddle, Braintree, or any other processor:

**1. Implement the interface:**

```php
namespace App\Billing;

use Taphra\Billing\AbstractBillingProvider;
use Taphra\Billing\BillingProviderInterface;
// ...implement all methods...

class PaddleProvider extends AbstractBillingProvider
{
    public function getName(): string { return 'paddle'; }
    // ...
}
```

**2. Register it (choose one approach):**

```php
// In a ServiceProvider boot() — explicit registration:
Billing::extend('paddle', \App\Billing\PaddleProvider::class);
```

```php
// Or place the class at Taphra\Billing\Providers\PaddleProvider — resolved automatically by convention.
```

**3. Add config:**

```yaml
# app/Config/billing.yml
default_provider: paddle

providers:
  paddle:
    driver: paddle
    vendor_id: "${PADDLE_VENDOR_ID}"
    vendor_auth_code: "${PADDLE_AUTH_CODE}"
```

Application code using `Billing::provider()`, the `Billable` trait, and `Event::on('billing.*')` listeners requires **zero changes**.

---

## Database tables

### `billing_customers`

| Column          | Type          | Notes                                    |
|-----------------|---------------|------------------------------------------|
| `id`            | INT PK        |                                          |
| `billable_type` | VARCHAR(150)  | Owner class (e.g. `App\DataStores\UserDataStore`) |
| `billable_id`   | INT           | Owner primary key                        |
| `provider`      | VARCHAR(50)   | e.g. `stripe`                            |
| `provider_id`   | VARCHAR(100)  | e.g. `cus_xxx`                           |
| `email`         | VARCHAR(255)  |                                          |
| `name`          | VARCHAR(255)  | nullable                                 |
| `created_at`    | DATETIME      |                                          |
| `updated_at`    | DATETIME      |                                          |

### `billing_subscriptions`

| Column                 | Type         | Notes                                      |
|------------------------|--------------|--------------------------------------------|
| `id`                   | INT PK       |                                            |
| `billing_customer_id`  | INT          | FK → `billing_customers.id`                |
| `provider`             | VARCHAR(50)  | e.g. `stripe`                              |
| `provider_id`          | VARCHAR(100) | e.g. `sub_xxx`                             |
| `plan_id`              | VARCHAR(100) | Price/plan ID at the provider              |
| `status`               | VARCHAR(30)  | `active` · `trialing` · `past_due` · `canceled` · `incomplete` · `paused` |
| `trial_ends_at`        | DATETIME     | nullable                                   |
| `current_period_start` | DATETIME     | nullable                                   |
| `current_period_end`   | DATETIME     | nullable                                   |
| `canceled_at`          | DATETIME     | nullable                                   |
| `created_at`           | DATETIME     |                                            |
| `updated_at`           | DATETIME     |                                            |
