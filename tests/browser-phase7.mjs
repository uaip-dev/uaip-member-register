// Phase 7 browser checks: Emails screen (edit, save, test, run the daily check) and adding
// points to ticked members on the member list, as the Membership Manager "smmgr".
// Usage: node tests/browser-phase7.mjs <test-users-password-file> <screenshot-dir>
// Set UAIP_SM_DEV to the dev folder as a Windows path when running from elsewhere.
// Needs playwright-core and Microsoft Edge. Removes BT-PT-* members before it starts.
import { chromium } from "playwright-core";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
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
foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-PT-%'" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); }
$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add = array_filter( Uaip_Sm_Fields::preset_professional(), function ( $f ) use ( $have ) { return ! in_array( $f['key'], $have, true ); } );
Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array_values( $add ) ) );
Uaip_Sm_Members::save( array( 'member_no' => 'BT-PT-1', 'name' => 'Mata Contoh 1', 'ceu_points' => '10', 'valid_until' => '2099-12-31' ), 0, array( 'password' => 'none' ) );
Uaip_Sm_Members::save( array( 'member_no' => 'BT-PT-2', 'name' => 'Mata Contoh 2', 'valid_until' => '2099-12-31' ), 0, array( 'password' => 'none' ) );
Uaip_Sm_Members::save( array( 'member_no' => 'BT-PT-3', 'name' => 'Mata Contoh 3', 'ceu_points' => '4', 'valid_until' => '2099-12-31' ), 0, array( 'password' => 'none' ) );
`);

const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
let fails = 0;
const check = (name, ok, extra = "") => {
  console.log(`${ok ? "ok  " : "FAIL"} ${name}${extra ? "  " + extra : ""}`);
  if (!ok) fails++;
};
const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort()); // No outside requests (e.g. avatars).
ctx.setDefaultNavigationTimeout(90000);
const page = await ctx.newPage();
const errors = [];
page.on("pageerror", (e) => errors.push(page.url() + " :: " + String(e)));
const text = async (sel) => ((await page.locator(sel).first().textContent()) || "").trim();
await wpLogin(page, "smmgr", PW);

// --- Emails screen ----------------------------------------------------------------------------
const EMAILS = `${BASE}/wp-admin/admin.php?page=uaip-sm-emails`;
await page.goto(EMAILS);
check("emails screen", (await text("h1")) === "Member Emails");
check("daily check scheduled", (await text(".uaip-sm-card p:nth-of-type(2)")).includes("Next check:"));
check("merge tags listed", (await page.locator(".uaip-sm-tags code", { hasText: "{valid_until}" }).count()) === 1);
check("IC number not offered as a tag", (await page.locator(".uaip-sm-tags code", { hasText: "{ic_number}" }).count()) === 0);
const original = await page.inputValue("#uaip-sm-reminder-subject");
await page.fill("#uaip-sm-reminder-subject", "Renew {member_no} before {valid_until}");
await page.fill("#uaip-sm-reminder-days", "45, 7");
await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Save emails"]')]);
check("emails saved", (await text(".notice-success p")) === "Emails saved.");
check("subject kept", (await page.inputValue("#uaip-sm-reminder-subject")) === "Renew {member_no} before {valid_until}");
check("reminder days kept", (await page.inputValue("#uaip-sm-reminder-days")) === "45, 7");
await page.screenshot({ path: `${shots}/sm-emails.png`, fullPage: true });

// A test email: the dev site may have no mail server, so either message is fine.
await Promise.all([page.waitForNavigation(), page.click('#uaip-sm-email-reminder button[name="test"]')]);
check("test email reported", /test email/.test(await text(".notice p")), await text(".notice p"));

await Promise.all([page.waitForNavigation(), page.click('button[name="run_check"]')]);
check("daily check runs from the screen", (await text(".notice-success p")).startsWith("Daily check done:"));

// Put the defaults back.
await page.fill("#uaip-sm-reminder-subject", original);
await page.fill("#uaip-sm-reminder-days", "30, 7, 0");
await Promise.all([page.waitForNavigation(), page.click('input[type=submit][value="Save emails"]')]);

// --- Add points to ticked members ----------------------------------------------------------------
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-PT`);
await page.check('tbody#the-list tr:has-text("BT-PT-1") input[type=checkbox]');
await page.check('tbody#the-list tr:has-text("BT-PT-2") input[type=checkbox]');
await page.fill("#uaip-sm-add-amount", "2.5");
await page.selectOption("#uaip-sm-add-field", "ceu_points");
await Promise.all([page.waitForNavigation(), page.click('input[name="uaip_sm_add_number"]')]);
check("points added message", (await text(".notice-success p")) === "Added for 2 members.");
const pts = wp(`foreach ( array( 'BT-PT-1', 'BT-PT-2', 'BT-PT-3' ) as $n ) { $m = Uaip_Sm_Members::find_by_member_no( $n ); echo Uaip_Sm_Members::value( $m, 'ceu_points' ), ';'; }`);
check("points added to the ticked members only", pts === "12.5;2.5;4;", pts);
await page.screenshot({ path: `${shots}/sm-add-points.png`, fullPage: true });

const id1 = wp(`echo Uaip_Sm_Members::find_by_member_no( 'BT-PT-1' )['id'];`);
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-member&id=${id1}`);
check("points change in the activity", (await text(".uaip-sm-activity li")).includes("CEU points: 10 → 12.5"));

await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-PT`);
await page.check('tbody#the-list tr:has-text("BT-PT-3") input[type=checkbox]');
await Promise.all([page.waitForNavigation(), page.click('input[name="uaip_sm_add_number"]')]);
check("no amount: explained", (await text(".notice-error p")).startsWith("Enter an amount"));

check("no JS errors", errors.length === 0, errors.join(" | "));
await browser.close();
console.log(fails ? `${fails} failed` : "all passed");
process.exit(fails ? 1 : 0);
