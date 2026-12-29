<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Validate the bounded JSON contract before any catalog access.
 */
class Selection
{
    public const SALES = ['units', 'revenue'];
    public const STRATEGIES = ['current', 'newest', 'name', ...self::SALES];

    /** @var int */
    public readonly int $categoryId;
    /** @var int */
    public readonly int $storeId;
    /** @var string */
    public readonly string $strategy;
    /** @var bool */
    public readonly bool $availableFirst;
    /** @var array<int, int> */
    public readonly array $pins;
    /** @var bool */
    public readonly bool $restore;

    /**
     * Parse only ranking inputs. A client cannot supply its own product list or position map.
     *
     * @param string $value
     * @throws LocalizedException
     */
    public function __construct(string $value)
    {
        if (strlen($value) > 16000) {
            throw new LocalizedException(__('The preview request is too large.'));
        }
        $data = json_decode($value, true, 5);
        if (!is_array($data) || count($data) !== 6
            || !is_int($data['category'] ?? null) || $data['category'] < 2
            || !is_int($data['store'] ?? null) || $data['store'] < 1
            || !in_array($data['strategy'] ?? null, self::STRATEGIES, true)
            || !is_bool($data['availableFirst'] ?? null) || !is_bool($data['restore'] ?? null)
            || !is_array($data['pins'] ?? null) || count($data['pins']) > Planner::LIMIT
        ) {
            throw new LocalizedException(__('Check the category, store view and ranking settings.'));
        }
        foreach ($data['pins'] as $id => $slot) {
            if (!is_int($id) || $id < 1 || !is_int($slot) || $slot < 1 || $slot > Planner::LIMIT) {
                throw new LocalizedException(__('Each pin needs a product and a valid slot.'));
            }
        }
        if ($data['restore'] && ($data['pins'] || $data['availableFirst'] || $data['strategy'] !== 'current')) {
            throw new LocalizedException(__('Preview the previous order without new ranking settings.'));
        }
        ksort($data['pins']);
        $this->categoryId = $data['category'];
        $this->storeId = $data['store'];
        $this->strategy = $data['strategy'];
        $this->availableFirst = $data['availableFirst'];
        $this->pins = $data['pins'];
        $this->restore = $data['restore'];
    }

    /**
     * Sales figures are available only on the permission-checked visual board.
     */
    public function usesSales(): bool
    {
        return in_array($this->strategy, self::SALES, true);
    }

    /**
     * Return the original wire format for a saved selection.
     */
    public function settings(): array
    {
        return [
            'category' => $this->categoryId,
            'store' => $this->storeId,
            'strategy' => $this->strategy,
            'availableFirst' => $this->availableFirst,
            'pins' => $this->pins,
            'restore' => $this->restore
        ];
    }
}
