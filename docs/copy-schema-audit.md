# Copy and schema audit

Texts, settings, and guides compared with the code. Second audit, 2026-12-28, at `77190f7`, before the test build of 1.3.0. The first one was at `ff23726`.

| Result | Findings |
| --- | ---: |
| First audit: closed | 47 of 47, one with a small rest that is deferred |
| New, closed | 20 of 20 |
| New, deferred | 3 |

## First audit

Checked again in the current code.

| Findings | State | Note |
| --- | --- | --- |
| U1 to U16 | Closed | |
| U17 | Closed, rest deferred | The unused texts are gone from `en.json`, and `ui.rounded_corners` is removed. `login_invalid` is used again. Other languages still have some of the old keys. They are never shown, so they can go with the next translation update. |
| R1 | Closed | The release and package workflows build the offline FAQ fresh. The build was tried here with the same version and `--strict`, without a warning, and the old AI page is gone. The copy in the repository stays old until the next merge into `dev`. |
| R2 to R15 | Closed | |
| M1 to M11 | Closed | M10 got an addition for the new screen files, see N16 |
| P1, P2 | Closed | |
| O1, O2 | Closed | O2 had new lines that were out of date, see N17 |

## New findings

What misleads staff most comes first in each group. **All of them are closed.** Line numbers and problems are those of `77190f7`, before the fixes.

### ui-theme-screens and admin-customizer

| # | File, line | Problem | New text |
| ---: | --- | --- | --- |
| N1 | `assets/js/admin/search.js:57`, `:47`, `:69`, `:84` | The changelog says that the search finds the old names. "Open Photobooth files uploader", "Shutter animation", and "Start screen (title)" find nothing. "canva" does not find Strip Designs or Booth Screens, and "snow" finds nothing. | Line 57: add `snow canva own`. Line 47: add `canva`. Line 69: add `start screen`. Line 84: add `open photobooth`. New line: `['shutter animation circle flash', ['userinterface:ui_shutter_animation', 'userinterface:ui_shutter_cheese_img']],` |
| N2 | `resources/lang/en.json:1225` `screens:error_server` | "The choice could not be saved" also appears when an upload, a download, or saving a screen fails | "The booth has a problem. Please try again, or look at the log in the debug panel." |
| N3 | `en.json:1201` `screens:camera_behind` | Own screens are hidden then, too (`SeasonLookService::getLook()`) | "Seasonal looks and your own screens are not shown at the moment, because the camera picture is behind the start page. Turn off “Use preview from device cam as background” in the settings under Live preview." |
| N4 | `en.json:807` `manual:userinterface:ui_shutter_animation` | The flash also needs the switch **Animations** (`api.shutter.play` in `assets/js/core.js`) | "Shows a short, soft white flash when a photo was taken. It appears only while Animations is on, on the page Booth Screens." |
| N5 | `en.json:1193` `screens:animations_text` | Does not say that the flash goes off, too | Last sentence: "The booth is then the same without movement and without the white flash after a photo." |
| N6 | `en.json:746` `manual:userinterface:booth_screens` | Own screens and animations are missing | "Choose the look of the screens that guests see: the normal Sulyap Talâ screens, a look for Christmas, Halloween, or summer, or a screen of your own. You can also turn the animations on or off there." |
| N7 | `admin/helper/brand.php:8`, `:22` | A test build after 1.2.0 is named 1.2.1 by `git-tag-version`, so the admin panel says "Test build of 1.2.1", not 1.3.0. The comment names 1.3.0. | Comment: `"1.2.1-HEAD-SNAPSHOT.20261228031839855"`. Show only "Test build". The full version stays one tap away. |

### docs/changelog.md

The heading `## 4.x development` (`:12`) mixes 1.3.0, 1.2.0, and the original project.

| # | Line | Problem | New text |
| ---: | --- | --- | --- |
| N8 | `:12` | No heading for 1.3.0 or 1.2.0, so a shop owner cannot see what is new | Sections for 1.3.0 and 1.2.0 with their date, split by what the tags `v1.1.0` and `v1.2.0` contain. Everything older stays below. |
| N9 | `:105-109`, `:110`, `:113`, `:115` | They announce AI themes, an AI button, e-mail, keying backgrounds, chroma capture, and Rembg. Line 72 says that these are removed. | Keep them under `## 4.x development` with one sentence below the heading: "AI, e-mail, and green screen in this list were removed in 1.2.0." |
| N10 | `:33` | "The Sulyap Talâ logo and a short version are at the top." | "The Sulyap Talâ logo and the version number are at the top." |
| N11 | `:36` | "The search still finds the old names" is only true after N1. **Shutter animation** and "start screen" are not in the list of new names. | Before "The search": "**Shutter animation** is **Flash on the screen after each photo**, and the start screen is now called the start page everywhere." |
| N12 | `:44` | The license of a font says nothing to a shop owner | Remove the line |

Otherwise the entries for 1.3.0 are complete and agree with the code and with each other.

### docs/workflow.md (main session)

| # | Line | Problem | New text |
| ---: | --- | --- | --- |
| N13 | `:251` | The setting also takes own screens | "a setting has the values `off`, `auto`, one look (`christmas-a` to `summer-c`), or an own screen (`own:<id>`)." |
| N14 | `:67` | The page never mentions the flash or the animations | New step before it: "A short, soft white flash shows that the photo was taken (`ui.shutter_animation`)." Below the list of screens at `:251`: "**Animations:** `ui.animations` is on by default. It turns all movement of the guest screens and the flash on or off. Nothing waits for an animation, and nothing moves around the QR code while it is shown." |
| N15 | `:339`, `:343` | Rules of `ScreenDesignService` are missing | `layers`: add "A layer needs its own picture." Below the table: "`schemaVersion` is `1`. `season`, `pictures`, and `layers` are optional, everything else is required, and unknown fields are refused. A replaced or deleted screen stays in `private/screens/.deleted` for 30 days." |

### Other guides

| # | Owner | File, line | Problem | New text |
| ---: | --- | --- | --- | --- |
| N16 | main session | `.agents/docs/kiosk-agents.md:41` | No owner for the new files | Add to `admin-customizer`: `api/screenStyle.php`, `src/Service/ScreenDesignService.php`, `src/Exception/ScreenDesignException.php`, `resources/screens/`, `assets/screens/` |
| N17 | `feature-benchmark` | `docs/feature-benchmark.md:13`, `:68`, `:69`, `:93`, `:151` | Screens as files, animations, search, and the shared look are "Being built" | "Present" |
| N18 | `release-ci` | `docs/faq/windows-booth.md:119`, `:131` | The pages are at the top of the menu, not "below **Print**" or "below **QR Code**" | "**Daily Summary** at the top of the menu in the admin panel shows ..." and "In the admin panel, open **QR Download** at the top of the menu and follow the steps there." |
| N19 | `release-ci` | `docs/faq/windows-booth.md:214`, `:229`, `:231` | Own screens are hidden behind the camera, too. The page offers four logo versions. "sway" and "drift" are called "Swing" and "Float" there. | `:214`: "Seasonal looks and your own screens are not shown while ..." `:229`: "**The logo** in its original colors, in cream, in cream and gold, or in cream and orange for dark pictures, or no logo. Its shape always stays the same." `:231`: "They can twinkle, fall, swing, float, or move like waves." |
| N20 | `release-ci` | `docs/faq/windows-booth.md:256`, `docs/install/windows-kiosk-setup.md:16`, `:20`, `:198`, `:396` | Links go to the working branch `claude/festive-galileo-601v3q` and break when it is deleted | `dev` instead of the branch name. The links show the new state once 1.3.0 is merged. |

## Third check

On 2026-12-28, after the animation menu and the deletion of online strips after 3 days, the changed texts in `resources/lang/en.json`, `docs/faq/windows-booth.md`, and `docs/workflow.md` were compared. Nothing to change.

## Deferred

- **Old keys in other languages**, see U17.
- **`docs/performance-audit.md:56`, `:66`, `:68`** still count a shutter of 1 second. The flash takes half a second. `perf-speed-audit` runs again before the release and measures it.
- **"start screen" in older guides:** `docs/customizing/styles.md:27`, `:31`, `:33`, and `docs/faq/index.md:205`. The meaning is clear, so it can wait for the next change of these pages.

## Checked and fine

- `screen.json`: the service, `screens.js`, the nine files in `resources/screens/`, the contract, and the guide use the same fields, choices, sizes, and limits, apart from N15 and N19.
- Every message that `screens.js` can show has a text, some from Strip Designs.
- All targets in the word list of the search exist, and all "wifi", "copies", and "paper" examples find the right setting.
- All six passwords and PINs in the settings use the hidden field with the eye button.
- The flash takes 500 ms instead of 1000 ms, as the changelog says.
- Every other renamed setting has the same name in its field, in the help texts, and in the guides.

## Not checked

- The app was not started, and nothing was tried on Windows, a phone, or a printer.
- The search was tried with its own code and the English texts, not in the browser.
- The workflows were read, and only the FAQ step was run, without `pipx`.
- Texts in other languages were searched only for removed keys.
