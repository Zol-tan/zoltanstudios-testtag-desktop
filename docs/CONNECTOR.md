# Site connector (Claude ↔ cPanel) and the deploy workflow

`server/api/mcp.php` is a custom connector for Claude. It runs on the website as
the cPanel user and lets Claude:

- **use cPanel** - email accounts and forwarders, domains, DNS, MySQL databases,
  SSL certificates, PHP versions, cron jobs, disk use, backups - through cPanel's
  own API (UAPI, and API 2 for cron), with an API token;
- **work on the website's files** in `public_html`, with a backup of every change
  and an undo;
- read the PHP error logs.

The **Deploy Web App** workflow uses the same file to put `dist/` live.

## cPanel tools

| Tool | Does | Suggested Claude permission |
|---|---|---|
| `cpanel_overview` | Domains, disk, email accounts + forwarders, databases, SSL expiry, PHP versions, cron | Always allow |
| `cpanel_read` | Any cPanel function that only looks something up (list/get/fetch/check...) | Always allow |
| `cpanel_change` | Anything that changes the account (add a mailbox, edit DNS, change PHP version, run AutoSSL, make a backup...) | **Ask every time** |

- Refused outright: API tokens, the cPanel password, two-factor, login sessions,
  team users / sub-accounts, SSH keys, purchases, and cPanel's File Manager API
  (files go through the file tools, which keep backups).
- `cpanel_change` writes every call to the log with its reason; anything named
  like a password, key, token or certificate is logged as `***`.
- **cPanel changes can't be undone by `undo_change`** (only file changes can).
  Claude is told to read the current state first and say what will change.

## File tools - what they can and can't do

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
   - Simplest: URL `https://zoltanstudios.au/api/mcp.php?key=zsk_...` (your key in the address),
     no sign-in. Keep this URL private - it works like a password.
   - Or: URL without `?key=`, Sign-in method **API key**, Send as **Authorization: Bearer**.
   - A connector can't be edited: to change it, remove it (three-dot menu) and add it again.
5. **Connect cPanel:** cPanel → Security → **Manage API Tokens** → Create.
   Name it `claude`; an expiry date is a good idea (you'll redo this step then).
   Copy the token (cPanel shows it once). Edit `zs-mcp/config.json` again so it reads:
   ```json
   {
       "key": "zsk_…(leave as it was)…",
       "created": "…(leave as it was)…",
       "cpanel_token": "THE-TOKEN-FROM-CPANEL"
   }
   ```
   Mind the comma after the `created` line. Save. Then in Claude, ask for a
   cPanel overview to check it works.
   - The token never leaves the server: calls go to cPanel on the same machine
     (`https://127.0.0.1:2083`). If your host blocks that, add
     `"cpanel_base": "https://zoltanstudios.au:2083"`. If the username isn't
     detected, add `"cpanel_user": "yourcpaneluser"`.
6. **Tool permissions in Claude:** in the connector's settings set `cpanel_change`,
   `write_file`, `move_to_trash`, `undo_change` and `deploy_files` to ask first;
   the rest can be always allowed.
7. **GitHub, for deploys:** repo → Settings → Environments → New environment → `production`.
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
- **"cPanel isn't connected yet"** - `cpanel_token` is missing from `config.json`.
- **"cPanel refused the API token"** - the token was deleted or expired, or the
  username is wrong (set `cpanel_user`).
- **"Couldn't reach cPanel"** - set `cpanel_base` as in step 5.
- **config.json edit broke everything (500)** - the JSON has a typo (usually a
  missing comma or quote). Fix it in File Manager.
- **403 / 406 from the host** - the host's firewall (ModSecurity) didn't like a
  request. File contents go as base64, which usually avoids it; tell your host
  if it keeps happening on `api/mcp.php`.
- **Change the key** - edit `config.json` (any 32+ character value), then update
  Claude and the GitHub secret.
- **Cut cPanel access only** - delete the token in Manage API Tokens (or remove
  `cpanel_token`); the file tools keep working.
- **Turn it off** - rename or remove `public_html/api/mcp.php`. `~/zs-mcp` (log,
  backups, trash) can stay.
- **Backups pile up** - `~/zs-mcp/backups` keeps every old version; delete old
  dated folders in File Manager when you're happy.
