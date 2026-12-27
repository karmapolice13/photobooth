# Performance audit

What makes the booth feel slow on a Windows Mini PC that runs both the browser and the PHP server. Written 2026-12-27 against `f878341`.

**Status: five of the six High items are fixed.** Items 1, 2, 3, 4, and 6 were fixed after this audit, so their line numbers, waits, and download sizes describe the state before. Item 5 and the Medium and Low items are open. Item 3 needs the same change in the `php.ini` of an existing Windows installation.

## How to read this

- **Measured** means an exact file size or count. **From code** means a fact read in the source. **Estimate** means a judgement.
- No running booth was timed. Every runtime timing is `To measure on target Windows Mini PC`. Impact ratings are estimates until then.
- Assumed setup: landscape screen, USB webcam, `preview.mode=device_cam`, `preview.camTakesPic=on`, all other settings at their defaults, no guest photos in the gallery.
- Production hardware: Windows Mini PC, Canon EOS 2000D as a webcam, and HiTi P525L. Added after this audit and still to measure there: the still picture check (`watchSleep` in `assets/js/preview.js`, four small pictures per second, off by default) and the 1200 × 1800 px print sheet (`PrintSheetUtility`).
- Not in the repository yet: an IndexedDB queue. It gets a budget only.
- Added after this audit: the service worker `sw.js`. It loads 0.5 MB in advance. With the start page files it used 1.6 MB in a Linux test.

## Start page payload

Measured from the real output of `index.php` and a built copy. Gzip is level 6. The Windows guide does not set up compression, so assume raw sizes there.

| Group | Files | Raw bytes | Gzip bytes |
| --- | ---: | ---: | ---: |
| HTML | 1 | 19,634 | 3,463 |
| CSS | 8 | 283,373 | 57,110 |
| JavaScript, including `api/settings.php` | 13 | 437,417 | 120,056 |
| Logo and background | 2 | 174,331 | 173,716 |
| Fonts (Dosis 400 and 700, Font Awesome solid) | 3 | 152,768 | 152,367 |
| Translations and sound list | 2 | 112,304 | 27,430 |
| **Total** | **29** | **1,179,827** | **534,142** |

The font list is inferred from the CSS. Icons and the manifest add up to 16,826 bytes. The largest files:

| File | Raw | Gzip | Note |
| --- | ---: | ---: | --- |
| `resources/img/brand/logo.png` | 174,184 | 173,589 | 858 x 534, shown at up to 30% of the screen width |
| Font Awesome `fa-solid-900.woff2` | 119,488 | 119,105 | Used by the default icons |
| `material-icons/css/material-icons.css` | 116,066 | 19,302 | Not used by the default booth page |
| `api/translations.php` | 111,669 | 27,294 | Also contains the admin texts |
| `resources/js/core.js` | 91,981 | 18,644 | Not minified |
| `resources/css/framework.css` | 59,189 | 10,258 | Not minified |

Render-blocking: eight stylesheets and jQuery in the head (`template/components/main.head.php:40-52`). The other scripts sit at the end of the body, but none is deferred.

## Critical path

| Step | What happens | Where |
| --- | --- | --- |
| 1. Launch | PHP builds the page with every gallery photo in it. The browser loads the CSS and 13 scripts. | `index.php:55`, `template/components/main.footer.php:7-19`, `index.php:104-107` |
| 2. Ready | Translations load, then the sound list, one after the other. | `assets/js/tools.js:286-293` |
| 3. Preview | A tap opens the webcam while the countdown is already running. | `assets/js/core.js:661`, `assets/js/preview.js:213` |
| 4. Countdown | 5 s for a photo or 3 s per collage shot, then 1 s of "cheese". | `assets/js/core.js:710-711` |
| 5. Capture | The frame goes to a canvas, the webcam closes, and the canvas becomes a base64 JPEG. | `assets/js/core.js:310-317`, `assets/js/core.js:827` |
| 6. Upload | PHP decodes the JPEG to check it, then saves it. | `api/capture.php:96`, `src/Utility/ImageUtility.php:60` |
| 7. Shutter | A 1 s animation plays. Processing has not started yet. | `assets/js/core.js:874-877` |
| 8. Processing | PHP applies filter, frame, and collage, writes a thumbnail, and saves the result. | `assets/js/core.js:1206-1217`, `api/applyEffects.php:100-287` |
| 9. Result | The browser loads the full-size JPEG and shows it over a blurred copy. | `assets/js/core.js:1604-1662`, `assets/sass/components/_stage.scss:60-90` |
| 10. Reset | After 90 s or the home button, the booth checks the server and reloads the whole page. | `assets/js/core.js:119-121`, `assets/js/tools.js:730-734` |

**Built-in waits** (from code, default settings):

- Photo: 1 s after the server has the picture, before processing starts.
- Four-shot collage: 40 s in total, which is 4 x (3 s countdown + 1 s cheese + 1 s shutter + 5 s showing the shot).
- 6 s of that comes after the last shot, before the collage is started (`assets/js/core.js:926-936`).

**PHP requests:** 5 for each reset (reachability check, page, settings, translations, sounds), 2 for each photo, and 5 for each four-shot collage.

## Bottlenecks

Ranked by expected effect. Each row names the agent that would make the fix.

### High

| # | Bottleneck | Evidence | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 1 | Guests wait for animations before processing starts | `assets/js/core.js:874-877` waits for two 500 ms animations. A continuous collage waits 5 s more after the last shot (`assets/js/core.js:924-936`). | Start `applyEffects.php` at once and play the animation meanwhile | `kiosk-pwa-imaging` |
| 2 | Every PHP request starts Git twice | `src/Service/ApplicationService.php:45-46` and `:56-57` run two `git` commands while `package.json:3` says `4.99.0`. That is 10 process starts per reset. Starting processes is slow on Windows. | Look up the version only where it is shown, or cache it | `kiosk-pwa-imaging` (file has no owner yet) |
| 3 | PHP recompiles the app on every request | OPcache is commented out in `resources/windows/php.ini:976` and `:1777`, and the Windows guide does not mention it. Measured: 212 to 237 PHP files, about 1.07 to 1.13 MB of source, per request. | Enable OPcache in the shipped file and the guide | `release-ci` (`php.ini` has no owner yet) |
| 4 | The countdown forces layout work on every frame | `assets/sass/components/_countdown.scss:29-38` animates `font-size` from `80vh` to 0 on outlined text, over the live video | Animate `transform: scale()` and `opacity` instead | `kiosk-pwa-imaging` |
| 5 | The webcam closes after every shot | `assets/js/core.js:317` stops the preview, and `assets/js/preview.js:448-457` stops the camera. The next photo must open it again. Collages reopen it early (`assets/js/core.js:920`), which hides part of the delay. | Hide the video but keep the stream open between shots and for a short time after | `camera-recovery`, with `kiosk-pwa-imaging` for `core.js` |
| 6 | Every reset downloads unchanged files again | `assets/js/tools.js:730-734` adds `refresh=1`. `index.php:18-19` then gives every asset a new address through `src/Service/AssetService.php:24-26`. Measured: 20 CSS and JS files, 707,731 bytes. The browser probably cannot reuse its compiled scripts either. | Use `refresh=1` only after an update or a manual refresh, not for guest resets | `kiosk-pwa-imaging` |

### Medium

| # | Bottleneck | Evidence | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 7 | Collages decode the same photos again and again | See [Image work](#image-work). Prepared copies are decoded even when nothing changes (`src/Collage.php:522-534`), then again when placed (`src/Collage.php:591-595`). | Keep the decoded photo, and skip the edit copy when nothing changes | `kiosk-pwa-imaging` |
| 8 | Photos are always saved again at quality 100 | Making the thumbnail sets `imageModified` (`src/Image.php:635`, `api/applyEffects.php:243`), so the quick copy at `api/applyEffects.php:284` is skipped even for an unchanged photo | Remember the flag before making the thumbnail | `queue-resilience` |
| 9 | Overlay frames are decoded and resized for every slot | With `take_frame=always`, `src/Image.php:1350-1351` calls `applyFrame`, which loads the PNG each time (`src/Image.php:798-803`). A 2x4 strip does this 8 times. | Cache the resized frame per size | `kiosk-pwa-imaging` |
| 10 | Encoding the photo blocks the page | `assets/js/core.js:827` uses synchronous `toDataURL`. Base64 and form encoding make the upload about 42% larger (calculated average). | `toBlob` with `FormData`, keeping the server's JPEG check | `kiosk-pwa-imaging`, `queue-resilience` |
| 11 | The result photo is painted three times, once with a 40px blur | `assets/sass/components/_stage.scss:29`, `:72-76`, and `:85`, all from the full-size file | Blur a small copy such as the thumbnail, and paint the photo once | `kiosk-pwa-imaging` |
| 12 | Collage shots are loaded twice | `assets/js/core.js:910` preloads one address, but `:908` shows another with `?filter=` added | Use the same address for both | `kiosk-pwa-imaging` |
| 13 | PHP requests from the booth wait for each other | `lib/boot.php:69` opens the session, and no app code calls `session_write_close()`. During a long request the reachability check waits too, and after 1 s the reconnecting screen appears (`assets/js/tools.js:267`). | Release the session once the CSRF check has passed | `queue-resilience` (`lib/boot.php` has no owner yet) |
| 14 | The start page grows with every photo | `template/components/gallery.images.php:15` prints all photos. Measured: 19,634 bytes with none, 98,419 with 200, 413,619 with 1,000. Tiles use full-size photos because `use_thumb` is off by default (`src/Configuration/Section/GalleryConfiguration.php:18`). | Load the gallery when it opens, and turn on thumbnails for kiosks | `kiosk-pwa-imaging` |
| 15 | FTP upload delays the result (only when FTP is on) | `api/applyEffects.php:298-300` uploads before it answers | Server outbox, already planned as step 5 | `queue-resilience` |

### Low

| # | Bottleneck | Evidence | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 16 | Unused files on the booth page | Two Material Icons stylesheets, 119,380 bytes (`template/components/main.head.php:42-43`). Socket.IO, 47,295 bytes, loads even with the buzzer off (`template/components/main.footer.php:11`). | Load them only where used | `kiosk-pwa-imaging` |
| 17 | App scripts and CSS are not minified | `gulpfile.mjs` has no minify step. A test run took the eight app scripts from 220,466 to 154,607 bytes and `framework.css` from 59,189 to 50,525. | Add a minify step | `release-ci` |
| 18 | Startup requests run one by one | `assets/js/tools.js:286-293`, never cached | Fetch both together, and send only the texts the booth needs | `kiosk-pwa-imaging` |
| 19 | The logo could be smaller | A lossless WebP is 117,902 bytes instead of 174,184, with identical pixels. The banner drops from 305,202 to 195,438, but the booth page does not load it. | Convert only if approved. `assets/sass/components/_logo.scss:37` matches the name `logo.png` and must change with it. | `release-ci` |
| 20 | Blur and blending over moving video | Filter menu blur (`assets/sass/components/_sidenav.scss:52`) and logo blending (`assets/sass/components/_logo.scss:38`). The logo matters only with `preview.asBackground`. | Measure first | `kiosk-pwa-imaging` |

## Image work

JPEG work on the server for each session, counted from code with default settings, no filter, and no flip:

| Session | Decodes | Encodes | Notes |
| --- | ---: | ---: | --- |
| One photo | 2 | 2 | Plus one frame PNG, because `picture.take_frame` is on |
| Four-shot collage, four slots | 13 | 3 | Two of the encodes are the same collage at quality 100 |
| Four-shot 2x4 strip, eight slots | 17 | 3 | The four photos are placed twice (`src/Collage.php:536-538`) |

- A preview flip adds one decode and one encode per shot (`src/PhotoboothCapture.php:81-102`). A filter or picture flip adds one encode per collage shot (`src/Collage.php:528-529`).
- The bundled 4-shot layouts are 1800 x 1200, 1200 x 1800, or 600 x 1800. One full layer in memory takes 4 bytes per pixel, so 1800 x 1200 needs 8,640,000 bytes.

## Memory over many sessions

From code. The full reload at each reset clears page memory, so a slow leak over many hours is unlikely. **Fixing item 6 must keep that reload.**

- Fine already: one camera stream at a time, result button handlers are replaced and not stacked, one reused capture canvas, and the only object URL is freed (`assets/js/selfie.js:30`).
- Fine already: the canvas uses the camera size (1280 x 720 by default), not the screen's pixel ratio. Windows display scaling does not make captures larger.
- Can grow: guests who keep pressing "new photo" never trigger a reset. Each result adds a gallery tile holding the full-size photo (`assets/js/core.js:1717-1720`).
- Can grow: the browser's disk cache takes up to 707,731 new bytes per reset, about 35 MB over 50 sessions (item 6).

## Target budgets

Proposed targets, not measurements. Current timings are all `To measure on target Windows Mini PC`.

| Metric | Target |
| --- | --- |
| Cold start: browser opens to start button usable | 3 s or less |
| Reset: reload to start button usable | 1.5 s or less |
| Tap to live preview | 1 s or less |
| Preview during the countdown | 30 FPS or the camera's rate, no task over 50 ms |
| Shutter to photo result | 2 s or less |
| Last collage shot to finished strip | 4 s or less |
| Shutter to encoded photo in the browser | 100 ms or less |
| Any single PHP request without image work | 100 ms or less |
| Start page payload | 850 KB raw or less, without guest photos |
| Page memory after 50 sessions | At most 10% above session 5, and 500 MB or less for the tab |
| Service worker pre-cache (built, 0.5 MB) | 1.5 MB or less, no guest photos, ignores `r=` |
| Queue write of one photo to IndexedDB (not built yet) | 100 ms or less, stored as a blob and not base64 |

## Profiling checklist

Use the real Mini PC, webcam, and screen, in the normal kiosk window. Note the Windows display scaling, camera resolution, PHP version, and booth commit.

1. **Prepare.** Close other apps. Set `dev.loglevel` to 1 so the console shows `Taking picture took` and `Processing ... took`. Open DevTools with F12.
2. **Cold start.** Restart Windows, open the booth, then record a reload in the Performance tab. Repeat three times and keep the middle value.
3. **Network.** Leave "Disable cache" off. Reset the booth twice. Count the files that are downloaded again and note the time of each `api/` request.
4. **PHP.** Open `api/csrf.php` ten times and note the middle time. Repeat with OPcache on, then with `git` calls removed on a test copy. This checks items 2 and 3.
5. **Preview.** Record one full countdown in the Performance tab. Turn on "Frame Rendering Stats" in the Rendering tab. Look for repeated Layout blocks and tasks over 50 ms.
6. **Camera.** Measure the time from the tap to the first video frame, for the first photo and for the next one.
7. **Shutter to result.** Record from the last countdown second to the result. Do this for a photo, a collage, and a collage with a frame.
8. **Memory.** Take a heap snapshot after session 5 and after session 50. Compare detached elements and the total. Do one run with resets, and one using only "new photo". Also note the tab's memory in the browser task manager.
9. **Large gallery.** Repeat step 2 with about 500 photos.
10. **Lighthouse.** Run a desktop Performance pass on the start page. Current versions have no PWA score, so check the manifest in the Application tab.

Save the traces and add the results here in a new table with the date and commit.

## Suggested order

1. Items 2 and 3. They speed up every request and carry little risk.
2. Items 1, 4, and 6. Guests notice these most, and the changes are small.
3. Item 5, with the camera recovery tests run again.
4. Items 7 to 9.
5. The rest, based on what the measurements show.
