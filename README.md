# WP Search Plus

Better native WordPress search — no extra tables, no re-indexing, no external service.

By default WordPress only searches post titles and content, and ranks results by date. Search Plus also searches **custom fields** and **taxonomy term names**, ranks **title matches above content matches**, and can keep **password-protected posts** out of results.

## Why

Visitors search for things WordPress can't find: a product SKU stored in a custom field, a category name, a price. And when they do find something, the most relevant post (the one with the term in its title) can sit below a dozen newer posts that merely mention it. This plugin fixes both, using the same search box your theme already has.

## What it changes

- **Searches custom fields** — the term is also matched against post meta values (price, SKU, any custom field).
- **Searches taxonomy terms** — a search for "recipes" finds posts in the Recipes category even if the word never appears in the post itself.
- **Title-weighted relevance** — title match scores 3, excerpt 2, content 1, per term; results are ordered by score, then newest first.
- **Excludes password-protected posts** from results (on by default).
- **Limits searched post types** — pick which public post types the front-end search covers (posts + pages by default).

## Settings

**Settings → Search Plus** controls everything. All five options are on by default except taxonomy-term search (it adds two extra joins, so it is opt-in).

Search semantics stay the same as core: every search term must match somewhere (AND across terms), and any searched field can satisfy a term (OR across fields).

## Notes

- Only the main front-end search is enhanced. Admin search and custom `WP_Query` searches are untouched.
- Meta and term joins add `DISTINCT` automatically, so a post with several matching meta values still appears once.
- All search terms are escaped with `$wpdb->esc_like()` and bound via `$wpdb->prepare()`.

## Requirements

- WordPress 5.8+
- PHP 7.4+

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
