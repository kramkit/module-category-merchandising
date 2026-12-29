<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Validate the draft reference, editor text and explicit action separately from ranking controls.
 */
class DraftInput
{
    /** @var int */
    public readonly int $id;
    /** @var int */
    public readonly int $version;
    /** @var string */
    public readonly string $title;
    /** @var string */
    public readonly string $note;
    /** @var string */
    public readonly string $action;

    /**
     * @param string $payload
     */
    public function __construct(string $payload)
    {
        $data = strlen($payload) <= 12000 ? json_decode($payload, true, 3) : null;
        if (!is_array($data) || count($data) !== 5
            || !is_int($data['id'] ?? null) || $data['id'] < 0 || $data['id'] > 4294967295
            || !is_int($data['version'] ?? null) || $data['version'] < 0 || $data['version'] > 4294967295
            || !is_string($data['title'] ?? null) || !is_string($data['note'] ?? null)
            || !in_array($data['action'] ?? null, ['save', 'open', 'rebase', 'publish'], true)
            || ($data['id'] === 0 && ($data['version'] !== 0 || $data['action'] !== 'save'))
            || ($data['id'] > 0 && $data['version'] === 0 && $data['action'] !== 'open')
        ) {
            throw new LocalizedException(__('Choose a valid draft and version.'));
        }
        $this->title = trim($data['title']);
        $this->note = trim($data['note']);
        $this->id = $data['id'];
        $this->version = $data['version'];
        $this->action = $data['action'];
        if (mb_strlen($this->title) > 120 || mb_strlen($this->note) > 1000
            || preg_match('/[\x00-\x1F\x7F]/u', $data['title'])
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $data['note'])
            || (in_array($this->action, ['save', 'rebase'], true) && !preg_match('/\S/u', $this->title))
        ) {
            throw new LocalizedException(__('Enter a title of 1–120 characters and a note of up to 1,000 characters.'));
        }
    }
}
