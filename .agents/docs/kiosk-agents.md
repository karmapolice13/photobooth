# Kiosk agent ground rules

Shared facts for the `queue-resilience`, `camera-recovery`, `ui-theme-screens`, `print-imaging-hw`, `admin-customizer`, `release-ci`, `feature-benchmark`, `perf-speed-audit`, and `copy-schema-audit` agents in `.claude/agents/`. Read this and [AGENTS.md](../../AGENTS.md) first. Where an agent file assumes something this page contradicts, this page wins.

[Booth workflow](../../docs/workflow.md) defines how the booth behaves in every step. Read it before each task, keep your change in line with it, and list every deviation in your handoff. Only the main session changes that page, after the owner agrees.

[System calls](../../docs/syscall.md) lists every endpoint, camera call, error reason, file, and Windows script. Look there before you add one, and add yours in the same change. `tests/Unit/SyscallReferenceTest.php` compares the list with the code.

## What this repository is

- A PHP 8.4 server app with a jQuery frontend. GitHub Pages can host the docs only, never the booth.
- Photos are filtered, framed, and composed into collages in PHP (`api/applyEffects.php`, `src/Image.php`, `src/Collage.php`). The browser canvas only grabs a frame (`assets/js/core.js`).
- The browser holds photo bytes only when `preview.camTakesPic` is on. DSLR and command captures happen on the server and cannot be taken while it is unreachable.
- There is no scanner. QR codes are generated only. Keep a `type` field in queue records, but do not build scanning unless asked.
- `sw.js` in the project root is the service worker, and `offline.html` is its waiting page. Pages always come from the server. Files in `resources/` and `node_modules/` are cached by path and `v=`. There is no IndexedDB code.
- Raise `VERSION` in `sw.js` after changing `PRECACHE`, `offline.html`, or the brand images in it. List new root files in `scripts/pack-build.js`.
- Before a test build or a release goes to the owner, run `npm run build:head`, pack the ZIP, and open all links of the unpacked ZIP with the Apache settings of the Windows booth: `node tests/smoke/links.cjs <address> <user> <password>` with `tests/smoke/apache-windows.conf`. The normal test server on Linux hides broken links.
- Edit `assets/js/` and `assets/sass/`. Never edit generated `resources/js/` or `resources/css/`.
- Build URLs from `environment.publicFolders` and `PathUtility::getPublicPath()` so subdirectory installs work.
- Camera access and service workers need HTTPS or `localhost`.

## Production hardware

Design and test for this booth. [Windows booth](../../docs/faq/windows-booth.md) has the setup, the open questions, and the test plan.

- **Computer:** Windows Mini PC in landscape, running the browser and the PHP server. Check layouts at 100%, 125%, and 150% display scaling.
- **Camera:** Canon EOS 2000D through EOS Webcam Utility (USB) or an HDMI capture card, used as a normal `getUserMedia` camera. It can sleep while the driver keeps sending a still picture, so a live track does not prove a live camera. `preview.detect_sleep` handles this.
- **Printer:** HiTi P525L, dye sublimation, 300 DPI, 4x6 inch paper, cut into two 2x6 inch strips by the driver.
- **Print sizes:** strip 600 x 1800 px, sheet 1200 x 1800 px with two identical strips. `PrintSheetUtility` is the only place that builds sheets.
- **Browser printing:** `photoboothTools.printSheet()` prints 4in x 6in pages without margins. `--kiosk-printing` skips the dialog and always uses the default printer.
- **QR links:** `QrLinkUtility` is the only place that builds photo links and Wi-Fi codes. The booth runs on `localhost`, so never put the browser's own address into a code. The Wi-Fi password must not be sent with the settings.
- None of this hardware is available here. Never report it as tested.

## File ownership

One owner per file. Send changes for another agent's file to its owner.

| Agent | Owns |
| --- | --- |
| `queue-resilience` | Service worker (`sw.js`, `offline.html`), IndexedDB queue and its module, server outbox (`api/outbox.php`, `src/Service/OutboxService.php`, `src/Service/RemoteStorageService.php`), `api/capture.php`, `api/applyEffects.php`, `api/applyVideoEffects.php`, `api/selfie.php`, `src/PhotoboothCapture.php`, `lib/boot.php`, `api/staff.php`, `src/Service/StaffAccessService.php`, `api/events.php`, `src/Service/EventService.php`, `api/usbCopy.php`, `src/Service/UsbCopyService.php`, `src/Utility/UsbDrives.php` |
| `camera-recovery` | `assets/js/preview.js`, camera modules, `src/Configuration/Section/PreviewConfiguration.php` |
| `ui-theme-screens` | `assets/sass/`, `template/` except `template/collage/`, `index.php`, `src/Utility/ThemeUtility.php`, `src/Utility/PrivacyNoticeUtility.php`, `src/Utility/DiskSpace.php`, `assets/js/admin/`, `assets/js/screensaver.js`, `assets/js/staffpanel.js`, `assets/js/adminshortcut.js`, `initialize` in `assets/js/tools.js`, `resources/img/site.webmanifest`, `lib/configsetup.inc.php`, `resources/lang/en.json` |
| `print-imaging-hw` | `template/collage/`, `src/Image.php`, `src/Collage.php`, `src/Service/StripDesignService.php`, `src/Service/StripDesignEditorService.php`, `src/Utility/StripTemplateUtility.php`, `src/Exception/StripDesignException.php`, `src/Utility/PrintSheetUtility.php`, `src/Service/PrintManagerService.php`, `src/Configuration/Section/PrintConfiguration.php`, `api/print.php`, `api/printDB.php`, `resources/windows/`, `src/Service/ApplicationService.php`, `api/checkVersion.php` |
| `admin-customizer` | The owner's pages with their scripts and styles: `admin/strips/`, `admin/screens/`, `admin/summary/`, `admin/activity/`, `admin/download/`, `admin/events/`, `assets/js/admin/` and `assets/sass/admin-*.scss` for these pages. Their endpoints `api/strips.php`, `api/activity.php` with `src/Service/ActivityLogService.php`, `api/screens.php`, `api/screenStyle.php`, `api/summary.php`, and `api/paper.php`, with `src/Service/SeasonLookService.php`, `src/Service/ScreenDesignService.php`, `src/Exception/ScreenDesignException.php`, `src/Service/DailySummaryService.php`, `src/Service/PaperCounterService.php`, and `src/Utility/DesignPackage.php`. `resources/strips/`, `assets/strips/`, `resources/screens/`, and `assets/screens/` |
| `release-ci` | `.github/workflows/`, `package.json`, `gulpfile.mjs`, lint config, shared test harness and smoke tests, `docs/` except the files below |
| `feature-benchmark` | `docs/feature-benchmark.md` |
| `perf-speed-audit` | `docs/performance-audit.md` |
| `copy-schema-audit` | `docs/copy-schema-audit.md` |

### Shared scripts

`assets/js/core.js` and `assets/js/tools.js` serve several agents. Each agent edits only its own parts, and never at the same time as another agent.

| Agent | Parts |
| --- | --- |
| `queue-resilience` | `sendOutbox`, capture IDs and retries (`captureId`, `retryTakePic`, `callTakePicApi`), `reloadPage`, `navigate`, reconnecting screen |
| `camera-recovery` | `api.camera`, `stopPreviewAndCaptureFromVideo`, calls to `photoboothPreview` |
| `ui-theme-screens` | Markup, labels, and button order of the countdown, review, and result screens, `api.stripMenu`, and `overlay`, `button`, `modal`, `confirm`, `askCopies`, `askPin` |
| `print-imaging-hw` | `printSheet`, `printImage` |

- Each agent writes regression tests for its own behavior changes. `release-ci` runs them in CI.
- Pass new admin fields and translation keys to `ui-theme-screens` in the handoff.

## Shared contracts

- Queue status: `queued` -> `uploading` -> `synced`, or `failed` once retries run out. A manual flush moves `failed` back to `queued`.
- The browser creates one `captureId` per shot. Retries reuse it, and the server returns the first result for a repeated ID.
- Delete a queued blob only after the server confirms it is stored.
- Never retry prints automatically.
- Strip designs are `private/strips/<id>/strip.json`, as defined in the booth workflow. `StripDesignService` is the only code that reads, checks, and translates them. The page sends a design ID, never a layout or a number of photos that the server trusts.
- `ui-theme-screens` owns the settings form, the shared look of all admin pages, and `assets/sass/season-*.scss`. `queue-resilience` owns the QR download behind `admin/download/`: `api/downloadStorage.php`, `api/downloadStatus.php`, and the `Download*` services.
- The QR download with mobile data follows its contract in the booth workflow. The server owns state and link, and pages only show them.
- FTP uploads and remote deletions go through `OutboxService`. Do not contact that server in a request that a guest waits for.
- `photoboothPreview.pausePreview()` hides the camera and keeps it open for 3 minutes. `stopPreview()` closes it. Ask `hasPicture()` right before each shot, because an open camera can still be asleep.
- `photobooth:camera` reports `status` (`idle`, `starting`, `live`, `failed`) and `error`. `api.camera` in `core.js` shows the messages.
- `applyEffects.php` returns the first result when the same request is repeated, so the browser may send it again after a lost answer.
- `FileLock::acquireForPhoto()` guards all files of one photo or collage. Long endpoints call `session_write_close()` after their session checks and must not write `$_SESSION` later.
- Endpoints that change or add photos call `checkCsrfOrFail()`. Those outside the photo flow also call `checkBoothAccessOrFail()`.
- Never cache API writes, admin or login pages, or guest photos in `Cache Storage`. `photoboothTools.reloadPage()` adds a changing `r=` parameter to every asset URL, so cache keys must ignore it.
- Never navigate or reload while the server is unreachable or unsynced items would be lost.

## Order of work

- **Wave 0:** the main session writes and locks `docs/workflow.md`. `feature-benchmark` and `perf-speed-audit` run read-only in parallel. The user confirms the scope before any code changes.
- **Wave 1:** `queue-resilience` and `camera-recovery` in parallel. Both must report `Status: Ready` with exact API contracts: function names, parameters, return values, events, and error states.
- **Wave 2:** `ui-theme-screens` first. `print-imaging-hw` starts once DOM IDs and hooks are locked, so screen changes cannot break the 1200 x 1800 px print.
- **Wave 2.5:** `copy-schema-audit` checks texts, settings, manifest fields, and docs. The owners fix what it finds, and the main session checks that it is solved.
- **Wave 3:** `admin-customizer` builds the owner's pages. `copy-schema-audit` and `perf-speed-audit` run again. Then `release-ci` checks the combined diff: builds, tests, Windows launcher docs, and merge readiness. It sends defects back to the owner and gives a go or no-go with the commands run and their exit codes.

Start runtime changes only after the user approves that step. Never push to `main` or `dev`.
