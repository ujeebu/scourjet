<?php
namespace Taphra\Billing\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Billing\Billing;
use Taphra\Billing\DataStore\BillingCustomerDataStore;
use Taphra\Billing\DataStore\BillingSubscriptionDataStore;

/**
 * php taphra billing:sync [--provider=stripe]
 *
 * Re-fetches all subscriptions from the provider and updates the local
 * billing_subscriptions table. Useful after a webhook outage or initial setup.
 */
#[AsCommand(name: 'billing:sync', description: 'Sync subscription statuses from the billing provider')]
class BillingSyncCommand extends Command
{
    protected static $defaultName        = 'billing:sync';
    protected static $defaultDescription = 'Sync subscription statuses from the billing provider';

    /** Add the --provider and --dry-run options. */
    protected function configure(): void
    {
        $this
            ->addOption('provider', null, InputOption::VALUE_OPTIONAL, 'Provider name (default from billing.yml)')
            ->addOption('dry-run',  null, InputOption::VALUE_NONE,     'Show what would be synced without writing');
    }

    /**
     * Fetch every locally stored subscription of the provider's customers again
     * and write the provider's current state back (not with --dry-run). An error
     * on one subscription is printed and counted, and the sync goes on; any error
     * makes the command return FAILURE.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $providerName = $input->getOption('provider') ?? Billing::defaultProvider();
        $dryRun       = (bool) $input->getOption('dry-run');

        $output->writeln("Syncing subscriptions from <info>$providerName</info>" . ($dryRun ? ' (dry-run)' : '') . '…');

        $cusDs  = new BillingCustomerDataStore();
        $subDs  = new BillingSubscriptionDataStore();
        $all    = $cusDs->findAllForProvider($providerName);
        $synced = 0;
        $errors = 0;

        foreach ($all as $cusRow) {
            $subs = $subDs->findForCustomer((int) $cusRow['id']);
            foreach ($subs as $subRow) {
                try {
                    $result = Billing::provider($providerName)->getSubscription($subRow['provider_id']);

                    if (!$dryRun) {
                        $subDs->syncFromProvider(
                            billingCustomerId: (int) $cusRow['id'],
                            provider:         $providerName,
                            providerId:       $result->id,
                            planId:           $result->planId,
                            status:           $result->status,
                            trialEnd:         $result->trialEnd,
                            periodStart:      $result->currentPeriodStart,
                            periodEnd:        $result->currentPeriodEnd,
                            canceledAt:       $result->canceledAt,
                        );
                    }

                    $output->writeln("  <comment>sub {$result->id}</comment> → <info>{$result->status}</info>");
                    $synced++;
                } catch (\Throwable $e) {
                    $output->writeln("  <error>Error syncing {$subRow['provider_id']}: {$e->getMessage()}</error>");
                    $errors++;
                }
            }
        }

        $output->writeln("\nDone. Synced: $synced, Errors: $errors");
        return $errors > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
