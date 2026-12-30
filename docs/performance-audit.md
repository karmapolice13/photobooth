# Performance audit

What makes the booth feel slow on a Windows Mini PC that runs both the browser and the PHP server. Third audit, 2026-12-29: version 1.8.1 before its release, compared with 1.8.0 (`62b21f5`).

**Status: ready. No part of 1.8.1 was measurably slower than in 1.8.0.** The start page loads a third less, and each reset needs less than a third of the data. All times on the booth itself are still open.

## Result in short

| | 1.8.0 | 1.8.1 | |
| --- | ---: | ---: | --- |
| Start page, first load | 1,521,947 bytes | 1,040,170 bytes | 32% less |
| Requests of the first load | 33 | 30 | 3 fewer |
| Data from the server at each reset | 249,734 bytes | 75,895 bytes | 70% less |
| Texts for the page (`api/translations.php`) | 217,062 bytes | 43,474 bytes | 80% less |
| Texts and sounds ready | 86 ms | 44 ms | Loaded at the same time now |
| Reset until the start screen shows | 71 ms | 65 ms | Same |
| Last photo to the review | 556 ms | 554 ms | Same, mostly the wanted flash |
| Strip in PHP, default layout | 124 ms | 122 ms | Same |
| Script memory after 30 visits | 2.42 MB | 2.06 MB | Less, and it does not grow |
| Release ZIP | 42,869,345 bytes | 42,818,111 bytes | Same |

## How to read this

- **Measured here** means a Linux test machine with 4 processors, Apache with PHP 8.4.29 and OPcache in a container, headless Chromium 159 at 1920 x 1080, and an invented camera with small photos. Values are medians. Another job sometimes ran at the same time, so differences of a few milliseconds mean nothing.
- These times only compare two versions. Every time on the booth is `To measure on target Windows Mini PC`.
- Sizes are those of the files, without compression.
- **Setup:** four-photo strips (`1x4-02`), review, looks, staff panel, and browser printing on. Single photos and gallery off. Countdowns were set to one second.
- **Not measured this time:** moving screens, print sheets, QR download, events, old browsers, and anything with the Canon EOS 2000D, the HiTi P525L, or Windows. There is no IndexedDB queue in the booth, so there is nothing to check.

## Start page

| First load | 1.8.0 | 1.8.1 | Change |
| --- | ---: | ---: | ---: |
| HTML | 22,751 | 22,438 | -313 |
| CSS, 8 files, now 6 | 341,767 | 204,550 | -137,217 |
| JavaScript, 13 files, now 12 | 599,163 | 428,442 | -170,721 |
| Logo, background, scene | 178,503 | 178,503 | 0 |
| Fonts, 3 files | 152,780 | 152,780 | 0 |
| Settings, texts, sounds, and other data | 226,983 | 53,457 | -173,526 |
| **Total** | **1,521,947** | **1,040,170** | **-481,777** |

- **Reset:** the service worker or the browser answers everything except the page and the requests to `api/`. The server log shows this for both versions. The logo is not asked for again.
- **Loaded in advance by the service worker:** 6 files, 513,324 bytes, unchanged.
- **After a reset,** texts and sounds are ready 104 ms after the page starts to load, 144 ms before.

## Cost of the new parts

Measured here inside PHP. The first two rows are part of the work of a request, not a request of their own.

| Part | Time here | Where |
| --- | ---: | --- |
| One entry in the Activity Log | 0.01 ms, the same with a file of 1.9 MB | `src/Service/ActivityLogService.php:248` |
| Finding the changed settings for the entry | 0.27 ms | `src/Service/ConfigurationService.php:112` |
| Saving the settings, all of it | 3.1 ms, before 2.9 ms | `ConfigurationService::update()` |
| Free space of the disk, in the staff panel | below 0.01 ms, first time up to 0.4 ms | `src/Utility/DiskSpace.php` |
| Whole answer of the staff panel | 17 ms in both versions | `api/staff.php` |
| Privacy notice in the start page | 0.4 to 0.9 ms more, off by default | `template/components/start.privacy.php` |
| Showing a month with 16,166 entries in the Activity Log | 0.1 s and 19 MB of memory | `src/Service/ActivityLogService.php:175` |

- If two requests write to the log at the same moment, one waits at most about 0.1 s. Then its entry is lost, and the request goes on.
- **`api/stripMenu.php`, every 30 s on the waiting start page:** 19 ms in both versions and 259 bytes, or 276 bytes with the privacy notice. The smallest request of the booth takes 17 ms here, so almost all of it is starting the app. No new regular request was added.
- A slow or full disk on Windows is `To measure on target Windows Mini PC`.

## Memory

30 visits in a row with four photos each, after cleaning up the memory. In 1.8.1 each visit with a reset also opened and closed the privacy notice.

| | Visit 1 | Visit 5 | Visit 30 |
| --- | ---: | ---: | ---: |
| 1.8.0, reset after each visit | 2.48 MB | 2.47 MB | 2.42 MB |
| 1.8.1, reset after each visit | 2.12 MB | 2.06 MB | 2.06 MB |
| 1.8.1, nodes and listeners | 1062 / 63 | 1062 / 63 | 1062 / 63 |
| 1.8.0, **another strip** without a reset | 3.69 MB | 4.14 MB | 4.54 MB |
| 1.8.1, **another strip** without a reset | 3.35 MB | 3.78 MB | 4.20 MB |
| 1.8.1, nodes and listeners | 1145 / 99 | 1150 / 100 | 1150 / 100 |

- **No leak was found.** Without a reset, the memory stays at about 4.2 MB after visit 10.
- **Camera:** each page opened one stream and never a second one. None was open after a reset. Without a reset, the same stream is used again.
- Not measured: the memory of the whole browser, and a day with the real camera.

## Open items

The numbers continue those of the earlier audits. Impact is an estimate until the booth is measured.

| # | Impact | Problem | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 27 | Medium, high on a weak graphics chip | Every layer of an own screen is as large as the screen, also for one small star (`src/Service/ScreenDesignService.php:190-225`). In the second audit, without a graphics chip, six moving layers reached 19 pictures per second and needed 74 MB. | Measure first. Then cut each layer to the part that can be seen. `getSwingPoint()` (`:764`) already finds it. Until then, use at most three moving layers. | `admin-customizer` |
| 31 | Medium until measured | The small pictures of the 13 looks take 1.5 s of PHP work here (`api/looks.php`, `StripGifService::createLooks()`). This is the same in 1.8.0. It starts while guests check their photos, and the buttons work without the pictures. On a slow PC, guests may see the page without pictures first. **Half of it done in 1.10.0:** each photo is cut once for all looks (`Image::renderSlotFilters()`). 14 pictures of one photo took 382 ms before and 189 ms after, measured on the development machine. The pictures are the same. The rest is To measure on target Windows Mini PC. | Measure first. If it is slow, turn off looks that nobody uses. | `print-imaging-hw` |
| 32 | Low | **Done in 1.10.0:** PhotoSwipe loaded although the gallery is off: 90,204 bytes at the first load (`index.php:48`, `template/components/main.footer.php:18-21`) | None. It loads only while the gallery is on | `ui-theme-screens` |
| 28 | Low | Pictures of own screens are in `private/`, so the service worker does not keep them, and the browser asks for them again at a reset | Add a version to their address in `getCssUrl()` (`:227`), and let `sw.js` keep this folder | `queue-resilience`, `admin-customizer` |
| 30 | Low | With two or more strip designs, the start page loads the pictures of all designs of today (`assets/js/core.js:1213-1219`) | Fine up to about ten designs | `ui-theme-screens` |
| 7 | Low | The default layout copies each photo, and opens it twice (`src/Collage.php:514-541`). Strip designs do not. | Use the photos directly | `print-imaging-hw` |
| 23 | Low | An upright strip is turned by 90 degrees for the print and then back (`api/print.php:160-163`, `src/Utility/PrintSheetUtility.php:69-70`) | Turn it only when a frame, code, or text is added | `print-imaging-hw` |
| 10 | Low | `toDataURL` holds up the page and makes the upload larger (`assets/js/core.js:2775`) | `toBlob`, if the Mini PC needs more than 100 ms | `queue-resilience` |
| 24 | Low | The check for a sleeping camera reads a small picture back four times per second (`assets/js/preview.js:187`, `:210`) | Measure first | `camera-recovery` |
| 9, 14 | Off in the kiosk setup | With a frame on every photo, the frame is opened again for each one (`src/Image.php:958`). With the gallery on, the page has an entry for every photo (`template/components/gallery.images.php:15`). | Only needed if the booth uses them | `print-imaging-hw`, `ui-theme-screens` |
| 19 | Low | The logo (174,184 bytes) is the largest file of the first load, and the banner has 305,202 bytes. Lossless WebP files with the same pixels may be smaller. | Only if the owner approves | `release-ci` |
| 20 | Low | Blur over other pictures in the filter menu (`assets/sass/components/_sidenav.scss:52`) | Measure first | `ui-theme-screens` |

**PINs written by hand:** a PIN as plain text in `config/my.config.inc.php` makes every request slower, because it is hashed each time (`src/Service/ConfigurationService.php:360`). Saving the settings once solves it. The setup script writes no PIN.

### Done

- **16:** the Material Icons styles load only if a setting or own file uses them. Socket.IO was loaded on every booth, also without remote buttons. Now it loads only with remote buttons or a rotary knob.
- **17:** scripts and styles are smaller. `core.js` went from 202,006 to 135,989 bytes, `framework.css` from 117,583 to 99,903.
- **18:** the start page gets only the texts for guests, together with the sounds.
- **22:** the logo has a version in its address, so the browser keeps it.
- **26:** the release has no developer tools anymore (`scripts/pack-build.js`). This was done before 1.8.0.
- **29:** old records of the QR download are only cleaned up in the request of the outbox (`src/Service/OutboxService.php:216`), so no guest waits for it. This was solved before 1.8.0, too.
- Items 1 to 6, 8, 11 to 13, 15, and 21 were done before. Item 25 stays as it is.

## Target budgets

Targets, not measurements. All times on the booth are `To measure on target Windows Mini PC`.

| Metric | Target |
| --- | --- |
| Cold start: browser opens to start button usable | 3 s or less |
| Reset: reload to start button usable | 1.5 s or less |
| Tap to live preview | 1 s or less |
| Camera open to usable picture | 3 s or less |
| Preview during the countdown | 30 pictures per second or the camera's rate, no task over 50 ms |
| Moving start screen | 30 pictures per second or more |
| Shutter to encoded photo in the browser | 100 ms or less |
| Last photo to review | 1.5 s or less |
| Pictures on the page of the looks | 4 s or less after the last photo |
| Last tap before the strip to the finished strip | 4 s or less |
| Print tap to sheet sent to the printer | 3 s or less |
| Any PHP request without image work | 100 ms or less |
| Start page, first load (now 1,040,170 bytes) | 1,000,000 bytes or less. Item 32 is enough for it. |
| Start page, data at each reset (now 75,895 bytes) | 100,000 bytes or less |
| Artwork for one strip template | 500 KB or less |
| Pictures of an own screen | 3 MB or less in total, at most three moving layers until measured |
| Page memory after 50 visits | At most 10% above visit 10, and 500 MB or less for the tab |
| Service worker, loaded in advance (now 513,324 bytes) | 1.5 MB or less, no guest photos |
| Release ZIP (now 42.8 MB) | 50 MB or less |

## Checklist for the Mini PC

Use the real Mini PC, camera, and screen in the normal kiosk window. Write down the display scaling, camera resolution, PHP version, and booth version.

1. **Prepare.** Close other apps. Set `dev.loglevel` to 1. Open DevTools with F12.
2. **Cold start.** Restart Windows, open the booth, and record a reload in the Performance tab. Do it three times and keep the middle value.
3. **Network.** Leave "Disable cache" off. Reset twice. Only the page and requests to `api/` should come from the server.
4. **PHP.** Open `api/csrf.php` ten times and note the middle time. More than 100 ms points to OPcache, Windows Defender, or a PIN as plain text.
5. **Moving start screen.** Check in `chrome://gpu` that the graphics chip is used. Turn on "Frame Rendering Stats" in the Rendering tab. Note the pictures per second and the graphics load in the Task Manager for Halloween C, Christmas A, and an own screen with six moving layers. After 3 minutes without a touch, the load must drop.
6. **Camera.** Time the tap to the first camera picture with the EOS 2000D, ten times. Note the slowest, and if a countdown starts again. Compare the load with `preview.detect_sleep` on and off.
7. **Photos to strip.** Record from the last countdown to the result. Note the times of `api/looks.php` and `api/applyEffects.php`, once with a fast tap on **Looks good** and once with 10 s of waiting. Then time a print.
8. **QR download.** Repeat step 7 without internet and with a slow phone hotspot. The strip must come as fast as before.
9. **Settings and staff panel.** Save the settings and open the staff panel. Note both times, because Windows Defender may check each file.
10. **Memory.** Take a heap snapshot after visits 10 and 50, with retakes and the staff panel. Do one run with resets and one with **another strip**. Also note the tab in the task manager of the browser.
11. **Update.** Time **Update Booth** from start to end.
12. **Lighthouse.** Run a desktop Performance pass on the start page.

Add the results here in a new table with the date and version. Steps 5 and 7 come first, because items 27 and 31 depend on them.
