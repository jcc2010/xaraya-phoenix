<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\View;

use PHPUnit\Framework\TestCase;
use Xaraya\Module\Blog\View\NowList;

final class NowListTest extends TestCase
{
    /** @param list<mixed> $now */
    private static function extra(array $now, ?string $url = 'https://src.test/blog/src/now'): array
    {
        return ['_athenana' => ['now' => $now, 'now_url' => $url]];
    }

    /** @return array<string, mixed> */
    private static function entry(array $overrides = []): array
    {
        return $overrides + [
            'verb' => 'watching', 'label' => 'Watching', 'title' => 'Paris, Texas', 'maker' => 'Wim Wenders',
            'year' => 1984, 'image' => 'https://src.test/p/cover.jpg', 'url' => 'https://src.test/s/01abc',
            'at' => '2026-12-12',
        ];
    }

    public function testAFullEntryRoundTrips(): void
    {
        $now = NowList::fromExtra(self::extra([self::entry()]));
        self::assertSame([self::entry()], $now->items);
        self::assertSame('https://src.test/blog/src/now', $now->url);
    }

    public function testEntriesWithoutATitleAreSkipped(): void
    {
        $now = NowList::fromExtra(self::extra([
            self::entry(['title' => '']),
            self::entry(['title' => 42]),
            'not an entry',
            ['verb' => 'reading'],
            self::entry(['title' => '  Dune  ']),
        ]));
        self::assertSame(['Dune'], array_column($now->items, 'title'));
    }

    public function testOptionalFieldsAreCheckedAndDefaulted(): void
    {
        [$item] = NowList::fromExtra(self::extra([[
            'verb' => 'reading', 'title' => 'Dune', 'maker' => '', 'year' => '1965x',
            'image' => 'javascript:alert(1)', 'url' => '/s/01abc', 'at' => '2026-12-12T20:15:00+00:00',
        ]]))->items;
        self::assertSame([
            'verb' => 'reading', 'label' => 'Reading', 'title' => 'Dune', 'maker' => null, 'year' => null,
            'image' => null, 'url' => null, 'at' => '2026-12-12',
        ], $item);

        [$item] = NowList::fromExtra(self::extra([['title' => 'Dune', 'year' => '1965', 'at' => 'yesterday']]))->items;
        self::assertSame('Now', $item['label']);
        self::assertSame('', $item['verb']);
        self::assertSame(1965, $item['year']);
        self::assertNull($item['at']);
    }

    public function testLongStringsAreCapped(): void
    {
        [$item] = NowList::fromExtra(self::extra([self::entry(['title' => str_repeat('é', 400), 'label' => str_repeat('x', 60)])]))->items;
        self::assertSame(300, mb_strlen($item['title']));
        self::assertSame(40, mb_strlen($item['label']));
    }

    public function testAtMostTwelveEntriesAreKept(): void
    {
        $entries = [];
        for ($n = 1; $n <= 13; $n++) {
            $entries[] = self::entry(['title' => "Title {$n}"]);
        }
        $now = NowList::fromExtra(self::extra($entries));
        self::assertCount(12, $now->items);
        self::assertSame('Title 12', $now->items[11]['title']);
    }

    public function testNoListMeansNothing(): void
    {
        foreach ([[], ['_athenana' => 'x'], ['_athenana' => ['now' => 'x', 'now_url' => 'https://src.test/now']], self::extra([])] as $extra) {
            $now = NowList::fromExtra($extra);
            self::assertSame([], $now->items);
            self::assertNull($now->url, 'no url without items');
        }
        self::assertNull(NowList::fromExtra(self::extra([self::entry()], 'javascript:x'))->url);
        self::assertNull(NowList::fromExtra(self::extra([self::entry()], "https://src.test/now\n"))->url, 'no trailing newline');
    }

    public function testImagesAreListedOnceAndSwappedForLocalCopies(): void
    {
        $now = NowList::fromExtra(self::extra([
            self::entry(),
            self::entry(['title' => 'Again']),
            self::entry(['title' => 'Other', 'image' => 'https://src.test/p/other.jpg']),
            self::entry(['title' => 'None', 'image' => null]),
        ]));
        self::assertSame(['https://src.test/p/cover.jpg', 'https://src.test/p/other.jpg'], $now->images());

        $local = $now->withImages(['https://src.test/p/cover.jpg' => 'https://xar.test/media/01aaaaaaaaaaaaaaaaaaaaaaaa.jpg']);
        self::assertSame(
            ['https://xar.test/media/01aaaaaaaaaaaaaaaaaaaaaaaa.jpg', 'https://xar.test/media/01aaaaaaaaaaaaaaaaaaaaaaaa.jpg', 'https://src.test/p/other.jpg', null],
            array_column($local->items, 'image'),
        );
        self::assertSame($now->url, $local->url);
    }
}
