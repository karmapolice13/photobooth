# Performance audit

What makes the booth feel slow on a Windows Mini PC that runs both the browser and the PHP server. First written 2026-12-27 against `f878341`, checked again the same day against `70743a6`.

**Status: no High item is open.** Items 1 to 6, 8, 13, and 15 are fixed. Line numbers of fixed items describe the state before. No timing has been measured on the booth yet.

## How to read this

- **Measured** means an exact file size or count. **From code** means a fact read in the source. **Calculated** means arithmetic on such facts. **Estimate** means a judgement.
- No running booth was timed. Every runtime timing is `To measure on target Windows Mini PC`. Impact ratings are estimates until then.
- **Default setup:** landscape screen, USB webcam, `preview.mode=device_cam`, `preview.camTakesPic=on`, all other settings at their defaults, no guest photos in the gallery.
- **Kiosk setup:** what `resources/windows/setup-sulyaptala.ps1:75-98` installs. Four-photo strips (`1x4-02`) with a review screen, printing in the browser, `preview.detect_sleep` on, single photos and gallery off.
- Production hardware: Windows Mini PC, Canon EOS 2000D as a webcam, and HiTi P525L. None of it was available for this audit.
- Not in the repository: an IndexedDB queue. It gets a budget only.

## Start page payload

Measured from the output of `index.php` and a built copy of the same code. Gzip is level 6. Neither the Windows guide nor the setup script turns on compression, so assume raw sizes there.

| Group | Files | Raw bytes | Gzip bytes |
| --- | ---: | ---: | ---: |
| HTML | 1 | 19,548 | 3,601 |
| CSS | 8 | 286,817 | 57,491 |
| JavaScript, including `api/settings.php` | 13 | 452,505 | 123,341 |
| Logo and background | 2 | 174,331 | 173,604 |
| Fonts (Dosis 400 and 700, Font Awesome solid) | 3 | 152,768 | 152,367 |
| Translations and sound list | 2 | 116,492 | 28,811 |
| **Total, default setup** | **29** | **1,202,461** | **539,215** |
| **Total, kiosk setup with staff panel** | **30** | **1,224,080** | **545,673** |

The total grew by 22,634 bytes since the first audit, mostly in `core.js` and `framework.css`. The staff panel adds `staffpanel.js` (23,690 bytes) when it is turned on. The font list is inferred from the CSS. Icons and the manifest add 16,878 bytes. The largest files:

| File | Raw | Gzip | Note |
| --- | ---: | ---: | --- |
| `resources/img/brand/logo.png` | 174,184 | 173,462 | 858 x 534, shown at up to 30% of the screen width |
| Font Awesome `fa-solid-900.woff2` | 119,488 | 119,105 | Used by the default icons |
| `material-icons/css/material-icons.css` | 116,066 | 19,284 | Not used by the default booth page |
| `api/translations.php` | 115,857 | 28,673 | Also contains the admin texts |
| `resources/js/core.js` | 103,410 | 21,092 | Not minified |
| `resources/css/framework.css` | 62,633 | 10,839 | Not minified |

Render-blocking: eight stylesheets and jQuery in the head (`template/components/main.head.php:40-53`). The other scripts sit at the end of the body, but none is deferred.

**Service worker:** `sw.js` (4,667 bytes) loads five files in advance, 496,527 bytes in total. 305,202 of them are the banner, which is the default screensaver picture. Pages and `api/` requests always go to the server, so the cache protects against outages but does not remove PHP work from a reset.

## Critical path

| Step | What happens | Where |
| --- | --- | --- |
| 1. Launch | PHP builds the page. With the gallery on, every photo is in it. The browser loads the CSS and 13 or 14 scripts. | `index.php:55`, `template/components/main.footer.php:7-19`, `index.php:111-119` |
| 2. Ready | Translations load, then the sound list, one after the other. | `assets/js/tools.js:284-293` |
| 3. Preview | A tap opens the webcam while the countdown is already running. | `assets/js/core.js:795`, `assets/js/preview.js:331` |
| 4. Countdown | 5 s for a photo or 3 s per collage shot, then 1 s of "cheese". | `assets/js/core.js:844-845` |
| 5. Capture | The frame goes to a canvas, the webcam closes, and the canvas becomes a base64 JPEG. | `assets/js/core.js:429-441`, `:961` |
| 6. Upload | PHP decodes the JPEG to check it, then saves it. | `api/capture.php:96`, `src/Utility/ImageUtility.php:50-68` |
| 7. Shutter | A 1 s animation plays. A photo or the last shot of a continuous collage is processed behind it. | `assets/js/core.js:1012-1018`, `:1325` |
| 8. Review (kiosk setup) | The guest sees all shots, can retake one, and taps to continue. After 20 s it continues by itself. | `assets/js/core.js:163-263`, `:1035-1041` |
| 9. Processing | PHP applies filter, frame, and collage, writes a thumbnail, and saves the result. | `assets/js/core.js:1355-1366`, `api/applyEffects.php:99-287` |
| 10. Result | The browser loads the full-size JPEG and shows it over a blurred copy. | `assets/js/core.js:1802-1816`, `assets/sass/components/_stage.scss:60-90` |
| 11. Print | PHP builds the 1200 x 1800 px sheet, and a hidden frame loads and prints it. | `api/print.php:123-223`, `assets/js/tools.js:864-895` |
| 12. Reset | After 90 s or the home button, the booth checks the server and reloads the whole page. | `assets/js/core.js:119-121`, `assets/js/tools.js:261-274` |

**Built-in waits** (from code):

- Photo: none before processing. The result appears after the 1 s animation at the earliest.
- Four-shot collage: 34 s until the last shot. That is 4 x (3 s countdown + 1 s cheese) and 3 x (1 s shutter + 5 s showing the shot). The 5 s is the setting `collage.continuous_time`.
- With the review screen, processing starts when the guest taps, or after `collage.review_time` (20 s).
- A retake takes 4 s plus the shutter, and then the review starts again.

**PHP requests:** 6 for each reset (reachability check, page, settings, translations, sounds, outbox), 3 for each photo, 6 for each four-shot collage, and 1 for each print.

## Bottlenecks

Ranked by expected effect. The numbers stay the same as in the first audit. Each row names the agent that would make the fix.

### Fixed

| # | Bottleneck | Now |
| ---: | --- | --- |
| 1 | Guests waited for animations before processing started | `processPic(result, shutter)` starts processing at once and only shows the result after the animation (`assets/js/core.js:1072-1075`, `:1175`, `:1370`) |
| 2 | Every PHP request started Git twice | Git runs only for a development version (`src/Service/ApplicationService.php:41-45`) |
| 3 | PHP recompiled the app on every request | OPcache is on in `resources/windows/php.ini:976` and `:1777`. The setup script installs this file. A booth set up by hand needs the same two lines. |
| 4 | The countdown forced layout work on every frame | Only `transform` and `opacity` are animated (`assets/sass/components/_countdown.scss:31-40`). The new countdown design must keep that. |
| 6 | Every reset downloaded unchanged files again | Only a manual reload adds `refresh=1` (`assets/js/tools.js:734-742`). Item 22 is what remains. |
| 15 | FTP upload delayed the result | Uploads go through the outbox (`api/applyEffects.php:302`). Chroma photos still upload at once when `keying.show_all` is off (`:298-300`). |

### High

| # | Bottleneck | Evidence | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 5 | **Fixed.** The webcam closed after every shot | `stopPreviewAndCaptureFromVideo` (`assets/js/core.js:429-441`) calls `stopPreview`, and `stopVideo` stops the camera (`assets/js/preview.js:500-518`). A strip opens the camera at least four times, and once more for each retake. | Hide the video but keep the stream open for the session. See [Keeping the camera open](#keeping-the-camera-open). | `camera-recovery` |

### Medium

| # | Bottleneck | Evidence | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 8 | **Fixed.** Results were always saved again at quality 100 | Making the thumbnail sets `imageModified` (`src/Image.php:635`, `api/applyEffects.php:242`), so the quick copy at `:283` is never used. Every strip is encoded twice in full size. | Remember the flag before making the thumbnail | `queue-resilience` |
| 7 | Collages decode the same photos again and again | See [Image work](#image-work). Copies are decoded even when nothing changes (`src/Collage.php:522-534`), then again when placed (`:591-595`). | Keep the decoded photo, and skip the edit copy when nothing changes | `print-imaging-hw` |
| 13 | **Fixed, except `api/print.php`.** PHP requests from the booth waited for each other | `lib/boot.php:69` opens the session, and only `api/outbox.php:13` releases it early. During a long request the reachability check waits too, and after 1 s the reconnecting screen appears (`assets/js/tools.js:267`). | Release the session in `api/capture.php` and `api/applyEffects.php` once the CSRF check has passed | `queue-resilience` |
| 10 | Encoding the photo blocks the page | `assets/js/core.js:961` uses synchronous `toDataURL`. Base64 and form encoding make the upload about 42% larger (calculated average). | `toBlob` with `FormData`, keeping the server's JPEG check | `queue-resilience` |
| 11 | The result photo is painted three times, once with a 40px blur | `assets/sass/components/_stage.scss:29`, `:68-79`, and `:81-90`, all from the full-size file | Solved by the planned cream background. See [Result screen redesign](#result-screen-redesign). | `ui-theme-screens` |
| 12 | Collage shots are loaded again under new addresses | `assets/js/core.js:1058` preloads one address, and `:1056` shows another. The review screen uses a third one, new each time it opens (`:171`, `:189`). | Use one address per shot, and change it only after a retake | `ui-theme-screens` |
| 23 | The print sheet is built only after the tap | `api/print.php:125-223` decodes the strip, turns it by 90 degrees, and `src/Utility/PrintSheetUtility.php:38-43` turns it back. Then it is saved at quality 100. | Turn the strip only when a frame, QR code, or text is added | `print-imaging-hw` |
| 9 | Overlay frames are decoded and resized for every slot | With `take_frame=always`, `src/Image.php:1350-1351` calls `applyFrame`, which loads the PNG each time (`:798-803`). A 2x4 strip does this 8 times. Off in the kiosk setup. | Cache the resized frame per size | `print-imaging-hw` |
| 14 | The start page grows with every photo | `template/components/gallery.images.php:15` prints all photos. Measured at `f878341`: 19,634 bytes with none, 98,419 with 200, 413,619 with 1,000. Tiles use full-size photos because `use_thumb` is off by default (`src/Configuration/Section/GalleryConfiguration.php:18`). Gallery off in the kiosk setup. | Load the gallery when it opens, and turn on thumbnails for kiosks | `ui-theme-screens` |

### Low

| # | Bottleneck | Evidence | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 21 | The shutter animation forces layout work | `assets/js/core.js:665-677` animates `width` and `paddingBottom` for 0.5 s, now while the server is processing | Animate `transform: scale()` | `ui-theme-screens` |
| 22 | Some files have no version in a release | `scripts/pack-build.js` leaves out `package-lock.json`, which `src/Asset/VersionStrategy/AutoVersionStrategy.php:58-60` needs. The nine `node_modules` files (427,169 bytes) and the logo then have no `v=`, so `sw.js` asks the network first. The browser's own cache may still answer. | Add `package-lock.json` to the package, and build the logo address with `AssetService` | `release-ci`, `ui-theme-screens` |
| 16 | Unused files on the booth page | Two Material Icons stylesheets, 119,380 bytes (`template/components/main.head.php:42-43`). Socket.IO, 47,295 bytes, loads even with the buzzer off (`template/components/main.footer.php:11`). | Load them only where used | `ui-theme-screens` |
| 17 | App scripts and CSS are not minified | `gulpfile.mjs` has no minify step. The nine app scripts have 263,181 bytes and `framework.css` 62,633. A test at `f878341` made the scripts about 30% and the CSS about 15% smaller. | Add a minify step | `release-ci` |
| 18 | Startup requests run one by one | `assets/js/tools.js:284-293`, never cached | Fetch both together, and send only the texts the booth needs | `ui-theme-screens` (function has no owner yet) |
| 24 | The sleeping camera check reads pictures back | `watchSleep` (`assets/js/preview.js:132-166`) draws and reads 160 x 90 px four times per second and allocates 57,600 bytes each time. Small, but it runs during the countdown. | Measure first. Make sure that the preview stays smooth. | `camera-recovery` |
| 25 | The outbox is called when there is nothing to send | `sendOutbox` runs after every page load and every result, and every 5 minutes (`assets/js/core.js:352-365`, `:1368`), also with FTP and e-mail off | Skip it when both are off and nothing is waiting | `queue-resilience` |
| 19 | The logo could be smaller | A lossless WebP is 117,902 bytes instead of 174,184, with identical pixels. The banner drops from 305,202 to 195,438. | Convert only if approved. `assets/sass/components/_logo.scss:37` matches the name `logo.png` and must change with it. | `release-ci` |
| 20 | Blur and blending over moving video | Filter menu blur (`assets/sass/components/_sidenav.scss:52`) and logo blending (`assets/sass/components/_logo.scss:38`). The logo matters only with `preview.asBackground`. | Measure first | `ui-theme-screens` |

## Keeping the camera open

**Built after this audit** as `photoboothPreview.pausePreview()`. The text below describes the state before.

This is item 5. How long EOS Webcam Utility needs to open the EOS 2000D is `To measure on target Windows Mini PC`.

**Why it matters more than the waiting time.** The countdown does not wait for the camera. A strip shot has 4 s from the tap to the picture. With `preview.detect_sleep`, the camera must also deliver two different samples, which takes at least 0.5 s. A camera that needs more than about 3.5 s (calculated) is not ready, so the booth waits and then **starts the whole countdown again** (`assets/js/core.js:851-856`). This affects the first shot and every retake. Shots 2 to 4 reopen the camera early (`:1068`) and have 5 s more.

**What stays slow.** Each reset reloads the page, which closes the camera. The first shot of every session still has to open it.

**What must be true to keep it open safely:**

1. **Hiding and stopping are separate.** `stopVideo` does both today. Between shots, hide the video and frames but leave the stream, its watchers, and `wanted` alone. Leaving the page, an error, or a time limit still stops it. One stream at most, as `tests/browser/camera-recovery.html` checks.
2. **Sleep checks start fresh when the video is shown again.** A hidden video is not checked (`isWatchable`, `assets/js/preview.js:97`), but the last sample is kept (`:139`, `:155`). A camera that fell asleep while hidden differs once from that old sample and counts as awake for 2 s. Clear the sample and `lastChangeAt` whenever the video is hidden. `hasPicture()` (`:300`) must then stay false until two new samples differ.
3. **`hasPicture()` is still asked right before each shot.** An open stream does not prove that the Canon is awake.
4. **The staff panel does not lose the camera.** It stops the camera on closing only if it was `idle` on opening (`assets/js/staffpanel.js:325`, `:339`). With a kept stream the state is `live`, so the panel leaves it open and the time limit must close it. The limit must not run out while `staffPanel.isOpen()` is true. "Restart camera" and the camera list must still open a new stream.
5. **The size matches.** Photos and collages can use different sizes (`getSize`, `assets/js/preview.js:199`). Reopen when they differ. The defaults are the same.
6. **Other camera setups do not change.** With `commands.preview_kill`, or without `camTakesPic`, another program may need the camera, so stop it as today.
7. **It ends.** Close it when the result screen resets, which the reload already does, or after a fixed time if `picture.time_to_live` is 0.

**Related gap, fixed since:** the staff panel shows the camera in its own small video while the main one is hidden. The checks for a sleeping or frozen camera do not run then, so the panel reports a sleeping Canon as working. Owner: `camera-recovery`.

## Result screen redesign

The new result screen has a plain cream background instead of the blurred photo (item 11). What that saves, from code:

- **One 40px blur.** `.stage--result::before` stretches the full-size photo over 110% of the screen and blurs it.
- **Two of three photo layers.** Only one picture of the strip is left to scale and paint. At 1920 x 1080, one full-screen layer takes 8,294,400 bytes, and the blurred one at least 10,036,224 (calculated).
- **Repainting.** Buttons, messages, and the filter menu no longer lie over a blurred layer.

It does **not** save download time, PHP work, or the first decoding of the photo. A strip of 600 x 1800 px needs 4,320,000 bytes decoded either way. The saved time is `To measure on target Windows Mini PC`.

To get the full saving, remove `::before` **and** the photo on `.stage--result` itself. It inherits `--stage-background-image` at `_stage.scss:29`, so removing only the blur still paints the photo twice. Showing the strip as one `<img>` does both. Avoid new `backdrop-filter` effects on this screen.

## Image work

JPEG work on the server for each session, counted from code with default settings, no filter, and no flip:

| Session | Decodes | Encodes | Notes |
| --- | ---: | ---: | --- |
| One photo | 2 | 2 | Plus one frame PNG, because `picture.take_frame` is on |
| Four-shot strip `1x4-02` (kiosk setup) | 13 | 3 | 4 uploads checked, 4 copies, 4 placed, 1 result. Two of the encodes are the same strip at quality 100. |
| Four-shot 2x4 strip, eight slots | 17 | 3 | The four photos are placed twice (`src/Collage.php:536-538`) |
| Each retake | 1 | 0 | The check of the new upload |
| Each print | 1 | 1 | Plus two turns by 90 degrees. Several copies use one sheet. |

- Items 7 and 8 would bring the kiosk strip to 9 or fewer decodes and 2 encodes.
- A preview flip adds one decode and one encode per shot (`src/PhotoboothCapture.php:81-104`). A filter or picture flip adds one encode per collage shot (`src/Collage.php:528-529`).
- The bundled 4-shot layouts are 1800 x 1200, 1200 x 1800, or 600 x 1800. One full layer in memory takes 4 bytes per pixel, so the print sheet needs 8,640,000 bytes.

## Memory over many sessions

From code. The full reload at each reset clears page memory, so a slow leak over many hours is unlikely. **Keep that reload.**

- Fine already: one camera stream at a time, result button handlers are replaced and not stacked, one reused capture canvas, and the only object URL is freed (`assets/js/selfie.js:30`).
- Fine already: the canvas uses the camera size (1280 x 720 by default), not the screen's pixel ratio. Windows display scaling does not make captures larger.
- Fine already, added since: the staff panel removes its listeners, video, and timer on closing. The review screen removes its photos and timer. Only one print frame exists at a time. The service worker keeps only the newest version of each file.
- Watch: the review screen shows all shots in full size, 3,686,400 bytes decoded for each 1280 x 720 photo (calculated).
- Can grow: guests who keep pressing "new photo" never trigger a reset. With the gallery on, each result adds a tile holding the full-size photo (`assets/js/core.js:1927-1982`).

## Target budgets

Proposed targets, not measurements. Current timings are all `To measure on target Windows Mini PC`.

| Metric | Target |
| --- | --- |
| Cold start: browser opens to start button usable | 3 s or less |
| Reset: reload to start button usable | 1.5 s or less |
| Tap to live preview | 1 s or less |
| Preview during the countdown | 30 FPS or the camera's rate, no task over 50 ms |
| Shutter to photo result | 2 s or less |
| Last collage shot, or tap on the review screen, to finished strip | 4 s or less |
| Print tap to sheet sent to the printer | 3 s or less |
| Camera open to usable picture (`hasPicture`) | 3 s or less, so that no countdown starts again |
| Shutter to encoded photo in the browser | 100 ms or less |
| Any single PHP request without image work | 100 ms or less |
| Start page payload | 850 KB raw or less, without guest photos |
| Artwork for one strip template | 500 KB or less for frame and background together, no larger than the printed size |
| Page memory after 50 sessions | At most 10% above session 5, and 500 MB or less for the tab |
| Service worker pre-cache (now 496,527 bytes) | 1.5 MB or less, no guest photos, ignores `r=` |
| Queue write of one photo to IndexedDB (not built yet) | 100 ms or less, stored as a blob and not base64 |

## Profiling checklist

Use the real Mini PC, webcam, and screen, in the normal kiosk window. Note the Windows display scaling, camera resolution, PHP version, and booth commit.

1. **Prepare.** Close other apps. Set `dev.loglevel` to 1 so the console shows `Taking picture took` and `Processing ... took`. Open DevTools with F12.
2. **Cold start.** Restart Windows, open the booth, then record a reload in the Performance tab. Repeat three times and keep the middle value.
3. **Network.** Leave "Disable cache" off. Reset the booth twice. Count the files that are downloaded again and note the time of each `api/` request.
4. **PHP.** Open `api/csrf.php` ten times and note the middle time. Check in `phpinfo()` that OPcache is on. This confirms items 2 and 3.
5. **Preview.** Record one full countdown in the Performance tab, once with `preview.detect_sleep` on and once with it off. Turn on "Frame Rendering Stats" in the Rendering tab. Look for repeated Layout blocks and tasks over 50 ms.
6. **Camera.** Measure the time from the tap to the first video frame with the EOS 2000D, for the first shot, the next shot, and a retake. Repeat ten times each and note the slowest. Note if a countdown starts again. This decides item 5.
7. **Shutter to result.** Record from the last countdown second to the result. For a strip, start at the tap on the review screen. Then time a print from the tap to the print job.
8. **Memory.** Take a heap snapshot after session 5 and after session 50. Include some retakes and staff panel visits. Compare detached elements and the total. Do one run with resets, and one using only "new photo". Also note the tab's memory in the browser task manager.
9. **Large gallery.** Repeat step 2 with about 500 photos.
10. **Lighthouse.** Run a desktop Performance pass on the start page. Current versions have no PWA score, so check the manifest in the Application tab.

Save the traces and add the results here in a new table with the date and commit.

## Suggested order

1. Measure the camera (step 6 of the checklist). Then item 5, with the camera recovery tests run again on the real Canon.
2. Item 11 with the result screen redesign, and items 12 and 21 while those screens are open.
3. Items 8 and 13. Both are small changes on the path of every strip.
4. Items 7 and 23, with the print tests run again.
5. Items 16, 17, and 22.
6. The rest, based on what the measurements show.
