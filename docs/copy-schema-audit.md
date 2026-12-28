# Copy and schema audit

Texts, settings, and guides compared with the code. First audit, 2026-12-28, at `ff23726`. Everything since `v1.2.0` (`6b8acbb`) was checked in depth, the rest of the project more lightly.

Each group starts with what misleads guests or staff most. Every row was checked in the code of that commit, so line numbers can move later. Work that was still in progress is left out: animations, and the new look and search of the admin panel.

| Owner | Findings |
| --- | ---: |
| `ui-theme-screens` | 17 |
| `release-ci` | 15 |
| main session | 11 |
| `print-imaging-hw` | 2 |
| `perf-speed-audit` | 1 |
| `feature-benchmark` | 1 |

## ui-theme-screens

All rows are in `resources/lang/en.json` unless another file is named.

| # | File, line, key | Current text | Required update |
| ---: | --- | --- | --- |
| U1 | `:64` `collage_idle_warning`, `:34` `busyCollage` | Guests read "continue your collage" and "Processing collage ..." (`assets/js/core.js:191`, `:2097`) | Say "strip" when the booth makes strips, as on the other guest screens |
| U2 | `:716` `manual:reset:reset_remove_config` | "Deletes all settings of this booth" | The reset removes `config/my.config.inc.php` only. Say that the QR Download keys, strip designs and their dates, the paper counter, and the daily summary stay |
| U3 | `:717` `manual:reset:reset_remove_media` | Says nothing about strips online | Add: strips that are already online stay there until their last day. Uploads that still wait are canceled. Also correct "videos gets removed" to "videos are removed" |
| U4 | `admin/upload/index.php:109` `invalid_session` | The key does not exist, so the page shows `invalid_session` | Add it, for example "The page was open too long. Load it again and try once more." |
| U5 | `:362` `manual:authentication:login_staff_panel` | Names only the hidden corner, and four tasks | Add the small lock on the start page and the paper counter |
| U6 | `:690` `manual:qr:qr_enabled` | "the button stays hidden while the address works only on this computer" | Add that with **QR Download** on, the code for the internet appears next to the strip without this address (`assets/js/core.js`, `api.onlineDownload`) |
| U7 | `:561` `manual:general:local_timezone` | "for example in the print list and in photo names" | Add the date on the strip, the day when seasonal designs and looks change, and the days of the daily summary |
| U8 | `:386` `manual:collage:collage_layout`, `:420` `manual:collage:strip_designs` | "while no strip design is on", "As soon as one design is on" | A design can be on and still wait for its dates. Say "while no strip design is on for today" |
| U9 | `:572` `manual:general:theme_manager`, `:747` `manual:theme_title` | "for example the look for Christmas" | Seasonal looks now have their own page, Booth Screens. Use another example, such as a wedding |
| U10 | `:1706` `summary:error_server` | "look at the log in the admin panel" | "in the debug panel", as in `strips:error_server` (`:1465`) and `qr_download:reason_booth` (`:1076`) |
| U11 | `:1460` `strips:error_picture_damaged`, `:1461` `strips:error_picture_missing` | "Import it again" | The buttons say "Upload picture or design" and "Use another picture". Say "Upload it again" |
| U12 | Login: `qr_download:login_title` `:1061`, `strips:error_login_title` `:1453`, `screens:login_title` `:1218`, `summary:login_title` `:1714`, `strips:login` `:1519`, `screens:login` `:1216`, `summary:login` `:1712` | Two titles ("You are logged out", "Please log in again") and three buttons ("Open login", "Log in", "Open the login") for one situation | One title and one button for all four pages |
| U13 | `:1212` `screens:error_title`, `:1243` `screens:use` | "This did not work", "Use this screen" | "That did not work" as on the other pages, and "Use this look", because the page calls it a look |
| U14 | `:117` `collage:strip_designs`, `:1804` `userinterface:booth_screens` | "Strip designs", "Booth screens" | The pages are called "Strip Designs" and "Booth Screens" (`:1656`, `:1242`) |
| U15 | "start screen" and "start page", for example `:320`, `:497`, `:1199`, `:1322` | Both names for the same page | Use "start page" everywhere, as all new texts do |
| U16 | `:1721` `summary:retakes` | "Retakes" counts single photos, but the guest button "Retake" (`:1193`) starts a whole new strip | "Photos taken again" |
| U17 | Unused texts and settings, listed [below](#unused-texts-and-settings) | Not shown anywhere | Remove, or keep on purpose |

### Unused texts and settings

No use was found for these keys, neither written out nor built from parts:

- `adminpanel_back`, `choose_background`, `choose_frame`, `download_zip`, `image_rotation`, `login_invalid`, `toggleFullscreen`, `ftp:missing_parameters`
- With their `manual:` texts: `collage:generator:portrait`, `collage:generator:rotate_after_creation`, `collage:generator:add_image`, `collage:generator:general_settings`, `collage:generator:text_settings`, `qr:qr_ecLevel`, `screensaver:screensaver_text_color`, `screensaver:screensaver_text_font`, `userinterface:background_admin`, `userinterface:colors_button_font`, `userinterface:colors_countdown`, `userinterface:colors_start_font`

Settings:

- `ui.rounded_corners` (`src/Configuration/Section/UiConfiguration.php:92`) has no field, and nothing reads it.
- `background.admin`, `screensaver.text_color`, and `screensaver.text_font` have no field but are still read, for old settings files. Keep them.
- All other settings and fields match. Every field has a label and a help text.

## release-ci

| # | File, line | Current text | Required update |
| ---: | --- | --- | --- |
| R1 | `faq/` (the offline FAQ in the release ZIP, `scripts/pack-build.js`) | Built from old docs. It still has the page `faq/faq/ai-themes/` and "AI Themes" in the menu, and lacks QR Download, seasonal designs, and the paper counter | Build it again before the release and remove old pages. `.github/workflows/build-faq.yml` runs only on `dev` |
| R2 | `docs/install/windows-kiosk-setup.md:349` | Only the hidden corner: "Nothing is visible in that corner" | Add the small lock on the start page |
| R3 | `docs/install/windows-kiosk-setup.md:351-359` | The table of buttons lacks the paper counter. "The panel cannot see paper" | Add **Paper**, and say that it counts sheets but cannot look into the printer |
| R4 | `docs/install/windows-kiosk-setup.md:309`, `:315`, `:409` | QR codes only through the Wi-Fi of the booth. "Without QR codes, skip steps 3 and 4" | Name QR Download with mobile data, which needs neither step. In Troubleshooting, separate the two kinds of code |
| R5 | `docs/faq/index.md:51`, `:53` | Staff panel without the small lock and the paper counter | Add both |
| R6 | `docs/faq/index.md:237`, `:238`, `:380`, `docs/faq/usb-sync.md:187` | `admin/debugpanel` | `admin/debug`. The old address does not exist |
| R7 | `docs/faq/index.md:223` | `phpinfo.php` | `test/phpinfo.php` |
| R8 | `README.md:54` | Offline FAQ at `localhost/manual/faq` | `localhost/faq` |
| R9 | `docs/faq/screensaver.md:33` | "**Slide change interval**: minutes between media switches" | The setting counts seconds: "Change interval (sec)" |
| R10 | `docs/faq/screensaver.md:3`, `:24`, `:26`, `:32`, `docs/faq/index.md:63` | "General → Screensaver", "Screensaver text", "Text backdrop color", "Timeout before screensaver" | Screensaver is its own section. The labels are "Text", "Text backdrop", and "Start after (min)" |
| R11 | `docs/faq/index.md:460` | "How do I use QR codes for downloads?" describes only the local address | Add QR Download with a link to `windows-booth.md` |
| R12 | `docs/faq/index.md:367` | Waiting uploads are explained for FTP only | QR Download uses the same list |
| R13 | `docs/faq/windows-booth.md:68` | "as soon as one design is on" | "as soon as one design is on for today", as in U8 |
| R14 | `docs/faq/index.md:202` | "Use stream from device cam as background" | "Use preview from device cam as background" |
| R15 | `docs/faq/custom-collage.md:351`, `README.md` | The date box has no sizes. The README never names the strip booth or its Windows setup | Add "at least 100 px wide, 24 to 200 px high". Link to `resources/windows/README.md` |

## Main session

| # | File, line | Current text | Required update |
| ---: | --- | --- | --- |
| M1 | `docs/workflow.md:204`, `:240`, `:250`, `:273` | "**Planned for 1.3.0.**" at QR download, seasons, date on the strip, and paper counter with daily summary | "Built". All four are in the code |
| M2 | `docs/workflow.md:294` | "**Planned for 1.3.0.**" for all design files | "Built" for the rules and strips. Only "Screens" (`:310`) is planned |
| M3 | `docs/workflow.md:114` | The staff panel "locks itself 10 minutes after the last action" | It closes after 2 minutes, the PIN prompt after 30 seconds (`assets/js/staffpanel.js:7-8`). 10 minutes is only the limit on the server. Add the paper counter |
| M4 | `docs/workflow.md:97` | The QR code "opens the photo over the local Wi-Fi" | With QR Download on, the code for the internet comes first. The local code is the fallback |
| M5 | `docs/workflow.md:278` | The paper counter covers "guests, automatic prints, and staff reprints" | Add test prints from Strip Designs |
| M6 | `docs/workflow.md:179` | "only the first one by `id` is used" | Only designs that are on for today count, and own designs come before seasonal ones |
| M7 | `docs/workflow.md:154-177` | The field table lacks `season` and `dates`, but says that unknown fields are refused | Add both rows with a link to their contracts |
| M8 | `docs/workflow.md:187-200` | The Strip Designs page imports only PNG or JPG | Add design files (ZIP), download, Replace picture, dates, and the seasonal part |
| M9 | `docs/roadmap-phases.md:9-10` | 1.2.0 "Being built", 1.3.0 "Approved, starts after 1.2.0" | 1.2.0 is released, 1.3.0 is being built |
| M10 | `.agents/docs/kiosk-agents.md:35-68` | No owner for `admin/screens/`, `api/screens.php`, and the services for looks, downloads, design files, the paper counter, and the summary | Add them to the table |
| M11 | `.claude/agents/feature-benchmark.md:32`, `:44` | "QR/email" handoff, and "AI themes" as a feature that the fork has | Remove both, they are gone since 1.2.0 |

## print-imaging-hw

| # | File, line | Current text | Required update |
| ---: | --- | --- | --- |
| P1 | `resources/windows/README.md:118`, `resources/windows/backup-booth.cmd` | The backup "copies photos, settings, and private files" | Add that the keys of QR Download are not in the backup, as `docs/faq/windows-booth.md:141` says |
| P2 | `resources/windows/README.md:39-50` | The table of changed folders lacks `C:\Apache24\photobooth-private` | Add it: keys of QR Download, made by the booth and not touched by updates |

## Other owners

| # | Owner | File, line | Required update |
| ---: | --- | --- | --- |
| O1 | `perf-speed-audit` | `docs/performance-audit.md:85` | Remove the sentence about chroma photos and `keying.show_all`. Both are gone |
| O2 | `feature-benchmark` | `docs/feature-benchmark.md:51`, `:65-67`, `:79`, `:189` | Date on the print is built, not missing. Add QR Download with mobile data and the paper counter |

## Checked and fine

- No text for AI, e-mail, Magic Greenscreen, or chroma is left in any language file.
- `strip.json`: `StripDesignService`, `strips.js`, and `custom-collage.md` use the same fields, apart from R15.
- Every reason that the QR download and the design files can report has a text.
- The other messages in `resources/windows/*.ps1` and `*.cmd` use the right names and paths.

## Not checked

- The app was not started, and nothing was tried on Windows, a phone, or a printer.
- Texts in languages other than English were searched only for removed features.
- Guides for Linux, Raspberry Pi, and gphoto2 were only searched for old names and paths.
