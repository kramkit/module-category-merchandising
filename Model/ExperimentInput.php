<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

class ExperimentInput
{
    public const MAX_COUNT = 1000000000;
    public const COUNTS = ['exposed', 'clickers', 'cart_users', 'buyers', 'returned_buyers'];

    /** @var string */
    public readonly string $action;
    /** @var string|null */
    public readonly ?string $comparison;
    /** @var float|null */
    public readonly ?float $baseline;
    /** @var float|null */
    public readonly ?float $mde;
    /** @var float|null */
    public readonly ?float $returnLimit;
    /** @var bool */
    public readonly bool $reviewComplete;
    /** @var array<string, array<string, int>> */
    public readonly array $groups;

    /**
     * Accept only planning parameters and aggregate groups.
     *
     * @param string $payload
     */
    public function __construct(string $payload)
    {
        $data = strlen($payload) <= 1200 ? json_decode($payload, true, 4) : null;
        $action = $data['action'] ?? null;
        $comparison = $action === 'analyze' ? ($data['comparison'] ?? null) : null;
        $randomized = $comparison === 'randomized';
        $planning = $action === 'plan' || $randomized;
        $keys = match (true) {
            $action === 'plan' => ['action', 'baseline', 'mde'],
            $action === 'analyze' && $randomized => [
                'action', 'comparison', 'baseline', 'mde', 'return_limit', 'review_complete', 'control', 'treatment'
            ],
            $action === 'analyze' && $comparison === 'historical' => ['action', 'comparison', 'control', 'treatment'],
            default => []
        };
        if (!$keys || !is_array($data) || !$this->hasKeys($data, $keys)
            || ($randomized && !is_bool($data['review_complete']))
        ) {
            throw new LocalizedException(__('Enter the required aggregate experiment inputs.'));
        }

        $this->action = $action;
        $this->comparison = $comparison;
        $this->baseline = $planning ? $this->percentage($data['baseline']) : null;
        $this->mde = $planning ? $this->percentage($data['mde']) : null;
        if ($planning && ($this->baseline <= 0 || $this->mde <= 0 || $this->baseline + $this->mde >= 100)) {
            throw new LocalizedException(__(
                'Use a positive baseline and detectable lift whose sum is below 100%. Enter lift in percentage points.'
            ));
        }
        $this->returnLimit = $randomized ? $this->percentage($data['return_limit']) : null;
        $this->reviewComplete = $randomized && $data['review_complete'];
        $this->groups = $action === 'analyze' ? [
            'control' => $this->counts($data['control']),
            'treatment' => $this->counts($data['treatment'])
        ] : [];
    }

    /**
     * Check the exact set of accepted fields.
     *
     * @param array $data
     * @param array $keys
     */
    private function hasKeys(array $data, array $keys): bool
    {
        return count($data) === count($keys) && !array_diff_key(array_flip($keys), $data);
    }

    /**
     * Validate a rate or absolute percentage-point input.
     *
     * @param mixed $value
     */
    private function percentage(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0 || $value > 100
            || (float)$value !== round($value, 6)
        ) {
            throw new LocalizedException(__('Enter rates and thresholds from 0 to 100 with up to six decimal places.'));
        }
        return (float)$value;
    }

    /**
     * Validate that distinct outcome counts fit their denominators.
     *
     * @param mixed $group
     */
    private function counts(mixed $group): array
    {
        if (!is_array($group) || !$this->hasKeys($group, self::COUNTS)) {
            throw new LocalizedException(__('Enter the five aggregate counts for each group.'));
        }
        foreach ($group as $count) {
            if (!is_int($count) || $count < 0 || $count > self::MAX_COUNT) {
                throw new LocalizedException(__('Enter whole shopper counts from 0 to 1,000,000,000.'));
            }
        }
        if (max($group['clickers'], $group['cart_users'], $group['buyers']) > $group['exposed']
            || $group['returned_buyers'] > $group['buyers']
        ) {
            throw new LocalizedException(__(
                'Clickers, cart users and buyers must each fit within exposures. '
                . 'Returned buyers must fit within buyers.'
            ));
        }
        return $group;
    }
}
