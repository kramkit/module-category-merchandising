<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * Run only saved decisions and protect later native edits on every transition.
 */
class CampaignRuntime
{
    /**
     * @param CampaignStorage $storage
     * @param CampaignClock $clock
     * @param CampaignPolicy $policy
     * @param CampaignReview $review
     * @param CampaignAccess $access
     * @param CampaignVerification $verification
     * @param RuleStorage $rules
     * @param RuleReview $context
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CampaignStorage $storage,
        private readonly CampaignClock $clock,
        private readonly CampaignPolicy $policy,
        private readonly CampaignReview $review,
        private readonly CampaignAccess $access,
        private readonly CampaignVerification $verification,
        private readonly RuleStorage $rules,
        private readonly RuleReview $context,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Recheck the current version under lock, then release it before querying search.
     *
     * @param int $category
     * @param int $id
     * @param int $version
     */
    public function tick(int $category, int $id, int $version): void
    {
        $result = $this->rules->transaction($category, null, function () use ($category, $id, $version): array {
            $entry = $this->storage->get($category, $id, $version);
            $selection = $this->context->selection($category, $entry['storeId']);
            $now = $this->clock->now();
            $inFlight = in_array($entry['state'], ['active', 'scheduled'], true);
            if ($entry['state'] === 'scheduled' && $now >= $entry['endUtc']) {
                $entry['state'] = 'missed';
                $entry['detail'] = (string)__('The campaign window closed before launch. No positions changed.');
                return $this->storage->save($entry, 'missed', $entry['scheduler']);
            }
            if ($now < $entry['startUtc']) {
                return [];
            }
            if (!$this->access->authorized($entry)) {
                return $this->hold($entry, (string)__('Review approval and scheduling permissions.'), true);
            }
            try {
                $native = $this->rules->links($category, true);
                if (!$this->review->intact($entry, $native)) {
                    return $this->hold($entry, (string)__('A later category edit was preserved.'));
                }
                $available = [];
                if ($inFlight && $now < $entry['endUtc']) {
                    if (!empty($this->rules->head($category)['rule']['automatic'])) {
                        return $this->hold($entry, (string)__('A recurring rule now manages this category.'), true);
                    }
                    $available = $this->review->available($selection, $entry, $entry['state'] === 'scheduled');
                }
            } catch (LocalizedException $error) {
                return $this->hold($entry, $error->getMessage(), true);
            }
            $action = $this->policy->next($entry, $now, $available);
            if ($action === 'wait') {
                if ($entry['readiness'] === 'pending' && $entry['retryAt'] <= $now
                    && $entry['attempts'] >= CampaignPolicy::CHECK_LIMIT
                ) {
                    $entry['readiness'] = 'failed';
                    $entry['retryAt'] = null;
                    $entry['detail'] = (string)__('The last listing check did not complete. Retry verification.');
                    return $this->storage->save($entry, 'timeout', $entry['scheduler']);
                }
                return [];
            }
            if ($action === 'unavailable') {
                return $this->hold($entry, (string)__('No approved first-slot SKU was available at launch.'));
            }
            return $this->apply($entry, $action, $entry['scheduler']);
        });
        if (!empty($result['check'])) {
            $this->finish($result, $result['scheduler']);
        }
    }

    /**
     * Manual recovery must pass the same exact ownership check as automatic expiry.
     *
     * @param Selection $selection
     * @param array $entry
     * @param string $action
     * @param int $actor
     */
    public function recover(Selection $selection, array $entry, string $action, int $actor): array
    {
        $native = $this->rules->links($selection->categoryId, true);
        if (!$this->review->intact($entry, $native)) {
            return $this->hold($entry, (string)__('A later category edit was preserved.'), false, $actor);
        }
        $entry['attempts'] = 0;
        return $this->apply($entry, $action, $actor);
    }

    /**
     * Keep mismatches visible and never restore over an unrelated manual decision.
     *
     * @param array $entry
     * @param string $detail
     * @param bool $canStop
     * @param int|null $actor
     */
    private function hold(array $entry, string $detail, bool $canStop = false, ?int $actor = null): array
    {
        $entry['state'] = match ($entry['state']) {
            'scheduled' => 'blocked',
            'active', 'conflict' => 'conflict',
            default => $entry['state']
        };
        $entry['canStop'] = $canStop;
        $entry['detail'] = $detail;
        $entry['retryAt'] = null;
        $entry['readiness'] = 'review';
        return $this->storage->save($entry, 'hold', $actor ?? $entry['scheduler']);
    }

    /**
     * Commit one of the immutable reviewed orders or the exact native baseline.
     *
     * @param array $entry
     * @param string $action
     * @param int $actor
     */
    private function apply(array $entry, string $action, int $actor): array
    {
        if ($action !== 'retry') {
            $snapshot = $entry['snapshot'];
            $before = $snapshot[$entry['mode']];
            $entry['state'] = match ($action) {
                'expire' => 'ended',
                'stop', 'abort' => 'stopped',
                'primary', 'backup' => 'active'
            };
            $entry['mode'] = $entry['state'] === 'active' ? $action : 'base';
            $entry['selected'] = $entry['mode'] === 'base' ? '' : $entry[$action];
            $after = $snapshot[$entry['mode']];
            $entry['changeId'] = $this->storage->publish($entry, $before, $after, $actor);
            $entry['refreshIds'] = array_keys(array_diff_assoc($after, $before));
            $entry['attempts'] = 0;
            $entry['outcome'] = match ($action) {
                'abort' => (string)__('No approved SKU was available. Restored the original order.'),
                'expire', 'stop' => (string)__('Restored the original positions.'),
                'backup' => (string)__('The backup SKU took slot one.'),
                default => (string)__('The primary SKU took slot one.')
            };
        }
        $entry['attempts']++;
        $entry['readiness'] = 'pending';
        $entry['detail'] = $entry['outcome'] . ' ' . __('Waiting for a guest listing check.');
        $entry['retryAt'] = (new \DateTimeImmutable($this->clock->now(), new \DateTimeZone('UTC')))
            ->modify('+1 minute')->format('Y-m-d H:i:s');
        return $this->storage->save($entry, $action, $actor) + ['check' => true];
    }

    /**
     * Persist the guest observation only if the committed revision is still current.
     *
     * @param array $entry
     * @param int $actor
     */
    public function finish(array $entry, int $actor): array
    {
        if (empty($entry['check'])) {
            return $entry;
        }
        try {
            [$status, $detail] = $this->verification->check($entry);
        } catch (\Throwable $error) {
            $this->logger->error('Campaign listing check failed.', ['exception' => $error, 'id' => $entry['id']]);
            $status = 'pending';
            $detail = (string)__('Guest listing check failed. Check the indexers and search service.');
        }
        return $this->rules->transaction($entry['categoryId'], null, function () use (
            $entry,
            $actor,
            $status,
            $detail
        ): array {
            $category = $entry['categoryId'];
            $current = $this->storage->get($category, $entry['id'], $entry['version']);
            if (!$this->review->intact($current, $this->rules->links($category, true))) {
                return $this->hold($current, (string)__('A later category edit was preserved.'), false, $actor);
            }
            if ($status === 'pending' && $current['attempts'] >= CampaignPolicy::CHECK_LIMIT) {
                $status = 'failed';
                $detail .= ' ' . __('Automatic checks have stopped. Review the listing and retry.');
            }
            $current['readiness'] = $status;
            $current['detail'] = $current['outcome'] . ' ' . $detail;
            if ($status !== 'pending') {
                $current['retryAt'] = null;
            }
            return $this->storage->save($current, 'verify', $actor);
        });
    }
}
