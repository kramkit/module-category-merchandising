<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Integration;

use KramKit\CategoryMerchandising\Model\CampaignClock;
use KramKit\CategoryMerchandising\Model\SalesSignals;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[DbIsolation]
class SalesSignalsTest extends TestCase
{
    private const STORE = 1;
    private const FROM = '2026-02-16 05:00:00';
    private const UNTIL = '2026-03-18 04:00:00';
    private const SIMPLE = 9012341;
    private const CONFIGURABLE = 9012342;
    private const VARIANT = 9012343;
    private const FIXED_BUNDLE = 9012344;
    private const DYNAMIC_BUNDLE = 9012345;
    private const COMPONENT = 9012346;
    private const NO_SALES = 9012347;

    /** @var AdapterInterface */
    private AdapterInterface $db;

    /** @var string */
    private string $orders;

    /** @var string */
    private string $items;

    /** @var bool */
    private bool $ownTransaction = false;

    /** @var SalesSignals */
    private SalesSignals $signals;

    protected function setUp(): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $this->db = $resource->getConnection('sales');
        $this->orders = $resource->getTableName('sales_order', 'sales');
        $this->items = $resource->getTableName('sales_order_item', 'sales');
        $this->ownTransaction = !$this->db->getTransactionLevel();
        if ($this->ownTransaction) {
            $this->db->beginTransaction();
        }
        $store = $this->createStub(Store::class);
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $clock = $this->createStub(CampaignClock::class);
        $clock->method('now')->willReturn('2026-03-18 12:00:00');
        $clock->method('zone')->willReturn('America/New_York');
        $this->signals = new SalesSignals($resource, $stores, $clock);
    }

    protected function tearDown(): void
    {
        if ($this->ownTransaction) {
            $this->db->rollBack();
        }
    }

    public function testAggregatesRefundsAndDiscountsAcrossTheStoreOrderCohort(): void
    {
        $order = $this->order(['created_at' => self::FROM, 'order_currency_code' => 'EUR']);
        $this->item($order, self::SIMPLE, [
            'qty_ordered' => '3.2500', 'qty_invoiced' => '2.2500', 'qty_canceled' => '1.0000',
            'qty_refunded' => '0.2500', 'base_row_invoiced' => '123.4567',
            'base_discount_invoiced' => '10.0000', 'base_discount_tax_compensation_invoiced' => '1.0000',
            'base_amount_refunded' => '13.4000', 'base_discount_refunded' => '1.2000',
            'base_discount_tax_compensation_refunded' => '0.2000', 'base_tax_invoiced' => '29.0000'
        ]);
        $last = $this->order(['created_at' => '2026-03-18 03:59:59']);
        $this->item($last, self::SIMPLE, ['qty_invoiced' => '0.5000', 'base_row_invoiced' => '8.7654']);
        $this->item($this->order(['created_at' => '2026-02-16 04:59:59']), self::SIMPLE);
        $this->item($this->order(['created_at' => self::UNTIL]), self::SIMPLE);
        $this->item($this->order(['store_id' => 0]), self::SIMPLE);
        $this->item($this->order(['state' => Order::STATE_CANCELED]), self::SIMPLE);
        $this->item($this->order(['base_currency_code' => 'GBP']), self::NO_SALES, [
            'qty_invoiced' => 0, 'base_row_invoiced' => 0
        ]);

        self::assertSame([
            'from' => self::FROM,
            'until' => self::UNTIL,
            'currency' => 'USD',
            'products' => [
                self::SIMPLE => ['units' => 25000, 'revenue' => 1108221, 'refunds' => 2500],
                self::NO_SALES => ['units' => 0, 'revenue' => 0, 'refunds' => 0]
            ]
        ], $this->signals->read(self::STORE, [self::SIMPLE, self::NO_SALES, self::SIMPLE]));
    }

    public function testAttributesConfigurableAndBundleActivityToThePurchasedProduct(): void
    {
        $order = $this->order();
        $configurable = $this->item($order, self::CONFIGURABLE, [
            'product_type' => 'configurable', 'qty_ordered' => 2, 'qty_invoiced' => 2, 'qty_refunded' => 1,
            'base_row_invoiced' => 100, 'base_discount_invoiced' => 10,
            'base_amount_refunded' => 50, 'base_discount_refunded' => 5
        ]);
        $this->item($order, self::VARIANT, [
            'parent_item_id' => $configurable, 'qty_ordered' => 2, 'qty_invoiced' => 2, 'qty_refunded' => 1,
            'base_row_invoiced' => 0
        ]);
        $this->item($order, self::VARIANT, ['qty_ordered' => 3, 'qty_invoiced' => 3, 'base_row_invoiced' => 80]);

        $fixed = $this->item($order, self::FIXED_BUNDLE, [
            'product_type' => 'bundle', 'product_options' => '{"product_calculations":1}',
            'qty_ordered' => 2, 'qty_invoiced' => 2, 'qty_refunded' => 1,
            'base_row_invoiced' => 80, 'base_amount_refunded' => 40
        ]);
        $this->item($order, self::COMPONENT, [
            'parent_item_id' => $fixed, 'qty_ordered' => 6, 'qty_invoiced' => 6, 'qty_refunded' => 3,
            'base_row_invoiced' => 80
        ]);

        $dynamic = $this->item($order, self::DYNAMIC_BUNDLE, [
            'product_type' => 'bundle', 'product_options' => '{"product_calculations":0}',
            'qty_ordered' => 2, 'qty_invoiced' => 8, 'qty_refunded' => 8, 'base_row_invoiced' => 140
        ]);
        $this->item($order, self::COMPONENT, [
            'parent_item_id' => $dynamic, 'qty_ordered' => 6, 'qty_invoiced' => 6, 'qty_refunded' => 3,
            'base_row_invoiced' => 60, 'base_discount_invoiced' => 6,
            'base_amount_refunded' => 30, 'base_discount_refunded' => 3
        ]);
        $this->item($order, self::VARIANT, [
            'parent_item_id' => $dynamic, 'qty_ordered' => 8, 'qty_invoiced' => 6, 'qty_canceled' => 2,
            'base_row_invoiced' => 80, 'base_discount_invoiced' => 8
        ]);

        self::assertSame([
            self::CONFIGURABLE => ['units' => 10000, 'revenue' => 450000, 'refunds' => 10000],
            self::VARIANT => ['units' => 30000, 'revenue' => 800000, 'refunds' => 0],
            self::FIXED_BUNDLE => ['units' => 10000, 'revenue' => 400000, 'refunds' => 10000],
            self::DYNAMIC_BUNDLE => ['units' => 10000, 'revenue' => 990000, 'refunds' => 5000],
            self::COMPONENT => ['units' => 0, 'revenue' => 0, 'refunds' => 0]
        ], $this->signals->read(self::STORE, [
            self::CONFIGURABLE, self::VARIANT, self::FIXED_BUNDLE, self::DYNAMIC_BUNDLE, self::COMPONENT
        ])['products']);
    }

    #[DataProvider('incompatibleCurrencies')]
    public function testRejectsRelevantIncompatibleBaseCurrency(?string $currency): void
    {
        $this->item($this->order(), self::SIMPLE);
        $this->item($this->order(['base_currency_code' => $currency]), self::SIMPLE);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('different or missing base currency');
        $this->signals->read(self::STORE, [self::SIMPLE]);
    }

    public static function incompatibleCurrencies(): iterable
    {
        yield 'previous base currency' => ['EUR'];
        yield 'unrecorded base currency' => [null];
        yield 'invalid case' => ['usd'];
    }

    public function testRejectsAmountsOutsideFixedPointIntegerRange(): void
    {
        $this->item($this->order(), self::SIMPLE, ['base_row_invoiced' => '922337203685477.5808']);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('too large to rank safely');
        $this->signals->read(self::STORE, [self::SIMPLE]);
    }

    private function order(array $data = []): int
    {
        $this->db->insert($this->orders, $data + [
            'increment_id' => 'kk-sales-' . bin2hex(random_bytes(6)),
            'store_id' => self::STORE, 'state' => Order::STATE_PROCESSING,
            'created_at' => '2026-03-01 14:00:00', 'base_currency_code' => 'USD',
            'order_currency_code' => 'USD', 'base_shipping_invoiced' => '15.0000'
        ]);
        return (int)$this->db->lastInsertId($this->orders);
    }

    private function item(int $orderId, int $productId, array $data = []): int
    {
        $this->db->insert($this->items, $data + [
            'order_id' => $orderId, 'product_id' => $productId, 'product_type' => 'simple',
            'qty_ordered' => 1, 'qty_invoiced' => 1, 'base_row_invoiced' => '9.9500'
        ]);
        return (int)$this->db->lastInsertId($this->items);
    }
}
