<?php
declare(strict_types=1);

namespace Vendor\Module\Console\Command;

use Magento\Setup\Console\Command\UpgradeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Core setup:upgrade, exactly as the installed Magento version ships it, minus its last step (app:config:import).
 *
 * For a project whose app/etc/config.php carries `scopes`, `themes` or `system` for the build (static content and
 * compile without a database) while the DATABASE is the truth for websites, stores and settings. app:config:import
 * makes the database match the file: it creates, updates and DELETES websites, store groups and stores, without asking
 * when there is no terminal, and setup:upgrade calls it in --dry-run too.
 *
 * Core looks the import up in the console application. A command added under that name replaces it for this process
 * only: no copy of core code (every step a later Magento adds to setup:upgrade runs here too), no plugin, no change to
 * bin/magento. Same options as setup:upgrade, given before or after its name.
 *
 * Install: copy into a module of yours, change the namespace and NAME, and register it in that module's etc/di.xml:
 *   <type name="Magento\Framework\Console\CommandListInterface"><arguments><argument name="commands" xsi:type="array">
 *       <item name="setupUpgradeNoImport" xsi:type="object">Vendor\Module\Console\Command\SetupUpgradeNoImport</item>
 *   </argument></arguments></type>
 * Check: bin/magento vendor:setup:upgrade --dry-run=1   must print "app:config:import skipped".
 */
class SetupUpgradeNoImport extends Command
{
    private const NAME = 'vendor:setup:upgrade';
    private const IMPORT = 'app:config:import';
    /** How core reaches the import (2.4.7 to 2.4.9). If core stops doing it this way the replacement is never asked. */
    private const CORE_CALL = 'getApplication()->find(ConfigImportCommand::COMMAND_NAME)';

    protected function configure(): void
    {
        $this->setName(self::NAME)
            ->setDescription('setup:upgrade without the config import (takes the options of setup:upgrade)')
            ->ignoreValidationErrors(); // the options are core's: they are passed on untouched
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $app = $this->getApplication();
        $skip = new class (self::IMPORT) extends Command {
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $output->writeln('<info>' . $this->getName() . ' skipped: websites, stores, themes and settings stay as they are in the database</info>');
                return Command::SUCCESS;
            }
        };
        method_exists($app, 'addCommand') ? $app->addCommand($skip) : $app->add($skip); // add() goes away in symfony/console 8
        $argv = $_SERVER['argv'] ?? [];
        $own = array_search(self::NAME, $argv, true);
        $core = (string)@file_get_contents((string)(new \ReflectionClass(UpgradeCommand::class))->getFileName());
        // never start the upgrade with the real import still reachable, or without the options that were given
        if ($own === false || $app->find(self::IMPORT) !== $skip || !str_contains($core, self::CORE_CALL)) {
            $output->writeln('<error>' . self::NAME . ': nothing was run. ' . ($own === false
                ? 'Call it by its full name.'
                : self::IMPORT . ' cannot be replaced in this Magento version: setup:upgrade no longer calls it through the console application.')
                . '</error>');
            return Command::FAILURE;
        }
        // every token but this command's name: options given before the name (--dry-run=1 <name>) count too
        array_splice($argv, $own, 1);
        $coreInput = new ArgvInput(array_merge(['', 'setup:upgrade'], array_slice($argv, 1)));
        $coreInput->setInteractive($input->isInteractive());
        return $app->find('setup:upgrade')->run($coreInput, $output);
    }
}
