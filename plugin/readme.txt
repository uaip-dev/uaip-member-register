=== UAIP Member Register ===
Contributors: uaip
Tags: membership, members, member portal, association, certificates
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Member register and member portal for associations, NGOs and professional bodies: your own fields, member logins, certificates, renewals. Free.

== Description ==

UAIP Member Register keeps your association's membership records in WordPress and gives every member a portal to log in to. It is made for associations, NGOs, clubs and professional bodies that issue membership numbers and certificates, track validity dates and want to stop managing members in a spreadsheet. Everything in this plugin is free: no locked features, no trial limits and no nag notices.

= Your own member register =

* Set up the fields you keep for each member: membership ID, name, email, identity number, phone, certification numbers, invoice number, outstanding fees, CEU points, or anything else. Twelve field types, including dates, amounts of money, choice lists and identity numbers (with a Malaysian MyKad format check).
* Start from a template for your kind of organisation: professional body, association / NGO, club / society, alumni association, or trade / business association. Each sets up the usual fields and membership types; change them as you like.
* Try it first with sample members: invented Malaysian names, companies, identity numbers and certificates in every status (any likeness to real people is coincidental), that one click removes again. No email is ever sent to them.
* Membership types (e.g. Individual, Student, Corporate) with their own validity (1, 2, 3 or 5 years, or until 31 December) and an optional membership ID pattern that suggests the next number.
* A searchable member list with filters (active, expiring in 30 days, expired, pending, suspended, by type, fees outstanding), columns you choose, and bulk actions: change status, renew, email a set-password link, add CEU points, export, delete.
* Every change is written to the member's activity log: who changed what, and when.

= Members log in =

* Every member is a WordPress user with a Member role, kept out of the WordPress dashboard. A Membership Manager role lets secretariat staff run the register without being WordPress administrators.
* Members log in with their membership ID or email address, on your site or through the normal WordPress login page.
* The first password can be the member's IC (identity) number, which they must change at their first login, or a set-password link sent by email.
* Failed member logins are limited per account and per IP address, and the error message never reveals whether a membership ID exists. Only member logins are affected: administrators, editors and other accounts log in exactly as WordPress (and your security plugin) decides.

= The member portal =

Add the Member Portal block (or the `[uaip_member_portal]` shortcode) to a page, or let the plugin create the page for you. Members see:

* **Overview:** status (with "expires in N days"), membership type, validity, CEU points and any amount due with your payment instructions.
* **My details:** the fields you show to members; the ones you allow can be updated by the member. Identity numbers are masked.
* **Certificates:** their certificates to download.
* **Password:** change their password.

The portal works without JavaScript, is never cached by page caches and is hidden from search engines. A separate Member Login block (`[uaip_member_login]`) is available too.

= Certificates =

* Upload existing certificates (PDF, JPG, PNG) to a member, or many at once as a ZIP file whose file names are membership IDs or certification numbers. You see which file goes to which member before anything is added.
* Certificate files are stored in a private folder and are only ever sent to the member they belong to (and to membership staff). Downloads are recorded. Site Health warns if your server lets the folder be opened directly, and shows the fix.
* Optionally email the member that a certificate is ready.

= Corporate members with staff logins =

A membership type can be a company. The company record holds the membership, fees, invoices and certificates; each staff person gets a login of their own (numbered from the company's membership ID, e.g. ABC-0003-01) and sees the company's membership in the portal. One staff login is the primary contact, the only one who sees fees and invoices.

= Renewals and emails =

* A daily check sends renewal reminders (30, 7 and 0 days before expiry by default), a "membership expired" email, and can move expired members to another WordPress role.
* Emails for login details, reminders, expiry and certificates, with editable text and merge tags such as {name}, {member_no}, {valid_until} and {portal_url}. Sensitive fields can never be put in an email.

= Moving from Excel =

Import your member list from a CSV file (comma, semicolon or tab separated; Excel and Google Sheets both work). Columns are matched to your fields automatically, in English or Malay, and a dry run shows what would be added, updated or refused before anything is saved. Common spreadsheet problems are handled: dates in any common format, Excel date numbers, MyKad numbers that lost their leading zero. Export your members to CSV at any time.

= Privacy and security =

* Sensitive fields (such as IC numbers) are masked everywhere except the member's edit screen, never put in emails, left out of exports unless you choose them, and every export is logged.
* Optional encryption of sensitive fields in the database, with a key you keep in wp-config.php.
* Works with the WordPress personal data export and erase tools, and suggests text for your privacy policy.
* No external services: the plugin makes no requests to other servers, loads nothing from other sites and adds no tracking. The only request it makes is the Site Health check, which asks your own site whether the private certificate folder can be opened from the web.

= Languages =

English, ready for translation. A complete Bahasa Melayu translation will be added on translate.wordpress.org, from where WordPress installs it automatically.

= Source code =

The plugin's full source, including the unminified JavaScript and CSS and the build scripts, is at [github.com/uaip-dev/uaip-member-register](https://github.com/uaip-dev/uaip-member-register).

== Installation ==

1. Install and activate the plugin from Plugins → Add New Plugin.
2. Go to Membership → Members and choose the kind of organisation closest to yours under "Get started". Click "Set up fields and types", or "Set up and add sample members" to try the plugin with made-up members first.
3. Check the fields (Membership → Fields) and membership types and their validity (Membership → Membership Types), and change what you need.
4. Go to Membership → Settings: choose how members log in and get their first password and click "Save Changes", then click "Create a Member Portal page".
5. Add members one by one (Membership → Add Member) or import them from a CSV file (Membership → Import / Export).

== Frequently Asked Questions ==

= Is it really free? =

Yes. There is no premium version, licence key or locked feature.

= Can members log in with their IC number as the password? =

Yes, as their first password. Under Membership → Settings choose "Set the first password from a member field" and pick the IC number field (if your template has none, add an "Identity number" field under Membership → Fields first). The member logs in with their membership ID and IC number (digits only) and must choose their own password straight away. Failed logins are limited, so IC numbers cannot be guessed one after another.

= What does a member see if their membership has expired? =

They can still log in. The portal shows that the membership expired and asks them to renew. You can choose to hide certificates while a membership is expired, and to move expired members to another WordPress role.

= Can members pay their fees online? =

Not in this version. The portal shows the amount due and your payment instructions (for example your bank details).

= How do corporate members work? =

Tick "Company with staff logins" for the membership type, add the company as a member, then use "Add staff login" on the company's screen for each staff person. Fields can belong to each staff person, to the company, or to the company but only be seen by the primary contact.

= The reminder emails do not arrive. =

Check that your site can send email at all (Membership → Emails → "Save and send me a test"); an SMTP plugin usually fixes delivery. WordPress runs the daily check when someone visits the site, so on a quiet site ask your host to run wp-cron.php once a day.

= My site runs on nginx. Are certificates safe? =

The plugin protects its private folder with .htaccess, which nginx ignores. Tools → Site Health tells you whether the folder can be opened from the web and gives the one-line nginx rule to close it.

= What if I lose the encryption key? =

Encrypted values cannot be read without it. Keep a copy of UAIP_SM_KEY from wp-config.php somewhere safe before you turn encryption on.

= I tried it out with test data. Can I start again? =

Yes. Membership → Settings → Start over deletes all members, certificates and the activity log and puts fields, membership types, settings and email texts back to their defaults. Members' WordPress user accounts are kept as Subscribers; only the accounts made for sample members are deleted. Only administrators see it, and you type RESET to confirm.

= I loaded the sample members. How do I get rid of them? =

Click "Remove sample data" in the yellow banner on any Membership screen. It deletes the sample members, their certificates and the WordPress accounts made for them, and keeps your fields and membership types. Real members you added in the meantime are kept.

= What happens to my data if I delete the plugin? =

Nothing, unless you turn on "Delete all members, fields, files and settings when the plugin is deleted" under Membership → Settings. Even then, real members keep their WordPress user accounts (as Subscribers); only the accounts made for sample members are deleted.

= Does the plugin ever delete WordPress user accounts? =

Only in these cases:

* You delete members on the Members screen and leave "Also delete their WordPress user accounts" ticked. Only accounts that hold nothing but member rights are deleted; a Membership Manager can only delete the member logins the plugin created.
* You remove the sample data, or use Start over while sample members are loaded: the accounts made for the sample members are deleted.
* You delete the plugin with "Delete all members, fields, files and settings" turned on: again only the accounts made for sample members.

The accounts of editors, administrators, Membership Managers and anyone else with more rights than a member are never deleted, and neither is your own account. Real members keep their accounts on Start over (as Subscribers) and when you delete a member with the box unticked.

= Can a Membership Manager change other people's WordPress accounts? =

Only the member logins this plugin created. When a new member's email address already belongs to a WordPress account (a shop customer, a subscriber, staff, or a user of another site in the network), only someone WordPress lets edit that user, normally an administrator, can link it to the member. The same applies to changing that account's email address, resetting its password or deleting it.

= Does the plugin send data anywhere? =

No. It makes no requests to other servers (the Site Health check only asks your own site). Emails are sent by your own site. The activity log records which staff member or member did what, and from which IP address.

== Screenshots ==

1. Get started: choose the kind of organisation closest to yours, and try it with sample members if you like.
2. The member list with status filters, your own columns and bulk actions.
3. A member's record: fields, membership, login and activity.
4. A corporate member with staff logins and a primary contact.
5. The member portal: status, a renewal reminder and the amount due with your payment instructions.
6. The member portal: certificates to download.
7. Fields: set up the details you keep, here an IC number with the MyKad check.
8. CSV import: columns are matched automatically, also when the headings are in Malay.
9. The import check shows what would be added and which rows have problems, before anything is saved.
10. Settings: how members log in, their first password, and the member portal.

== Changelog ==

= 0.1.0 =
* First release: member fields and types, member list and activity log, member logins with membership ID and first password from a field, member portal, private certificates with bulk ZIP upload, corporate members with staff logins, renewal reminders and emails, CSV import and export, encryption of sensitive fields, privacy tools, templates for five kinds of organisation, sample members, a "Start over" reset.
