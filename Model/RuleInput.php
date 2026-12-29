<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use JsonException;
use Magento\Framework\Exception\LocalizedException;
use stdClass;

/**
 * Validate and normalize a bounded rule document before it reaches the planner.
 */
class RuleInput
{
    private const MAX_BYTES = 131072;
    private const KEYS = [
        'name', 'source', 'mode', 'conditions', 'minimum', 'exclude', 'keep', 'boost', 'demote', 'locks', 'automatic'
    ];
    private const OPERATORS = [
        'sku' => ['eq', 'contains', 'prefix'],
        'name' => ['eq', 'contains', 'prefix'],
        'type' => ['eq'],
        'manufacturer' => ['eq'],
        'color' => ['eq'],
        'size' => ['eq'],
        'price' => ['gte', 'lte'],
        'created_at' => ['gte', 'lte'],
        'available' => ['eq']
    ];

    /** @var array */
    public readonly array $data;

    /**
     * @param string $json
     * @throws LocalizedException
     */
    public function __construct(string $json)
    {
        if (strlen($json) > self::MAX_BYTES) {
            $this->invalid();
        }
        try {
            $decoded = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->invalid();
        }
        $this->checkUniqueKeys($json);
        $input = $this->object($decoded, self::KEYS);
        $name = $this->text($input['name'], 100);
        if (!is_int($input['source']) || $input['source'] < 2 || $input['source'] > 4294967295
            || !in_array($input['mode'], ['all', 'any'], true)
            || !is_int($input['minimum']) || $input['minimum'] < 0 || $input['minimum'] > 100
            || !is_bool($input['automatic'])
        ) {
            $this->invalid();
        }

        $conditions = $this->list($input['conditions'], 1, 12);
        $normalizedConditions = [];
        foreach ($conditions as $condition) {
            $row = $this->object($condition, ['field', 'operator', 'value']);
            $field = $row['field'];
            $operator = $row['operator'];
            if (!is_string($field) || !is_string($operator)
                || !isset(self::OPERATORS[$field]) || !in_array($operator, self::OPERATORS[$field], true)
            ) {
                $this->invalid();
            }
            $value = $this->text($row['value'], 255);
            if (($field === 'price' && !preg_match('/\A[0-9]+(?:\.[0-9]{1,4})?\z/', $value))
                || ($field === 'created_at' && !$this->validDate($value))
                || ($field === 'available' && !in_array($value, ['0', '1'], true))
            ) {
                $this->invalid();
            }
            $normalizedConditions[] = ['field' => $field, 'operator' => $operator, 'value' => $value];
        }

        $directives = [];
        foreach (['exclude', 'keep', 'boost', 'demote'] as $key) {
            $directives[$key] = $this->skus($input[$key]);
        }
        $locks = [];
        $slots = [];
        $lockSkus = [];
        foreach ($this->list($input['locks'], 0, 500) as $lock) {
            $row = $this->object($lock, ['sku', 'slot']);
            $sku = $this->text($row['sku'], 64);
            $slot = $row['slot'];
            if (!is_int($slot) || $slot < 1 || $slot > 500
                || isset($slots[$slot]) || isset($lockSkus[':' . $sku])
            ) {
                $this->invalid();
            }
            $slots[$slot] = true;
            $lockSkus[':' . $sku] = true;
            $locks[] = ['sku' => $sku, 'slot' => $slot];
        }
        usort($locks, static fn (array $a, array $b): int => $a['slot'] <=> $b['slot']);

        $excluded = array_fill_keys(
            array_map(static fn (string $sku): string => ':' . $sku, $directives['exclude']),
            true
        );
        foreach (['keep', 'boost', 'demote'] as $key) {
            foreach ($directives[$key] as $sku) {
                if (isset($excluded[':' . $sku])) {
                    $this->invalid();
                }
            }
        }
        if (array_intersect($directives['exclude'], array_column($locks, 'sku'))
            || array_intersect($directives['boost'], $directives['demote'])
        ) {
            $this->invalid();
        }

        $this->data = [
            'name' => $name,
            'source' => $input['source'],
            'mode' => $input['mode'],
            'conditions' => $normalizedConditions,
            'minimum' => $input['minimum'],
            'exclude' => $directives['exclude'],
            'keep' => $directives['keep'],
            'boost' => $directives['boost'],
            'demote' => $directives['demote'],
            'locks' => $locks,
            'automatic' => $input['automatic']
        ];
    }

    /**
     * Check the exact property names before reading values.
     *
     * @param mixed $value
     * @param array $keys
     * @return array
     */
    private function object(mixed $value, array $keys): array
    {
        if (!$value instanceof stdClass) {
            $this->invalid();
        }
        $data = get_object_vars($value);
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data))) {
            $this->invalid();
        }
        return $data;
    }

    /**
     * Require an actual JSON list within its item limit.
     *
     * @param mixed $value
     * @param int $minimum
     * @param int $maximum
     * @return array
     */
    private function list(mixed $value, int $minimum, int $maximum): array
    {
        if (!is_array($value) || count($value) < $minimum || count($value) > $maximum) {
            $this->invalid();
        }
        return $value;
    }

    /**
     * Trim text and reject control characters and excessive length.
     *
     * @param mixed $value
     * @param int $maximum
     * @return string
     */
    private function text(mixed $value, int $maximum): string
    {
        if (!is_string($value) || preg_match('/[\p{Cc}\p{Cf}]/u', $value)) {
            $this->invalid();
        }
        $value = preg_replace('/\A\s+|\s+\z/u', '', $value);
        if ($value === '' || $value === null || mb_strlen($value, 'UTF-8') > $maximum) {
            $this->invalid();
        }
        return $value;
    }

    /**
     * Produce a stable, case-sensitive SKU list.
     *
     * @param mixed $value
     * @return array
     */
    private function skus(mixed $value): array
    {
        $result = [];
        $seen = [];
        foreach ($this->list($value, 0, 500) as $sku) {
            $sku = $this->text($sku, 64);
            if (isset($seen[':' . $sku])) {
                $this->invalid();
            }
            $seen[':' . $sku] = true;
            $result[] = $sku;
        }
        sort($result, SORT_STRING);
        return $result;
    }

    /**
     * Validate a calendar date without applying the server's timezone.
     *
     * @param string $value
     * @return bool
     */
    private function validDate(string $value): bool
    {
        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) === 1
            && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
    }

    /**
     * JSON decoding otherwise silently accepts repeated object keys.
     *
     * @param string $json
     */
    private function checkUniqueKeys(string $json): void
    {
        $stack = [];
        $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];
            if ($char === '{' || $char === '[') {
                $stack[] = $char === '{' ? [] : null;
            } elseif ($char === '}' || $char === ']') {
                array_pop($stack);
            } elseif ($char === '"') {
                $start = $i++;
                while ($i < $length && $json[$i] !== '"') {
                    if ($json[$i] === '\\') {
                        $i++;
                    }
                    $i++;
                }
                $end = $i;
                $next = $i + 1;
                while ($next < $length && str_contains(" \r\n\t", $json[$next])) {
                    $next++;
                }
                if ($next < $length && $json[$next] === ':') {
                    $key = ':' . json_decode(substr($json, $start, $end - $start + 1), true);
                    $index = count($stack) - 1;
                    if (isset($stack[$index][$key])) {
                        $this->invalid();
                    }
                    $stack[$index][$key] = true;
                }
            }
        }
    }

    /**
     * Report invalid input without echoing the submitted document.
     *
     * @throws LocalizedException
     */
    private function invalid(): never
    {
        throw new LocalizedException(__('Enter a valid merchandising rule.'));
    }
}
