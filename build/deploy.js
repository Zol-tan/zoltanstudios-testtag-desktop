#!/usr/bin/env node
// ===========================================================================
// build/deploy.js - put dist/ live through the site connector (api/mcp.php)
// ===========================================================================
//
//   ZS_MCP_URL=https://zoltanstudios.au/api/mcp.php ZS_MCP_KEY=zsk_... \
//     node build/deploy.js [--dry-run] [--expect-build web-0.11-...]
//
// - Sends every file in dist/ except index.html (the desktop wrapper's splash;
//   it would replace the website's home page) and _verify.js.
// - Asks the server for checksums first and only sends files that differ.
// - Order: assets and code first, then testtag-app.html, then sw.js last, so a
//   phone never gets the new service worker before the files it caches exist.
// - Every write is backed up on the server; the change ids printed at the end
//   undo the deploy (undo_change in Claude, or list_changes to see them).
// - Checks the server's checksums again afterwards.

"use strict";
const fs = require("fs");
const path = require("path");
const crypto = require("crypto");

const DIST = path.join(__dirname, "..", "dist");
const URL_ = process.env.ZS_MCP_URL;
const KEY = process.env.ZS_MCP_KEY;
const DRY = process.argv.includes("--dry-run");
const SKIP = new Set(["index.html", "_verify.js"]);
const LAST = ["testtag-app.html", "sw.js"];     // in this order, after everything else
const BATCH_BYTES = 600 * 1024;                  // base64 per request (host firewalls cap request bodies)

function fail(msg) {
  console.error("✗ " + msg);
  process.exit(1);
}

if (!URL_ || !KEY) fail("Set ZS_MCP_URL and ZS_MCP_KEY");
if (!/^https:\/\//.test(URL_) && !/^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(URL_)) fail("ZS_MCP_URL must be https://");

let rpcId = 0;
async function call(name, args) {
  const res = await fetch(URL_, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json, text/event-stream", "X-ZS-Key": KEY },
    body: JSON.stringify({ jsonrpc: "2.0", id: ++rpcId, method: "tools/call", params: { name, arguments: args } }),
  });
  const text = await res.text();
  if (res.status === 401) fail("The server refused the key (401). Check the ZS_MCP_KEY secret against ~/zs-mcp/config.json.");
  if (res.status === 403 || res.status === 406 || res.status === 413) {
    fail(`The host blocked the request (${res.status}) - probably its firewall (ModSecurity) or a size limit. Body: ${text.slice(0, 300)}`);
  }
  let msg;
  try { msg = JSON.parse(text); } catch (e) { fail(`Not JSON from the server (HTTP ${res.status}): ${text.slice(0, 300)}`); }
  if (msg.error) fail(`${name}: ${msg.error.message}`);
  const out = (msg.result.content || []).map((c) => c.text).join("\n");
  if (msg.result.isError) fail(`${name}: ${out}`);
  return out;
}

(async () => {
  const html = fs.readFileSync(path.join(DIST, "testtag-app.html"), "utf8");
  const build = (html.match(/build: (web-[^ ]+)/) || [])[1] || "?";
  const cache = (fs.readFileSync(path.join(DIST, "sw.js"), "utf8").match(/zs-testtag-v[\d.]+/) || [])[0] || "?";
  const want = process.argv[process.argv.indexOf("--expect-build") + 1];
  if (process.argv.includes("--expect-build") && want !== build) fail(`dist/ is ${build}, expected ${want}`);

  const names = fs.readdirSync(DIST).filter((f) => !SKIP.has(f) && fs.statSync(path.join(DIST, f)).isFile());
  names.sort((a, b) => {
    const ia = LAST.indexOf(a), ib = LAST.indexOf(b);
    return (ia === -1 ? -1 : ia) - (ib === -1 ? -1 : ib) || a.localeCompare(b);
  });
  const files = names.map((f) => {
    const buf = fs.readFileSync(path.join(DIST, f));
    return { path: f, buf, sha: crypto.createHash("sha256").update(buf).digest("hex") };
  });

  console.log(`Deploying ${build} (cache ${cache}) - ${files.length} files in dist/ (index.html never sent)`);
  console.log(await call("site_info", {}));

  const live = JSON.parse(await call("file_hashes", { paths: files.map((f) => f.path) }));
  const todo = files.filter((f) => live[f.path] !== f.sha);
  for (const f of files) {
    const s = live[f.path];
    console.log(`  ${todo.includes(f) ? (s ? "update " : "new    ") : "same   "} ${f.path}`);
  }
  if (!todo.length) { console.log("✓ Everything is already live."); return; }
  if (DRY) { console.log(`Dry run: ${todo.length} file(s) would be sent.`); return; }

  // Batches in the order above; sw.js always alone and last.
  const batches = [];
  let cur = [], size = 0;
  for (const f of todo) {
    const b64 = f.buf.toString("base64");
    const alone = f.path === "sw.js";
    if (cur.length && (alone || size + b64.length > BATCH_BYTES)) { batches.push(cur); cur = []; size = 0; }
    cur.push({ path: f.path, content_base64: b64 });
    size += b64.length;
    if (alone) { batches.push(cur); cur = []; size = 0; }
  }
  if (cur.length) batches.push(cur);

  const ids = [];
  for (const [i, b] of batches.entries()) {
    const out = await call("deploy_files", { files: b, note: `GitHub deploy ${build} (${i + 1}/${batches.length})` });
    const id = (out.match(/Change id: (\S+)/) || [])[1];
    if (id) ids.push(id);
    console.log(out.split("\n").map((l) => "  " + l).join("\n"));
  }

  const after = JSON.parse(await call("file_hashes", { paths: todo.map((f) => f.path) }));
  const bad = todo.filter((f) => after[f.path] !== f.sha);
  if (bad.length) fail("Checksums don't match after the deploy: " + bad.map((f) => f.path).join(", ") + ". Undo with change ids: " + ids.join(", "));

  console.log(`✓ ${todo.length} file(s) live and verified. Change ids (undo in Claude with undo_change): ${ids.join(", ")}`);
  if (process.env.GITHUB_STEP_SUMMARY) {
    fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY,
      `### Deployed ${build} (cache ${cache})\n\n${todo.map((f) => "- `" + f.path + "`").join("\n")}\n\n` +
      `**To undo:** ask Claude to run \`undo_change\` with: ${ids.map((i) => "`" + i + "`").join(", ")}\n`);
  }
})().catch((e) => fail(e.stack || String(e)));
