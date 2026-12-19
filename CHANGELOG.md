# Changelog

## 3.1.0 *Cyclops* (2026-12-19)

Smaller images for phones, and an optional second step at sign-in.

- Photo and gallery posts offer smaller copies (480, 960 and 1600 px wide) of the images Phoenix stores, through
  `srcset`, so a phone downloads less. Copies are made on first request and kept in `var/copies`;
  `bin/xar media:copies <blog>` makes them ahead of time. They need PHP's `gd` extension, now in the Docker image;
  without it, and for GIF, AVIF and animated images, pages show the original. Copies carry the colour profile but no
  EXIF, so no location. Feeds are unchanged.
- The stored size of a new photo is the one it is shown at, also when the camera was turned. `media:copies` corrects
  older ones.
- **A second step at sign-in.** At `/account/security` a user can turn on codes from an authenticator app, with 10
  recovery codes for a lost phone. It is optional; `AUTH_SECOND_STEP=admins` requires it of Administrators. Wrong
  codes are limited per account and mailed to its owner, and `bin/xar user:second-step <handle> --off` lets someone
  locked out back in. Needs `composer install` and `bin/xar migrate`.
- Development dependencies: Twig 3.31.1 and symfony/filesystem 7.4.27, for their security advisories. A site that uses
  Twig themes should update its own copy with `composer update twig/twig`.

## 3.0.2 *Cyclops* (2026-12-14)

A patch release: an Athena mirror shows the source's Now list.

- A mirror of an Athena blog shows the source's Now list (what its owner is watching, reading, listening to …) as a
  band above the posts on the blog home: up to four cards, and an "All N" link to the source's Now page when there
  are more. The list comes from the feed's `_athenana.now`; with local media, sync and `media:localize` store the
  covers too. Themes style `.blog-now` or override `blog::partials/now`.

## 3.0.1 *Cyclops* (2026-12-04)

A patch release: inline images in post text become local media, and the fetcher is hardened.

- Local media now covers `<img>` tags inside post text: sync and `media:localize` download them, and the JSON feed,
  RSS and pages serve the local copies.
- Fetches (sync and media) run on Phoenix's own HTTP/1.0 client, so the time limit also covers a server that sends
  its headers slowly. NAT64 local-use, Teredo and 6to4-relay addresses are refused as well.
  - A 304 or 204 reply ends at its headers, even with a `Content-Length`, and the last chunk of a chunked reply
    ends the read, so neither waits for the server to close the connection. Chunked bodies are decoded strictly and in
    linear time.
  - An empty read over TLS no longer counts as the end of the response.
  - Spaces and non-ASCII characters in a URL's path are percent-encoded instead of refused.
  - When a host has several addresses, each is tried in turn until one connects.
- Inline images: a protocol-relative `src` (`//host/x.png`) is localized as https. A tag whose attributes a browser
  could read differently from Phoenix's scanner is left as it is, and so is an `<img` inside another tag's attribute,
  a comment or a `<script>`. Only `content_html` and the Athena comment are rewritten, not every text field.
- The HTML sanitizer trims whitespace around `href`, `src` and `cite` itself, so its output no longer depends on the
  libxml version (ubuntu-26.04's keeps it).

## 3.0.0 *Cyclops* (2026-10-23)

The first release of Xaraya Phoenix, a small, modern fork of Xaraya. It is a blogging engine that speaks Athena's
JSON Feed natively. It is numbered 3.0, not 1.0, so that it sorts after upstream Xaraya's 2.x tags, which the fork
carries.

**Kernel**

- PHP 8.3+, PSR-7/15 HTTP, FastRoute, and a small DI container.
- Portable migrations and a query builder for SQLite, MySQL 8 / MariaDB 10.6+ and Postgres 14+.
- Modules with manifests that declare routes, migrations, middleware, commands, blocks, grants and hooks.
- Themes in PHP or Twig with overridable templates, blocks and regions; the `phoenix` theme.
- Users, roles and grants with "own" instances, plus:
  - database sessions;
  - CSRF protection;
  - login throttling;
  - password reset by email.
- Security headers on HTML pages, including a strict CSP.
- Mail drivers: `log`, `mail`, `smtp` (STARTTLS or TLS, AUTH PLAIN/LOGIN) and `memory`.
- The `bin/xar` CLI: `install`, `migrate`, `module:*`, `user:*`, `asset:publish`, `cache:clear` and `serve`.

**Blog**

- Mirrors Athena (or any JSON Feed 1.1 source) with quick and full syncs, and serves an identical `feed.json`,
  `feed.xml` and `/s/{id}.json`. Checked against all 2,944 posts of a live Athena blog.
- Public pages: home, post, tag, tag cloud, about and search, with sidebar blocks.
- Native writing:
  - an admin with posts, preview, media upload, pinning, blog settings and tags (rename, merge, remove, filter);
  - a JSON API with bearer tokens;
  - Micropub, including its media endpoint.
- Post ownership, with Authors limited to their own posts; `blog:owner` to assign existing posts.
- `blog:mode` switches a blog between mirror and native without changing any post id.

**Packaging**

- A Docker image (PHP 8.4 + Apache) with a single data volume, and a first-start install from environment variables.
  CI builds it and smoke-tests it.
- Guides: [installing](docs/install.md), [upgrading and backups](docs/upgrade.md), and
  [Athena mirroring and cut-over](docs/athena.md).

**Not in 3.0**

- Dynamic data and categories (tags cover categories).
- The generic JSON importer.
- IndieAuth: Micropub clients use tokens from `token:create`.
- Smaller deferred items are listed in `docs/superpowers/plans/*-followups.md`.

The original Xaraya code was removed from the tree. It remains in git history and in the upstream repository.
