# Performance audit

What makes the booth feel slow on a Windows Mini PC that runs both the browser and the PHP server. Second audit, 2026-12-28, against `77190f7`, before the test build of 1.3.0. It is compared with version 1.2.0 (`6b8acbb`).

**Status: nothing has to be fixed before the test build.** Fix item 26 before the release if possible, because it halves the download. Look at own booth screens with many moving layers (item 27) on the real Mini PC before guests see them.

## Result in short

| | 1.2.0 | Now | |
| --- | ---: | ---: | --- |
| Last photo to review | 1,059 ms | 556 ms | Faster, the flash is 0.5 s shorter |
| Tap to the review of four photos, short test times | 15.3 s | 13.3 s | Faster for the same reason |
| Review to the start of the strip on the screen | 128 ms | 129 ms | Same |
| Strip in its final place | with the line above | 500 ms later | New animation. Buttons work at once. |
| Strip in PHP, default layout | 127 ms | 129 ms | Same |
| Wait for the QR download before the strip | - | none | Also without internet and with a storage that hangs |
| Start page, first load | 1,276,640 bytes | 1,364,922 bytes | 7% more |
| Release ZIP | 77.1 MB | 84.4 MB | 9% more |
| Work of the start page without guests | none | a glow and one small request every 30 s | More with moving screens, see [Idle start page](#idle-start-page) |

## How to read this

- **Measured here** means this test machine: Linux, 4 processors, Apache with PHP 8.4.29 and OPcache in a container, headless Chromium 159 at 1920 x 1080, an invented camera, and photos of 1280 x 720. Other work ran on the machine at the same time, so versions were measured in turns, and medians are given.
- These times are good for comparing two versions. They say nothing about the time on the booth. Every time on the booth is `To measure on target Windows Mini PC`.
- The test browser has no graphics chip. Animations are drawn by the processor, so their numbers are a worst case.
- **From code** means a fact read in the source. **Estimate** means a judgement. Impact ratings are estimates until the booth is measured.
- **Setup:** the settings of `resources/windows/setup-sulyaptala.ps1:97-121` with the staff panel. Four-photo strips (`1x4-02`), review screen, browser printing, single photos and gallery off. Countdown and pauses were shortened for the tests of whole visits.
- The Windows Mini PC, the Canon EOS 2000D, and the HiTi P525L were not available. There is no IndexedDB queue in the repository, so it was not checked.

## Start page and result page

Measured here, without compression. The Windows setup does not turn it on either.

| Start page, first load | 1.2.0 | Now | Change |
| --- | ---: | ---: | ---: |
| HTML | 18,858 | 19,305 | 447 |
| CSS, 8 files | 297,632 | 310,496 | 12,864 |
| JavaScript, 13 files | 505,501 | 546,369 | 40,868 |
| Logo and background | 174,331 | 174,331 | 0 |
| Fonts, 3 files | 152,780 | 152,780 | 0 |
| Settings, translations, sounds, outbox | 127,538 | 161,641 | 34,103 |
| **Total, 31 requests** | **1,276,640** | **1,364,922** | **88,282** |
| Elements in the page | 140 | 147 | 7 |

What grew: `api/translations.php` 33,971 bytes, `core.js` 25,998, `staffpanel.js` 14,593, and `framework.css` 12,864.

| Start page with | Requests | Bytes, first load |
| --- | ---: | ---: |
| A seasonal look of the app | 32 to 37 | 1,377,749 to 1,436,504 |
| The look Mistletoe and all six Christmas strips | 41 | 2,108,409 |
| An own screen with three pictures and six layers (about 1.3 MB of pictures) | 41 | 2,733,306 |

- **Later loads:** the service worker answers everything except the page and four requests to `api/`. Of these, the 152,134 bytes of translations are the largest. The logo is asked for again because its address has no version (item 22). The pictures of an own screen are also asked for at every reset, with short "not changed" answers (item 28).
- **Service worker:** 6 files and 513,324 bytes are loaded in advance, the same as in 1.2.0.
- **Start page after a reset:** the start screen is active after 52 ms in both versions here, 54 ms with a seasonal look and six strips, and 74 ms with the own screen.
- **Result page, first 5 seconds:** 3 requests and 168,893 bytes in 1.2.0. Now 7 requests and 174,778 bytes with a seasonal look and the QR download. The finished strip is almost all of it. The code itself has 5,088 bytes.
- **Tap to review:** 4 requests to the server in both versions, one for each photo, and each photo is loaded once.

## Times during a visit

Measured here in the browser. The time to the camera is that of an invented camera and says nothing about the Canon.

| Step | 1.2.0 | Now |
| --- | ---: | ---: |
| Tap to the first camera picture | 62 ms | 62 ms |
| The same with an own screen of six layers | - | 109 ms |
| Upload and check of a photo | 23 ms | 24 ms |
| Last photo to review | 1,059 ms | 556 ms |
| Tap in the review to the result page | 128 ms | 129 ms |
| Result page to the QR code | - | 517 ms |

- About 500 of the 556 ms to the review are the white flash (`assets/js/core.js:1406-1434`), which is wanted.
- The code for the download waits 500 ms on purpose, so it does not move while someone scans it (`assets/js/core.js:548-556`).
- Encoding the camera picture blocks the page for 4.6 ms here (item 10).
- During the countdown both versions draw 60 pictures per second. The start screen with its layers rests then.

### Strips in PHP

`api/applyEffects.php`, 14 strips each, in turns. Smallest and largest time in brackets.

| Strip | 1.2.0 | Now |
| --- | ---: | ---: |
| Default layout `1x4-02` | 127 ms (126 to 131) | 129 ms (127 to 131) |
| Own design with the Mistletoe picture | 135 ms (133 to 144) | 137 ms (135 to 140) |
| Seasonal design Mistletoe | - | 137 ms (135 to 141) |
| The same picture with a date | - | 138 ms (135 to 145) |
| Print sheet (`api/print.php`) | 107 ms (105 to 113) | 107 ms (106 to 111) |

A seasonal strip costs the same as an own design. The date adds about 1 ms, and the daily summary and paper counter cannot be seen in these times.

### QR download

The strip never waits for it. The page loads the strip and asks for the state side by side (`assets/js/core.js:2890-2891`), and `api/applyEffects.php:367` only writes two small files. Four visits each, tap in the review to the result page:

| Storage | Result page | PHP |
| --- | ---: | ---: |
| Turned off | 128 ms | 121 ms |
| Works | 129 ms | 120 ms |
| Answers with a wrong certificate | 128 ms | 120 ms |
| Needs 15 s for each file | 129 ms | 119 ms |
| Name cannot be found, no internet | 145 ms | 135 ms |

- The last row is one picture of the screen later. Its PHP times (114 to 136 ms) overlap with those of the others.
- While an upload hung until its limit of 20 s, 15 more strips took 131 ms (at most 134), and `api/downloadStatus.php` took 12 ms.
- On the result page, the state is asked for every 3 s until the upload is done. Without internet, this goes on while the page is open.
- With 2,000 records from the last days, each strip takes about 13 ms longer (item 29).

## Idle start page

There is one regular timer on the start page. The staff dot has none: it comes with the page and changes only in the staff panel. No request every 15 s was found.

| Request | How often | Time here |
| --- | --- | ---: |
| `api/stripMenu.php`: strips, look, and animations | Every 30 s (`assets/js/core.js:1109-1114`) | 13 ms, with an own screen 14 ms |
| `api/outbox.php` | Every 5 minutes, every 30 s while uploads wait (`assets/js/core.js:1098`) | 13 ms, with 300 waiting uploads 16 ms |

The smallest PHP request of the booth takes 13 ms here, so nearly all of this is starting the app. That is about 40 s of PHP work in 24 hours, calculated. New photos and strips do not wait for these requests.

### Moving screens

Measured here **without a graphics chip**, for 5 to 8 s each. "Graphics work" is the share of one processor. "Memory" is that of all picture layers, calculated from their size.

| Start page | Pictures per second | Graphics work | Memory |
| --- | ---: | ---: | ---: |
| 1.2.0 | nothing moves | 0% | - |
| Normal screens, only the glow of the button | 60 | 4% | 17 MB |
| Christmas A, B, C | 60 | 73%, 22%, 64% | 34, 18, 34 MB |
| Halloween A, B, C | 60, 60, 56 | 89%, 17%, 98% | 30, 18, 51 MB |
| Summer A, B, C | 60 | 69%, 45%, 72% | 33, 21, 33 MB |
| Own screen, pictures without layers | 60 | 4% | 9 MB |
| Own screen, 1 moving layer | 60 | 82% | 26 MB |
| Own screen, 2 moving layers | 45 | 98% | 35 MB |
| Own screen, 4 moving layers | 27 | 99% | 52 MB |
| Own screen, 6 moving layers | 19 | 99% | 74 MB |
| Any of them after 3 minutes without a touch | rests | 0% | the same |

- The page itself does almost nothing: under 1 ms of script and style work per second and no layout work in all cases.
- The pause after 3 minutes works. Mouse movements also wake the screen, so the mouse must lie still.
- How many layers the graphics chip of the Mini PC can move is `To measure on target Windows Mini PC`.

## Memory

Measured here after cleaning up the memory. 30 visits in a row with four photos each, a seasonal look, a strip design, and the QR download in the new version. "Again" is the button for another strip on the result page, without a reload.

| | Visit 1 | Visit 5 | Visit 30 |
| --- | ---: | ---: | ---: |
| 1.2.0, reset after each visit: script memory | 2.36 MB | 2.41 MB | 3.20 MB |
| Now, reset after each visit: script memory | 2.34 MB | 2.44 MB | 3.24 MB |
| Now, reset: nodes and listeners | 740 / 68 | 740 / 68 | 740 / 68 |
| Now, reset: memory of the tab process | 44 MB | 44 MB | 48 MB |
| 1.2.0, again without a reset: script memory | 3.67 MB | 4.03 MB | 10.77 MB |
| Now, again without a reset: script memory | 3.69 MB | 4.15 MB | 10.77 MB |
| Now, again: memory of the tab process | 46 MB | 49 MB | 66 MB |

- **No leak was found, and nothing got worse.** Elements in the page stayed at 148 with resets and 154 without.
- Most of the growth in the "again" rows comes from the measuring tool, which connected again after every five visits. Eight more visits with one connection added 0.07 MB of script memory and no listener.
- Keep the full reload at each reset. It also frees the pictures that the tab process keeps.
- A whole day with the real camera is `To measure on target Windows Mini PC`.

## Release package

Built here like a release, with the developer tools and the FAQ of 1.2.0. Sizes in the ZIP.

| Folder | 1.2.0 | Now |
| --- | ---: | ---: |
| `tools` (PHPStan, PHPUnit, and other developer tools) | 41,256,952 | 41,256,952 |
| `resources/img` | 9,234,405 | 9,836,200 |
| `resources/screens` (files for the download of the looks) | 0 | 4,245,518 |
| `resources/strips` | 0 | 1,990,037 |
| `resources/fonts` | 109,741 | 266,301 |
| `resources/js` and `resources/css` | 217,792 | 316,885 |
| Everything else | 23,055,419 | 23,155,364 |
| **ZIP file** | **77,144,063** | **84,379,055** |
| Files | 14,462 | 14,720 |

The seasonal screens and strips explain almost all of the growth. The largest part is old and not needed on a booth: `tools` has 5,187 of the 14,720 files.

## Bottlenecks

The numbers continue those of the first audit. Each row names the agent that would make the fix.

### New

| # | Impact | Problem | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 26 | Medium | The package has the developer tools: 41 of 84 MB and a third of the files (`scripts/pack-build.js:65`). Every update downloads, unpacks, and copies them, and Windows Defender may check each one. | Remove `archive.directory('tools')`. The ZIP then has about 43 MB. Only the `composer` scripts for developers use this folder. Run the updater test again. | `release-ci` |
| 27 | Medium, high on a weak graphics chip | Every layer of an own screen is as large as the screen, also when it only shows a small star (`src/Service/ScreenDesignService.php:679-714`). Six of them need 74 MB and, without a graphics chip, reach 19 pictures per second. | `getSwingPoint()` (`:722`) already finds what can be seen. Use it to cut the picture to this area, and keep its place in the name. Until then, tell staff on the Booth Screens page to use as few moving layers as possible. Measure on the Mini PC first. | `admin-customizer` |
| 28 | Low | Pictures of own screens are in `private/`, so the service worker does not keep them, and up to nine requests are made at every reset. | Nothing now. Later, add a version to their address in `getCssUrl()` (`:207`) and let `sw.js` keep files in `private/screens/`. | `queue-resilience`, `admin-customizer` |
| 29 | Low | Every new strip looks at all records of the QR download and reads those older than a day (`src/Service/DownloadService.php:555-571`), while the guest waits. With 2,000 records it takes 13 ms here, on Windows probably more. | Do it in `api/outbox.php`, or only read files that are older than 8 days | `queue-resilience` |
| 30 | Low | The start page loads the pictures of all strip designs of today, about 110,000 bytes each (`assets/js/core.js:697-703`) | Fine up to about ten designs. More only costs the first load. | `ui-theme-screens` |

### Still open

| # | Impact | Problem | Suggested fix | Owner |
| ---: | --- | --- | --- | --- |
| 18 | Medium | `api/translations.php` sends 152,134 bytes at every reset, 29% more than in 1.2.0. By name, only 174 of 1,951 texts appear in the scripts and pages of the booth. Translations and sounds load one after the other (`assets/js/tools.js:291-300`). | Send only the texts of the booth, with a version in the address, and load both at the same time. Some names are put together in the code, so test every screen. | `ui-theme-screens` |
| 16 | Low | Two Material Icons styles, 119,380 bytes (`template/components/main.head.php:47-48`), and Socket.IO, 47,295 bytes (`template/components/main.footer.php:11`), load without being used | Load them only where used | `ui-theme-screens` |
| 17 | Low | Scripts and styles are not made smaller. `core.js` now has 155,734 bytes. | Add a minify step to `gulpfile.mjs` | `release-ci` |
| 7 | Low | The default layout copies and decodes each photo twice (`src/Collage.php:513-541`). Strip designs do not. | Use the photos directly there, too | `print-imaging-hw` |
| 23 | Low | The print sheet turns the strip by 90 degrees and back (`api/print.php:160-163`, `src/Utility/PrintSheetUtility.php:38-43`) | Turn it only when a frame, code, or text is added | `print-imaging-hw` |
| 10 | Low | `toDataURL` blocks the page and makes the upload larger (`assets/js/core.js:1747`) | `toBlob` with `FormData`, if the Mini PC needs more than 100 ms | `queue-resilience` |
| 22 | Low | The logo has no version in its address (`template/components/start.logo.php:8`) | Build it with `AssetService` | `ui-theme-screens` |
| 24 | Low | The check for a sleeping camera reads the picture back four times per second (`assets/js/preview.js:187`) | Measure first | `camera-recovery` |
| 9, 14 | Off in the kiosk setup | Frames are decoded for each photo with `take_frame=always` (`src/Image.php:1510-1511`). The page holds every photo of the gallery (`template/components/gallery.images.php:15`). | Keep the frame in memory. Load the gallery when it opens. | `print-imaging-hw`, `ui-theme-screens` |
| 19 | Low | The logo and the banner could be lossless WebP files with the same pixels | Only if approved | `release-ci` |
| 20 | Low | Blur over other pictures (`assets/sass/components/_sidenav.scss:52`) | Measure first | `ui-theme-screens` |

Item 25, a call of the outbox when nothing waits, stays as it is: it takes 13 ms every 5 minutes.

### Fixed

Items 1 to 6, 8, 11 to 13, 15, and 21. Since the first audit, the blurred copies behind the result are gone, each photo of a strip has one address, `api/print.php` no longer holds up other requests, and the flash changes only its opacity. The camera stays open between the photos (`photoboothPreview.pausePreview()`).

**PINs written by hand:** a PIN as plain text in `config/my.config.inc.php` made every request about 200 ms slower here, because it is hashed each time (`src/Service/ConfigurationService.php:335-353`). Saving the settings once in the admin panel solves it. The setup script writes no PIN.

## Target budgets

Targets, not measurements. Current times on the booth are all `To measure on target Windows Mini PC`.

| Metric | Target |
| --- | --- |
| Cold start: browser opens to start button usable | 3 s or less |
| Reset: reload to start button usable | 1.5 s or less |
| Tap to live preview | 1 s or less |
| Camera open to usable picture (`hasPicture`) | 3 s or less, so that no countdown starts again |
| Preview during the countdown | 30 pictures per second or the camera's rate, no task over 50 ms |
| Moving start screen | 30 pictures per second or more |
| Last photo to review | 1.5 s or less |
| Tap on the review screen to finished strip | 4 s or less |
| Wait for the QR download before the strip | None |
| Print tap to sheet sent to the printer | 3 s or less |
| Shutter to encoded photo in the browser | 100 ms or less |
| Any single PHP request without image work | 100 ms or less |
| Start page payload, normal screens (now 1,364,922 bytes) | 850 KB or less. Items 16 to 18 are the way there. |
| Artwork for one strip template | 500 KB or less |
| Pictures of an own screen | 3 MB or less in total, at most three moving layers until measured |
| Page memory after 50 visits | At most 10% above visit 5, and 500 MB or less for the tab |
| Service worker pre-cache (now 513,324 bytes) | 1.5 MB or less, no guest photos |
| Release ZIP (now 84.4 MB) | 50 MB or less |

## Profiling checklist

Use the real Mini PC, camera, and screen, in the normal kiosk window. Note the Windows display scaling, camera resolution, PHP version, and booth commit. Do steps 2 to 8 with 1.2.0 and the test build if there is time.

1. **Prepare.** Close other apps. Set `dev.loglevel` to 1 so the console shows `Taking picture took` and `Processing ... took`. Open DevTools with F12.
2. **Cold start.** Restart Windows, open the booth, then record a reload in the Performance tab. Repeat three times and keep the middle value.
3. **Network.** Leave "Disable cache" off. Reset the booth twice. Count the files that are downloaded again and note the time of each `api/` request.
4. **PHP.** Open `api/csrf.php` ten times and note the middle time. Check in `phpinfo()` that OPcache is on. More than 100 ms points to OPcache, Windows Defender, or a PIN as plain text.
5. **Moving start screen.** Check in `chrome://gpu` that the graphics chip is used. Turn on "Frame Rendering Stats" in the Rendering tab. Note the pictures per second and the graphics load in the Task Manager for Halloween C, Christmas A, and an own screen with six moving layers. Wait 3 minutes without touching anything and check that the load drops.
6. **Camera.** Measure the time from the tap to the first video picture with the EOS 2000D, for the first photo and a retake. Repeat ten times each and note the slowest. Note if a countdown starts again.
7. **Photos to strip.** Record from the last countdown second to the review, then from the tap on the review screen to the result. Do it with the default layout, a seasonal strip, and a strip with a date. Then time a print from the tap to the print job.
8. **QR download.** Repeat step 7 with the internet cable pulled out and with a slow phone hotspot. The strip must come as fast as before.
9. **Memory.** Take a heap snapshot after visit 5 and after visit 50. Include some retakes and staff panel visits. Do one run with resets, and one using only the button for another strip. Also note the tab in the browser task manager.
10. **Update.** Time **Update Booth** from start to end, with and without item 26.
11. **Lighthouse.** Run a desktop Performance pass on the start page.

Save the traces and add the results here in a new table with the date and commit.

## Suggested order

1. Item 26 before the release. It is one line and a new test of the updater.
2. Steps 5 to 8 of the checklist with the test build on the Mini PC.
3. Item 27, sooner if step 5 shows fewer than 30 pictures per second.
4. Items 18, 16, 17, and 22 together, for a smaller start page.
5. Items 29, 7, and 23, then the rest, based on the measurements.
