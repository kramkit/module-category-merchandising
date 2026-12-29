<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Model\Category;
use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;

/**
 * Reuse an observed guest listing only while editing the same catalog inputs.
 */
class ListingSnapshot
{
    public const LIFETIME = 60;

    /**
     * @param CacheInterface $cache
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * A category has at most one recent set of observations across all views.
     *
     * @param int $category
     * @param string $baseline
     */
    public function load(int $category, string $baseline): array
    {
        if (strlen($baseline) !== 64) {
            return [];
        }
        try {
            $raw = $this->cache->load($this->key($category));
            if (!$raw) {
                return [];
            }
            $data = json_decode($raw, true, 10, JSON_THROW_ON_ERROR);
            if (($data['baseline'] ?? null) === $baseline && ($data['expires'] ?? 0) > time()
                && is_array($data['views'] ?? null)
            ) {
                return $data['views'];
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the listing preview cache.', ['exception' => $error]);
        }
        return [];
    }

    /**
     * Expire from the start of the search. Reusing an observation never renews it.
     *
     * @param int $category
     * @param string $baseline
     * @param array $views
     * @param int $started
     */
    public function save(int $category, string $baseline, array $views, int $started): void
    {
        $expires = $started + self::LIFETIME;
        $remaining = $expires - time();
        if ($remaining <= 0) {
            return;
        }
        foreach ($views as $view) {
            if ($view['listing']['issues']) {
                return;
            }
        }
        try {
            $this->cache->save(
                json_encode(compact('baseline', 'expires', 'views'), JSON_THROW_ON_ERROR),
                $this->key($category),
                [Category::CACHE_TAG . '_' . $category],
                $remaining
            );
        } catch (\Throwable $error) {
            $this->logger->warning('Could not save the listing preview cache.', ['exception' => $error]);
        }
    }

    /**
     * Keep the cache bounded independently of how many pins are changed.
     *
     * @param int $category
     */
    private function key(int $category): string
    {
        return 'KRAMKIT_MERCH_LISTING_' . $category;
    }
}
