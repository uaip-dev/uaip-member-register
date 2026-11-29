// Phase 5 browser checks: certificate upload on the member screen, admin download, the
// private folder refusing direct URLs, bulk ZIP with preview, member download in the portal,
// and the gate refusing other users.
// Usage: node tests/browser-phase5.mjs <test-users-password-file> <screenshot-dir>
// Set UAIP_SM_DEV to the dev folder as a Windows path when running from elsewhere.
// Needs playwright-core and Microsoft Edge. Removes BT-CERT-* members before it starts.
import { chromium } from "playwright-core";
import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { crc32 } from "node:zlib";

const [pwFile, shots] = process.argv.slice(2);
const PW = readFileSync(pwFile, "utf8").trim();
const BASE = "http://localhost:8098";

// wp-login.php moves focus to the username box shortly after it loads, which can race with
// typing; fill once the page has settled and check both values before submitting.
async function wpLogin(page, user, pass) {
  await page.goto(`${BASE}/wp-login.php`, { waitUntil: "networkidle" });
  await page.waitForTimeout(400);
  for (let i = 0; i < 3; i++) {
    await page.fill("#user_login", user);
    await page.fill("#user_pass", pass);
    if ((await page.inputValue("#user_login")) === user && (await page.inputValue("#user_pass")) === pass) break;
  }
  await Promise.all([page.waitForNavigation(), page.click("#wp-submit")]);
}

const devDir = process.env.UAIP_SM_DEV || join(dirname(fileURLToPath(import.meta.url)), "..", "dev");
function wp(code) {
  return execFileSync("docker", ["compose", "run", "--rm", "-T", "cli", "wp", "eval", code], {
    cwd: devDir,
    stdio: ["ignore", "pipe", "ignore"],
  }).toString().trim();
}

// A ZIP without compression (enough for test files).
function makeZip(entries) {
  const parts = [];
  const central = [];
  let offset = 0;
  for (const [name, text] of entries) {
    const data = Buffer.from(text);
    const fname = Buffer.from(name);
    const crc = crc32(data);
    const local = Buffer.alloc(30);
    local.writeUInt32LE(0x04034b50, 0);
    local.writeUInt16LE(10, 4);
    local.writeUInt32LE(crc, 14);
    local.writeUInt32LE(data.length, 18);
    local.writeUInt32LE(data.length, 22);
    local.writeUInt16LE(fname.length, 26);
    parts.push(local, fname, data);
    const cen = Buffer.alloc(46);
    cen.writeUInt32LE(0x02014b50, 0);
    cen.writeUInt16LE(20, 4);
    cen.writeUInt16LE(10, 6);
    cen.writeUInt32LE(crc, 16);
    cen.writeUInt32LE(data.length, 20);
    cen.writeUInt32LE(data.length, 24);
    cen.writeUInt16LE(fname.length, 28);
    cen.writeUInt32LE(offset, 42);
    central.push(cen, fname);
    offset += 30 + fname.length + data.length;
  }
  const cd = Buffer.concat(central);
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0);
  end.writeUInt16LE(entries.length, 8);
  end.writeUInt16LE(entries.length, 10);
  end.writeUInt32LE(cd.length, 12);
  end.writeUInt32LE(offset, 16);
  return Buffer.concat([...parts, cd, end]);
}

const ids = JSON.parse(
  wp(`
global $wpdb;
foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-CERT-%'" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( get_users( array( 'search' => '*@cert.example.com', 'search_columns' => array( 'user_email' ) ) ) as $u ) { if ( ! user_can( $u, 'edit_posts' ) ) { wp_delete_user( $u->ID ); } }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%uaip_sm_lf_%'" );
$page = (int) Uaip_Sm_Settings::get( 'portal_page' );
if ( ! $page || 'publish' !== get_post_status( $page ) ) {
  // Reuse a page that already holds the portal block (e.g. after a test left the setting empty).
  $found = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC', 's' => 'wp:uaip-member-register/portal', 'search_columns' => array( 'post_content' ), 'fields' => 'ids' ) );
  $page = $found ? (int) $found[0] : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Member Portal', 'post_content' => '<!-- wp:uaip-member-register/portal /-->' ) );
}
$s = array_merge( (array) get_option( 'uaip_sm_settings', array() ), array( 'portal_page' => $page, 'portal_certificates' => true, 'cert_hide_expired' => false ) );
update_option( 'uaip_sm_settings', $s );
$out = array();
foreach ( array( 1, 2 ) as $n ) {
  $id = Uaip_Sm_Members::save( array( 'member_no' => 'BT-CERT-' . $n, 'name' => 'Sijil Contoh ' . $n, 'email' => 'sijil' . $n . '@cert.example.com', 'valid_until' => '2099-12-31' ), 0, array( 'password' => 'none' ) );
  $m = Uaip_Sm_Members::get( $id );
  wp_set_password( 'Kata-Laluan-2026', (int) $m['user_id'] );
  Uaip_Sm_Members::set_must_change( $id, false );
  $out[] = $id;
}
echo wp_json_encode( array( 'ids' => $out, 'portal' => get_permalink( $page ) ) );
`),
);
const [id1] = ids.ids;
const portalUrl = ids.portal;

const dir = mkdtempSync(join(tmpdir(), "uaip-sm-"));
const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
const pdfPath = join(dir, "sijil.pdf");
writeFileSync(pdfPath, PDF);
const zipPath = join(dir, "sijil.zip");
writeFileSync(zipPath, makeZip([["BT-CERT-2.pdf", PDF], ["NOBODY-1.pdf", PDF], ["readme.txt", "x"]]));

const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
let fails = 0;
const check = (name, ok, extra = "") => {
  console.log(`${ok ? "ok  " : "FAIL"} ${name}${extra ? "  " + extra : ""}`);
  if (!ok) fails++;
};
const errors = [];
async function newPage() {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, acceptDownloads: true });
  await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort()); // No outside requests (e.g. avatars).
  ctx.setDefaultNavigationTimeout(90000);
  const page = await ctx.newPage();
  page.on("pageerror", (e) => errors.push(page.url() + " :: " + String(e)));
  return { ctx, page };
}

// --- Manager: upload on the member screen ------------------------------------------------
let memberLink = "";
{
  const { ctx, page } = await newPage();
  await wpLogin(page, "smmgr", PW);
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-member&id=${id1}`);
  await page.setInputFiles("#uaip-sm-cert-file", pdfPath);
  await page.fill("#uaip-sm-cert-title", "CPI Certificate");
  await page.fill("#uaip-sm-cert-no", "CPI-2026-0001");
  await page.fill("#uaip-sm-cert-expires", "2027-12-31");
  await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Upload certificate"]')]);
  check("certificate added", (await page.locator(".notice-success p").first().textContent())?.includes("Certificate added"));
  check("listed on the member", (await page.locator(".uaip-sm-certificates tbody tr").count()) === 1);
  check("logged", (await page.locator(".uaip-sm-activity li").first().textContent())?.includes("Certificate added: CPI Certificate"));
  await page.screenshot({ path: `${shots}/sm-member-certificates.png`, fullPage: true });

  const [dl] = await Promise.all([page.waitForEvent("download"), page.click('.uaip-sm-certificates a:has-text("Download")')]);
  check("admin download is the PDF", readFileSync(await dl.path(), "utf8").startsWith("%PDF-"));
  check("download name from ID and certificate no.", dl.suggestedFilename() === "BT-CERT-1-CPI-2026-0001.pdf", dl.suggestedFilename());

  // The stored file cannot be fetched by its address.
  const stored = wp(`$f = Uaip_Sm_Files::for_member( ${id1} ); echo $f[0]['path'];`);
  const direct = await page.request.get(`${BASE}/wp-content/uploads/uaip-member-register/${stored}`);
  check("direct URL refused", direct.status() === 403, String(direct.status()));
  const listing = await page.request.get(`${BASE}/wp-content/uploads/uaip-member-register/files/`);
  check("folder listing refused", listing.status() === 403, String(listing.status()));

  // Bulk ZIP.
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-certificates`);
  await page.setInputFiles("#uaip-sm-zip", zipPath);
  await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Upload and preview"]')]);
  check("preview: 1 of 2 files match", (await page.locator(".wrap > p").first().textContent())?.includes("1 of 2 files match"));
  check("unmatched file shown", (await page.locator(".uaip-sm-zip-table td.is-unmatched").count()) === 1);
  await page.fill("#uaip-sm-zip-title", "CPI Certificate");
  await page.screenshot({ path: `${shots}/sm-certificates-zip.png`, fullPage: true });
  await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Add 1 certificate"]')]);
  check("ZIP added", (await page.locator(".notice-success p").textContent())?.startsWith("1 certificate added. 1 file had no matching member"));
  await ctx.close();
}

// --- Member: portal download, and the gate refusing others ---------------------------------
{
  const { ctx, page } = await newPage();
  await page.goto(portalUrl);
  await page.fill('input[name="log"]', "BT-CERT-1");
  await page.fill('input[name="pwd"]', "Kata-Laluan-2026");
  await Promise.all([page.waitForNavigation(), page.click('.uaip-sm-login button[type="submit"]')]);
  await page.click('.uaip-sm-tabs a:has-text("Certificates")');
  check("certificate in the portal", (await page.locator(".uaip-sm-files li").count()) === 1 && (await page.locator(".uaip-sm-files").textContent()).includes("No. CPI-2026-0001"));
  await page.screenshot({ path: `${shots}/sm-portal-certificates.png`, fullPage: true });
  const link = page.locator(".uaip-sm-files a").first();
  memberLink = new URL(await link.getAttribute("href"), BASE).toString();
  const [dl] = await Promise.all([page.waitForEvent("download"), link.click()]);
  check("member download is the PDF", readFileSync(await dl.path(), "utf8").startsWith("%PDF-"));

  // Someone else's file id with this member's link: refused.
  const other = wp(`$f = Uaip_Sm_Files::for_member( ${ids.ids[1]} ); echo $f[0]['id'];`);
  const swapped = memberLink.replace(/uaip_sm_file=\d+/, `uaip_sm_file=${other}`);
  const res = await page.request.get(swapped);
  check("other member's file refused", res.status() === 403, String(res.status()));
  await ctx.close();
}
{
  const { ctx, page } = await newPage();
  const res = await page.request.get(memberLink);
  check("logged-out visitor refused", res.status() === 403, String(res.status()));
  await ctx.close();
}

const log = wp(`echo implode( ',', wp_list_pluck( Uaip_Sm_Log::for_member( ${id1}, 5 ), 'action' ) );`);
check("downloads logged", log.split(",").filter((a) => a === "file_downloaded").length === 2, log);
check("no JS errors", errors.length === 0, errors.join(" | "));
await browser.close();
console.log(fails ? `${fails} failed` : "all passed");
process.exit(fails ? 1 : 0);
