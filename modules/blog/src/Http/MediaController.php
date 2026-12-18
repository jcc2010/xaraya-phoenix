<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Http;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Xaraya\Kernel\Http\Controller;
use Xaraya\Kernel\Http\Exception\NotFound;
use Xaraya\Kernel\Routing\UrlGenerator;
use Xaraya\Module\Blog\Media\ImageCopies;
use Xaraya\Module\Blog\Media\MediaStore;

final class MediaController extends Controller
{
    public function __construct(
        private readonly MediaStore $store,
        private readonly ImageCopies $copies,
        private readonly UrlGenerator $urls,
    ) {}

    /** @param array<string, string> $params */
    public function show(ServerRequestInterface $request, array $params): ResponseInterface
    {
        $row = $this->row($params);

        return self::file($this->store->absolutePath($row), (string) $row['mime']);
    }

    /**
     * A smaller copy of an image, made on the first request. When there is none the answer is a redirect to the
     * original, so a page that offered it never shows a broken image.
     *
     * @param array<string, string> $params
     */
    public function copy(ServerRequestInterface $request, array $params): ResponseInterface
    {
        $row = $this->row($params);
        $width = (int) $params['width'];
        if ($width >= (int) $row['width']) {
            throw new NotFound();
        }
        $copy = $this->copies->copy($row, $width);
        if ($copy->path !== null) {
            return self::file($copy->path, (string) $row['mime']);
        }

        return new Response(302, [
            'Location' => $this->urls->generate('blog.media', ['id' => $params['id'], 'ext' => $params['ext']]),
            'Cache-Control' => $copy->permanent ? 'public, max-age=86400' : 'no-store',
        ]);
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function row(array $params): array
    {
        $row = $this->store->find($params['id']);
        if ($row === null || (MediaStore::TYPES[(string) $row['mime']] ?? null) !== $params['ext']) {
            throw new NotFound();
        }

        return $row;
    }

    private static function file(string $path, string $mime): ResponseInterface
    {
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new NotFound();
        }

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        $size = filesize($path);
        if ($size !== false) {
            $headers['Content-Length'] = (string) $size;
        }

        return new Response(200, $headers, Stream::create($handle));
    }
}
