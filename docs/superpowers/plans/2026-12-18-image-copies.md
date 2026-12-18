# Smaller image copies and `srcset`: design and plan

**Spec:** issue #3 (owner, 18 Dec 2026: "Post all three", "Send groups 1 to 4"). Photo and gallery posts emit `srcset`
and `sizes` for images Phoenix stores, with copies 480, 960 and 1600 px wide made on first request.

**Size:** medium (a few hours). **Tech:** PHP 8.3 and the optional `gd` extension. No migration, no new package.

## Design

- **Which images.** JPEG, PNG and WebP rows of `media`, when GD can read and write the type. GIF is never resized
  (GD would keep only the first frame) and neither is AVIF (already small, and slow to encode). Remote images keep
  their plain `src`.
- **URL.** `/media/{id}-{width}.{ext}`; the route accepts only the widths 480, 960 and 1600, and only for a row that
  exists and is wider than the copy. So an image can have at most three copies, whatever is requested.
- **Made once.** The first request makes the copy and stores it in `var/copies` (`blog.copies`), named after the
  stored file, so rows that share a file share its copies. It is not in `var/cache`: upgrades clear that.
- **Bounded work.** Dimensions come from the header before any decode. More than 25 million pixels is never decoded
  (an iPhone's 24 MP photo fits). One resize runs at a time (a lock file); a request that can't get the lock within
  5 seconds is sent to the original. The memory limit is raised for the resize if the host allows it, otherwise the
  original is used.
- **When there is no copy**, the answer is a 302 to the original, so a page never shows a broken image. If the file
  itself is the reason (animated, CMYK, unreadable, or the copy is no smaller in bytes) an empty `.none` marker stops
  it from being tried again, and the redirect may be cached for a day. Otherwise (lock, memory, disk) it is
  `no-store` and the next request tries again.
- **Animation.** Animated WebP (`ANIM` chunk) and APNG (`acTL` chunk) are left alone.
- **Rotation.** GD drops EXIF, so a JPEG's orientation is applied to the copy. The small copy is turned, not the
  large original, to save memory. A PNG or WebP with an orientation other than 1 is left alone. `media.width` and
  `height` become the size as shown (swapped for orientations 5 to 8) for new files.
- **Colour.** A JPEG's ICC profile and a PNG's colour chunks are carried to the copy (iPhone photos are Display P3).
  A WebP with a profile is left alone. Nothing else is carried, so copies hold no GPS position.
- **Markup.** `srcset` lists the copies narrower than the image, plus the image itself when it is at most 1600 px
  wide; `src` stays the original. No `srcset` without at least one copy. `width` and `height` are kept, and filled
  from the media row when the post has none, because `sizes` would otherwise stretch a small picture.
- **`sizes`**, from the theme's layout (72rem page, 18rem sidebar from 60rem, 1rem page padding, 2rem gap):
  photo `(min-width: 72rem) 50rem, (min-width: 60rem) calc(100vw - 22rem), calc(100vw - 2rem)`; gallery tiles are
  at least 10rem wide and grow to share the row: `(min-width: 24rem) 20rem, calc(100vw - 2rem)`.
- **Existing images.** `bin/xar media:copies <handle>` makes the missing copies and corrects `width`/`height` of
  rotated JPEGs stored earlier. Optional: copies are otherwise made on first view.

## Facts the plan relies on

- `MediaStore` (`modules/blog/src/Media/MediaStore.php`) has `find()`, `lookup()`, `absolutePath()`, `TYPES`,
  `MAX_PIXELS` and a private static `dimensions()`; `media` rows have `id, blog_id, path, mime, width, height`.
- `MediaUrls::map()` (`modules/blog/src/Http/MediaUrls.php`) gives source URL => absolute local URL, and is also used by the feeds, which must not change.
- `PostViewFactory::make(Blog, Post, array $media, bool $pinned, bool $cached)` is called from
  `BlogPagesController` (twice), `PostPageController` and `PostFormController::preview()`.
- Uploaded images are stored in posts as `{app.url}/media/{id}.{ext}`, with no `source_url`.
- `SyncLock` is non-blocking, has no wait and is keyed by blog handle (`blog-{handle}.lock`), so `ImageCopies` takes its own
  `flock` on `.lock` inside `var/copies`.
- `PostView::$images` is `list<array{url, width, height}>`, also built in `tests/Module/Blog/Support/PostViews.php`.
- The Docker image has no GD (`Dockerfile`); CI's `setup-php` lists its extensions in `.github/workflows/ci.yml`.

## Tasks (each test first)

### Task 1: `ImageFile`, what the header says
Create `modules/blog/src/Media/ImageFile.php` and `tests/Module/Blog/Media/ImageFileTest.php`.
`ImageFile::read(string $bytes): ?self` with `width`, `height` (as stored), `mime`, `channels`, `orientation` (1-8),
`animated`, `profile` (raw colour segments or chunks); `displaySize(): array{int, int}`. Reads JPEG APP1/APP2, PNG
chunks and RIFF chunks; every length is bounds-checked. Modify `MediaStore::dimensions()` to use `displaySize()`.

### Task 2: `ImageCopies`, making and finding a copy
Create `modules/blog/src/Media/ImageCopies.php` and `tests/Module/Blog/Media/ImageCopiesTest.php`.
`WIDTHS`, `MAX_PIXELS`, `widths(array $row): list<int>`, `copy(array $row, int $width): CopyResult` (a path, or none
with whether that is permanent). Register it in `modules/blog/src/BlogServiceProvider.php` with `blog.copies`.

### Task 3: the route
Modify `modules/blog/src/Routes.php` (`blog.media.copy`) and `modules/blog/src/Http/MediaController.php`. Create
`tests/Module/Blog/Http/MediaCopyTest.php`: 200 and headers, 404 for other widths, a width not below the image's,
a wrong extension and an unknown id, 302 for an animated file, one file on disk after two requests.

### Task 4: the pages
Modify `MediaUrls` (`images(Blog, list<Post>)`: shown URL => `srcset`, `width`, `height`), `PostViewFactory`,
`PostView`, the four callers' controllers, and `photo` and `gallery` in `.php` and `.twig`. Tests in
`PostTemplatesTest`, `PostViewFactoryTest` and a page test under both engines. Feeds stay byte-identical.

### Task 5: `media:copies`, docs and packaging
Create `modules/blog/src/Cli/MediaCopiesCommand.php` and its test; modify `modules/blog/module.json`, `composer.json`
(`suggest`), `Dockerfile` (gd with JPEG and WebP), `ci.yml` (gd), `README.md`, `docs/install.md`, `docs/upgrade.md`
and `CHANGELOG.md`.

### Task 6: verify
Full suites, both engines in a browser at desktop and phone widths with a scratch database, and the network log
showing which file a phone-sized window downloads.
