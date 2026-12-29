<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Expose a read-only review and a separately authorized, version-bound reconciliation.
 */
class RuleManager
{
    /**
     * @param RuleStorage $storage
     * @param RuleReview $review
     * @param Refresh $refresh
     */
    public function __construct(
        private readonly RuleStorage $storage,
        private readonly RuleReview $review,
        private readonly Refresh $refresh
    ) {
    }

    /**
     * Return only the fields needed by the comparison panel.
     *
     * @param Selection $selection
     * @param int $version
     * @param RuleInput|null $input
     * @param bool $restore
     */
    public function preview(Selection $selection, int $version, ?RuleInput $input, bool $restore = false): array
    {
        $action = $restore ? 'restore' : 'apply';
        $plan = $this->review->build($selection, $version, $input?->data, $action, false);
        return array_intersect_key($plan, array_flip([
            'version', 'revision', 'counts', 'rows', 'warnings', 'blocked', 'changed', 'views'
        ]));
    }

    /**
     * Require confirmation and a matching review for catalog edits.
     *
     * @param Selection $selection
     * @param int $version
     * @param RuleInput|null $input
     * @param string $action
     * @param string $revision
     * @param bool $reviewed
     * @param int $editor
     */
    public function publish(
        Selection $selection,
        int $version,
        ?RuleInput $input,
        string $action,
        string $revision,
        bool $reviewed,
        int $editor
    ): array {
        if (!$reviewed || $editor < 1 || !in_array($action, ['apply', 'restore', 'pause'], true)
            || ($action !== 'pause' && strlen($revision) !== 64)
        ) {
            throw new LocalizedException(__('Review and confirm the rule changes before publishing.'));
        }
        $definition = $action === 'apply' ? $input?->data : null;
        return $this->execute($selection, $version, $definition, $action, $revision, $editor);
    }

    /**
     * Accept only the stored definition approved for this exact revision and owner.
     *
     * @param int $category
     * @param int $version
     * @param int $owner
     */
    public function reconcile(int $category, int $version, int $owner): array
    {
        $head = $this->storage->head($category);
        if ($owner < 1 || $head['owner'] !== $owner || $head['version'] !== $version
            || empty($head['rule']['automatic'])
        ) {
            throw new LocalizedException(__('The scheduled rule has changed or is paused.'));
        }
        $selection = $this->review->selection($category, $head['store']);
        return $this->execute($selection, $version, $head['rule'], 'scheduled', '', $owner);
    }

    /**
     * Lock the category, recheck the live inputs and refresh only after commit.
     *
     * @param Selection $selection
     * @param int $version
     * @param array|null $definition
     * @param string $action
     * @param string $revision
     * @param int $editor
     */
    private function execute(
        Selection $selection,
        int $version,
        ?array $definition,
        string $action,
        string $revision,
        int $editor
    ): array {
        $result = $this->storage->transaction(
            $selection->categoryId,
            $definition['source'] ?? null,
            function () use ($selection, $version, $definition, $action, $revision, $editor): array {
                $plan = $this->review->build($selection, $version, $definition, $action, true);
                if (in_array($action, ['apply', 'restore'], true) && !hash_equals($plan['revision'], $revision)) {
                    throw new LocalizedException(__('The catalog changed. Preview the rule again.'));
                }
                if ($plan['blocked']) {
                    throw new LocalizedException(__('This rule is blocked. %1', $plan['blocked'][0]));
                }
                if (!$plan['changed']) {
                    return ['changed' => false, 'version' => $version];
                }
                return $this->storage->record($selection, $plan, $editor, $action);
            }
        );
        if (!$result['changed']) {
            return $result + ['message' => (string)__('This rule is already up to date.')];
        }
        $status = $result['ids'] ? $this->refresh->execute($result['path'], $result['ids']) : 'unchanged';
        $message = (string)__('Saved rule revision %1 as change #%2.', $result['version'], $result['changeId']);
        $message .= match ($status) {
            'failed', 'invalid' => ' ' . __('Check the category and search indexes before relying on the listing.'),
            'scheduled' => ' ' . __('The scheduled indexers must finish before the listing is current.'),
            default => ''
        };
        unset($result['ids'], $result['path']);
        return $result + ['refresh' => $status, 'message' => $message];
    }
}
