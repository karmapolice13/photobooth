# Kiosk agent ground rules

Shared facts for the `queue-resilience`, `camera-recovery`, `kiosk-pwa-imaging`, `release-ci`, `feature-benchmark`, and `perf-speed-audit` agents in `.claude/agents/`. Read this and [AGENTS.md](../../AGENTS.md) first. Where an agent file assumes something this page contradicts, this page wins.

## What this repository is

- A PHP 8.4 server app with a jQuery frontend. GitHub Pages can host the docs only, never the booth.
- Photos are filtered, framed, and composed into collages in PHP (`api/applyEffects.php`, `src/Image.php`, `src/Collage.php`). The browser canvas only grabs a frame (`assets/js/core.js`) and does chroma keying (`assets/js/chromakeying.js`).
- The browser holds photo bytes only when `preview.camTakesPic` is on. DSLR and command captures happen on the server and cannot be taken while it is unreachable.
- There is no scanner. QR codes are generated only. Keep a `type` field in queue records, but do not build scanning unless asked.
- `sw.js` in the project root is the service worker, and `offline.html` is its waiting page. Pages always come from the server. Files in `resources/` and `node_modules/` are cached by path and `v=`. There is no IndexedDB code.
- Raise `VERSION` in `sw.js` after changing `PRECACHE`, `offline.html`, or the brand images in it. List new root files in `scripts/pack-build.js`.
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
| `queue-resilience` | Service worker (`sw.js`, `offline.html`), IndexedDB queue and its module, server outbox (`api/outbox.php`, `src/Service/OutboxService.php`, `src/Service/RemoteStorageService.php`, `src/Service/MailService.php`), `api/capture.php`, `api/applyEffects.php`, `api/applyVideoEffects.php`, `api/selfie.php`, `api/sendPic.php`, `src/PhotoboothCapture.php` |
| `camera-recovery` | `assets/js/preview.js`, camera modules, `src/Configuration/Section/PreviewConfiguration.php` |
| `kiosk-pwa-imaging` | `assets/js/core.js`, `assets/js/tools.js`, `assets/js/screensaver.js`, `assets/js/selfie.js`, `assets/js/chromakeying.js`, `assets/sass/`, `template/`, `index.php`, `resources/img/site.webmanifest`, `src/Image.php`, `src/Collage.php`, `src/Utility/PrintSheetUtility.php`, `src/Configuration/Section/PrintConfiguration.php`, `api/print.php`, `lib/configsetup.inc.php`, `resources/lang/en.json` |
| `release-ci` | `.github/workflows/`, `package.json`, `gulpfile.mjs`, lint config, shared test harness and smoke tests, `README.md`, `docs/` except the files below |
| `feature-benchmark` | `docs/feature-benchmark.md` |
| `perf-speed-audit` | `docs/performance-audit.md` |

- Each agent writes regression tests for its own behavior changes. `release-ci` runs them in CI.
- `core.js` calls the queue and camera modules. Those modules do not edit `core.js`.
- Pass new admin fields and translation keys to `kiosk-pwa-imaging` in the handoff.

## Shared contracts

- Queue status: `queued` -> `uploading` -> `synced`, or `failed` once retries run out. A manual flush moves `failed` back to `queued`.
- The browser creates one `captureId` per shot. Retries reuse it, and the server returns the first result for a repeated ID.
- Delete a queued blob only after the server confirms it is stored.
- Never retry prints automatically.
- FTP uploads, remote deletions, and guest e-mails go through `OutboxService`. Do not contact those servers in a request that a guest waits for.
- Never cache API writes, admin or login pages, or guest photos in `Cache Storage`. `photoboothTools.reloadPage()` adds a changing `r=` parameter to every asset URL, so cache keys must ignore it.
- Never navigate or reload while the server is unreachable or unsynced items would be lost.

## Order of work

1. Server safety: capture IDs, unique filenames, image validation, FTP failures that do not fail the photo.
2. Safe reset: reachability check before reload, reconnecting screen, idle timeout during a collage.
3. Camera recovery.
4. Browser queue and collage resume.
5. Server outbox for FTP and mail.
6. Service worker and manifest.
7. Kiosk and operator controls.
8. Docs and verification matrix.

Start runtime changes only after the user approves that step.
