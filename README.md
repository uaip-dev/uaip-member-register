# UAIP Member Register

A free WordPress plugin for associations, NGOs and professional bodies. It keeps the
member register in WordPress, with fields the admin sets up, and gives every member a
portal to log in to: status and validity, their details, certificate downloads and
password change. Everything in it is free, with no locked features or nags.

Maintained by [UAIP](https://uaip.dev/) (WordPress.org: `uaip`).

## Repository layout

| Folder | What |
|---|---|
| `plugin/` | The WordPress plugin (PHP). `plugin/build/` is generated. |
| `src/admin/` | Admin screen scripts (TypeScript) and styles. |
| `tests/` | PHP tests that run on the dev site with `wp eval-file`, and Playwright browser checks. |
| `dev/` | Docker setup for a local WordPress test site. |
| `scripts/` | Build and packaging scripts. |

## Build

Requirements: Node 22.13+ and pnpm.

```sh
pnpm install
pnpm build        # src/ → plugin/build/
pnpm watch        # rebuild on change, with source maps
pnpm check        # type-check the admin scripts
pnpm zip          # build + dist/uaip-member-register.zip
```

## Local WordPress

```sh
cd dev
docker compose up -d
sh setup.sh       # installs WordPress 7.1.5, activates the plugin and Plugin Check
```

Site: http://localhost:8098 (user `admin`, password in `dev/.data/admin-password.txt`).
Sample data is always fictional: made-up members and ID numbers, never real member data.

Demo data (a fictional association with members in every status, certificates, two corporate
members with staff logins and some activity) replaces all members on the site:

```sh
cd dev
docker compose run --rm -T cli wp eval-file /uaip-dev/seed-demo.php <demo-password>
```

Every demo login (e.g. `PPC-0001`, `PPC-C001-01`) gets `<demo-password>`, except `PPC-0004`,
whose first password is the IC number `900114036602` and must be changed. The PHP tests
replace the membership types, so run them on a site without demo members and seed again after.

Tests:

```sh
cd dev
docker compose run --rm -T cli wp eval-file /uaip-tests/install-test.php   # tables, roles, settings, uninstall
docker compose run --rm -T cli wp eval-file /uaip-tests/members-test.php   # fields, types, members, user sync
docker compose run --rm -T cli wp eval-file /uaip-tests/portal-test.php    # login, lockout, passwords, portal
docker compose run --rm -T cli wp eval-file /uaip-tests/import-test.php    # CSV import and export
docker compose run --rm -T cli wp eval-file /uaip-tests/cert-test.php      # certificates and bulk ZIP
docker compose run --rm -T cli wp eval-file /uaip-tests/staff-test.php     # company memberships, staff logins
docker compose run --rm -T cli wp eval-file /uaip-tests/email-test.php     # emails and the daily check
docker compose run --rm -T cli wp eval-file /uaip-tests/privacy-test.php   # encryption, privacy tools
docker compose run --rm -T cli wp eval-file /uaip-tests/reset-test.php     # Settings → Start over
docker compose run --rm -T cli wp eval-file /uaip-tests/templates-test.php # templates and sample members
docker compose run --rm -T cli wp eval-file /uaip-tests/accounts-test.php  # staff accounts protected, private folder
```

`tests/install-test.php` drops and re-creates the plugin's tables, and `reset-test.php`,
`templates-test.php` and `browser-phase8.mjs` empty the register, so member records on the
dev site are lost (fields, types and settings are put back). Only run them on the dev site.

Browser checks (`tests/browser-phase*.mjs`) need `playwright-core` and Microsoft Edge, and log
in as the test users `smmgr` (Membership Manager) and `smmem` (Member):

```sh
node tests/browser-phase3.mjs dev/.data/test-users-password.txt <screenshot-folder>
```

When running a copy from another folder, set `UAIP_SM_DEV` to the `dev` folder as a Windows
path (in Git Bash: `UAIP_SM_DEV="$(pwd -W)/dev"`). The checks block every request that is not to
localhost.

The plugin folder is a bind mount of `plugin/`. Never run `wp plugin uninstall` or
`wp plugin delete` on the dev site: that would delete the source.

## Translations

`plugin/languages/` holds only the template (`.pot`). Translations are not shipped in the
plugin: wordpress.org delivers them from translate.wordpress.org. The Bahasa Melayu
translation is kept in `languages/` at the top of this repo (`ms_MY.po`, compiled `.mo`, and
a `.json` for the block editor script) for importing there; the dev site mounts that folder
as `wp-content/languages/plugins`, so it is used there like a language pack. After changing
strings:

```sh
cd dev
docker compose run --rm -T cli sh -c 'cd /var/www/html/wp-content/plugins/uaip-member-register && L=/var/www/html/wp-content/languages/plugins && wp i18n make-pot . languages/uaip-member-register.pot --slug=uaip-member-register && wp i18n update-po languages/uaip-member-register.pot $L/ && wp i18n make-mo $L/ && wp i18n make-json $L/ --no-purge'
```

then translate the new entries in `languages/uaip-member-register-ms_MY.po` and run the
last two commands again. Accessibility: `node tests/a11y.mjs <password-file>` (needs
`axe-core`).

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).
