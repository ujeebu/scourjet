<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The migrate:* sub-commands other than `migrate` itself:
 *
 *   php taphra migrate:down [id]   roll back the last migration, or every one after [id]
 *   php taphra migrate:rollback    roll back the last migration
 *   php taphra migrate:reset       roll back every migration, then run them all again
 *   php taphra migrate:status      show which migrations ran and which are pending
 *
 * Each one runs the matching Migration::console() sub-command, so the
 * behaviour is the same as `php taphra migration <sub-command>`.
 */
class MigrateActionCommand extends MigrateCommand
{
    /**
     * @param string $subcommand  Migration::console() sub-command, e.g. 'down'.
     * @param string $name        Console name, e.g. 'migrate:down'.
     * @param string $summary     One-line description for `php taphra list`.
     * @param bool   $takesId     Whether the command accepts an optional migration ID.
     */
    public function __construct(
        private readonly string $subcommand,
        string $name,
        private readonly string $summary,
        private readonly bool $takesId = false,
    ) {
        parent::__construct($name);
    }

    /**
     * The built-in migrate:* sub-commands.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        return [
            new self('down', 'migrate:down', "Roll back the last migration, or every migration after [id] ('reset' rolls back all)", true),
            new self('rollback', 'migrate:rollback', 'Roll back the last migration'),
            new self('reset', 'migrate:reset', 'Roll back every migration, then run them all again'),
            new self('status', 'migrate:status', 'Show which migrations ran and which are pending'),
        ];
    }

    /**
     * Set the description, the optional id argument when the sub-command takes
     * one, and the --dry-run option for every sub-command but status.
     */
    protected function configure(): void
    {
        $this->setDescription($this->summary);
        if ($this->takesId) {
            $this->addArgument('id', InputArgument::OPTIONAL, "Migration ID to roll back to ('reset' rolls back all)");
        }
        if ($this->subcommand !== 'status') {
            $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show which migrations would run without executing them');
        }
    }

    /**
     * Run the Migration::console() sub-command, with the id and --dry-run when
     * given, and return its exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $args = [$this->subcommand];
        if ($this->takesId) {
            $args[] = $input->getArgument('id');
        }
        if ($input->hasOption('dry-run') && $input->getOption('dry-run')) {
            $args[] = '--dry-run';
        }
        return $this->runLegacy($args, $output);
    }
}
