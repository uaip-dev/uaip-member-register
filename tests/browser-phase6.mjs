// Phase 6 browser checks: company membership with staff logins. Manager creates a company
// (no login), adds staff logins numbered from it, changes the primary contact; staff log in
// with their login IDs and see the company's membership (fees only for the primary
// contact); deleting the company removes its staff.
// Usage: node tests/browser-phase6.mjs <test-users-password-file> <screenshot-dir>
// Set UAIP_SM_DEV to the dev folder as a Windows path when running from elsewhere.
// Needs playwright-core and Microsoft Edge. Removes BT-CO-* members before it starts.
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

const portalUrl = wp(`
global $wpdb;
foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-CO-%' AND parent_id IS NULL" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( get_users( array( 'search' => '*@co.example.com', 'search_columns' => array( 'user_email' ) ) ) as $u ) { if ( ! user_can( $u, 'edit_posts' ) ) { wp_delete_user( $u->ID ); } }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%uaip_sm_lf_%'" );
$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add = array_filter( Uaip_Sm_Fields::preset_professional(), function ( $f ) use ( $have ) { return ! in_array( $f['key'], $have, true ); } );
$all = array_merge( Uaip_Sm_Fields::all(), array_values( $add ) );
foreach ( $all as $i => $f ) { if ( in_array( $f['key'], array( 'invoice_no', 'outstanding_fees' ), true ) ) { $all[ $i ]['scope'] = 'company_primary'; } }
Uaip_Sm_Fields::save( $all );
$types = array();
foreach ( Uaip_Sm_Types::all() as $t ) { if ( 'corporate' !== $t['key'] ) { $types[] = $t; } }
foreach ( array_keys( Uaip_Sm_Types::counts() ) as $used ) { if ( '' !== $used && 'corporate' !== $used && ! in_array( $used, wp_list_pluck( $types, 'key' ), true ) ) { $types[] = array( 'key' => $used, 'label' => ucfirst( $used ) ); } }
$types[] = array( 'key' => 'corporate', 'label' => 'Corporate', 'validity' => 'calendar', 'pattern' => '', 'company' => true );
Uaip_Sm_Types::save( $types );
$page = (int) Uaip_Sm_Settings::get( 'portal_page' );
if ( ! $page || 'publish' !== get_post_status( $page ) ) {
  // Reuse a page that already holds the portal block (e.g. after a test left the setting empty).
  $found = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC', 's' => 'wp:uaip-simple-membership/portal', 'search_columns' => array( 'post_content' ), 'fields' => 'ids' ) );
  $page = $found ? (int) $found[0] : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Member Portal', 'post_content' => '<!-- wp:uaip-simple-membership/portal /-->' ) );
}
$s = array_merge( (array) get_option( 'uaip_sm_settings', array() ), array( 'portal_page' => $page, 'password_mode' => 'field', 'password_field' => 'ic_number', 'currency' => 'RM', 'login_identifier' => 'both' ) );
update_option( 'uaip_sm_settings', $s );
echo get_permalink( $page );
`);

const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
let fails = 0;
const check = (name, ok, extra = "") => {
  console.log(`${ok ? "ok  " : "FAIL"} ${name}${extra ? "  " + extra : ""}`);
  if (!ok) fails++;
};
const errors = [];
async function newPage() {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort()); // No outside requests (e.g. avatars).
  ctx.setDefaultNavigationTimeout(90000);
  const page = await ctx.newPage();
  page.on("pageerror", (e) => errors.push(page.url() + " :: " + String(e)));
  page.on("dialog", (d) => d.accept());
  return { ctx, page };
}
const text = async (page, sel) => ((await page.locator(sel).first().textContent()) || "").trim();

// --- Manager --------------------------------------------------------------------------------
let companyUrl = "";
{
  const { ctx, page } = await newPage();
  await wpLogin(page, "smmgr", PW);

  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-types`);
  check("company flag on the type", await page.isChecked('tr:has(input[type=hidden][value="corporate"]) input[name$="[company]"]'));

  // The company record.
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-member`);
  await page.selectOption("#uaip-sm-type", "corporate");
  check("company form hides personal fields", await page.locator("#uaip-sm-ic_number").isHidden());
  check("company form hides the first password", await page.locator('input[name="first_password"]').first().isHidden());
  await page.fill("#uaip-sm-member_no", "BT-CO-1");
  await page.fill("#uaip-sm-name", "Syarikat Contoh Sdn Bhd");
  await page.fill("#uaip-sm-email", "office@co.example.com");
  await page.fill("#uaip-sm-invoice_no", "INV-77");
  await page.fill("#uaip-sm-outstanding_fees", "750");
  await page.fill("#uaip-sm-valid_until", "2099-12-31");
  await Promise.all([page.waitForNavigation(), page.click("#submit")]);
  check("company added", (await text(page, ".notice-success p")) === "Member added.");
  check("company has no login", (await text(page, "#postbox-container-1 .postbox:nth-child(2) .inside")).includes("no login of its own"));
  check("staff panel shown", (await text(page, "#uaip-sm-staff")).includes("No staff logins yet."));
  companyUrl = page.url().split("&uaip_sm_msg")[0];

  // Two staff logins.
  for (const [name, email, ic] of [["Ali Contoh", "ali@co.example.com", "820202-02-1111"], ["Bala Contoh", "bala@co.example.com", "830303-03-2222"]]) {
    await page.goto(companyUrl);
    await Promise.all([page.waitForNavigation(), page.click('#uaip-sm-staff a:has-text("Add staff login")')]);
    check(`add staff form for ${name}`, (await text(page, "h1")).startsWith("Add Staff Login to Syarikat Contoh"));
    await page.fill("#uaip-sm-name", name);
    await page.fill("#uaip-sm-email", email);
    await page.fill("#uaip-sm-ic_number", ic);
    check("company fields not on the staff form", (await page.locator("#uaip-sm-invoice_no").count()) === 0);
    await page.check('input[name="first_password"][value="field"]');
    await Promise.all([page.waitForNavigation(), page.click("#submit")]);
    check(`staff ${name} added`, (await text(page, ".notice-success p")) === "Member added.");
  }
  check("second staff numbered from the company", (await text(page, "h1")) === "Edit Member BT-CO-1-02");
  await page.screenshot({ path: `${shots}/sm-staff-edit.png`, fullPage: true });

  await page.goto(companyUrl);
  check("staff panel lists both", (await page.locator("#uaip-sm-staff tbody tr").count()) === 2);
  await Promise.all([page.waitForNavigation(), page.click('#uaip-sm-staff button:has-text("Make primary contact")')]);
  check("primary contact changed", (await text(page, ".notice-success p")) === "Primary contact changed.");
  check("BT-CO-1-02 is primary", (await text(page, '#uaip-sm-staff tbody tr:has-text("BT-CO-1-02") td:nth-child(5)')) === "Yes");
  await page.screenshot({ path: `${shots}/sm-company-edit.png`, fullPage: true });

  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-CO`);
  check("list notes the company", (await text(page, 'tbody#the-list tr:has-text("Syarikat") .uaip-sm-row-note')) === "Company · 2 staff logins");
  check("list notes staff", (await text(page, 'tbody#the-list tr:has-text("BT-CO-1-01") .uaip-sm-row-note')) === "Staff of BT-CO-1");

  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-fields`);
  await page.locator("tr", { has: page.locator(".uaip-sm-f-keycell", { hasText: /^outstanding_fees$/ }) }).getByRole("button", { name: "Edit" }).click();
  check("field scope shown", await page.isChecked('input[name="uaip-sm-f-scope"][value="company_primary"]'));
  await ctx.close();
}

// --- Staff in the portal --------------------------------------------------------------------
async function staffPortal(login, ic) {
  const { ctx, page } = await newPage();
  await page.goto(portalUrl);
  await page.fill('input[name="log"]', login);
  await page.fill('input[name="pwd"]', ic);
  await Promise.all([page.waitForNavigation(), page.click('.uaip-sm-login button[type="submit"]')]);
  await page.fill("#uaip-sm-current-password", ic);
  await page.fill("#uaip-sm-new-password", "Kata-Laluan-2026");
  await page.fill("#uaip-sm-confirm-password", "Kata-Laluan-2026");
  await Promise.all([page.waitForNavigation(), page.click('form button[type="submit"]')]);
  return { ctx, page };
}
{
  const { ctx, page } = await staffPortal("BT-CO-1-01", "820202021111");
  check("staff header names the company", (await page.locator(".uaip-sm-head").textContent()).includes("Staff of Syarikat Contoh Sdn Bhd (BT-CO-1)"));
  check("staff sees the company validity", (await page.locator(".uaip-sm-summary").first().textContent()).includes("December 31, 2099"));
  check("non-primary staff do not see fees", (await page.locator(".uaip-sm-owing").count()) === 0);
  await ctx.close();
}
{
  const { ctx, page } = await staffPortal("BT-CO-1-02", "830303032222");
  check("primary contact sees the fees", (await text(page, ".uaip-sm-owing")).includes("RM 750.00"));
  await page.screenshot({ path: `${shots}/sm-portal-staff.png`, fullPage: true });
  await ctx.close();
}

// --- Delete the company ---------------------------------------------------------------------
{
  const { ctx, page } = await newPage();
  await wpLogin(page, "smmgr", PW);
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-CO`);
  const row = page.locator('tbody#the-list tr:has-text("Syarikat")');
  await row.hover();
  await Promise.all([page.waitForNavigation(), row.locator(".delete a").click()]);
  check("delete warns about staff", (await text(page, ".ul-disc li")).includes("(and its 2 staff logins)"));
  await Promise.all([page.waitForNavigation(), page.click("#submit")]);
  const left = wp(`global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-CO-%'" ) . ',' . ( email_exists( 'ali@co.example.com' ) ? 'account' : 'none' );`);
  check("company and staff gone, accounts too", left === "0,none", left);
  await ctx.close();
}

check("no JS errors", errors.length === 0, errors.join(" | "));
await browser.close();
console.log(fails ? `${fails} failed` : "all passed");
process.exit(fails ? 1 : 0);
