# Changelog

All notable changes to Lean Auto-Links are documented here.

## [1.2.0] - 2026-02-26

### Added
- Global `default_nofollow_external` setting — external links are `nofollow` by default (safe)
- Per-keyword **DF** (dofollow) column — override global nofollow for specific keywords
- Nofollow global status in Stats tab

### Changed
- Replaced per-keyword `nofollow` flag with `dofollow` override (inverted logic, safer default)
- Updated Settings UI — nofollow control is now global default + per-keyword override
- Improved description text in Keywords tab explaining Sp/DF/Group columns

### Removed
- Removed `sponsored_rel` global toggle (sponsored is always per-keyword)
- Removed `add_nofollow` global toggle (replaced by smarter `default_nofollow_external`)

## [1.1.0] - 2026-02-26

### Added
- Per-keyword `nofollow` flag (NF column in Keywords table)
- Auto-detect all public post types by default (no manual selection needed)
- Post types description helper text

### Changed
- `sponsored` and `nofollow` are now per-keyword instead of global settings
- Post types default changed from `[post, page]` to all public post types

### Removed
- Removed global `sponsored_rel` setting
- Removed global `add_nofollow` setting

## [1.0.0] - 2026-02-26

### Added
- Initial release
- Custom keyword → URL mapping with optional "sponsored" flag
- Configurable protected zones (headings, captions, blockquotes)
- REST API for CRUD operations on keywords
- Bulk import via POST endpoint (deduplicates automatically)
- Group-based keyword organization (custom, glosario, actores, affiliate)
- Settings page with 3 tabs (Keywords, Settings, Stats)
- External links: `target="_blank"`, `rel="noopener"`
- Transient-based keyword caching
- Unicode-aware word boundary matching
- Longer terms matched first
- Optional plural suffix matching (es, s, ing)
- Filter by group in Keywords tab
- Quick add buttons (+1, +5 keywords)
