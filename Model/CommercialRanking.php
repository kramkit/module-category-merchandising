<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * Keep sensitive totals out of ordinary catalog reads and listing observations.
 */
class CommercialRanking
{
    public const RESOURCE = 'KramKit_CategoryMerchandising::sales';

    /**
     * @param AuthorizationInterface $authorization
     * @param SalesSignals $signals
     */
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly SalesSignals $signals
    ) {
    }

    /**
     * Enforce access here as well as in Admin so reopening a draft cannot bypass the gate.
     *
     * @param Selection $selection
     * @param array $catalog
     */
    public function apply(Selection $selection, array $catalog): array
    {
        if (!$selection->usesSales()) {
            return $catalog;
        }
        if (!$this->authorization->isAllowed('KramKit_CategoryMerchandising::preview')
            || !$this->authorization->isAllowed(self::RESOURCE)
        ) {
            throw new LocalizedException(__('Ranking by store sales requires additional access.'));
        }
        if ($selection->storeId !== $catalog['storeId'] || !$catalog['products']) {
            throw new LocalizedException(__('Select a store view and a category with direct products.'));
        }
        $data = $this->signals->read($selection->storeId, array_column($catalog['products'], 'id'));
        $withSales = 0;
        foreach ($catalog['products'] as $index => $product) {
            $sales = $data['products'][$product['id']] ?? [];
            if (!is_int($sales['units'] ?? null) || !is_int($sales['revenue'] ?? null)
                || !is_int($sales['refunds'] ?? null)
            ) {
                throw new LocalizedException(__('The sales totals are incomplete. Refresh the preview.'));
            }
            $catalog['products'][$index]['sales'] = $sales;
            $withSales += (int)($sales[$selection->strategy] > 0);
        }
        $catalog['period'] = [
            'from' => $data['from'],
            'until' => $data['until'],
            'currency' => $data['currency'],
            'positive' => $withSales
        ];
        return $catalog;
    }
}
