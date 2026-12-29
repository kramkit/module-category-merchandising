<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use JsonException;
use Magento\Framework\Exception\LocalizedException;

/**
 * Hash the native category snapshot in the same JSON format as the bulk preview.
 */
class AuditFingerprint
{
    private const CHUNK_SIZE = 128;

    /**
     * Digest all rows in bounded chunks.
     *
     * @param array $identity Category, store, website, path and latest change from the bulk snapshot.
     * @param iterable $rows Database rows in ascending position and product ID order.
     * @return array{baseline: string, total: int}
     * @throws LocalizedException
     */
    public function calculate(array $identity, iterable $rows): array
    {
        $hash = hash_init('sha256');
        $chunk = [];
        $total = 0;
        $previousPosition = null;
        $previousId = 0;

        try {
            hash_update($hash, '[' . json_encode($identity, JSON_THROW_ON_ERROR) . ',[');
            foreach ($rows as $row) {
                if (++$total > BulkOrder::LIMIT) {
                    throw new LocalizedException(
                        __('Choose a category with 1 to %1 direct products.', BulkOrder::LIMIT)
                    );
                }
                if (!is_array($row) || count($row) !== 4 || !is_string($row['sku'] ?? null)) {
                    throw new LocalizedException(__('The category product order is invalid.'));
                }
                $link = $this->toInteger($row['link'] ?? null);
                $id = $this->toInteger($row['id'] ?? null);
                $position = $this->toInteger($row['position'] ?? null);
                if ($link === null || $id === null || $position === null
                    || ($previousPosition !== null && $position < $previousPosition)
                    || ($position === $previousPosition && $id <= $previousId)
                ) {
                    throw new LocalizedException(__('The category product order is invalid.'));
                }

                if (count($chunk) === self::CHUNK_SIZE) {
                    hash_update($hash, $this->encodeRows($chunk) . ',');
                    $chunk = [];
                }
                $row['link'] = $link;
                $row['id'] = $id;
                $row['position'] = $position;
                $chunk[] = $row;
                $previousPosition = $position;
                $previousId = $id;
            }
            if ($total === 0) {
                throw new LocalizedException(__('Choose a category with 1 to %1 direct products.', BulkOrder::LIMIT));
            }
            hash_update($hash, $this->encodeRows($chunk) . ']]');
        } catch (JsonException $exception) {
            throw new LocalizedException(__('The category product order is invalid.'), $exception);
        }

        return ['baseline' => hash_final($hash), 'total' => $total];
    }

    /**
     * Remove the chunk's outer brackets so the rows join into a single JSON list.
     *
     * @param array $rows
     * @return string
     * @throws JsonException
     */
    private function encodeRows(array $rows): string
    {
        return substr(json_encode($rows, JSON_THROW_ON_ERROR), 1, -1);
    }

    /**
     * Read a decimal integer without truncation or saturation on overflow.
     *
     * @param mixed $value
     * @return int|null
     */
    private function toInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $integer = (int) $value;
        if ((string) $integer === $value) {
            return $integer;
        }
        if (preg_match('/\A[+-]?[0-9]+\z/', $value) !== 1) {
            return null;
        }
        $digits = ltrim($value, '+-0');
        $normalized = $digits === '' ? '0' : ($value[0] === '-' ? '-' : '') . $digits;
        return (string) $integer === $normalized ? $integer : null;
    }
}
