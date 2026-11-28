<?php
namespace Taphra\Billing\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Billing\Migrations\CreateBillingTables;

/**
 * php taphra billing:migrate
 *
 * Creates billing_customers and billing_subscriptions tables using
 * Taphra SchemaBuilder (driver-agnostic DDL).
 */
class BillingMigrateCommand extends Command
{
    protected static $defaultName        = 'billing:migrate';
    protected static $defaultDescription = 'Create billing_customers and billing_subscriptions tables';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!class_exists('\\Taphra\\SqlConnectionManager')) {
            $output->writeln('<error>Taphra database layer not available.</error>');
            return Command::FAILURE;
        }

        try {
            $conn    = \Taphra\SqlConnectionManager::getInstance()->getConnection('main');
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
