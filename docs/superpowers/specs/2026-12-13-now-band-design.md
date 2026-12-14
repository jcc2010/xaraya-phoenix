# The Now band in the feed: design

**Owner, 13 Dec 2026:** "do option 2". Option 2 was: Denison adds the blog's Now items (title, maker, cover, verb) to
its feed, and Phoenix stores them and shows a band like Denison's, so a mirror such as wyome.com/blog/wyome carries a
real copy rather than a link back.

## Why
Denison's blog home opens with a "Now" band: up to four covers of what the owner is watching, reading, listening to,
casting or cooking, with an "All N" link to `/blog/{handle}/now`. None of it is in the feed today, so a Phoenix mirror
cannot show it. The pinned post already travels (`_athenana.pinned_id`); this is the same idea for Now.

## Goals
- Denison's main blog feed carries the current Now list in `_athenana.now`.
- Phoenix keeps the list on the blog, stores the covers locally when the blog's media is local, and shows a Now band
  at the top of the blog home in both the PHP and Twig templates, styled by its theme.
- A mirror's band empties when Denison's does.

## Non-goals
- No `/now` page or shelf in Phoenix in this cut: "All N" links to Denison's `/now` (`now_url`).
- No Now in Phoenix's native (non-mirror) blogs, and no admin screen for it.
- No change to what Denison shows on its own pages.

## Anti-goals
- The feed must not publish anything the public blog page does not already show: the same items, the same title,
  maker, year and cover, and a post link only when the post is itself public (`PublicItems::isOnFrontPage`).
- A feed fetched with a cursor (`?before=`), a tag feed or a topic site's feed must not carry `now`, as none carries
  `pinned_id`: a mirror must not take an older page's or a tag's list for the blog's.

## The contract
Page 1 of `/blog/{handle}/feed.json` (no cursor, no tag, not a topic site), when the media and Now switches are on and
the owner has at least one current Now item:

```json
"_athenana": {
  "pinned_id": "…",
  "subscribe_url": "…",
  "now": [
    {
      "verb": "watching",
      "label": "Watching",
      "title": "Paris, Texas",
      "maker": "Wim Wenders",
      "year": 1984,
      "image": "https://denison.app/…/cover.jpg",
      "url": "https://denison.app/s/01…",
      "at": "2026-12-12"
    }
  ],
  "now_url": "https://denison.app/blog/wyome/now"
}
```

- `now` is every current Now item, newest `now_at` first, at most 12. `verb` is the stored `now_as`; `label` is
  `Item::NOW_VERBS[verb]` (`"Now"` if unknown). `title` is required; `maker`, `year`, `image` and `url` are null
  when there is none. `image` is the absolute public URL of the cover Denison's band shows (`nowLine()['cover']`
  asset, its `pageUrl()`). `at` is the date of `now_at` (`YYYY-MM-DD`): the `/now` page shows only the day, so the feed does too (owner, 14 Dec 2026).
- `now_url` is `BlogUrls::now($blogger)`, present whenever `now` is.
- No current items, or a switch off: neither key. Absence on page 1 means "empty now".
- The feed's validator (ETag / Last-Modified, if any) must change when the Now list changes, or a mirror's conditional
  fetch keeps the old list.

## Phoenix
- Storing: nothing new. `JsonFeedAdapter::feedMeta` already keeps every `_athenana` key except `pinned_id` in
  `blogs.extra` on page 1 of every sync, and drops it when the feed stops sending it.
- Media: when `blog.media` is `local`, each sync that read page 1 also stores the `now[*].image` URLs through
  `MediaStore::localize`, so a cover is served from `/media/` like a post's picture. A cover that fails stays remote,
  as for posts.
- Reading: a small value type parses `extra._athenana.now` defensively (skip entries without a string `title`; URLs
  must be http(s); `year` an int or null; keep at most 12) and maps `image` through the same local-media lookup the
  post views use.
- Showing: the blog home (`blog::home`) renders a `blog::partials/now` band above the pinned post when the list is
  not empty: a heading "Now", up to four cards (cover, label, title linked to `url` when present, year, maker), and
  "All N" linking to `now_url` when there are more than four. PHP and Twig render identically (`Html::normalize`
  parity tests). Covers are `<img alt="" loading="lazy" referrerpolicy="no-referrer">`.
- Phoenix's own feed keeps re-emitting `_athenana` (it does today), so a mirror of a mirror keeps the band.
- Styles: neutral rules in `blog.css`; the wyome theme restyles them to match its `.entry-media` look.

## Denison
- `PublicFeedController` adds `now` and `now_url` beside `pinned_id`, under the same page-1, no-tag, no-site test,
  from the same query as the band (`BlogController::nowItems`, or a shared helper so the two cannot drift).
- Tests: present on page 1 with a current item; absent with a cursor, on a tag feed, on a topic site, with either
  switch off, and when nothing is current; a private item gives `url: null`; the validator changes with the list.
- Whether a public promise page (standards, privacy) describes what the blog feed carries is checked with the
  oath-keeper skill; any wording change goes to the owner.

## Calls made without the owner (marked as such)
- At most 12 items in the feed, and four on Phoenix's band, as on Denison's band.
- No Phoenix `/now` page in this cut; "All N" goes to Denison.
- The list lives in `blogs.extra` rather than a new table: it is small, replaced wholesale on every page-1 fetch.
