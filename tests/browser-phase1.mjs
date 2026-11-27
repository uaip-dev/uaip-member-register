// Phase 1 browser checks for UAIP Simple Membership on the dev site.
// Needs playwright-core and Edge; users smmgr (Membership Manager) and smmem (Member) on the dev
// site, sharing the password in dev/.data/test-users-password.txt.
// Usage: node browser-phase1.mjs <password-file> <screenshot-dir>
import { chromium } from "playwright-core";
import { readFileSync } from "node:fs";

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
const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
let fails = 0;
const check = (name, ok, extra = "") => { console.log(`${ok ? "ok  " : "FAIL"} ${name}${extra ? "  " + extra : ""}`); if (!ok) fails++; };

async function login(user) {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort()); // No outside requests (e.g. avatars).
  const page = await ctx.newPage();
  const errors = [];
  page.on("pageerror", (e) => errors.push(page.url() + " :: " + String(e) + " :: " + (e.stack || "").split(String.fromCharCode(10)).slice(0, 3).join(" / ")));
  await wpLogin(page, user, PW);
  return { ctx, page, errors };
}

// Manager: sees the menu, can save settings without manage_options.
{
  const { ctx, page, errors } = await login("smmgr");
  check("manager lands on Members after login", page.url().includes("page=uaip-sm-members"), page.url());
  check("manager opens Members", (await page.locator("h1").first().textContent())?.trim() === "Members");
  await page.screenshot({ path: `${shots}/sm-members.png` });
  await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-settings`);
  check("manager opens Settings", (await page.locator("h1").first().textContent())?.includes("Membership Settings"));
  await page.selectOption("#uaip-sm-login-identifier", "member_no");
  await page.check('input[name="uaip_sm_settings[password_mode]"][value="field"]');
  await page.selectOption("#uaip-sm-password-field", "ic_number");
  await page.uncheck('input[type=checkbox][name="uaip_sm_settings[hide_admin_bar]"]');
  await Promise.all([page.waitForNavigation(), page.click("#submit")]);
  check("manager saves settings", (await page.locator("#setting-error-settings_updated").count()) > 0, page.url());
  check("login identifier saved", (await page.inputValue("#uaip-sm-login-identifier")) === "member_no");
  check("password field saved", (await page.inputValue("#uaip-sm-password-field")) === "ic_number");
  check("unticked admin bar saved", !(await page.isChecked('input[type=checkbox][name="uaip_sm_settings[hide_admin_bar]"]')));
  await page.screenshot({ path: `${shots}/sm-settings.png`, fullPage: true });
  // Put the defaults back.
  await page.selectOption("#uaip-sm-login-identifier", "both");
  await page.check('input[name="uaip_sm_settings[password_mode]"][value="link"]');
  await page.selectOption("#uaip-sm-password-field", "");
  await page.check('input[type=checkbox][name="uaip_sm_settings[hide_admin_bar]"]');
  await Promise.all([page.waitForNavigation(), page.click("#submit")]);
  const res = await page.goto(`${BASE}/wp-admin/options-general.php`);
  check("manager still cannot open WP settings", res.status() === 403 || (await page.content()).includes("not allowed"));
  check("no JS errors (manager)", errors.length === 0, errors.join(" | "));
  await ctx.close();
}

// Member: bounced from wp-admin, no admin bar.
{
  const { ctx, page } = await login("smmem");
  await page.goto(`${BASE}/wp-admin/`);
  check("member is sent back to the site", !page.url().includes("/wp-admin"), page.url());
  check("member has no admin bar", (await page.locator("#wpadminbar").count()) === 0);
  const r = await page.request.post(`${BASE}/wp-admin/admin-ajax.php`, { form: { action: "heartbeat" } });
  check("admin-ajax still reachable for members", r.status() !== 302, String(r.status()));
  await ctx.close();
}

await browser.close();
console.log(fails ? `${fails} failed` : "all passed");
process.exit(fails ? 1 : 0);
