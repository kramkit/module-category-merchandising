<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

/**
 * Decide which single transition is legal at a particular UTC instant.
 */
class CampaignPolicy
{
    public const CHECK_LIMIT = 3;

    /**
     * Offer only mutations assigned to the current role and campaign state.
     *
     * @param array $item
     * @param array $permissions
     * @param int $store
     */
    public function actions(array $item, array $permissions, int $store): array
    {
        if ($item['storeId'] !== $store) {
            return [];
        }
        $choices = match ($item['state']) {
            'draft' => ['approve' => 'approve', 'cancel' => 'cancel'],
            'approved' => ['schedule' => 'schedule', 'cancel' => 'cancel'],
            'scheduled' => ['cancel' => 'cancel'],
            'active' => ['stop' => 'recover'],
            'conflict' => ['release' => 'recover'],
            default => []
        };
        if ($item['state'] === 'conflict' && $item['mode'] !== 'base' && $item['canStop']) {
            $choices['stop'] = 'recover';
        }
        if (in_array($item['readiness'], ['pending', 'review', 'failed'], true)
            && in_array($item['state'], ['active', 'ended', 'stopped'], true)
        ) {
            $choices['retry'] = 'recover';
        }
        return array_keys(array_filter($choices, static fn (string $key): bool => !empty($permissions[$key])));
    }

    /**
     * End before attempting a late start. A stock loss may select only a reviewed alternative.
     *
     * @param array $item
     * @param string $now UTC instant
     * @param array $available Flags keyed by SKU
     */
    public function next(array $item, string $now, array $available): string
    {
        if (in_array($item['state'], ['active', 'scheduled'], true)) {
            $active = $item['state'] === 'active';
            if ($now >= $item['endUtc']) {
                return $active ? 'expire' : 'missed';
            }
            if ($now < $item['startUtc']) {
                return 'wait';
            }
            if (!empty($available[$item['primary']])) {
                $mode = 'primary';
            } elseif ($item['backup'] !== '' && !empty($available[$item['backup']])) {
                $mode = 'backup';
            } else {
                return $active ? 'abort' : 'unavailable';
            }
            if (!$active || $item['mode'] !== $mode) {
                return $mode;
            }
        }
        return in_array($item['state'], ['active', 'ended', 'stopped'], true)
            && $item['readiness'] === 'pending' && $item['retryAt'] && $item['retryAt'] <= $now
            && $item['attempts'] < self::CHECK_LIMIT ? 'retry' : 'wait';
    }
}
