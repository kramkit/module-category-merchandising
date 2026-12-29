<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Keep campaign design, reservation, approval and operational recovery independently permissioned.
 */
class CampaignManager
{
    /**
     * @param CampaignStorage $storage
     * @param CampaignClock $clock
     * @param CampaignPolicy $policy
     * @param CampaignReview $review
     * @param CampaignRuntime $runtime
     * @param Catalog $catalog
     * @param RuleStorage $rules
     */
    public function __construct(
        private readonly CampaignStorage $storage,
        private readonly CampaignClock $clock,
        private readonly CampaignPolicy $policy,
        private readonly CampaignReview $review,
        private readonly CampaignRuntime $runtime,
        private readonly Catalog $catalog,
        private readonly RuleStorage $rules
    ) {
    }

    /**
     * Include all views in the calendar. Only the evaluation store offers actions.
     *
     * @param Selection $selection
     * @param array $permissions
     */
    public function calendar(Selection $selection, array $permissions): array
    {
        $this->catalog->read($selection, []);
        $timezone = $this->clock->zone($selection->storeId);
        $now = $this->clock->local($this->clock->now(), $timezone);
        $items = $this->storage->calendar($selection->categoryId);
        foreach ($items as $index => $item) {
            unset($items[$index]['refreshIds']);
            $items[$index]['actions'] = $this->policy->actions($item, $permissions, $selection->storeId);
        }
        return compact('timezone', 'now', 'items', 'permissions');
    }

    /**
     * Show the original approved order even after stock has changed.
     *
     * @param Selection $selection
     * @param int $id
     * @param int $version
     */
    public function inspect(Selection $selection, int $id, int $version): array
    {
        $this->catalog->read($selection, []);
        $entry = $this->storage->get($selection->categoryId, $id, $version);
        return $entry['snapshot']['preview'] + ['events' => $this->storage->events($id)];
    }

    /**
     * Save a fresh immutable decision without publishing or reserving the window.
     *
     * @param Selection $selection
     * @param string $definition
     * @param string $revision
     * @param int $actor
     */
    public function create(Selection $selection, string $definition, string $revision, int $actor): array
    {
        return $this->rules->transaction(
            $selection->categoryId,
            null,
            function () use ($selection, $definition, $revision, $actor): array {
                $snapshot = $this->review->build($selection, $definition, true);
                if (!hash_equals($snapshot['preview']['revision'], $revision)) {
                    throw new CampaignConflict(__('The reviewed catalog changed. Preview the campaign again.'));
                }
                if ($snapshot['preview']['blocked'] || $actor < 1) {
                    throw new LocalizedException(__('Resolve campaign blockers before saving.'));
                }
                $entry = $snapshot['definition'] + [
                    'id' => 0, 'version' => 0, 'categoryId' => $selection->categoryId,
                    'storeId' => $selection->storeId, 'owner' => $actor, 'approver' => 0, 'scheduler' => 0,
                    'state' => 'draft', 'readiness' => 'none', 'detail' => '', 'attempts' => 0, 'retryAt' => null,
                    'selected' => '', 'mode' => 'base', 'changeId' => $snapshot['changeId'], 'canStop' => false,
                    'snapshot' => $snapshot
                ];
                $saved = $this->storage->save($entry, 'create', $actor);
                return $this->result($saved, (string)__('Campaign draft saved.'));
            }
        );
    }

    /**
     * Serialize each transition with competing board, rule and campaign publishers.
     *
     * @param Selection $selection
     * @param int $id
     * @param int $version
     * @param string $action
     * @param array $permissions
     * @param int $actor
     */
    public function change(
        Selection $selection,
        int $id,
        int $version,
        string $action,
        array $permissions,
        int $actor
    ): array {
        $entry = $this->rules->transaction(
            $selection->categoryId,
            null,
            function () use ($selection, $id, $version, $action, $permissions, $actor): array {
                $entry = $this->storage->get($selection->categoryId, $id, $version);
                $allowed = $this->policy->actions($entry, $permissions, $selection->storeId);
                if ($actor < 1 || !in_array($action, $allowed, true)) {
                    throw new LocalizedException(__('This action is unavailable for this campaign, role or view.'));
                }
                if (in_array($action, ['approve', 'schedule'], true)) {
                    $this->review->validate($selection, $entry);
                    if ($action === 'approve') {
                        $entry['approver'] = $actor;
                        $entry['state'] = 'approved';
                    } else {
                        $entry['scheduler'] = $actor;
                        $entry['state'] = 'scheduled';
                    }
                } elseif ($action === 'cancel') {
                    $entry['state'] = 'cancelled';
                } elseif ($action === 'release') {
                    $entry['state'] = 'stopped';
                    $entry['readiness'] = 'none';
                    $entry['selected'] = '';
                    $entry['detail'] = (string)__('Released without changing the current category.');
                } else {
                    return $this->runtime->recover($selection, $entry, $action, $actor);
                }
                return $this->storage->save($entry, $action, $actor);
            }
        );
        if (in_array($action, ['stop', 'retry'], true)) {
            $entry = $this->runtime->finish($entry, $actor);
        }
        $message = match ($action) {
            'approve' => __('Campaign approved. Schedule it to enable publication.'),
            'schedule' => __('Campaign scheduled. Magento cron will check the start and end.'),
            'cancel' => __('Campaign cancelled before launch.'),
            'release' => __('Campaign released. Existing assignments were preserved.'),
            default => __('Campaign status updated. Check the listing status.')
        };
        return $this->result($entry, (string)$message);
    }

    /**
     * Expose the new revision without repeating the saved product snapshot.
     *
     * @param array $entry
     * @param string $message
     */
    private function result(array $entry, string $message): array
    {
        return [
            'id' => $entry['id'], 'version' => $entry['version'], 'state' => $entry['state'], 'message' => $message
        ];
    }
}
