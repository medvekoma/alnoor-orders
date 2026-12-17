# Alnoor Order App

Single-file PHP group ordering app for Alnoor restaurant. Shared-password auth, per-day JSON order storage, three views: login, menu (with the cart panel), group order (today's summary).

## Stack

- PHP 7.4+ (Hostinger shared hosting)
- Vanilla JS embedded in `index.php` — no frameworks, no build step
- JSON file storage in `data/`

## Files

- `index.php` — entire app (auth, API handlers, HTML/CSS/JS)
- `menu.json` — menu data, read server-side and embedded as JS constant `MENU`
- `config.php` — gitignored, holds `SHARED_PASSWORD`; copy from `config.example.php`
- `data/orders/order-YYYY-MM-DD.json` — daily order storage (one entry per nickname, replaced on resubmit)
- `data/.htaccess` — blocks direct web access to everything under `data/` (`Deny from all`); created automatically on first write

## API Endpoints (`?action=`)

| Action | Method | Returns |
|--------|--------|---------|
| `save_order` | POST | `{"ok":true}` or `{"error":"..."}` |
| `my_order` | GET | `{"nickname":"...","items":[...],"total":N}` or `{"items":null}` |
| `today_summary` | GET | `{"dishes":[{"dish":"...","qty":N,"price":N}],"total":N}` |
| `get_favorites` | GET | `{"items":[{"dish":"...","qty":N}]}` or `{"items":null}` |
| `save_favorite` | POST | Body `{"items":[{"dish","qty"}],"overwrite":bool}`. Saves the posted selection as the user's favorites. Dishes are validated against `menu.json`, qty must be 1-9, duplicates are dropped. An empty list is allowed and clears the favorites; a non-empty list with no valid dishes returns HTTP 400. Returns `{"ok":true,"items":[...]}`; HTTP 409 `{"exists":true}` if a favorites file exists and `{"overwrite":true}` was not sent |

All endpoints require a valid session; return HTTP 401 otherwise.

## Favorites

- Stored in `data/favorites/<first 16 hex of sha256(nickname)>.json` (hashed, so a nickname can never affect the file path): `{"nickname","updated","items":[{"dish","qty"}]}`. No prices are stored; prices always come from `menu.json`.
- "Save as favorite" lives in the cart panel (the "Your cart" sheet on phones, the side panel on desktop) and saves the current selection, submitted or not. With an empty cart it saves an empty list, which is how you clear your favorites.
- The Menu tab shows a favorites bar with a "Select my favorites" button only when the saved list is non-empty. It replaces the current selection; the user must still press Submit Order. Dishes no longer in `menu.json` are skipped with a notice.

## Views

1. **Menu** — menu with Add/qty steppers, pre-loads existing order on login, favorites bar on top. The cart (bottom bar + sheet on phones, side panel on desktop) lists the selection with Submit Order and "Save as favorite". Success is shown without text messages: Submit Order and "Save as favorite" briefly turn green with a checkmark ("✓ Submitted", "✓ Saved"), and saving a favorite also makes the favorites bar glow. Errors still show inline
2. **Group order** — aggregated dish counts for today (no names), with "Copy order" and "Send via WhatsApp" (opens a `wa.me` click-to-chat link to `RESTAURANT_WHATSAPP` with a greeting + the order pre-filled; the user presses Send)

## Configuration

The shared password lives in `config.php`, which is gitignored. To set it up:

```bash
cp config.example.php config.php
# edit config.php and set SHARED_PASSWORD to your actual secret
```

`config.php` also defines `RESTAURANT_WHATSAPP` (the restaurant's number; non-digits are stripped). If undefined, the WhatsApp button opens WhatsApp's chat picker instead of a specific chat.

`index.php` loads it via `require_once __DIR__ . '/config.php'`. Never commit `config.php`.

## Deployment

1. Copy and edit `config.php` with the real shared password (see above)
2. Upload `index.php`, `config.php`, `menu.json` to your web root on Hostinger
3. The web server must be able to create `data/` (or create it yourself and make it writable, chmod 755 or 775). It creates `data/orders/`, `data/favorites/` and `data/.htaccess` on first write
4. After the first order, verify `data/` (e.g. `/data/orders/order-YYYY-MM-DD.json`) returns 403 Forbidden

## Local Dev

```bash
php -S localhost:8000
```
