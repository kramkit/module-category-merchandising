<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Cron;

use KramKit\CategoryMerchandising\Model\AuditHistory;
use KramKit\CategoryMerchandising\Model\ImportAudit;
use Psr\Log\LoggerInterface;

/**
 * A separate scheduler keeps all storefront checks outside bulk publication transactions.
 */
class AuditImports
{
    /**
     * @param AuditHistory $history
     * @param ImportAudit $audit
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AuditHistory $history,
        private readonly ImportAudit $audit,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Limit wall time between attempts. Never interrupt an audit after it has started.
     */
    public function execute(): void
    {
        $deadline = microtime(true) + 20;
        foreach ($this->history->due() as $id) {
            try {
                $this->audit->run((int)$id);
            } catch (\Throwable $error) {
                $this->logger->error('Import audit dispatch failed.', ['audit' => $id, 'exception' => $error]);
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }
    }
}
