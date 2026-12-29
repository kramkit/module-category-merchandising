<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Console\Command;

use KramKit\CategoryMerchandising\Model\OperationalStatus;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Provide read-only monitoring for operators and deployment scripts.
 */
class StatusCommand extends Command
{
    /**
     * @param OperationalStatus $status
     */
    public function __construct(private readonly OperationalStatus $status)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:merchandising:status')
            ->setDescription('Check category merchandising cron, indexes and outstanding work')
            ->addOption('drain', null, InputOption::VALUE_NONE, 'Check for active workers and automation')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print a machine-readable report');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $report = $this->status->read((bool)$input->getOption('drain'));
        } catch (\Throwable $error) {
            $output->writeln($input->getOption('json') ? '{"ok":false,"error":"unavailable"}'
                : 'Status unavailable. Check the schema, database and indexers.');
            return Cli::RETURN_FAILURE;
        }
        if ($input->getOption('json')) {
            $output->writeln(json_encode($report, JSON_THROW_ON_ERROR));
        } else {
            $output->writeln('Category Merchandising · ' . $report['utc'] . ' UTC');
            $output->writeln(sprintf(
                'Bulk jobs %d · Pending checks %d · Campaigns %d · Automatic rules %d · Running workers %d',
                $report['work']['bulk'],
                $report['work']['audit'],
                $report['work']['campaign'],
                $report['work']['rules'],
                $report['running']
            ));
            if ($report['mode'] === 'drain') {
                $output->writeln($report['ok'] ? 'No outstanding automation.' : 'Resolve active automation first.');
            } else {
                $output->writeln(sprintf(
                    'Indexes %s · Overdue checks %d · Stalled jobs %d',
                    $report['indexReady'] ? 'ready' : 'pending',
                    $report['overdueAudits'],
                    $report['stalledJobs']
                ));
                foreach ($report['workers'] as $code => $worker) {
                    $output->writeln(sprintf(
                        '%s · %s · %s · %s',
                        $code,
                        $worker['status'],
                        $worker['finished'] ? $worker['finished'] . ' UTC' : 'No finish time',
                        $worker['healthy'] ? 'OK' : 'Check cron'
                    ));
                }
            }
        }
        return $report['ok'] ? Cli::RETURN_SUCCESS : Cli::RETURN_FAILURE;
    }
}
