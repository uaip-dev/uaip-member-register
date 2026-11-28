// Phase 2 browser checks (Fields, Membership Types, Members) on the dev site, as the
// Membership Manager "smmgr" (not a WordPress admin).
// Usage: node tests/browser-phase2.mjs <password-file> <screenshot-dir>
// Needs playwright-core and Microsoft Edge. Removes BT-* members before it starts.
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

function wp(...args) {
  return execFileSync("docker", ["compose", "run", "--rm", "-T", "cli", "wp", ...args], {
    cwd: devDir,
    stdio: ["ignore", "pipe", "ignore"],
  }).toString();
}
wp("eval", "global $wpdb; foreach ( $wpdb->get_col( \"SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE member_no LIKE 'BT-%'\" ) as $id ) { Uaip_Sm_Members::delete( (int) $id, true ); }");

const browser = await chromium.launch({ executablePath: "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe" });
let fails = 0;
const check = (name, ok, extra = "") => {
  console.log(`${ok ? "ok  " : "FAIL"} ${name}${extra ? "  " + extra : ""}`);
  if (!ok) fails++;
};

const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
await ctx.route((url) => !["localhost", "127.0.0.1"].includes(url.hostname), (route) => route.abort()); // No outside requests (e.g. avatars).
const page = await ctx.newPage();
// The dev site can be slow on the first admin load (update checks).
ctx.setDefaultNavigationTimeout(90000);
const errors = [];
page.on("pageerror", (e) => errors.push(page.url() + " :: " + String(e)));
page.on("dialog", (d) => d.accept());
await wpLogin(page, "smmgr", PW);

// --- Fields ----------------------------------------------------------------------------
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-fields`);
check("fields screen renders", (await page.locator(".uaip-sm-fields-table tbody tr").count()) >= 7);
check("template choice offered", (await page.locator("#uaip-sm-f-template option").count()) === 5);
await page.selectOption("#uaip-sm-f-template", "professional");
await page.getByRole("button", { name: "Add these fields" }).click();
const presetSaid = await page.textContent(".uaip-sm-fields-status");
check("template fields added or already there", /^Fields added: |^Those fields are already in the list/.test(presetSaid || ""));
if (/^Fields added: /.test(presetSaid || "")) {
  await page.click("#uaip-sm-fields-save");
  await page.waitForSelector(".uaip-sm-fields-status.is-ok");
  check("template fields saved", (await page.textContent(".uaip-sm-fields-status")) === "Fields saved.");
}
await page.reload();
check("IC number field listed", (await page.locator(".uaip-sm-f-keycell", { hasText: /^ic_number$/ }).count()) === 1);

// Edit a field label, move it, save.
const phoneRow = page.locator("tr", { has: page.locator(".uaip-sm-f-keycell", { hasText: /^phone$/ }) });
await phoneRow.getByRole("button", { name: "Edit" }).click();
await page.fill("#uaip-sm-f-help", "Mobile number, e.g. 012-345 6789");
await page.getByRole("button", { name: "Done" }).click();
await page.click("#uaip-sm-fields-save");
await page.waitForSelector(".uaip-sm-fields-status.is-ok");
await page.reload();
await phoneRow.getByRole("button", { name: "Edit" }).click();
check("field help saved", (await page.inputValue("#uaip-sm-f-help")) === "Mobile number, e.g. 012-345 6789");
await page.screenshot({ path: `${shots}/sm-fields.png`, fullPage: true });

// --- Types -----------------------------------------------------------------------------
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-types`);
if (!(await page.locator('input[type=hidden][value="individual"]').count())) {
  const row = page.locator("tr", { has: page.locator('input[placeholder="New type"]') });
  await row.locator('input[placeholder="New type"]').fill("Individual");
  await row.locator('input[name$="[key]"]').fill("individual");
  await row.locator('input[name$="[pattern]"]').fill("BT-I-{####}");
  await Promise.all([page.waitForNavigation(), page.click("#submit")]);
  check("type saved", (await page.locator(".notice-success").count()) === 1);
}
check("type listed", (await page.locator('input[type=hidden][value="individual"]').count()) === 1);
// Other tests may have saved the type without its number pattern: put it back.
const indRow = page.locator("tr", { has: page.locator('input[type=hidden][value="individual"]') });
if ((await indRow.locator('input[name$="[pattern]"]').inputValue()) !== "BT-I-{####}") {
  await indRow.locator('input[name$="[pattern]"]').fill("BT-I-{####}");
  await Promise.all([page.waitForNavigation(), page.click("#submit")]);
}

// --- Add member ------------------------------------------------------------------------
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-member`);
await page.selectOption("#uaip-sm-type", "individual");
check("next number offered", await page.isVisible("#uaip-sm-suggest"));
await page.click("#uaip-sm-suggest");
const no1 = await page.inputValue("#uaip-sm-member_no");
check("next number filled", /^BT-I-\d{4}$/.test(no1), no1);
await page.fill("#uaip-sm-name", "Siti Contoh");
await page.fill("#uaip-sm-email", "siti@bt.example.com");
await page.fill("#uaip-sm-ic_number", "880202-14-1234");
await page.check('input[name="first_password"][value="none"]');
await Promise.all([page.waitForNavigation(), page.click("#submit")]);
check("member added", (await page.textContent(".notice-success p"))?.trim() === "Member added.");
check("valid until filled from the type", (await page.inputValue("#uaip-sm-valid_until")) !== "");
await page.screenshot({ path: `${shots}/sm-member-edit.png`, fullPage: true });
const editUrl = page.url();

// Duplicate: errors listed, typed values kept.
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-member`);
await page.fill("#uaip-sm-member_no", no1);
await page.fill("#uaip-sm-name", "Duplicate Person");
await page.fill("#uaip-sm-ic_number", "8802021412");
await page.check('input[name="first_password"][value="none"]');
await Promise.all([page.waitForNavigation(), page.click("#submit")]);
check("duplicate number refused", (await page.locator("#uaip-sm-errors li").count()) === 2, String(await page.locator("#uaip-sm-errors li").allTextContents()));
check("typed name kept", (await page.inputValue("#uaip-sm-name")) === "Duplicate Person");
check("field marked invalid", (await page.getAttribute("#uaip-sm-member_no", "aria-invalid")) === "true");
check("focus on error list", await page.evaluate(() => document.activeElement?.id === "uaip-sm-errors"));

// Second member for the bulk action.
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-member`);
await page.selectOption("#uaip-sm-type", "individual");
await page.click("#uaip-sm-suggest");
const no2 = await page.inputValue("#uaip-sm-member_no");
await page.fill("#uaip-sm-name", "Raju Contoh");
await page.check('input[name="first_password"][value="none"]');
await Promise.all([page.waitForNavigation(), page.click("#submit")]);
check("second member gets the following number", no2 !== no1 && /^BT-I-\d{4}$/.test(no2), no2);

// --- Edit ------------------------------------------------------------------------------
await page.goto(editUrl);
await page.fill("#uaip-sm-phone", "012-345 6789");
await Promise.all([page.waitForNavigation(), page.click("#submit")]);
check("member saved", (await page.textContent(".notice-success p"))?.trim() === "Member saved.");
check("change in activity", (await page.locator(".uaip-sm-activity li").first().textContent())?.includes("012-345 6789"));

// --- List ------------------------------------------------------------------------------
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-I`);
check("search finds both", (await page.locator("tbody#the-list tr").count()) === 2);
check("IC masked in list", !(await page.content()).includes("880202-14-1234"));
await page.screenshot({ path: `${shots}/sm-members-list.png`, fullPage: true });
await page.check(`tbody#the-list tr:has-text("${no2}") input[type=checkbox]`);
await page.selectOption("#bulk-action-selector-top", "suspend");
await Promise.all([page.waitForNavigation(), page.click("#doaction")]);
check("bulk suspend", (await page.textContent(".notice-success p"))?.includes("Status changed for 1 member"));
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&member_status=suspended&s=BT-I`);
check("suspended filter", (await page.locator("tbody#the-list tr").count()) === 1);

// --- Delete ----------------------------------------------------------------------------
await page.goto(`${BASE}/wp-admin/admin.php?page=uaip-sm-members&s=BT-I`);
const row1 = page.locator(`tbody#the-list tr:has-text("${no1}")`);
await row1.hover();
await Promise.all([page.waitForNavigation(), row1.locator(".delete a").click()]);
check("delete asks first", (await page.locator("h1").textContent())?.trim() === "Delete members");
await Promise.all([page.waitForNavigation(), page.click("#submit")]);
check("member deleted", (await page.textContent(".notice-success p"))?.includes("1 member deleted"));

check("no JS errors", errors.length === 0, errors.join(" | "));
await ctx.close();
await browser.close();
console.log(fails ? `${fails} failed` : "all passed");
process.exit(fails ? 1 : 0);
