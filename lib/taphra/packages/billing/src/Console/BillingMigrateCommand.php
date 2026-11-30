<?php
namespace Taphra\Billing\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Billing\Migrations\CreateBillingTables;

/**
 * php taphra billing:migrate
 *
 * Creates billing_customers and billing_subscriptions tables using
 * Taphra SchemaBuilder (driver-agnostic DDL).
 */
#[AsCommand(name: 'billing:migrate', description: 'Create billing_customers and billing_subscriptions tables')]
class BillingMigrateCommand extends Command
{
    protected static $defaultName        = 'billing:migrate';
    protected static $defaultDescription = 'Create billing_customers and billing_subscriptions tables';

    /** Add the --connection option (a databases.yml key). */
    protected function configure(): void
    {
        $this->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Database connection name (databases.yml); default: Billing::connection()');
    }

    /**
     * Create the billing tables on --connection, or on Billing::connection().
     * Returns FAILURE when the Taphra database layer is missing or the migration
     * throws; the error is printed, not rethrown.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!class_exists('Taphra\\DatabaseConnection') || !class_exists('Taphra\\SchemaBuilder')) {
            $output->writeln('<error>Taphra database layer not available.</error>');
            return Command::FAILURE;
        }

        try {
            $conn    = \Taphra\DatabaseConnection::load((string) ($input->getOption('connection') ?: \Taphra\Billing\Billing::connection()));
            $schema  = new \Taphra\SchemaBuilder($conn);
            $mig     = new CreateBillingTables();
            $mig->up($schema);

            $output->writeln('<info>✓ billing_customers table ready.</info>');
            $output->writeln('<info>✓ billing_subscriptions table ready.</info>');
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>Migration failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
    }
}
