# Lean Auto-Links

Lightweight, configurable auto-linking engine for WordPress. Custom keywords, affiliate links, glossary terms — all managed from one place.

## Features
- Custom keyword → URL mapping with optional "sponsored" flag
- Configurable protected zones (headings, captions, blockquotes)
- REST API for programmatic keyword management (CRUD)
- Groups for organization (custom, glosario, actores, affiliate)
- External links: target="_blank", rel="sponsored", rel="nofollow"
- Longer terms matched first (no partial match bugs)
- ~30KB, single file, zero extra DB tables, zero dependencies

## Install
1. Download ZIP from GitHub releases
2. WP Admin → Plugins → Add New → Upload Plugin
3. Activate
4. Settings → Auto-Links

## REST API
- `GET/POST/PUT/DELETE /wp-json/lean-autolinks/v1/keywords`
- `GET/POST /wp-json/lean-autolinks/v1/settings`
- `POST /wp-json/lean-autolinks/v1/cache/flush`

## License
GPL-2.0-or-later
