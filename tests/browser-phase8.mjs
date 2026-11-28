// Getting started browser checks, as the Membership Manager "smmgr": the template choice on an
// empty member list, loading sample members, the sample banner, logging in to the portal as a
// sample member, removing the samples, and accessibility (axe) of these screens.
// Usage: node tests/browser-phase8.mjs <test-users-password-file> <screenshot-dir>
// Set UAIP_SM_DEV to the dev folder as a Windows path when running from elsewhere.
// Needs playwright-core, axe-core and Microsoft Edge. Deletes every member on the dev site
// (fields, types, settings and email texts are put back afterwards).
import { chromium } from "playwright-core";
import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const [pwFile, shots] = process.argv.slice(2);
const PW = readFileSync(pwFile, "utf8").trim();
const BASE = "http://localhost:8098";
const AXE = readFileSync(createRequire(import.meta.url).resolve("axe-core/axe.min.js"), "utf8");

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

let failed = 0;
function check(name, ok) {
  if (!ok) failed++;
  console.log(`${ok ? "ok  " : "FAIL"} ${name}`);
}
async function axe(page, name, scope) {
  await page.addScriptTag({ content: AXE });
  const v = await page.evaluate(async (sel) => {
    // eslint-disable-next-line no-undef
    const r = await axe.run({ include: [[sel]] }, { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "best-practice"] }, rules: { region: { enabled: false } } });
    return r.violations.map((x) => `${x.id}: ${x.nodes.map((n) => n.target.join(" ")).join(", ")}`);
  }, scope);
  check(`axe: ${name}${v.length ? ` (${v.join("; ")})` : ""}`, v.length === 0);
}

// Back up what a reset wipes; empty the register (keeping the portal page and test users).
const backup = wp(`
$b = array();
foreach ( array( 'uaip_sm_settings', 'uaip_sm_fields', 'uaip_sm_types', 'uaip_sm_emails' ) as $o ) { $b[ $o ] = get_option( $o ); }
$b['_members'] = get_users( array( 'role' => 'uaip_sm_member', 'fields' => 'ID' ) );
Uaip_Sm_Reset::run();
$s = (array) get_option( 'uaip_sm_settings', array() );
$found = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC', 's' => 'wp:uaip-simple-membership/portal', 'search_columns' => array( 'post_content' ), 'fields' => 'ids' ) );
$s['portal_page'] = $found ? (int) $found[0] : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Member Portal', 'post_content' => '<!-- wp:uaip-simple-membership/portal /-->' ) );
update_option( 'uaip_sm_settings', $s );
echo base64_encode( serialize( $b ) );
`);

const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
async function context() {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort());
  ctx.setDefaultNavigationTimeout(90000);
  return ctx;
}

try {
  const page = await (await context()).newPage();
  await wpLogin(page, "smmgr", PW);
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members`);
  check("get started panel on an empty register", (await page.locator(".uaip-sm-start").count()) === 1);
  check("five templates offered", (await page.locator(".uaip-sm-start input[name=template]").count()) === 5);
  await axe(page, "get started panel", ".uaip-sm-wrap");
  if (shots) await page.screenshot({ path: `${shots}/p8-start.png`, fullPage: true });

  // Template only.
  await page.check("input[name=template][value=club]");
  await Promise.all([page.waitForNavigation(), page.click('button[name=samples][value="0"]')]);
  check("template message", /Club \/ society/.test(await page.locator(".notice-success").first().innerText()));
  check("panel still offered (no members yet)", (await page.locator(".uaip-sm-start").count()) === 1);
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-types`);
  check("club types set up", (await page.locator('input[type=hidden][name$="[key]"]').evaluateAll((e) => e.map((x) => x.value).join(","))) === "adult,junior,family");

  // Template with sample members.
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members`);
  await page.check("input[name=template][value=trade]");
  await Promise.all([page.waitForNavigation(), page.click('button[name=samples][value="1"]')]);
  const banner = (await page.locator(".uaip-sm-samples-notice").innerText()).replace(/\s+/g, " ");
  check("sample banner shown", /Sample data/.test(banner));
  check("panel gone once there are members", (await page.locator(".uaip-sm-start").count()) === 0);
  check("sample members listed", (await page.locator("tbody#the-list tr").count()) >= 8);
  await axe(page, "member list with sample banner", ".uaip-sm-wrap");
  if (shots) await page.screenshot({ path: `${shots}/p8-samples.png`, fullPage: true });
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-fields`);
  check("banner on other membership screens", (await page.locator(".uaip-sm-samples-notice").count()) === 1);
  await axe(page, "fields screen with template choice", ".uaip-sm-wrap");

  const [, login, pass] = banner.match(/log in as (\S+) with the password (\S+?)\./) || [];
  check("banner names a login and password", Boolean(login && pass));
  const member = await (await context()).newPage();
  await member.goto(`${BASE}/wp-login.php`);
  const portal = wp("echo Uaip_Sm_Settings::portal_url();");
  check("portal page set", Boolean(portal));
  if (portal) {
    await member.goto(portal);
    await member.fill('input[name="log"]', login);
    await member.fill('input[name="pwd"]', pass);
    await Promise.all([member.waitForNavigation(), member.click('.uaip-sm-login button[type="submit"]')]);
    check("sample member sees the portal", new RegExp(login).test(await member.locator(".uaip-sm-front").innerText()));
  }

  // Remove.
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members`);
  await Promise.all([page.waitForNavigation(), page.getByRole("button", { name: "Remove sample data" }).click()]);
  check("removed message", /Sample data removed/.test(await page.locator(".notice-success").first().innerText()));
  check("register empty again", (await page.locator(".uaip-sm-start").count()) === 1);
  check("no sample accounts left", wp("echo count( get_users( array( 'meta_key' => 'uaip_sm_sample', 'fields' => 'ID' ) ) );") === "0");
} finally {
  await browser.close();
  wp(`
$b = unserialize( base64_decode( '${backup}' ) );
Uaip_Sm_Reset::run();
foreach ( $b['_members'] as $uid ) { $u = get_userdata( (int) $uid ); if ( $u ) { $u->set_role( 'uaip_sm_member' ); } }
unset( $b['_members'] );
foreach ( $b as $o => $v ) { if ( false === $v ) { delete_option( $o ); } else { update_option( $o, $v ); } }
`);
}
console.log(failed ? `${failed} failed` : "all passed");
process.exit(failed ? 1 : 0);
