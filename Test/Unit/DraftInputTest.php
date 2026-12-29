<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\DraftInput;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DraftInputTest extends TestCase
{
    private static function data(): array
    {
        return [
            'id' => 0,
            'version' => 0,
            'title' => 'Seasonal selection',
            'note' => 'Review before publishing',
            'action' => 'save'
        ];
    }

    private static function payload(array $changes = []): string
    {
        return json_encode(array_replace(self::data(), $changes), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function testAcceptsUnicodeAtCharacterLimitsAndTrimsText(): void
    {
        $title = str_repeat('界', 120);
        $note = str_repeat('é', 997) . "\n\t" . 'x';
        $draft = new DraftInput(self::payload(['title' => ' ' . $title . ' ', 'note' => ' ' . $note . ' ']));

        self::assertSame($title, $draft->title);
        self::assertSame($note, $draft->note);
        self::assertSame(0, $draft->id);
        self::assertSame(0, $draft->version);
        self::assertSame('save', $draft->action);
    }

    #[DataProvider('validReferences')]
    public function testAcceptsCurrentAndHistoricalReferences(int $id, int $version, string $action): void
    {
        $draft = new DraftInput(self::payload(['id' => $id, 'version' => $version, 'action' => $action]));

        self::assertSame($id, $draft->id);
        self::assertSame($version, $draft->version);
        self::assertSame($action, $draft->action);
    }

    public static function validReferences(): iterable
    {
        yield 'new save' => [0, 0, 'save'];
        yield 'open current' => [12, 0, 'open'];
        yield 'open historical' => [12, 2, 'open'];
        yield 'save existing' => [12, 3, 'save'];
        yield 'rebase existing' => [12, 3, 'rebase'];
        yield 'publish existing' => [12, 3, 'publish'];
        yield 'maximum reference' => [4294967295, 4294967295, 'open'];
    }

    public function testAcceptsEmptyTitleWhenOpeningOrPublishing(): void
    {
        foreach (['open', 'publish'] as $action) {
            $draft = new DraftInput(self::payload(['id' => 1, 'version' => 1, 'action' => $action, 'title' => '']));
            self::assertSame('', $draft->title);
        }
    }

    public function testAcceptsPayloadAtByteLimit(): void
    {
        $draft = new DraftInput(str_pad(self::payload(), 12000, ' '));

        self::assertSame('Seasonal selection', $draft->title);
    }

    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidPayload(string $payload): void
    {
        $this->expectException(LocalizedException::class);
        new DraftInput($payload);
    }

    public static function invalidPayloads(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'null' => ['null'];
        yield 'scalar' => ['42'];
        yield 'empty object' => ['{}'];
        yield 'array' => ['[1,2,3,4,5]'];
        yield 'unknown key' => [json_encode(self::data() + ['extra' => true], JSON_THROW_ON_ERROR)];
        $missing = self::data();
        unset($missing['note']);
        yield 'missing key' => [json_encode($missing, JSON_THROW_ON_ERROR)];
        $renamed = self::data();
        unset($renamed['note']);
        $renamed['unexpected'] = '';
        yield 'unexpected replacement key' => [json_encode($renamed, JSON_THROW_ON_ERROR)];
        yield 'invalid UTF-8' => [str_replace('Seasonal selection', "\xFF", self::payload())];
        yield 'oversized payload' => [str_pad(self::payload(), 12001, ' ')];
        yield 'excessive nesting' => ['{"id":[[[0]]],"version":0,"title":"a","note":"","action":"save"}'];

        foreach ([
            'id' => [-1, 4294967296, '0', 0.5, null, true, []],
            'version' => [-1, 4294967296, '0', 0.5, null, true, []],
            'title' => [null, 3, [], '', '   ', "\u{00A0}", str_repeat('界', 121), "a\nb", "a\x7Fb"],
            'note' => [null, 3, [], str_repeat('é', 1001), "a\x00b", "a\x0Bb", "a\x7Fb"],
            'action' => [null, 1, [], '', 'SAVE', 'delete']
        ] as $field => $values) {
            foreach ($values as $index => $value) {
                yield $field . ' invalid ' . $index => [self::payload([$field => $value])];
            }
        }

        foreach ([
            ['id' => 0, 'version' => 1, 'action' => 'save'],
            ['id' => 0, 'version' => 0, 'action' => 'open'],
            ['id' => 0, 'version' => 0, 'action' => 'rebase'],
            ['id' => 0, 'version' => 0, 'action' => 'publish'],
            ['id' => 1, 'version' => 0, 'action' => 'save'],
            ['id' => 1, 'version' => 0, 'action' => 'rebase'],
            ['id' => 1, 'version' => 0, 'action' => 'publish'],
            ['id' => 1, 'version' => 1, 'action' => 'rebase', 'title' => ' ']
        ] as $index => $reference) {
            yield 'invalid reference ' . $index => [self::payload($reference)];
        }
    }
}
