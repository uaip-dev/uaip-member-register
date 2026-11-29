// Phase 4 browser checks: CSV upload, column mapping, dry run, import, export, export of
// selected members and the template, as the Membership Manager "smmgr".
// Usage: node tests/browser-phase4.mjs <test-users-password-file> <screenshot-dir>
// Set UAIP_SM_DEV to the dev folder as a Windows path when running from elsewhere.
// Needs playwright-core and Microsoft Edge. Removes BT-IMP-* members before it starts.
import { chromium } from "playwright-core";
import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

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
wp(`
global $wpdb;
foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-IMP-%'" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( get_users( array( 'search' => '*@imp.example.com', 'search_columns' => array( 'user_email' ) ) ) as $u ) { if ( ! user_can( $u, 'edit_posts' ) ) { wp_delete_user( $u->ID ); } }
$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add = array_filter( Uaip_Sm_Fields::preset_professional(), function ( $f ) use ( $have ) { return ! in_array( $f['key'], $have, true ); } );
Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array_values( $add ) ) );
$s = array_merge( (array) get_option( 'uaip_sm_settings', array() ), array( 'password_mode' => 'field', 'password_field' => 'ic_number' ) );
update_option( 'uaip_sm_settings', $s );
`);

const dir = mkdtempSync(join(tmpdir(), "uaip-sm-"));
const csvPath = join(dir, "ahli.csv");
writeFileSync(
  csvPath,
  "\uFEFFNo Ahli;Nama;Emel;No KP;No HP;Tarikh Tamat;Catatan\r\n" +
    "BT-IMP-1;Zainab Contoh;zainab@imp.example.com;870707-07-7070;013-222 3333;31/12/2027;=HYPERLINK(\"x\")\r\n" +
    "BT-IMP-2;Kumar Contoh;kumar@imp.example.com;880808-08-8080;;;\r\n" +
    "BT-IMP-3;Tiada Emel;bukan-emel;890909-09-9090;;;\r\n",
);
const badPath = join(dir, "ahli.xlsx");
writeFileSync(badPath, "not a csv");

const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
let fails = 0;
const check = (name, ok, extra = "") => {
  console.log(`${ok ? "ok  " : "FAIL"} ${name}${extra ? "  " + extra : ""}`);
  if (!ok) fails++;
};
const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, acceptDownloads: true });
await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort()); // No outside requests (e.g. avatars).
// The dev site can be slow on the first admin load (update checks).
ctx.setDefaultNavigationTimeout(90000);
const page = await ctx.newPage();
const errors = [];
page.on("pageerror", (e) => errors.push(page.url() + " :: " + String(e)));
await wpLogin(page, "smmgr", PW);
const IMPORT = `${BASE}/wp-admin/admin.php?page=uaip-sm-import`;

// Wrong file type.
await page.goto(IMPORT);
await page.setInputFiles("#uaip-sm-csv", badPath);
await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Upload and continue"]')]);
check("non-CSV refused", (await page.locator(".notice-error").textContent())?.includes("Choose a CSV file"));

// Upload, mapping guessed from Malay titles.
await page.setInputFiles("#uaip-sm-csv", csvPath);
await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Upload and continue"]')]);
check("mapping screen", page.url().includes("step=map"), page.url());
const guessed = [];
for (let i = 0; i < 7; i++) guessed.push(await page.inputValue(`#uaip-sm-map-${i}`));
check("columns guessed", JSON.stringify(guessed) === JSON.stringify(["member_no", "name", "email", "ic_number", "phone", "valid_until", ""]), JSON.stringify(guessed));
check("samples shown", (await page.locator(".uaip-sm-examples").first().textContent())?.includes("BT-IMP-1"));
await page.check('input[name="options[password]"][value="field"]');
await page.screenshot({ path: `${shots}/sm-import-map.png`, fullPage: true });
await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Check the file"]')]);

// Dry run.
await page.waitForSelector("#uaip-sm-import-run", { timeout: 60000 });
const count = async (cls) => Number((await page.locator(`.uaip-sm-counts tr.is-${cls} td`).nth(1).textContent()) || -1);
check("dry run: 2 new", (await count("created")) === 2);
check("dry run: 1 problem", (await count("errors")) === 1);
check("problem row listed", (await page.locator(".uaip-sm-issues tbody tr").first().textContent())?.includes("not a valid email"));
check("nothing saved yet", wp(`echo Uaip_Sm_Members::find_by_member_no( 'BT-IMP-1' ) ? 'yes' : 'no';`) === "no");
await page.screenshot({ path: `${shots}/sm-import-check.png`, fullPage: true });

// Import.
await page.click("#uaip-sm-import-run");
await page.waitForFunction(() => document.querySelector('[role="status"]')?.textContent === "Import finished.", null, { timeout: 120000 });
check("import: 2 added", (await count("created")) === 2);
const imported = JSON.parse(
  wp(`$m = Uaip_Sm_Members::find_by_member_no( 'BT-IMP-1' ); echo wp_json_encode( array( $m['values']['ic_number'], $m['valid_until'], $m['must_change_password'], isset( $m['values']['catatan'] ) ) );`),
);
check("imported values", JSON.stringify(imported) === JSON.stringify(["870707-07-7070", "2027-12-31", 1, false]), JSON.stringify(imported));
await page.screenshot({ path: `${shots}/sm-import-done.png`, fullPage: true });

// Cancel on the check step discards the uploaded file.
const csvCount = () => Number(wp(`$d = wp_upload_dir( null, false ); echo count( (array) glob( trailingslashit( $d['basedir'] ) . 'uaip-member-register/imports/*.csv' ) );`));
await page.goto(IMPORT);
await page.setInputFiles("#uaip-sm-csv", csvPath);
await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Upload and continue"]')]);
await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Check the file"]')]);
await page.waitForSelector('a:has-text("Cancel import")', { timeout: 60000 });
const before = csvCount();
await Promise.all([page.waitForNavigation(), page.click('a:has-text("Cancel import")')]);
check("cancel on the check step goes back to the upload form", (await page.locator("#uaip-sm-csv").count()) === 1, page.url());
check("cancel deletes the uploaded file", csvCount() === before - 1, `${before} -> ${csvCount()}`);

// Export: default columns leave the IC number out.
await page.goto(IMPORT);
const [download] = await Promise.all([page.waitForEvent("download"), page.click('input[type=submit][value="Download CSV"]')]);
const exported = readFileSync(await download.path(), "utf8");
check("export has a BOM", exported.charCodeAt(0) === 0xfeff);
check("export has labels and members", exported.includes("Membership ID") && exported.includes("BT-IMP-1") && exported.includes("Zainab Contoh"));
check("export leaves the IC number out", !exported.includes("870707"));

// Export of selected members from the list, then the template.
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-IMP`);
await page.check('tbody#the-list tr:has-text("BT-IMP-2") input[type=checkbox]');
await page.selectOption("#bulk-action-selector-top", "export");
const [sel] = await Promise.all([page.waitForEvent("download"), page.click("#doaction")]);
const selected = readFileSync(await sel.path(), "utf8");
check("selected export has only that member", selected.includes("BT-IMP-2") && !selected.includes("BT-IMP-1"));

// Bulk delete leads to the confirmation screen (nothing is deleted without confirming).
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-IMP`);
await page.check('tbody#the-list tr:has-text("BT-IMP-2") input[type=checkbox]');
await page.selectOption("#bulk-action-selector-top", "delete");
await Promise.all([page.waitForNavigation(), page.click("#doaction")]);
check("bulk delete asks for confirmation", page.url().includes("view=delete") && (await page.locator('input[name="uaip_sm_confirm_delete"]').count()) === 1, page.url());
check("the confirmation lists the member", (await page.locator(".wrap").textContent())?.includes("BT-IMP-2"));
await page.goto(IMPORT);
const [tpl] = await Promise.all([page.waitForEvent("download"), page.click('a:has-text("Download an empty template")')]);
const template = readFileSync(await tpl.path(), "utf8").trim().split("\n");
check("template is one header row with every field", template.length === 1 && template[0].includes("IC number"), template[0]);

const log = wp(`global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}uaip_sm_log WHERE action = 'members_exported' AND created_at > DATE_SUB( UTC_TIMESTAMP(), INTERVAL 5 MINUTE )" );`);
check("exports are logged", Number(log) >= 2, log);

check("no JS errors", errors.length === 0, errors.join(" | "));
await browser.close();
console.log(fails ? `${fails} failed` : "all passed");
process.exit(fails ? 1 : 0);
