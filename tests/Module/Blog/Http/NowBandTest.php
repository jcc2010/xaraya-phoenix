<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Http;

use Xaraya\Kernel\App;
use Xaraya\Module\Blog\Blog;

/** The source blog's Now list as a band on the blog home, in both engines. */
final class NowBandTest extends BlogPageTestCase
{
    private App $site;

    private Blog $blog;

    /** @param list<array<string, mixed>>|null $now */
    private function blogWithNow(?array $now, int $posts = 1): void
    {
        $this->site = $this->enableBlog();
        $this->blog = $this->nativeBlog($this->site);
        for ($n = 0; $n < $posts; $n++) {
            $this->addPost($this->site, $this->blog, self::postRecord($n));
        }
        if ($now !== null) {
            $this->blogs($this->site)->update($this->blog, ['extra' => ['_athenana' => [
                'now' => $now, 'now_url' => 'https://src.test/blog/src/now',
            ]]], $this->now());
        }
    }

    /** @return list<array<string, mixed>> */
    private static function items(int $count): array
    {
        $items = [];
        for ($n = 1; $n <= $count; $n++) {
            $items[] = ['verb' => 'reading', 'label' => 'Reading', 'title' => "Book {$n}", 'maker' => "Author {$n}", 'year' => 1990 + $n,
                'image' => "https://src.test/p/{$n}.jpg", 'url' => "https://src.test/s/{$n}", 'at' => '2026-12-12'];
        }

        return $items;
    }

    public function testTheBandShowsEachItemAboveThePosts(): void
    {
        $this->blogWithNow([
            ['verb' => 'watching', 'label' => 'Watching', 'title' => 'Paris, Texas', 'maker' => 'Wim Wenders', 'year' => 1984,
                'image' => 'https://src.test/p/pt.jpg', 'url' => 'https://src.test/s/01abc', 'at' => '2026-12-12'],
            ['verb' => 'listening', 'title' => 'Kind of <Blue>', 'maker' => null, 'year' => null, 'image' => null, 'url' => null],
        ]);
        $main = self::main($this->both('/blog/notes')[1]);
        self::assertStringContainsString('<section class="blog-now" aria-labelledby="blog-now-heading"><h2 id="blog-now-heading" class="now-heading">Now</h2><ul class="now-list">', $main);
        self::assertStringContainsString(
            '<li class="now-card"><span class="now-cover"><img src="https://src.test/p/pt.jpg" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer"></span>'
            . '<span class="now-verb">Watching</span><p class="now-title"><a href="https://src.test/s/01abc">Paris, Texas</a><span class="now-year">(1984)</span></p>'
            . '<p class="now-maker">Wim Wenders</p></li>',
            $main,
        );
        self::assertStringContainsString(
            '<li class="now-card"><span class="now-verb">Listening</span><p class="now-title">Kind of &lt;Blue&gt;</p></li>',
            $main,
            'no cover, link, year or maker: none rendered; the title is escaped',
        );
        self::assertStringNotContainsString('now-more', $main, 'no "All" link for two items');
        self::assertLessThan(strpos($main, 'class="post-list"'), strpos($main, 'class="blog-now"'));
    }

    public function testMoreThanFourItemsShowFourAndLinkToAll(): void
    {
        $this->blogWithNow(self::items(6));
        $main = self::main($this->both('/blog/notes')[1]);
        self::assertSame(4, substr_count($main, '<li class="now-card">'));
        self::assertStringContainsString('Book 4', $main);
        self::assertStringNotContainsString('Book 5', $main);
        self::assertStringContainsString('<p class="now-more"><a href="https://src.test/blog/src/now">All 6</a></p>', $main);
    }

    public function testNoListNoBand(): void
    {
        $this->blogWithNow(null);
        self::assertStringNotContainsString('blog-now', $this->both('/blog/notes')[1]);
    }

    public function testAnEmptyListNoBand(): void
    {
        $this->blogWithNow([]);
        self::assertStringNotContainsString('blog-now', $this->both('/blog/notes')[1]);
    }

    public function testOnlyTheFirstPageShowsTheBand(): void
    {
        $this->blogWithNow(self::items(2), 45);
        [, $html] = $this->both('/blog/notes');
        self::assertStringContainsString('blog-now', $html);
        self::assertSame(1, preg_match('#<a class="pager-next" rel="next" href="(/blog/notes\?before=[A-Za-z0-9_-]+)">#', $html, $m));
        self::assertStringNotContainsString('blog-now', $this->both($m[1])[1]);
    }
}
