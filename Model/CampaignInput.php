<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Magento\Framework\Exception\LocalizedException;
use stdClass;

/**
 * Validate a campaign definition using the store's timezone.
 */
class CampaignInput
{
    private const KEYS = ['name', 'reason', 'start', 'end', 'primary', 'backup'];

    /** @var array */
    public readonly array $data;

    /**
     * @param string $json
     * @param string $timezone
     * @throws LocalizedException
     */
    public function __construct(string $json, string $timezone)
    {
        if (strlen($json) > 12000) {
            $this->invalid();
        }
        try {
            $decoded = json_decode($json, false, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->invalid();
        }
        if (!$decoded instanceof stdClass) {
            $this->invalid();
        }
        $this->checkUniqueKeys($json);
        $input = get_object_vars($decoded);
        if (array_diff(array_keys($input), self::KEYS)
            || array_diff(['name', 'reason', 'start', 'end', 'primary'], array_keys($input))
        ) {
            $this->invalid();
        }
        if (($timezone !== 'UTC' && !str_contains($timezone, '/'))
            || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
        ) {
            throw new LocalizedException(__('Choose a valid store timezone.'));
        }
        $zone = new DateTimeZone($timezone);
        $name = $this->text($input['name'], 100);
        $reason = $this->text($input['reason'], 500);
        $primary = $this->text($input['primary'], 64);
        $backup = $this->text(array_key_exists('backup', $input) ? $input['backup'] : '', 64, true);
        if ($backup !== '' && $backup === $primary) {
            throw new LocalizedException(__('Choose a backup SKU different from the primary SKU.'));
        }
        $startUtc = $this->utc($input['start'], $zone);
        $endUtc = $this->utc($input['end'], $zone);
        if ($endUtc <= $startUtc) {
            throw new LocalizedException(__('The campaign end must be after its start.'));
        }
        $this->data = [
            'name' => $name,
            'reason' => $reason,
            'start' => $input['start'],
            'end' => $input['end'],
            'primary' => $primary,
            'backup' => $backup,
            'timezone' => $timezone,
            'startUtc' => $startUtc,
            'endUtc' => $endUtc
        ];
    }

    /**
     * Trim text after checking for control and format characters.
     *
     * @param mixed $value
     * @param int $maximum
     * @param bool $optional
     * @return string
     */
    private function text(mixed $value, int $maximum, bool $optional = false): string
    {
        if (!is_string($value) || preg_match('/[\p{Cc}\p{Cf}]/u', $value)) {
            $this->invalid();
        }
        $value = preg_replace('/\A\s+|\s+\z/u', '', $value);
        if ($value === null || (!$optional && $value === '') || mb_strlen($value, 'UTF-8') > $maximum) {
            $this->invalid();
        }
        return $value;
    }

    /**
     * Resolve a local minute only when it maps to exactly one UTC instant.
     *
     * @param mixed $value
     * @param DateTimeZone $zone
     * @return string
     */
    private function utc(mixed $value, DateTimeZone $zone): string
    {
        if (!is_string($value)
            || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2})\z/', $value, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            || (int)$parts[4] > 23 || (int)$parts[5] > 59
        ) {
            throw new LocalizedException(__('Enter a valid local date and time in YYYY-MM-DDTHH:mm format.'));
        }

        $utc = new DateTimeZone('UTC');
        $localAsUtc = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $utc);
        if ($localAsUtc === false) {
            $this->invalid();
        }
        $timestamp = $localAsUtc->getTimestamp();
        $transitions = $zone->getTransitions($timestamp - 172800, $timestamp + 172800);
        $offsets = array_unique(array_column($transitions ?: [], 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = $localAsUtc->setTimestamp($timestamp - $offset);
            if ($candidate->setTimezone($zone)->format('Y-m-d\TH:i') === $value) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            throw new LocalizedException(__('This local time is missing or ambiguous in the store timezone.'));
        }
        return $matches[0]->format('Y-m-d H:i:s');
    }

    /**
     * Check decoded key names because JSON decoding otherwise accepts duplicates.
     *
     * @param string $json
     */
    private function checkUniqueKeys(string $json): void
    {
        $seen = [];
        $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            if ($json[$i] !== '"') {
                continue;
            }
            $start = $i++;
            while ($i < $length && $json[$i] !== '"') {
                if ($json[$i] === '\\') {
                    $i++;
                }
                $i++;
            }
            $next = $i + 1;
            while ($next < $length && str_contains(" \r\n\t", $json[$next])) {
                $next++;
            }
            if ($next < $length && $json[$next] === ':') {
                $key = ':' . json_decode(substr($json, $start, $i - $start + 1), true);
                if (isset($seen[$key])) {
                    $this->invalid();
                }
                $seen[$key] = true;
            }
        }
    }

    /**
     * Report invalid input without exposing the submitted document.
     *
     * @throws LocalizedException
     */
    private function invalid(): never
    {
        throw new LocalizedException(__('Enter a valid campaign definition.'));
    }
}
