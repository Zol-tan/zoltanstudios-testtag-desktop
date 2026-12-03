# Site connector (Claude ↔ cPanel) and the deploy workflow

`server/api/mcp.php` is a custom connector for Claude. It runs on the website as
the cPanel user and lets Claude list, read and update files in `public_html`,
read the PHP error logs, and undo its own changes. The **Deploy Web App**
workflow uses the same file to put `dist/` live.

## What it can and can't do

| Can | Can't |
|---|---|
| List and read files in `public_html` (2 MB max per file) | Anything outside `public_html` (`..` and symlinks out are refused) |
| Create / replace files - **old version backed up first** | Read or change `config.php`, `.htpasswd`, `.user.ini`, `php.ini`, `.env` |
| "Delete" = move to `~/zs-mcp/trash` | Touch `testtag_uploads` (customer photos, signatures) or `.git` |
| Undo any change (and undo the undo) | Delete anything for good, or trash whole folders |
| Read `error_log` (site root and `api/`) | Run commands, see the database, see its own key |

Everything it changes is logged in `~/zs-mcp/log.jsonl` (outside `public_html`).

## One-time setup (about 10 minutes)

1. **Upload** `server/api/mcp.php` to `public_html/api/mcp.php` (cPanel File Manager → Upload).
2. **Make the key:** open `https://zoltanstudios.au/api/mcp.php` in a browser once.
   It answers "A key was created…" - the key is *not* shown on the page.
3. **Copy the key:** in File Manager go to your home folder (one level above
   `public_html`) → `zs-mcp` → `config.json` → Edit. Copy the `zsk_…` value.
   (Show hidden files isn't needed; the folder isn't hidden.)
4. **Add the connector in Claude:** Customize → Connectors → Add custom connector.
   - Name: `ZoltanStudios site`
   - URL: `https://zoltanstudios.au/api/mcp.php`
   - Authentication: **No sign-in**, then under **Request headers** add
     `X-ZS-Key` = the key.
5. **GitHub, for deploys:** repo → Settings → Environments → New environment → `production`.
   - Required reviewers: tick, add yourself (so nothing deploys without your tap).
   - Environment secrets → Add: `ZS_MCP_KEY` = the key.
   - Environment variables → Add: `ZS_MCP_URL` = `https://zoltanstudios.au/api/mcp.php`.

## Deploying

Actions → **Deploy Web App** → Run workflow (tick "Only show what would change" for a dry run).
It builds, checks `dist/` matches the source, then **waits for you to approve**
(GitHub notifies you; the mobile app can approve). It sends only files that
changed, never `index.html`, and `sw.js` last; then it re-checks every file's
checksum and reads the live page's build number. The run summary lists the
change ids - ask Claude to `undo_change` them to roll back.

## If something goes wrong

- **401** - the key in Claude / GitHub doesn't match `~/zs-mcp/config.json`.
- **403 / 406 from the host** - the host's firewall (ModSecurity) didn't like a
  request. File contents go as base64, which usually avoids it; tell your host
  if it keeps happening on `api/mcp.php`.
- **Change the key** - edit `config.json` (any 32+ character value), then update
  Claude and the GitHub secret.
- **Turn it off** - rename or remove `public_html/api/mcp.php`. `~/zs-mcp` (log,
  backups, trash) can stay.
- **Backups pile up** - `~/zs-mcp/backups` keeps every old version; delete old
  dated folders in File Manager when you're happy.
