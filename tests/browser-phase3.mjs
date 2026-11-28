// Phase 3 browser checks: member login with membership ID, forced password change, portal
// tabs, details form whitelist, logout, wp-login.php redirect, lockout and admin reset.
// Usage: node tests/browser-phase3.mjs <test-users-password-file> <screenshot-dir>
// Set UAIP_SM_DEV to the dev folder as a Windows path when running from elsewhere.
// Needs playwright-core and Microsoft Edge. Removes BT-P-* members before it starts.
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
const ADMIN_PW = readFileSync(join(devDir, ".data", "admin-password.txt"), "utf8").trim();

function wp(code) {
  return execFileSync("docker", ["compose", "run", "--rm", "-T", "cli", "wp", "eval", code], {
    cwd: devDir,
    stdio: ["ignore", "pipe", "ignore"],
  }).toString().trim();
}

// Setup: preset fields, IC passwords, a portal page, one fresh member.
const portalUrl = wp(`
global $wpdb;
foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-P-%'" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%uaip_sm_lf_%'" );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( get_users( array( 'search' => '*@bt.example.com', 'search_columns' => array( 'user_email' ) ) ) as $u ) { if ( ! user_can( $u, 'edit_posts' ) ) { wp_delete_user( $u->ID ); } }
$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add = array_filter( Uaip_Sm_Fields::preset_professional(), function ( $f ) use ( $have ) { return ! in_array( $f['key'], $have, true ); } );
Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array_values( $add ) ) );
$page = (int) Uaip_Sm_Settings::get( 'portal_page' );
if ( ! $page || 'publish' !== get_post_status( $page ) ) {
  // Reuse a page that already holds the portal block (e.g. after a test left the setting empty).
  $found = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC', 's' => 'wp:uaip-simple-membership/portal', 'search_columns' => array( 'post_content' ), 'fields' => 'ids' ) );
  $page = $found ? (int) $found[0] : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Member Portal', 'post_content' => '<!-- wp:uaip-simple-membership/portal /-->' ) );
}
$s = (array) get_option( 'uaip_sm_settings', array() );
$s = array_merge( $s, array( 'password_mode' => 'field', 'password_field' => 'ic_number', 'portal_page' => $page, 'portal_details' => true, 'portal_password' => true, 'currency' => 'RM', 'pay_instructions' => 'Bank transfer to Contoh Bank 1234-5678.', 'lockout_attempts' => 5, 'login_identifier' => 'both' ) );
update_option( 'uaip_sm_settings', $s );
Uaip_Sm_Members::save( array( 'member_no' => 'BT-P-1', 'name' => 'Nurul Contoh', 'email' => 'nurul@bt.example.com', 'ic_number' => '840404-04-1234', 'phone' => '012-111 2222', 'outstanding_fees' => '120', 'ceu_points' => '14', 'valid_until' => '2099-12-31' ), 0, array( 'password' => 'field' ) );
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
  const ctx = await browser.newContext({ viewport: { width: 1100, height: 900 } });
  await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort()); // No outside requests (e.g. avatars).
  const page = await ctx.newPage();
  // The dev site can be slow on the first admin load (update checks).
  ctx.setDefaultNavigationTimeout(90000);
  page.on("pageerror", (e) => errors.push(page.url() + " :: " + String(e)));
  return { ctx, page };
}
async function portalLogin(page, login, password) {
  await page.fill('input[name="log"]', login);
  await page.fill('input[name="pwd"]', password);
  await Promise.all([page.waitForNavigation(), page.click('.uaip-sm-login button[type="submit"]')]);
}
const text = async (page, sel) => ((await page.locator(sel).first().textContent()) || "").trim();

// --- Member ----------------------------------------------------------------------------
{
  const { ctx, page } = await newPage();
  const res = await page.goto(portalUrl);
  check("portal shows a login form", (await page.locator('input[name="log"]').count()) === 1);
  check("portal is not cached", (res.headers()["cache-control"] || "").includes("no-store"), res.headers()["cache-control"]);
  check("portal is not indexed", (await page.locator('meta[name="robots"][content*="noindex"]').count()) === 1);

  await portalLogin(page, "BT-P-1", "wrong-password");
  check("wrong password: generic error", (await text(page, ".uaip-sm-notice.is-error")).startsWith("The login details are not correct."));
  check("typed ID kept", (await page.inputValue('input[name="log"]')) === "BT-P-1");

  await portalLogin(page, "bt-p-1", "840404041234");
  check("first login asks for a new password", (await page.locator('input[name="new_password"]').count()) === 1 && (await page.locator(".uaip-sm-tabs").count()) === 0);
  await page.screenshot({ path: `${shots}/sm-portal-first.png`, fullPage: true });

  await page.fill("#uaip-sm-current-password", "840404041234");
  await page.fill("#uaip-sm-new-password", "840404-04-1234");
  await page.fill("#uaip-sm-confirm-password", "840404-04-1234");
  await Promise.all([page.waitForNavigation(), page.click('form button[type="submit"]')]);
  check("IC as new password refused", (await page.getAttribute("#uaip-sm-new-password", "aria-invalid")) === "true");

  await page.fill("#uaip-sm-current-password", "840404041234");
  await page.fill("#uaip-sm-new-password", "Kata-Laluan-2026");
  await page.fill("#uaip-sm-confirm-password", "Kata-Laluan-2026");
  await Promise.all([page.waitForNavigation(), page.click('form button[type="submit"]')]);
  check("password changed", (await text(page, ".uaip-sm-notice.is-success")) === "Your password has been changed.");
  check("still logged in after the change", (await page.locator(".uaip-sm-tabs").count()) === 1);
  check("amount due shown", (await text(page, ".uaip-sm-owing")).includes("RM 120.00"));
  check("how to pay shown", (await text(page, ".uaip-sm-pay")).includes("Contoh Bank 1234-5678"));
  await page.screenshot({ path: `${shots}/sm-portal-overview.png`, fullPage: true });

  // Details: only "member can change" fields are taken.
  await page.click('.uaip-sm-tabs a:has-text("My details")');
  check("IC masked in details", (await page.content()).includes("••••••-••-1234"));
  await page.fill("#uaip-sm-d-phone", "019-876 5432");
  await page.evaluate(() => {
    const form = document.querySelector('input[name="uaip_sm_form"][value="details"]').form;
    for (const [k, v] of [["status", "suspended"], ["ic_number", "990909-09-9999"], ["outstanding_fees", "0"]]) {
      const i = document.createElement("input");
      i.type = "hidden";
      i.name = `uaip_sm[${k}]`;
      i.value = v;
      form.append(i);
    }
  });
  await Promise.all([page.waitForNavigation(), page.click('form button[type="submit"]')]);
  check("details saved", (await text(page, ".uaip-sm-notice.is-success")) === "Your details have been saved.");
  const after = JSON.parse(
    wp(`$m = Uaip_Sm_Members::find_by_member_no( 'BT-P-1' ); echo wp_json_encode( array( $m['status'], $m['values']['ic_number'], $m['values']['outstanding_fees'], $m['values']['phone'] ) );`),
  );
  check("phone changed", after[3] === "019-876 5432", JSON.stringify(after));
  check("status, IC and fees not changeable", after[0] === "active" && after[1] === "840404-04-1234" && after[2] === "120.00", JSON.stringify(after));
  await page.screenshot({ path: `${shots}/sm-portal-details.png`, fullPage: true });

  // Logout lands back on the portal.
  await Promise.all([page.waitForNavigation(), page.click(".uaip-sm-logout")]);
  check("logout goes to the portal", page.url().startsWith(portalUrl) && (await text(page, ".uaip-sm-notice.is-success")) === "You have logged out.", page.url());

  // wp-login.php with the membership ID lands on the portal.
  await wpLogin(page, "BT-P-1", "Kata-Laluan-2026");
  check("wp-login.php sends members to the portal", page.url().startsWith(portalUrl), page.url());
  await ctx.close();
}

// --- Lockout ---------------------------------------------------------------------------
{
  const { ctx, page } = await newPage();
  await page.goto(portalUrl);
  for (let i = 0; i < 5; i++) await portalLogin(page, "BT-P-1", "wrong-" + i);
  await portalLogin(page, "BT-P-1", "Kata-Laluan-2026");
  check("locked after 5 failures", (await text(page, ".uaip-sm-notice.is-error")).startsWith("Too many failed login attempts"));
  await ctx.close();
}

// --- Manager: unblock and reset ----------------------------------------------------------
{
  const { ctx, page } = await newPage();
  await wpLogin(page, "smmgr", PW);
  const id = wp(`echo Uaip_Sm_Members::find_by_member_no( 'BT-P-1' )['id'];`);
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-member&id=${id}`);
  check("manager sees the block", (await page.locator('button[value="unlock"]').count()) === 1);
  await Promise.all([page.waitForNavigation(), page.click('button[value="unlock"]')]);
  check("unblocked", (await text(page, ".notice-success p")) === "The member can try to log in again.");
  await Promise.all([page.waitForNavigation(), page.click('button[value="reset_initial"]')]);
  check("reset to first password", (await text(page, ".notice-success p")).startsWith("The password is back to the first password"));
  check("reset is logged", (await text(page, ".uaip-sm-activity li")).startsWith("Password set back to the first password"));
  await page.screenshot({ path: `${shots}/sm-member-login-box.png`, fullPage: true });
  await ctx.close();
}
{
  const { ctx, page } = await newPage();
  await page.goto(portalUrl);
  await portalLogin(page, "BT-P-1", "840404041234");
  check("after reset: first password works and must be changed", (await page.locator('input[name="new_password"]').count()) === 1);
  await ctx.close();
}

// --- Admin: blocks are in the editor -------------------------------------------------------
{
  const { ctx, page } = await newPage();
  await wpLogin(page, "admin", ADMIN_PW);
  await page.goto(`${BASE}/wp-admin/post-new.php?post_type=page`);
  await page.waitForFunction(() => window.wp?.blocks?.getBlockType?.("core/paragraph"), null, { timeout: 60000 });
  const types = await page.evaluate(() => ["portal", "login"].map((b) => !!window.wp.blocks.getBlockType("uaip-simple-membership/" + b)));
  check("both blocks registered in the editor", types.every(Boolean), JSON.stringify(types));
  await ctx.close();
}

check("no JS errors", errors.length === 0, errors.join(" | "));
await browser.close();
console.log(fails ? `${fails} failed` : "all passed");
process.exit(fails ? 1 : 0);
