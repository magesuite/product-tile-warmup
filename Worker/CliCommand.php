<?php

declare(strict_types=1);

namespace MageSuite\ProductTileWarmup\Worker;

class CliCommand extends \Symfony\Component\Console\Command\Command
{
    protected const COMMAND_NAME = 'warmup:worker';

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME);

        $this->addOption(
            'configuration_file',
            'c',
            \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED,
            'Configuration file'
        );

        $this->addOption(
            'store_id',
            's',
            \Symfony\Component\Console\Input\InputOption::VALUE_OPTIONAL | \Symfony\Component\Console\Input\InputOption::VALUE_IS_ARRAY,
            'Store id'
        );

        $this->addOption(
            'group_id',
            'g',
            \Symfony\Component\Console\Input\InputOption::VALUE_OPTIONAL,
            'Group id'
        );

        $this->addOption(
            'output_to_console',
            'oc',
            \Symfony\Component\Console\Input\InputOption::VALUE_OPTIONAL,
            'Output logs to console'
        );
    }

    protected function execute(
        \Symfony\Component\Console\Input\InputInterface $input,
        \Symfony\Component\Console\Output\OutputInterface $output
    ): int {
        $worker = new Worker($input->getOptions());
        $worker->execute();

        return \Magento\Framework\Console\Cli::RETURN_SUCCESS;
    }
}
