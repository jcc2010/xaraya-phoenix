<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Media;

use PHPUnit\Framework\TestCase;
use Xaraya\Module\Blog\Media\InlineImages;

final class InlineImagesTest extends TestCase
{
    public function testSourcesFindsEveryQuotingStyleOnceAndDecodesEntities(): void
    {
        $html = '<p>a</p><img src="https://a.test/1.png" alt=""><IMG alt=x SRC=\'https://a.test/2.png?x=1&amp;y=2\'>'
            . '<img src=https://a.test/3.png><img src="https://a.test/1.png"><img src="/local.png"><img src="data:image/png;base64,AA">'
            . '<img data-src="https://a.test/lazy.png"><p>src="https://a.test/text.png"</p>';

        self::assertSame(
            ['https://a.test/1.png', 'https://a.test/2.png?x=1&y=2', 'https://a.test/3.png'],
            InlineImages::sources($html),
        );
        self::assertSame([], InlineImages::sources('<p>no images</p>'));
    }

    public function testRewriteReplacesOnlyMappedSrcValues(): void
    {
        $html = '<p>x</p><img src="https://a.test/1.png" alt="one" /><img alt="two" src=\'https://a.test/2.png?x=1&amp;y=2\'>'
            . '<img src="https://a.test/kept.png"><a href="https://a.test/1.png">link</a>';
        $media = [
            'https://a.test/1.png' => 'https://me.test/media/A.png',
            'https://a.test/2.png?x=1&y=2' => 'https://me.test/media/B.png?"<',
        ];

        self::assertSame(
            '<p>x</p><img src="https://me.test/media/A.png" alt="one" /><img alt="two" src="https://me.test/media/B.png?&quot;&lt;">'
            . '<img src="https://a.test/kept.png"><a href="https://a.test/1.png">link</a>',
            InlineImages::rewrite($html, $media),
        );
        self::assertSame($html, InlineImages::rewrite($html, []));
    }

    public function testSrcInsideAnotherAttributeIsNotTheSrc(): void
    {
        $html = '<img alt=" src=http://a.test/x.jpg" src="http://b.test/y.jpg"><img title=\'x src="http://a.test/x.jpg"\' src="http://c.test/z.jpg">';
        self::assertSame(['http://b.test/y.jpg', 'http://c.test/z.jpg'], InlineImages::sources($html));
        self::assertSame(
            '<img alt=" src=http://a.test/x.jpg" src="L1"><img title=\'x src="http://a.test/x.jpg"\' src="http://c.test/z.jpg">',
            InlineImages::rewrite($html, ['http://b.test/y.jpg' => 'L1', 'http://a.test/x.jpg' => 'BAD']),
        );
    }

    public function testQuotedGreaterThanAndSlashSeparatedSrc(): void
    {
        $html = '<img alt="a>b" src="http://a.test/1.png"><img/src="http://a.test/2.png"><img src="http://a.test/3.png"/>';
        self::assertSame(['http://a.test/1.png', 'http://a.test/2.png', 'http://a.test/3.png'], InlineImages::sources($html));
        self::assertSame(
            '<img alt="a>b" src="L1"><img/src="L2"><img src="L3"/>',
            InlineImages::rewrite($html, ['http://a.test/1.png' => 'L1', 'http://a.test/2.png' => 'L2', 'http://a.test/3.png' => 'L3']),
        );
        self::assertSame([], InlineImages::sources('<imgx src="http://a.test/1.png"><img src><img data-src="http://a.test/4.png">'));
    }

    public function testProtocolRelativeSrcIsReadAsHttps(): void
    {
        $html = '<img src="//a.test/1.png"><img src="///a.test/2.png">';
        self::assertSame(['https://a.test/1.png'], InlineImages::sources($html));
        self::assertSame('<img src="L1"><img src="///a.test/2.png">', InlineImages::rewrite($html, ['https://a.test/1.png' => 'L1']));
    }

    /** Where this scanner and a browser could disagree about the attributes, the tag is left alone. */
    public function testMalformedAttributesLeaveTheTagAlone(): void
    {
        $tags = [
            '<img =x="a src=http://e.test/a.png onerror=alert(1) ">',
            '<img a"b src=http://e.test/a.png onerror=alert(1) ">',
            '<img src=http://e.test/a.png"x onerror=alert(1) ">',
            '<img "a src=http://e.test/a.png>',
        ];
        foreach ($tags as $tag) {
            self::assertSame([], InlineImages::sources($tag), $tag);
            self::assertSame($tag, InlineImages::rewrite($tag, ['http://e.test/a.png' => 'L']), $tag);
        }
        self::assertSame(['http://e.test/b.png'], InlineImages::sources('<img alt="x"src="http://e.test/b.png" / >'));
    }

    public function testImgInsideAnotherTagCommentOrScriptIsNotAnImage(): void
    {
        $map = ['http://e.test/a.png' => '/media/a.png'];
        $html = '<a title="<img src=http://e.test/a.png onmouseover=alert(1)>">x</a>'
            . '<script>var s="<img src=http://e.test/a.png>";</script><!-- <img src=http://e.test/a.png> -->'
            . '<textarea><img src=http://e.test/a.png></textarea><p>1 < 2</p><img src=http://e.test/a.png>';
        self::assertSame(['http://e.test/a.png'], InlineImages::sources($html));
        self::assertSame(substr($html, 0, -strlen('<img src=http://e.test/a.png>')) . '<img src="/media/a.png">', InlineImages::rewrite($html, $map));

        $unclosed = '<img src=http://e.test/a.png><a title="x <img src=http://e.test/a.png onmouseover=alert(1)>';
        self::assertSame('<img src="/media/a.png"><a title="x <img src=http://e.test/a.png onmouseover=alert(1)>', InlineImages::rewrite($unclosed, $map));
    }
}
