<?php
namespace Taphra\Billing\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * php taphra billing:webhooks [--provider=stripe]
 *
 * Lists the normalised billing.* event types and their provider mappings.
 * Useful when wiring Event::on() listeners to figure out the right event name.
 */
#[AsCommand(name: 'billing:webhooks', description: 'List normalised billing webhook event types')]
class BillingWebhooksCommand extends Command
{
    protected static $defaultName        = 'billing:webhooks';
    protected static $defaultDescription = 'List normalised billing webhook event types';

    /** Per provider: normalised billing.* event => the provider's own event name. */
    private const EVENT_MAPS = [
        'stripe' => [
            'billing.subscription.created'   => 'customer.subscription.created',
            'billing.subscription.updated'   => 'customer.subscription.updated',
            'billing.subscription.canceled'  => 'customer.subscription.deleted',
            'billing.subscription.trial_ending' => 'customer.subscription.trial_will_end',
            'billing.charge.succeeded'       => 'payment_intent.succeeded',
            'billing.charge.failed'          => 'payment_intent.payment_failed',
            'billing.charge.refunded'        => 'charge.refunded',
            'billing.payment_method.attached'  => 'payment_method.attached',
            'billing.payment_method.detached'  => 'payment_method.detached',
            'billing.invoice.payment_succeeded'=> 'invoice.payment_succeeded',
            'billing.invoice.payment_failed'   => 'invoice.payment_failed',
        ],
    ];

    /** Add the --provider option (default "stripe"). */
    protected function configure(): void
    {
        $this->addOption('provider', null, InputOption::VALUE_OPTIONAL, 'Filter by provider', 'stripe');
    }

    /**
     * Print the normalised event names with the event each one maps to at the
     * --provider provider. A provider without a known mapping is refused
     * (FAILURE) rather than shown another provider's events.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $provider = strtolower(trim((string) $input->getOption('provider')));
        if (!isset(self::EVENT_MAPS[$provider])) {
            $output->writeln(sprintf(
                '<error>No webhook event mapping for provider "%s".</error> Known providers: %s.',
                $provider,
                implode(', ', array_keys(self::EVENT_MAPS))
            ));
            return Command::FAILURE;
        }

        $output->writeln("<info>Normalised billing events</info> (provider: $provider)");
        $output->writeln(str_repeat('─', 70));
        $output->writeln(sprintf('  %-42s %s', 'Normalised event (use in Event::on)', 'Provider event'));
        $output->writeln(str_repeat('─', 70));

        foreach (self::EVENT_MAPS[$provider] as $normalised => $providerEvent) {
            $output->writeln(sprintf('  <comment>%-42s</comment> %s', $normalised, $providerEvent));
        }

        $output->writeln('');
        $output->writeln('Example listener (in a ServiceProvider boot()):');
        $output->writeln('  <comment>Event::on(\'billing.subscription.created\', function(WebhookEvent $e) {</comment>');
        $output->writeln('  <comment>    // $e->object instanceof SubscriptionResult</comment>');
        $output->writeln('  <comment>});</comment>');

        return Command::SUCCESS;
    }
}
