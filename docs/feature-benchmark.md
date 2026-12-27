# Feature benchmark

What this fork needs to replace LumaBooth / dslrBooth on a Windows Mini PC, and what to build next. Updated 2026-12-27 against `70743a6`.

**Status: "Now" list approved by the owner on 2026-12-27.** The ranking is for a shop that sells photo strips only. "Next" and "Later" are not approved yet. The owner has since added guest flow and print features. The [roadmap](roadmap-phases.md) lists them and wins where the two differ.

## Summary

- **The features for a strip shop are built.** Four-photo strips, retake, doubled 4x6 sheets, a staff panel, and Windows setup scripts are in the code and need no internet.
- **The real booth is not tested yet.** The owner confirmed that the setup and one strip work on a Windows laptop with its own webcam. The Mini PC, the Canon EOS 2000D, and the HiTi P525L are still open.
- **Guest screens come next.** They mix fonts, use small buttons, and give every result button the same weight.
- **A failed print can go unnoticed.** When the browser prints, the booth cannot see empty paper or a switched off printer.
- **Updates take one double click.** **Update booth** downloads, checks, and installs a release, and the old version comes back if the new one fails. It is not tested on Windows yet and needs a first release.
- **QR on the guest's phone needs a real test.** The network address and the Wi-Fi code are built. A router and real phones are still needed.
- **Cloud features are optional.** Online galleries, SMS, and remote dashboards are not needed to run an event.
- **Cost:** LumaBooth for Windows is listed at $17 a month billed yearly (about $204 a year) or $49.99 month to month [1]. This fork has no licence fee. Printing, a router, and optional AI services still cost money.

## Names and method

- **LumaBooth for Windows** was called **dslrBooth** until version 8.0 in March 2026 [2]. It is the baseline, and "LumaBooth" below means this app.
- **LumaBooth for iPad, iPhone, and Mac** is a separate app with its own subscription [1]. **LumaShare** is a companion app for a sharing station [3].
- Fork scores come from reading the code. A setting counts only when code uses it. This review tested no booth, printer, or phone.
- "Setup" below means the settings that `resources/windows/setup-sulyaptala.ps1` writes for a new booth. Features that are off by default may be on there.
- The browser and the PHP server run on the same Mini PC, so "offline" means "no internet", not "no server".
- LumaBooth claims come from vendor pages **read through search summaries**. The pages could not be opened directly, and the product was not tested. **Not confirmed** means no source was found, not that the feature is absent.

## Feature matrix

### Capture and session

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| Countdown per mode | Yes [4] | **Present.** `api.countdown` in `assets/js/core.js`; separate times for photo, collage, video, and custom | Yes |
| USB webcam | Yes [5] | **Present.** `preview.mode=device_cam` with `preview.camTakesPic`, both set by the setup. Default size is 1280x720 (`PreviewConfiguration.php`). | Yes |
| Canon, Nikon, Sony | Yes, live control [5] | **Partial.** The Canon EOS 2000D is used as a webcam, untested (`docs/faq/windows-booth.md`). Direct control runs an outside command, digiCamControl by default (`CommandsConfiguration.php`). | Yes |
| Retake the latest shot | Yes [6] | **Present** for every photo (`api.collageReview` in `assets/js/core.js`, setting `collage.review`). Off by default, on in the setup | Yes |
| Retake any earlier shot | Not confirmed | **Present**, same screen | Yes |
| GIF and boomerang | Yes [5], [7] | **Partial.** `api/applyVideoEffects.php` needs ffmpeg and a video command. The Windows `take_video` command is empty. | Only with a custom command |
| Button labels guests understand | Not confirmed | **Partial.** The start button says "Collage", and review offers "Continue" and "Abort" (`resources/lang/en.json`) | Yes |
| Filters | Yes [4] | **Present.** 25 filters plus "plain" in `src/Enum/ImageFilterEnum.php` | Yes |
| Green screen | Yes [4] | **Present.** `chroma/`, `assets/js/chromakeying.js` | Yes |

### Layouts and print

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| Strip and collage templates | Editor and 820+ templates [2] | **Present.** JSON layouts in `template/collage/`, each with its own frame, background, and text (`Collage::renderCollage`) | Yes |
| Layout editor | Yes [8] | **Partial.** `admin/generator/index.php` saves one layout only (`Collage::EDITOR_LAYOUT_FILE`). More layouts are JSON files placed in `private/collage/layouts/`. | Yes |
| Two identical 2x6 strips on 4x6 | Prints 4x6 and 2x6 [5] | **Present.** `template/collage/community/1x4-02.json` makes one 600x1800 strip. `PrintSheetUtility::create` places it twice on a 1200x1800 sheet. Cutting is up to the printer driver. | Yes, untested on the HiTi |
| 300 DPI output | Not confirmed | **Present.** Print sheets are marked as 300 DPI (`PrintSheetUtility::DPI`). Each photo on `1x4-02` is about 522x360 px, so a 1280x720 camera picture is large enough. On a full 4x6 page it is enlarged. | Yes |
| Date on the print | Yes [9] | **Missing.** Text lines are fixed strings (`Image::applyText`) | - |
| Printer choice and print limit | Yes [4] | **Present.** `PrintManagerService`, `api/print.php` | Yes |
| Several copies | Yes, exact options not confirmed | **Present** in the browser (`photoboothTools.printSheet`). The setup allows 2 sheets, or 4 strips. The default Windows command only accepts a file name. | Yes, untested on a printer |
| Print without a dialog | Not confirmed | **Present.** `print.method=browser` with `--kiosk-printing` in `resources/windows/start-booth.cmd` | Yes, untested on the HiTi |
| Message when a print fails | Not confirmed | **Partial.** Server errors are shown as technical English text (`api/print.php`, `photoboothTools.printImage`). Browser printing does not notice printer errors and still counts the print. | Yes |
| Print an earlier photo again | Not confirmed | **Present.** The last eight photos in the staff panel, or `print.from_gallery` in `assets/js/photoswipe.js`. Both off by default | Yes |

### Sharing

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| QR over local Wi-Fi | Yes, in the Windows app and LumaShare [10] | **Present** (`qr.address`, `QrLinkUtility`), untested on real phones. Without an address the QR button still shows, with a note to ask the staff. See [QR without internet](#qr-without-internet). | Yes, with a router |
| QR to join the Wi-Fi | Yes, in LumaShare [11] | **Present** (`webserver.wifi_qr`), off by default, untested on real phones | Yes, with a router |
| Online gallery | Yes, fotoShare Cloud [1] | **Partial.** FTP upload to web space you already have (`RemoteStorageService`) | No |
| Email | Yes [12] | **Present.** `api/sendPic.php`, with your own SMTP account | Needs internet to send |
| Retry when internet returns | Yes for email and SMS; the Windows source is from 2014 [12] | **Present.** Server outbox for FTP and email (`src/Service/OutboxService.php`) | Yes, it waits |
| SMS | $10 a month extra [1] | **Missing** | No |

### Reliability and kiosk

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| Camera unplugged | Clearer message and no crash since 8.1.8 and 8.3; auto reconnect not confirmed [4] | **Present.** Named errors, frozen-picture check, and automatic retry in `assets/js/preview.js`. `preview.detect_sleep` pauses when a sleeping Canon sends a still picture; untested on the Canon | Yes |
| Camera picker | Not confirmed | **Present.** In the staff panel and on the test page `test/preview.php`, saved per browser | Yes |
| Idle attract screen | Start screen video [13] | **Present.** `assets/js/screensaver.js`: image, video, folder, or gallery | Yes |
| Return to start | Not confirmed | **Present.** `api.resetTimeOut` and `api.collageIdle` in `assets/js/core.js` | Yes |
| No lost or duplicate photos | Not confirmed | **Present.** One capture ID per shot (`CaptureResultService`) | Yes |
| PIN lock | Yes, with a delay after wrong tries [14] | **Partial.** Admin PIN in `login/index.php` and a separate staff PIN (`StaffAccessService`), both off by default. Leaving the kiosk browser with a keyboard is not covered. | Yes |
| Operator recovery menu | Not confirmed | **Present.** Staff panel: restart the camera, print again, send waiting items, reload (`assets/js/staffpanel.js`, `api/staff.php`). Off by default. It cannot show paper or printer errors. | Yes |
| Server stops for a moment | Not confirmed | **Present.** `sw.js` shows `offline.html`, then continues. Photos need the server. | Yes |
| Install and start on Windows | Not confirmed | **Present.** Scripts in `resources/windows/`. The setup worked on the owner's laptop, not yet on the Mini PC. | Yes, with the downloads in `bundle/` |
| Update | Not confirmed | **Present.** `setup-sulyaptala.ps1` downloads a release, compares its checksum, and restores the old version after a failure. Not tested on Windows yet. | Yes, with a ZIP in Downloads |
| Resume a half-finished collage | Not confirmed | **Missing.** A reload loses the unfinished strip | - |
| Copy photos to USB | Not confirmed | **Partial.** By hand with `resources/windows/backup-booth.cmd`. The automatic copy in `assets/js/sync-to-drive.js` stops on Windows. | Yes, by hand |

### Events and data

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| Look per event | Events with settings, synced online [2] | **Present.** Themes with export and import (`ThemeService`) | Yes |
| Photos separated per event | Yes [6] | **Missing.** One shared image folder, cleared by the reset in `api/admin.php` | - |
| Consent, disclaimer, survey | Yes [15] | **Missing.** There is only a notice for AI uploads | - |
| Automatic delete after N days | Not confirmed | **Missing.** Manual reset only | - |
| Counters | Sharing status in LumaShare [11] | **Partial.** Print count, file counts, and AI use | Yes |
| AI portraits | 20 free, then $0.10 each [1] | **Present.** Several paid services, or ComfyUI on your own hardware (`src/Ai/ComfyUiAdapter.php`) | Only with ComfyUI and a strong enough PC |

## QR without internet

Yes, it can work without internet. The photo page and the download come from the Mini PC, and `view.php` uses no outside files. It needs:

1. **A local network.** Use a small router or access point with no internet, with the Mini PC on it. Windows Mobile hotspot is risky here: users report that it will not start without an internet connection [16].
2. **A fixed address** for the Mini PC, such as `192.168.8.10`, reserved in the router.
3. **The network address in the admin panel** under **QR Code**. The booth itself stays on `http://localhost` for the camera. The panel warns when phones cannot open the code.
4. **A firewall rule** that lets the guest network reach the web server.
5. **FTP QR turned off** (`ftp.useForQr`), because that link needs the internet.

Guests must join the Wi-Fi first. Phones may warn about "no internet" or use mobile data instead. Test with an iPhone and an Android phone.

## Must-have parity and paid features

**Must have, offline and free**

- **Built:** capture, countdown, strips, retake, filters, frames, camera recovery, safe reset, idle screen, branding, doubled print sheets, staff panel, Windows setup, upload and email retry.
- **Works after manual setup:** QR that opens on phones without internet, the staff panel, and the admin login.
- **To verify on the real booth:** the Canon, printing, cutting, and copies on the HiTi.
- **To build:** clear guest screens, a clear message when no print comes out, and a safe one-click update.

**Paid or server-dependent**

| Feature | Free alternative | Decision |
| --- | --- | --- |
| fotoShare online gallery | Local QR. Optional FTP upload to web space you already have. | Replace |
| SMS and WhatsApp | QR or email | Skip |
| Event sync and web dashboard | Theme export and import | Replace |
| Template library | Own artwork with JSON layouts | Replace |
| Direct camera control | USB webcam, or digiCamControl for DSLR | Replace |
| AI portraits | ComfyUI on a suitable PC, or leave it off | Optional |
| LumaShare station | The booth gallery opened on a second device | Replace |

## Backlog

Effort: S is one small PR, M is one normal PR, L is several. Owners are listed in the [ground rules](https://github.com/karmapolice13/photobooth/blob/dev/.agents/docs/kiosk-agents.md). `release-ci` adds docs and tests for each item.

### Done

| Upgrade | Where |
| --- | --- |
| Retry queue for FTP and email | `src/Service/OutboxService.php`, `api/outbox.php` |
| Local QR and Wi-Fi code | `src/Utility/QrLinkUtility.php`, `api/qrcode.php` |
| 4x6 sheets, doubled strips, copies, printing without a dialog | `src/Utility/PrintSheetUtility.php`, `photoboothTools.printSheet` |
| Retake any photo of a strip | `api.collageReview` |
| Staff panel behind a PIN | `assets/js/staffpanel.js`, `api/staff.php` |
| Waiting page and cached program files | `sw.js`, `offline.html` |
| Windows setup, start, backup, and manual update | `resources/windows/` |

### Now

No item has a recurring fee, and the booth works offline with all of them. Only downloading an update (item 5) needs the internet.

| # | Upgrade | Impact | Effort | Owner |
| --- | --- | --- | --- | --- |
| 1 | Run the [test plan](#before-switching-a-live-event) on the Mini PC, Canon, and HiTi. It decides whether the booth can open. | High | S, no code | Booth owner. Print defects go to `print-imaging-hw`, camera defects to `camera-recovery`. |
| 2 | One booth font everywhere, and rounded pop-ups and PIN window with big buttons | Medium | M | `ui-theme-screens` |
| 3 | Clear guest screens, see below | High | M | `ui-theme-screens` |
| 4 | Clear message when a print fails, see below | High | S | `print-imaging-hw` for the cause, `ui-theme-screens` for the text |
| 5 | One-click updater, see below | Medium | L | `print-imaging-hw` for the updater, `ui-theme-screens` for the admin notice, `release-ci` for releases |

**Item 2, font.** Text without its own font falls back to a plain one. In `assets/sass/components/_reboot.scss`, `var(--font-family-default, --font-family)` names the second variable without `var()`. The booth font Dosis is already bundled (`assets/sass/fonts.scss`).

**Item 3, guest screens:**

- **Start:** a large "Tap to start" button under the logo. Today it says "Collage".
- **Countdown:** light text on a dark label, away from faces. Today one dark number fills 80% of the screen height (`_countdown.scss`).
- **Review:** a big "Looks good" and a smaller "Start over". Tapping a photo still retakes it.
- **Result:** calm cream background, larger strip, and a big "Print". "QR code", "Filter", and "New strip" are smaller, and "Delete" is set apart. Today all buttons share one row (`template/components/stage.results.php`).
- **QR code:** hide the button while phones cannot open the link (`config.qr.local_only`).

**Item 4, failed print.** The browser cannot tell whether paper came out, so the booth needs two messages:

- **The booth knows it failed:** replace the technical text with "Your strip was not printed. Please ask the staff." Keep the details in the log.
- **The booth cannot know:** after every print, show "No strip? Please ask the staff."

Staff then check the printer and print again from the staff panel. The guest text should not mention the PIN or the hidden corner. Never print again automatically.

**Item 5, updater.** Only staff start it, best after closing. It never runs by itself.

1. **Releases first.** This fork has none yet. `.github/workflows/release.yml` publishes a ZIP for each `v*.*.*` tag. It still needs a checksum file and the real version number: `package.json` holds the placeholder `4.99.0`.
2. **Notice in the admin panel** when this fork has a newer release. Today's check asks the original project, whose version would replace the booth's own features. Without internet it must stay silent and must not slow the panel.
3. **"Update Booth" on the desktop** downloads the release, compares the checksum, and backs up `config` and `private`.
4. **A way back.** It also keeps the old program files, checks that the booth answers, and restores the previous version and settings if it does not.

A failed or stopped download must leave the booth unchanged. Photos are never touched.

### Next

| # | Upgrade | Impact | Effort | Owner |
| --- | --- | --- | --- | --- |
| 6 | Printer state and stuck jobs from the Windows print queue in the staff panel. Needs the HiTi, because it is not known what its driver reports. | High | M | `print-imaging-hw`, `ui-theme-screens` |
| 7 | Date and event placeholders in the strip text | Medium | S | `print-imaging-hw` |
| 8 | Automatic photo backup to USB. A backup by hand exists. | Medium | M | `print-imaging-hw` |
| 9 | Optional delete after N days, never touching unsent items | Medium | M | `queue-resilience` |
| 10 | Optional consent notice before the first capture. Until then, a printed sign at the booth is free. | Medium | S | `ui-theme-screens` |
| 11 | Resume a strip after a crash or restart | Medium | M | `queue-resilience` |

### Later

| # | Upgrade | Impact | Effort | Owner |
| --- | --- | --- | --- | --- |
| 12 | Save several named layouts in the editor. A shop with one strip layout does not need it yet. | Low | M | `print-imaging-hw` |
| 13 | Separate photos and counts per event | Low | M | `queue-resilience`, `ui-theme-screens` |
| 14 | GIF and boomerang from the webcam | Low | L | `camera-recovery`, `ui-theme-screens` |
| 15 | Browser photo queue. Browser and server share one PC, so it helps less than on a tablet. | Low | L | `queue-resilience` |
| 16 | Share button on `view.php`. It needs HTTPS [17], so it will not work on a plain local network. | Low | S | `ui-theme-screens` |

## Skip for now

| Feature | Reason |
| --- | --- |
| SMS and WhatsApp | Needs the internet, and SMS needs a paid gateway. Both store phone numbers. |
| 360 and slow motion | Needs special hardware |
| Surveys | Extra guest data to protect, with no request for it |
| Card payments, cloud dashboard | Need the internet and an outside service |
| Direct posting to social networks | Needs app approval and guest logins |
| Seasonal strip artwork | Cancelled for now; the template format already supports it |

## Before switching a live event

For the Canon EOS 2000D and HiTi P525L, also run the [Windows booth test plan](faq/windows-booth.md#test-plan).

Run this on the real Mini PC with the internet unplugged. Keep a second way to take photos until it all passes.

- [ ] **Camera:** open the booth on `http://localhost`, allow the camera permanently, and pick it on the preview test page. 1280x720 is enough for strips.
- [ ] **Camera recovery:** unplug it during a countdown and during a collage. The booth must continue by itself.
- [ ] **Printer:** make it the default printer in Windows, then print one strip. Check that both halves match, the cut is in the middle, and the colours are right.
- [ ] **Copies:** print two copies. Two sheets and four strips must come out, with no dialog.
- [ ] **Print failure:** empty the paper and switch the printer off. Note what the booth shows and whether the job prints later.
- [ ] **Layouts:** take a full session in every layout you sell. Check frame, text, and the cut line of 2x6 strips.
- [ ] **Retake:** tap one photo on the review screen and take it again. Only that photo changes.
- [ ] **Staff panel:** turn it on, try a wrong PIN, then restart the camera and print the last strip again.
- [ ] **QR:** follow [QR without internet](#qr-without-internet), then scan the screen and a print with an iPhone and an Android phone.
- [ ] **Access:** turn on the admin login with a strong password and PIN before guests join the network. Decide if guests may browse the gallery.
- [ ] **Windows:** turn off sleep, screen timeout, and notifications, and set update hours outside the event.
- [ ] **Restart:** pull the power once. The server and booth page must come back without a keyboard.
- [ ] **Long run:** take 50 sessions in a row and check free disk space.
- [ ] **Backup:** run `backup-booth.cmd` after each event. Check the copy before you reset.

## Not confirmed

- Whether LumaBooth needs the internet to activate, or how long it runs offline. Vendor pages describe offline capture, but no current rule was found.
- What happens on screen when a LumaBooth subscription ends.
- Exact settings for offline QR in the current Windows version. Some support text points to LumaShare.
- Whether LumaBooth shows a template over the live picture, reconnects a webcam by itself, or deletes data after a set time.
- LumaBooth details in rows based on older sources [6], [9], and [12] may have changed.
- Whether the Canon and HiTi behave as described. No test on them has been reported.
- Whether the default Windows print command reports errors. `rundll32` is reported to always return success [18], so the booth's error check in `api/print.php` may not see a failure.

## Sources

Read through search summaries on 2026-12-27.

1. [LumaBooth pricing](https://dslrbooth.com/pricing) and [vendor comparison](https://dslrbooth.com/compare)
2. [dslrBooth is now LumaBooth for Windows](https://dslrbooth.com/blog/dslrbooth-is-now-lumabooth-for-windows-introducing-version-8-0)
3. [LumaShare](https://dslrbooth.com/lumashare-sharing-print-slideshow-app)
4. [LumaBooth for Windows release notes](https://dslrbooth.com/releases/lumabooth_windows/) and [green screen help](https://support.dslrbooth.com/hc/en-us/articles/208242117-Getting-Perfect-Green-Screen-Results)
5. [LumaBooth for Windows product page](https://dslrbooth.com/dslrBooth-Photo-Booth-Software)
6. Retake: [v5.5.31](https://dslrbooth.com/blog/dslrbooth-for-windows-v5-5-31) for the previous photo, [v6.40](https://dslrbooth.com/blog/dslrbooth-for-windows-v6-40-360-video-booth-and-spinner-support) for the whole session
7. [Version 8.3](https://dslrbooth.com/blog/lumabooth-windows-8-3-mirrored-photos-videos) and [360 booths](https://dslrbooth.com/360)
8. [Version 8.5 editors](https://dslrbooth.com/blog/lumabooth-windows-8-5-screen-editor)
9. [v5.22: date in templates](https://dslrbooth.com/blog/dslrbooth-for-windows-5-22-update)
10. [v7.43 release notes](https://dslrbooth.com/releases/lumabooth_windows/v7.43.0612.1/) and [QR code help](https://support.dslrbooth.com/hc/en-us/articles/201432420-QR-Codes)
11. [LumaShare v3.6: offline QR](https://dslrbooth.com/blog/lumashare-v3-6-offline-qr-code-and-whatsapp-sharing)
12. [Offline sharing, 2014](https://dslrbooth.com/blog/offline-sharing-qr-code-prints-windows-v2-9-2-1)
13. [v5.21](https://dslrbooth.com/blog/dslrbooth-for-windows-v5-21-update) and the [Apple app guide](https://support.dslrbooth.com/hc/en-us/articles/360021676233-LumaBooth-How-to-Overview)
14. [v7.47: PIN delay](https://dslrbooth.com/blog/dslrbooth-v7-47-photo-booth-cashless-payments-with-qr-codes-credit-cards)
15. [v6.36: disclaimer and survey](https://dslrbooth.com/blog/dslrbooth-for-windows-v6-36)
16. [Microsoft community: hotspot without internet](https://techcommunity.microsoft.com/discussions/windows11/windows-11-mobile-hot-spot-bug/4471462), a user report
17. [MDN: Navigator.share](https://developer.mozilla.org/en-US/docs/Web/API/Navigator/share)
18. [ReactOS CORE-9477](https://jira.reactos.org/browse/CORE-9477) and [scripting notes](https://www.robvanderwoude.com/2kprintcontrol.php)
