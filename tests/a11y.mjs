// Accessibility checks (axe-core, WCAG 2.1 A and AA) of the plugin's own markup: every admin
// screen and every portal view. WordPress's own admin chrome is left out (only
// .uaip-sm-wrap and .uaip-sm-front are checked).
// Usage: node tests/a11y.mjs <test-users-password-file>
// Needs playwright-core, axe-core and Microsoft Edge; set UAIP_SM_DEV to the dev folder as a
// Windows path when running a copy from elsewhere. Creates BT-A11Y-* members.
import { chromium } from "playwright-core";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const [pwFile] = process.argv.slice(2);
const PW = readFileSync(pwFile, "utf8").trim();
const BASE = "http://localhost:8098";
const AXE = readFileSync(createRequire(import.meta.url).resolve("axe-core/axe.min.js"), "utf8");
const devDir = process.env.UAIP_SM_DEV || join(dirname(fileURLToPath(import.meta.url)), "..", "dev");
function wp(code) {
  return execFileSync("docker", ["compose", "run", "--rm", "-T", "cli", "wp", "eval", code], {
    cwd: devDir,
    stdio: ["ignore", "pipe", "ignore"],
  }).toString().trim();
}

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

const ids = JSON.parse(
  wp(`
global $wpdb;
foreach ( array( 'AND parent_id IS NULL', '' ) as $w ) { foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-A11Y-%' {$w}" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); } }
$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add = array_filter( Uaip_Sm_Fields::preset_professional(), function ( $f ) use ( $have ) { return ! in_array( $f['key'], $have, true ); } );
Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array_values( $add ) ) );
$co_type = '';
foreach ( Uaip_Sm_Types::all() as $t ) { if ( ! empty( $t['company'] ) ) { $co_type = $t['key']; } }
$m = Uaip_Sm_Members::save( array( 'member_no' => 'BT-A11Y-1', 'name' => 'Akses Contoh', 'email' => 'akses@a11y.example.com', 'ic_number' => '740404-04-4444', 'outstanding_fees' => '50', 'ceu_points' => '8', 'valid_until' => gmdate( 'Y-m-d', strtotime( '+20 days' ) ) ), 0, array( 'password' => 'none' ) );
$row = Uaip_Sm_Members::get( $m );
wp_set_password( 'Kata-Laluan-2026', (int) $row['user_id'] );
Uaip_Sm_Members::set_must_change( $m, false );
$tmp = wp_tempnam( 'a11y' ); file_put_contents( $tmp, "%PDF-1.4\\n%%EOF\\n" );
Uaip_Sm_Files::add( $m, $tmp, 'c.pdf', array( 'title' => 'CPI Certificate', 'cert_no' => 'CPI-1' ), false );
$co = 0;
if ( $co_type ) {
  $co = Uaip_Sm_Members::save( array( 'member_no' => 'BT-A11Y-CO', 'name' => 'Syarikat Akses', 'type' => $co_type, 'valid_until' => '2099-12-31' ) );
  Uaip_Sm_Members::save( array( 'name' => 'Staf Akses', 'email' => 'staf@a11y.example.com' ), 0, array( 'password' => 'none', 'parent_id' => $co ) );
}
echo wp_json_encode( array( 'member' => $m, 'company' => $co, 'portal' => Uaip_Sm_Settings::portal_url() ) );
`),
);

const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
let total = 0;
async function audit(page, name, scope) {
  await page.addScriptTag({ content: AXE });
  const result = await page.evaluate(async (sel) => {
    // eslint-disable-next-line no-undef
    const r = await axe.run(
      { include: [[sel]] },
      { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "best-practice"] }, rules: { region: { enabled: false } } },
    );
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.slice(0, 4).map((n) => n.target.join(" ")) }));
  }, scope);
  total += result.length;
  console.log(`${result.length ? "FAIL" : "ok  "} ${name}${result.length ? "" : ""}`);
  for (const v of result) console.log(`     [${v.impact}] ${v.id}: ${v.help}\n       ${v.nodes.join("\n       ")}`);
}

async function context() {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort());
  ctx.setDefaultNavigationTimeout(90000);
  return ctx;
}

// --- Admin screens ---------------------------------------------------------------------------
{
  const ctx = await context();
  const page = await ctx.newPage();
  await wpLogin(page, "smmgr", PW);
  const admin = (q) => `${BASE}/wp-admin/admin.php?${q}`;
  const screens = [
    ["Members list", admin("page=uaip-sm-members&s=BT-A11Y")],
    ["Add member", admin("page=uaip-sm-member")],
    ["Edit member", admin(`page=uaip-sm-member&id=${ids.member}`)],
    ["Delete confirmation", null],
    ["Membership types", admin("page=uaip-sm-types")],
    ["Certificates", admin("page=uaip-sm-certificates")],
    ["Import / export", admin("page=uaip-sm-import")],
    ["Emails", admin("page=uaip-sm-emails")],
    ["Settings", admin("page=uaip-sm-settings")],
  ];
  if (ids.company) screens.push(["Company with staff", admin(`page=uaip-sm-member&id=${ids.company}`)]);
  for (const [name, url] of screens) {
    if (!url) {
      await page.goto(admin("page=uaip-sm-members&s=BT-A11Y-1"));
      const row = page.locator('tbody#the-list tr:has-text("BT-A11Y-1")');
      await row.hover();
      await Promise.all([page.waitForNavigation(), row.locator(".delete a").click()]);
    } else {
      await page.goto(url);
    }
    await audit(page, name, ".uaip-sm-wrap");
  }
  // Fields screen, with an editor open.
  await page.goto(admin("page=uaip-sm-fields"));
  await page.locator("tr", { has: page.locator(".uaip-sm-f-keycell", { hasText: /^ic_number$/ }) }).getByRole("button", { name: "Edit" }).click();
  await audit(page, "Fields (editing a field)", ".uaip-sm-wrap");
  // A failed save shows errors.
  await page.goto(admin("page=uaip-sm-member"));
  await page.fill("#uaip-sm-ic_number", "123");
  await Promise.all([page.waitForNavigation(), page.click("#submit")]);
  await audit(page, "Add member with errors", ".uaip-sm-wrap");
  await ctx.close();
}

// --- Portal --------------------------------------------------------------------------------
{
  const ctx = await context();
  const page = await ctx.newPage();
  await page.goto(ids.portal);
  await audit(page, "Portal: login form", ".uaip-sm-front");
  await page.fill('input[name="log"]', "BT-A11Y-1");
  await page.fill('input[name="pwd"]', "wrong");
  await Promise.all([page.waitForNavigation(), page.click('.uaip-sm-login button[type="submit"]')]);
  await audit(page, "Portal: login error", ".uaip-sm-front");
  await page.fill('input[name="pwd"]', "Kata-Laluan-2026");
  await Promise.all([page.waitForNavigation(), page.click('.uaip-sm-login button[type="submit"]')]);
  for (const tab of ["", "details", "certificates", "password"]) {
    await page.goto(tab ? `${ids.portal}?tab=${tab}` : ids.portal);
    await audit(page, `Portal: ${tab || "overview"}`, ".uaip-sm-front");
  }
  await page.fill("#uaip-sm-current-password", "not-the-password");
  await page.fill("#uaip-sm-new-password", "Long-enough-2026");
  await page.fill("#uaip-sm-confirm-password", "Long-enough-2026");
  await Promise.all([page.waitForNavigation(), page.click('form button[type="submit"]')]);
  await audit(page, "Portal: password error", ".uaip-sm-front");
  await ctx.close();
}

wp(`global $wpdb; foreach ( array( 'AND parent_id IS NULL', '' ) as $w ) { foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-A11Y-%' {$w}" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); } }`);
await browser.close();
console.log(total ? `${total} violations` : "no violations");
process.exit(total ? 1 : 0);
