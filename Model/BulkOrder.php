<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Generator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * Export the current native category order and plan an order from absolute SKU pins.
 */
class BulkOrder
{
    public const LIMIT = 50000;
    public const MAX_BYTES = 8388608;
    private const MAX_REPORTED_ERRORS = 100;

    /**
     * Fill unpinned slots in the existing order and preserve native positions for a no-op.
     *
     * @param array $products Rows with integer id and position, and string sku, in position and ID order.
     * @param string $csv
     * @return array
     * @throws LocalizedException
     */
    public function plan(array $products, string $csv): array
    {
        $skuToId = $this->indexCatalog($products);
        $result = ['errors' => [], 'errorCount' => 0, 'targets' => [], 'pins' => []];
        if (strlen($csv) > self::MAX_BYTES) {
            $this->recordError($result, 1, __('The CSV file exceeds 8 MiB.'));
            return $result;
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $this->recordError($result, 1, __('Upload a valid UTF-8 CSV file.'));
            return $result;
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        if ($csv === '') {
            $this->recordError($result, 1, __('Use the CSV header sku,slot.'));
            return $result;
        }

        $size = count($products);
        $idBySlot = [];
        $lineById = [];
        $rowCount = 0;
        foreach ($this->readRecords($csv) as $line => $fields) {
            if ($line === 1) {
                if ($fields !== ['sku', 'slot']) {
                    $this->recordError($result, $line, __('Use the CSV header sku,slot.'));
                }
                continue;
            }
            if (++$rowCount > self::LIMIT) {
                $this->recordError($result, $line, __('Use at most %1 CSV data rows.', self::LIMIT));
                break;
            }
            if ($fields === null) {
                $this->recordError($result, $line, __('Enter two comma-separated fields, sku and slot.'));
                continue;
            }

            [$sku, $slotText] = $fields;
            $message = $this->validatePin($skuToId, $lineById, $idBySlot, $size, $sku, $slotText);
            if ($message !== null) {
                $this->recordError($result, $line, $message);
                continue;
            }

            $id = $skuToId['sku:' . $sku];
            $idBySlot[(int) $slotText] = $id;
            $lineById[$id] = $line;
        }
        if ($products && !$rowCount && !$result['errorCount']) {
            $this->recordError($result, 2, __('Include at least one SKU and slot after the header.'));
        }
        if ($result['errorCount'] === 0) {
            $result['targets'] = $this->resolvePositions($products, $idBySlot, $lineById);
            $result['pins'] = $lineById;
        }
        return $result;
    }

    /**
     * Export an editable CSV whose SKU field values can be imported unchanged.
     *
     * @param array $products Rows with integer id and position, and string sku, in position and ID order.
     * @return string
     * @throws LocalizedException
     */
    public function export(array $products): string
    {
        $this->indexCatalog($products);
        $csv = "sku,slot\r\n";
        foreach ($products as $index => $product) {
            $sku = $product['sku'];
            $slot = $index + 1;
            if (preg_match('/[\x00-\x1F\x7F]/', $sku)) {
                throw new LocalizedException(__('The SKU at slot %1 contains a control character.', $slot));
            }
            // Spreadsheet programs can interpret formula prefixes in quoted CSV cells.
            if (preg_match('/\A[\p{Z}\p{Cf}]*[=+\-@＝＋－＠]/u', $sku) !== 0) {
                throw new LocalizedException(
                    __('The SKU at slot %1 cannot be exported safely to a spreadsheet.', $slot)
                );
            }
            $csv .= '"' . str_replace('"', '""', $sku) . '",' . $slot . "\r\n";
            if (strlen($csv) > self::MAX_BYTES) {
                throw new LocalizedException(__('The CSV file exceeds 8 MiB.'));
            }
        }
        return $csv;
    }

    /**
     * Check the source order and index exact SKU spellings.
     *
     * @param array $products
     * @return array<string, int>
     * @throws LocalizedException
     */
    private function indexCatalog(array $products): array
    {
        if (count($products) > self::LIMIT) {
            throw new LocalizedException(__('Bulk ordering is available for up to %1 category products.', self::LIMIT));
        }
        if (!array_is_list($products)) {
            throw new LocalizedException(__('The category product order is invalid.'));
        }

        $skuToId = [];
        $seenIds = [];
        $previousPosition = null;
        $previousId = 0;
        foreach ($products as $product) {
            if (!is_array($product)
                || !is_int($product['id'] ?? null)
                || !is_string($product['sku'] ?? null)
                || !is_int($product['position'] ?? null)
            ) {
                throw new LocalizedException(__('The category product order is invalid.'));
            }
            ['id' => $id, 'sku' => $sku, 'position' => $position] = $product;
            $key = 'sku:' . $sku;
            if ($id <= 0 || $sku === '' || !mb_check_encoding($sku, 'UTF-8')
                || isset($skuToId[$key]) || isset($seenIds[$id])
                || ($previousPosition !== null && $position < $previousPosition)
                || ($position === $previousPosition && $id <= $previousId)
            ) {
                throw new LocalizedException(__('The category product order is invalid.'));
            }
            $skuToId[$key] = $id;
            $seenIds[$id] = true;
            $previousPosition = $position;
            $previousId = $id;
        }
        return $skuToId;
    }

    /**
     * Read exactly two fields per record and retain physical line numbers through multiline fields.
     *
     * @param string $csv
     * @return Generator<int, ?array>
     */
    private function readRecords(string $csv): Generator
    {
        $length = strlen($csv);
        $offset = 0;
        $line = 1;
        while ($offset < $length) {
            $start = $offset;
            $fields = [];
            $column = 0;
            do {
                if ($column > 0) {
                    $offset++;
                }
                $field = $this->readField($csv, $offset, $length);
                if ($column < 2) {
                    $fields[] = $field;
                }
                $column++;
            } while ($field !== null && ($csv[$offset] ?? '') === ',');

            $end = $csv[$offset] ?? '';
            $crlf = $end === "\r" && ($csv[$offset + 1] ?? '') === "\n";
            if ($field !== null && ($end === '' || $end === "\n" || $crlf)) {
                $offset += $crlf ? 2 : (int) ($end === "\n");
            } else {
                $nextLine = strpos($csv, "\n", $offset);
                $offset = $nextLine === false ? $length : $nextLine + 1;
                $fields = null;
            }
            yield $line => $column === 2 ? $fields : null;
            $line += substr_count($csv, "\n", $start, $offset - $start);
        }
    }

    /**
     * Read one CSV field, stopping at the delimiter, line break or first syntax error.
     *
     * @param string $csv
     * @param int $offset
     * @param int $length
     * @return string|null
     */
    private function readField(string $csv, int &$offset, int $length): ?string
    {
        if ($offset === $length) {
            return '';
        }
        if ($csv[$offset] !== '"') {
            $start = $offset;
            $offset += strcspn($csv, ",\"\r\n", $offset);
            if (($csv[$offset] ?? '') === '"') {
                return null;
            }
            return substr($csv, $start, $offset - $start);
        }

        $field = '';
        $offset++;
        while (($quote = strpos($csv, '"', $offset)) !== false) {
            $field .= substr($csv, $offset, $quote - $offset);
            $offset = $quote + 1;
            if (($csv[$offset] ?? '') !== '"') {
                return $field;
            }
            $field .= '"';
            $offset++;
        }
        $offset = $length;
        return null;
    }

    /**
     * Validate a parsed pin against category membership, range and the pins already seen.
     *
     * @param array $skuToId
     * @param array $lineById
     * @param array $idBySlot
     * @param int $size
     * @param string $sku
     * @param string $slotText
     * @return Phrase|null
     */
    private function validatePin(
        array $skuToId,
        array $lineById,
        array $idBySlot,
        int $size,
        string $sku,
        string $slotText
    ): ?Phrase {
        if (preg_match('/[\x00-\x1F\x7F]/', $sku)) {
            return __('The SKU contains a control character.');
        }
        $id = $skuToId['sku:' . $sku] ?? null;
        if ($id === null) {
            return $sku === '' ? __('Enter a SKU.') : __('The SKU is not assigned to this category.');
        }
        $slot = (int) $slotText;
        if (!preg_match('/\A[0-9]+\z/', $slotText) || $slot < 1 || $slot > $size) {
            return __('Enter a whole-number slot between 1 and %1.', $size);
        }
        if (isset($lineById[$id])) {
            return __('The SKU already appears on line %1.', $lineById[$id]);
        }
        if (isset($idBySlot[$slot])) {
            return __('The slot already appears on line %1.', $lineById[$idBySlot[$slot]]);
        }
        return null;
    }

    /**
     * Fill the vacant slots with the remaining products in their original order.
     *
     * @param array $products
     * @param array $idBySlot
     * @param array $lineById
     * @return array<int, int>
     */
    private function resolvePositions(array $products, array $idBySlot, array $lineById): array
    {
        $targets = [];
        $originalIndex = 0;
        $moved = false;
        foreach ($products as $index => $product) {
            $slot = $index + 1;
            if (isset($idBySlot[$slot])) {
                $id = $idBySlot[$slot];
            } else {
                while (isset($lineById[$products[$originalIndex]['id']])) {
                    $originalIndex++;
                }
                $id = $products[$originalIndex]['id'];
                $originalIndex++;
            }
            $targets[$id] = $slot;
            $moved = $moved || $product['id'] !== $id;
        }
        if (!$moved) {
            foreach ($products as $product) {
                $targets[$product['id']] = $product['position'];
            }
        }
        return $targets;
    }

    /**
     * Count every invalid record while keeping the response size bounded.
     *
     * @param array $result
     * @param int $line
     * @param Phrase $message
     * @return void
     */
    private function recordError(array &$result, int $line, Phrase $message): void
    {
        if (++$result['errorCount'] <= self::MAX_REPORTED_ERRORS) {
            $result['errors'][] = ['line' => $line, 'message' => (string) $message];
        }
    }
}
