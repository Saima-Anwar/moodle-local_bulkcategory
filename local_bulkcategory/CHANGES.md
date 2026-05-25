# Changelog — Bulk Category Creator (local_bulkcategory)

All notable changes to this plugin are documented here.  
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

---

## [1.0.0] — 2026-05-21

### First public release

#### Added
- Interactive **Category Tree Browser** with AJAX lazy loading — no more flat dropdowns
- Live **search** with 400ms debounce, minimum 3 characters, two-phase DB strategy (prefix-first)
- Search results cached via Moodle MUC (5-minute TTL, zero repeated DB hits)
- **Dynamic Level Builder** — add/remove/reorder any number of levels
- Any level name, any values, any prefix — no hardcoded restrictions
- **CSV Import** tab — paste or upload a CSV file for explicit path creation
- **Template system** — save and reload level configurations from database
- **Bulk Category Manager** — browse, multi-select, bulk delete, bulk rename (find & replace)
- Full **preview tree** before any categories are created
- Existing categories automatically **skipped** — never duplicated
- Detailed **results log** (Created / Skipped / Errors)
- **Audit log** stored in `local_bulkcategory_log` database table
- Admin setting to enable/disable access for Category Managers

#### Security
- CSRF protection (`require_sesskey`) on all write operations
- Rate limiting: 120 AJAX requests per user per minute
- All category IDs validated against database before use
- JSON payload size limits (512 KB CSV, 32 KB levels, 64 KB program IDs)
- Maximum 15 levels, 100 values per level
- All output escaped with Moodle's `s()` function
- `X-Content-Type-Options: nosniff` and `Cache-Control: no-store` response headers
- Input mode whitelist validation
