# Copy and schema audit

Check of all texts, settings, and guides of 1.8.1, before its release. Done on 2026-12-29 by reading the code and with small scripts. Findings of earlier audits are solved or listed under "Deferred".

## Findings

**All of them are solved** on the same day. Those that can mislead guests or staff come first. Lines are those of the time of the audit.

| # | Severity | Owner | Where | Problem | Fix |
| --- | --- | --- | --- | --- | --- |
| A1 | High | `queue-resilience`, `ui-theme-screens` | `api/deletePhoto.php:97`, notice in `resources/lang/en.json` (`privacy_delete`), `docs/faq/windows-booth.md:394` | The notice and the guide say that staff can delete the photos of a guest with **Delete**. But **Delete** moves the single photos to `data/tmp/deleted` while `picture.keep_original` is on, which is the default, and it does not touch the print sheets in `data/print`. Without **Photo Cleanup**, they stay. | In `api/deletePhoto.php`, leave out the third value of `new FileDelete()`, and add `FolderEnum::PRINT->absolute()` to `$paths`. Then correct "like other deleted photos" in `docs/faq/windows-booth.md:344`. |
| A2 | Medium | `admin-customizer` | `docs/faq/windows-booth.md:220`, `docs/workflow.md:441` | "No names of guests or hosts" is not always true: an entry shows the ID of a strip design or a booth screen, and the ID comes from its name, for example `anna-and-ben`. | Say so in the guide and the contract. |
| A3 | Medium | `admin-customizer` | `docs/faq/windows-booth.md:219` | "Who" follows the login of the browser. If somebody is still logged in on the booth, a photo that a guest deletes counts as **Admin** or **Staff**. If the admin login is off, changes of the owner count as **Not logged in**. | Add both to the guide. |
| A4 | Low | `admin-customizer` | `src/Service/ActivityLogService.php`, `getPageLabel()` | The switch **Animations** of **Booth Screens** appears as `ui.animations`. | Add `$name === 'ui.animations'` to the case of `ui.season`. |
| A5 | Low | `admin-customizer` | `docs/workflow.md:439`, `:440` | The list of entries leaves out booth screens, the print counter, and deleted days of the Daily Summary. | Add them. |
| A6 | Low | `release-ci`, `feature-benchmark` | `resources/windows/README.md:5`, `docs/feature-benchmark.md:12`, `:127` | They say that the updater was never tested on Windows. `docs/faq/windows-booth.md:457` says that **Update Booth** works on a laptop. | Use the same sentence in all three, after the owner confirms it. |
| A7 | Low | `ui-theme-screens` | `en.json`, `disk_very_low` | "The disk is full soon." is not correct English. | "The disk will soon be full. Then the booth cannot save new photos." |
| A8 | Low | `ui-theme-screens` | `en.json`, `disk_help` | "delete them here" stands in the staff panel, which cannot delete photos. | "then delete them on the booth." |
| A9 | Low | `ui-theme-screens` | `en.json`, `manual:frontpage:ui_privacy_text` | "if you use photos for your page only after asking" is hard to understand. The guide says it better. | "for example that you ask before you post a photo, or that you make backups" |
| A10 | Low | `admin-customizer` | `assets/js/admin/templates.js`, `photo_inside_text` | The hint "Turn on Sample photos" also shows while they are on. **Strip Designs** hides it then. | Show it only while `boxes.photos` is false. |
| A11 | Low | `release-ci` | `docs/syscall.md:3` | "for 1.8.0" | "for 1.8.1" |

**A1** was solved in the code: **Delete** removes the single photos, the printed sheets, and the kept copies, too. For **A6**, the owner used **Update Booth** on the laptop.

## Deferred

- Old keys in other languages.
- `docs/feature-benchmark.md` has claims about LumaBooth from search summaries, as it says itself. They were not checked again.

## Checked and fine

- **Activity log:** 24 whole months stay, a clock that jumped cannot empty it, and a reset keeps it. Values, PINs, file names, and addresses cannot get in. Every action has a text and a kind.
- **Privacy notice:** the days come from the cleanup only if the owner agreed and no event runs. The days of the code are those of new links, at most 7. Printing, FTP, and the line of the hosts are right. 60 seconds, 300 and 80 characters are the same in code, settings, and guides.
- **Disk:** 5 GB and 1 GB are the same in the code, the texts, and the guides. Guests never see the warning.
- **Texts:** `en.json` is sorted, every new key is used, and no direct call uses a missing key. `show_wiki` is gone everywhere.
- **Texts for guests:** no script of a page with `main.footer.php` needs a text that `ADMIN_GROUPS` leaves out. This includes the gallery, the slideshow, and the test pages.
- **Settings:** the three `ui.privacy_*` settings are in the configuration, the form, and the groups, with the same limits.
- **`docs/syscall.md`:** all endpoints are listed once, all named files exist, and the new rows for `activity.php`, `staff.php`, `translations.php`, and `data/activity` are true.
- **`sw.js`:** nothing in `PRECACHE` changed, so `VERSION` stays 2.
- **Links and anchors** in `docs/`, `.agents/docs/`, and `resources/windows/README.md` lead to a page or heading.
- **Public files:** no secrets, private data, model names, or unlicensed software in the changes. The logo and the artwork in `resources/img` did not change.

## Not checked

- PHPUnit did not run, because this tree has no `vendor/bin/phpunit`. The endpoints, files, links, and texts were compared with scripts.
- Nothing was tried in a browser, on Windows, with a camera, or with a printer.
- The menus of Windows in part 8 of the setup guide were read, not tried.
- Whether 1.8.0 is published on GitHub, as the changelog and the roadmap say.
