<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\CampaignInput;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CampaignInputTest extends TestCase
{
    private static function data(): array
    {
        return [
            'name' => 'Winter campaign',
            'reason' => 'Seasonal launch',
            'start' => '2026-01-15T10:00',
            'end' => '2026-01-15T11:00',
            'primary' => 'SKU-1',
            'backup' => 'SKU-2'
        ];
    }

    private static function payload(array $changes = []): string
    {
        return json_encode(array_replace(self::data(), $changes), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function testNormalizesUnicodeAndUtc(): void
    {
        $input = new CampaignInput(self::payload([
            'name' => '  Été 界  ',
            'reason' => '  新商品  ',
            'primary' => '  é-1 ',
            'backup' => ' É-1 '
        ]), 'UTC');

        self::assertSame([
            'name' => 'Été 界',
            'reason' => '新商品',
            'start' => '2026-01-15T10:00',
            'end' => '2026-01-15T11:00',
            'primary' => 'é-1',
            'backup' => 'É-1',
            'timezone' => 'UTC',
            'startUtc' => '2026-01-15 10:00:00',
            'endUtc' => '2026-01-15 11:00:00'
        ], $input->data);
    }

    public function testAllowsMissingOrEmptyBackup(): void
    {
        $data = self::data();
        unset($data['backup']);
        $input = new CampaignInput(json_encode($data, JSON_THROW_ON_ERROR), 'UTC');
        self::assertSame('', $input->data['backup']);
        self::assertSame('', (new CampaignInput(self::payload(['backup' => '  ']), 'UTC'))->data['backup']);
    }

    public function testConvertsAcrossBerlinTransition(): void
    {
        $input = new CampaignInput(self::payload([
            'start' => '2026-03-29T01:30',
            'end' => '2026-03-29T03:30'
        ]), 'Europe/Berlin');
        self::assertSame('2026-03-29 00:30:00', $input->data['startUtc']);
        self::assertSame('2026-03-29 01:30:00', $input->data['endUtc']);
    }

    public function testConvertsFractionalOffset(): void
    {
        $input = new CampaignInput(self::payload(), 'Australia/Lord_Howe');
        self::assertSame('2026-01-14 23:00:00', $input->data['startUtc']);
        self::assertSame('2026-01-15 00:00:00', $input->data['endUtc']);
    }

    public function testAcceptsIanaEtcTimezone(): void
    {
        $input = new CampaignInput(self::payload(), 'Etc/GMT+5');
        self::assertSame('2026-01-15 15:00:00', $input->data['startUtc']);
    }

    public function testAcceptsUnicodeLengthBoundaries(): void
    {
        $input = new CampaignInput(self::payload([
            'name' => str_repeat('界', 100),
            'reason' => str_repeat('é', 500),
            'primary' => str_repeat('界', 64),
            'backup' => str_repeat('é', 64)
        ]), 'UTC');
        self::assertSame(100, mb_strlen($input->data['name'], 'UTF-8'));
        self::assertSame(500, mb_strlen($input->data['reason'], 'UTF-8'));
        self::assertSame(64, mb_strlen($input->data['primary'], 'UTF-8'));
    }

    #[DataProvider('invalidTimes')]
    public function testRejectsInvalidLocalTimes(string $timezone, string $start, string $end): void
    {
        $this->expectException(LocalizedException::class);
        new CampaignInput(self::payload(compact('start', 'end')), $timezone);
    }

    public static function invalidTimes(): iterable
    {
        yield 'Berlin gap' => ['Europe/Berlin', '2026-03-29T02:30', '2026-03-29T04:00'];
        yield 'Berlin fold' => ['Europe/Berlin', '2026-10-25T02:30', '2026-10-25T04:00'];
        yield 'Berlin end gap' => ['Europe/Berlin', '2026-03-29T01:30', '2026-03-29T02:30'];
        yield 'Berlin end fold' => ['Europe/Berlin', '2026-10-25T01:30', '2026-10-25T02:30'];
        yield 'Lord Howe gap' => ['Australia/Lord_Howe', '2026-10-04T02:15', '2026-10-04T03:00'];
        yield 'Lord Howe fold' => ['Australia/Lord_Howe', '2026-04-05T01:45', '2026-04-05T03:00'];
        yield 'equal' => ['UTC', '2026-01-15T10:00', '2026-01-15T10:00'];
        yield 'reversed' => ['UTC', '2026-01-15T11:00', '2026-01-15T10:00'];
        yield 'invalid leap day' => ['UTC', '2025-02-29T10:00', '2026-01-15T11:00'];
        yield 'zero year' => ['UTC', '0000-01-01T10:00', '2026-01-15T11:00'];
        yield 'hour' => ['UTC', '2026-01-15T24:00', '2026-01-16T11:00'];
        yield 'minute' => ['UTC', '2026-01-15T10:60', '2026-01-15T11:00'];
        yield 'seconds' => ['UTC', '2026-01-15T10:00:00', '2026-01-15T11:00'];
        yield 'offset' => ['UTC', '2026-01-15T10:00Z', '2026-01-15T11:00'];
        yield 'space separator' => ['UTC', '2026-01-15 10:00', '2026-01-15T11:00'];
    }

    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidPayload(string $payload): void
    {
        $this->expectException(LocalizedException::class);
        new CampaignInput($payload, 'UTC');
    }

    public static function invalidPayloads(): iterable
    {
        yield 'malformed' => ['{'];
        yield 'null' => ['null'];
        yield 'list' => ['[]'];
        yield 'scalar' => ['1'];
        yield 'extra key' => [self::payload(['version' => 1])];
        yield 'duplicate key' => [str_replace('"name":', '"name":"Other","name":', self::payload())];
        yield 'escaped duplicate key' => [str_replace('"name":', '"\\u006eame":"Other","name":', self::payload())];
        yield 'invalid UTF-8' => [str_replace('Winter', "\xFF", self::payload())];
        yield 'oversized' => [str_pad(self::payload(), 12001, ' ')];
        foreach (['name', 'reason', 'start', 'end', 'primary'] as $key) {
            $data = self::data();
            unset($data[$key]);
            yield 'missing ' . $key => [json_encode($data, JSON_THROW_ON_ERROR)];
        }
        foreach ([
            'name' => [null, 1, '', '  ', str_repeat('界', 101), "a\nb", "a\u{202E}b"],
            'reason' => [null, '', str_repeat('é', 501), "a\x00b"],
            'primary' => [null, '', '  ', str_repeat('é', 65), ['SKU']],
            'backup' => [null, 1, str_repeat('é', 65), ' SKU-1 ', "a\tb"],
            'start' => [null, [], 123],
            'end' => [null, [], 123]
        ] as $key => $values) {
            foreach ($values as $index => $value) {
                yield $key . ' invalid ' . $index => [self::payload([$key => $value])];
            }
        }
    }

    #[DataProvider('invalidZones')]
    public function testRejectsInvalidTimezone(string $timezone): void
    {
        $this->expectException(LocalizedException::class);
        new CampaignInput(self::payload(), $timezone);
    }

    public static function invalidZones(): iterable
    {
        yield [''];
        yield ['Europe/Unknown'];
        yield ['+02:00'];
        yield [' UTC '];
    }
}
