<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Read local merchandising signals for an order cohort from Magento's invoice and refund counters.
 */
class SalesSignals
{
    public const SCALE = 10000;
    private const DAYS = 30;

    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $stores
     * @param CampaignClock $clock
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly CampaignClock $clock
    ) {
    }

    /**
     * Report net invoiced units, net base merchandise revenue and refunded units by purchased product.
     *
     * The UTC interval is inclusive at the start and exclusive at the end. Refunds follow their order cohort.
     *
     * @param int $storeId
     * @param int[] $productIds
     * @return array{from: string, until: string, currency: string,
     *               products: array<int, array{units: int, revenue: int, refunds: int}>}
     */
    public function read(int $storeId, array $productIds): array
    {
        if ($storeId <= 0) {
            throw new LocalizedException(__('Select a storefront view to review commercial ranking.'));
        }
        if (count($productIds) > Planner::LIMIT) {
            throw new LocalizedException(__('Commercial ranking supports up to %1 products.', Planner::LIMIT));
        }
        $products = [];
        foreach ($productIds as $productId) {
            if (!is_int($productId) || $productId <= 0) {
                throw new LocalizedException(__('Commercial ranking requires valid product IDs.'));
            }
            $products[$productId] = ['units' => 0, 'revenue' => 0, 'refunds' => 0];
        }

        $currency = (string)$this->stores->getStore($storeId)->getBaseCurrencyCode();
        if (!preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw new LocalizedException(__('The store base currency is unavailable for commercial ranking.'));
        }
        $utc = new DateTimeZone('UTC');
        $local = (new DateTimeImmutable($this->clock->now(), $utc))
            ->setTimezone(new DateTimeZone($this->clock->zone($storeId)));
        $from = $local->modify('-' . self::DAYS . ' days')->setTime(0, 0)->setTimezone($utc)->format('Y-m-d H:i:s');
        $until = $local->setTime(0, 0)->setTimezone($utc)->format('Y-m-d H:i:s');

        if ($products) {
            foreach ($this->aggregate($storeId, array_keys($products), $from, $until, $currency) as $row) {
                if ((int)$row['mixed_currency']) {
                    throw new LocalizedException(
                        __('The selected sales include a different or missing base currency.')
                    );
                }
                $products[(int)$row['product_id']] = [
                    'units' => $this->integer($row['units']),
                    'revenue' => $this->integer($row['revenue']),
                    'refunds' => $this->integer($row['refunds'])
                ];
            }
        }

        return compact('from', 'until', 'currency', 'products');
    }

    /**
     * Group bundle rows by the purchased line before summing product totals in one sales query.
     *
     * @param int $storeId
     * @param int[] $productIds
     * @param string $from
     * @param string $until
     * @param string $currency
     */
    private function aggregate(int $storeId, array $productIds, string $from, string $until, string $currency): array
    {
        $db = $this->resource->getConnection('sales');
        $itemTable = $this->resource->getTableName('sales_order_item', 'sales');
        $bundle = "item.product_type = 'bundle'";
        $options = "IF(JSON_VALID(item.product_options), item.product_options, '{}')";
        $calculation = "JSON_UNQUOTE(JSON_EXTRACT($options, '$.product_calculations'))";
        $componentPriced = "$bundle AND $calculation = '" . AbstractType::CALCULATE_CHILD . "'";
        $dynamicBundle = "MAX($componentPriced) = 1";
        $units = $this->invoiced('item');
        $retained = $this->retained('item');
        $componentUnits = $this->invoiced('component');
        $componentRetained = $this->retained('component');
        $itemRevenue = $this->revenue('item');
        $componentRevenue = $this->revenue('component');

        // For a component-priced bundle, the least available component determines complete bundle equivalents.
        // Parent quantities may include dummy invoice and refund entries for each component transaction.
        $equivalents = 'COALESCE(item.qty_ordered, 0) / NULLIF(component.qty_ordered, 0)';
        $bundleUnits = "COALESCE(MIN(CAST($componentUnits AS DECIMAL(24, 8)) * $equivalents), 0)";
        $bundleRetained = "COALESCE(MIN(CAST($componentRetained AS DECIMAL(24, 8)) * $equivalents), 0)";
        $lines = $db->select()
            ->from(['sale' => $this->resource->getTableName('sales_order', 'sales')], [])
            ->joinInner(['item' => $itemTable], 'item.order_id = sale.entity_id', [])
            ->joinLeft(
                ['component' => $itemTable],
                'component.order_id = item.order_id AND component.parent_item_id = item.item_id AND '
                    . $componentPriced,
                []
            )
            ->columns([
                'product_id' => 'item.product_id',
                'invoiced' => new Expression("CASE WHEN $dynamicBundle THEN $bundleUnits ELSE MAX($units) END"),
                'retained' => new Expression("CASE WHEN $dynamicBundle THEN $bundleRetained ELSE MAX($retained) END"),
                'revenue' => new Expression("CASE WHEN $dynamicBundle THEN SUM($componentRevenue) "
                    . "ELSE MAX($itemRevenue) END"),
                'mixed_currency' => new Expression('MAX(CASE WHEN CAST(sale.base_currency_code AS BINARY) = :currency '
                    . 'THEN 0 ELSE 1 END)')
            ])
            ->where('sale.store_id = ?', $storeId)
            ->where('sale.created_at >= ?', $from)
            ->where('sale.created_at < ?', $until)
            ->where("COALESCE(sale.state, '') <> ?", Order::STATE_CANCELED)
            ->where('item.parent_item_id IS NULL OR item.parent_item_id = 0')
            ->where('item.product_id IN (?)', $productIds)
            ->group(['item.item_id', 'item.product_id']);

        $scale = self::SCALE;
        $select = $db->select()->from(['line' => $lines], [
            'product_id',
            'units' => new Expression("CAST(SUM(retained) * $scale AS DECIMAL(65, 0))"),
            'revenue' => new Expression("CAST(SUM(revenue) * $scale AS DECIMAL(65, 0))"),
            'refunds' => new Expression("CAST(SUM(invoiced - retained) * $scale AS DECIMAL(65, 0))"),
            'mixed_currency' => new Expression('MAX(mixed_currency)')
        ])->where('invoiced > 0 OR revenue <> 0')->group('product_id');

        return $db->fetchAll($select, ['currency' => $currency]);
    }

    /**
     * Bound invoiced units by the ordered quantity remaining after cancellations.
     *
     * @param string $alias Static SQL item alias
     */
    private function invoiced(string $alias): string
    {
        return "GREATEST(LEAST(COALESCE($alias.qty_invoiced, 0), "
            . "COALESCE($alias.qty_ordered, 0) - COALESCE($alias.qty_canceled, 0)), 0)";
    }

    /**
     * Count credit memo units once and prevent negative retained units.
     *
     * @param string $alias Static SQL item alias
     */
    private function retained(string $alias): string
    {
        return 'GREATEST(' . $this->invoiced($alias) . " - GREATEST(COALESCE($alias.qty_refunded, 0), 0), 0)";
    }

    /**
     * Use merchandise line amounts and the corresponding pre-tax discounts on both sides of the refund.
     *
     * @param string $alias Static SQL item alias
     */
    private function revenue(string $alias): string
    {
        return "COALESCE($alias.base_row_invoiced, 0) - COALESCE($alias.base_discount_invoiced, 0) "
            . "+ COALESCE($alias.base_discount_tax_compensation_invoiced, 0) "
            . "- COALESCE($alias.base_amount_refunded, 0) + COALESCE($alias.base_discount_refunded, 0) "
            . "- COALESCE($alias.base_discount_tax_compensation_refunded, 0)";
    }

    /**
     * Preserve exact fixed-point results and fail if a database total falls outside PHP's integer range.
     *
     * @param int|string $decimal
     */
    private function integer(int|string $decimal): int
    {
        $integer = filter_var($decimal, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new LocalizedException(__('A sales total is too large to rank safely.'));
        }
        return $integer;
    }
}
