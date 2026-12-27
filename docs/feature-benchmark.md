# Feature benchmark

What this fork needs to replace LumaBooth / dslrBooth on a Windows Mini PC, and what to build next. Updated 2026-12-27 against `e427a21`.

**Status: awaiting user pick.** Item 1 is done. The rest of the backlog is not approved yet.

## Summary

- **The core booth works offline today.** Countdown, webcam capture, strips and collages, frames, filters, gallery, idle screen, and camera recovery all run on the Mini PC.
- **The biggest gap is QR on the guest's phone.** It can work without internet, but the default QR code points to `localhost` when the booth is opened that way. A phone cannot open that address.
- **Printing on Windows needs a real test.** The default Windows command has no place for a copy count, and the booth may not notice a failed print.
- **Retake of the latest shot exists but is hidden by default.** It appears only when continuous collage mode is off.
- **Cloud features are optional.** Online galleries, SMS, and remote dashboards are not needed to run an event.
- **Cost:** LumaBooth for Windows is listed at $17 a month billed yearly (about $204 a year) or $49.99 month to month [1]. This fork has no licence fee. Printing, a router, and optional AI services still cost money.

## Names and method

- **LumaBooth for Windows** was called **dslrBooth** until version 8.0 in March 2026 [2]. It is the baseline, and "LumaBooth" below means this app.
- **LumaBooth for iPad, iPhone, and Mac** is a separate app with its own subscription [1]. **LumaShare** is a companion app for a sharing station [3].
- Fork scores come from reading the code. A setting counts only when code uses it. No booth, printer, or phone was tested.
- The browser and the PHP server run on the same Mini PC, so "offline" means "no internet", not "no server".
- LumaBooth claims come from vendor pages **read through search summaries**. The pages could not be opened directly, and the product was not tested. **Not confirmed** means no source was found, not that the feature is absent.

## Feature matrix

### Capture and session

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| Countdown per mode | Yes [4] | **Present.** `api.countdown` in `assets/js/core.js`; separate times for photo, collage, video, and custom | Yes |
| USB webcam | Yes [5] | **Present.** `preview.mode=device_cam` with `preview.camTakesPic`. Default size is 1280x720 (`PreviewConfiguration.php`). | Yes |
| Canon, Nikon, Sony | Yes, live control [5] | **Partial.** Runs an outside command. The Windows default is digiCamControl (`CommandsConfiguration.php`). | Yes |
| Retake the latest shot | Yes [6] | **Partial.** `collageRetake` in `assets/js/core.js`, hidden while `collage.continuous` is on, which is the default | Yes |
| Retake any earlier shot | Not confirmed | **Missing** | - |
| GIF and boomerang | Yes [5], [7] | **Partial.** `api/applyVideoEffects.php` needs ffmpeg and a video command. The Windows `take_video` command is empty. | Only with a custom command |
| Filters | Yes [4] | **Present.** 25 filters plus "plain" in `src/Enum/ImageFilterEnum.php` | Yes |
| Green screen | Yes [4] | **Present.** `chroma/`, `assets/js/chromakeying.js` | Yes |

### Layouts and print

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| Strip and collage templates | Editor and 820+ templates [2] | **Present.** JSON layouts in `template/collage/`, each with its own frame, background, and text (`Collage::renderCollage`) | Yes |
| Layout editor | Yes [8] | **Partial.** `admin/generator/index.php` saves one layout only (`Collage::EDITOR_LAYOUT_FILE`). More layouts are JSON files placed in `private/collage/layouts/`. | Yes |
| Two identical 2x6 strips on 4x6 | Prints 4x6 and 2x6 [5] | **Present.** `2x4-*` and `2x3-*` layouts repeat each shot (`Collage::calculateLimit`). Cutting is up to the printer driver. | Yes |
| 300 DPI output | Not confirmed | **Present.** Default canvas is 1800x1200, or 6x4 in at 300 DPI (`src/Collage.php`). A 1280x720 webcam picture is enlarged when it fills that page. | Yes |
| Date on the print | Yes [9] | **Missing.** Text lines are fixed strings (`Image::applyText`) | - |
| Printer choice and print limit | Yes [4] | **Present.** `PrintManagerService`, `api/print.php` | Yes |
| Several copies | Yes, exact options not confirmed | **Present** when printing in the browser (`print.method`). The default Windows command only accepts a file name. | Yes, untested on a printer |
| Reprint from the gallery | Not confirmed | **Present.** `print.from_gallery` in `assets/js/photoswipe.js`, off by default | Yes |

### Sharing

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| QR over local Wi-Fi | Yes, in the Windows app and LumaShare [10] | **Partial.** `api/qrcode.php` and `view.php` work, but the address must be set by hand. See [QR without internet](#qr-without-internet). | Yes, with a router |
| QR to join the Wi-Fi | Yes, in LumaShare [11] | **Missing.** The QR window only shows the Wi-Fi name (`webserver.ssid`) | - |
| Online gallery | Yes, fotoShare Cloud [1] | **Partial.** FTP upload to web space you already have (`RemoteStorageService`) | No |
| Email | Yes [12] | **Present.** `api/sendPic.php`, with your own SMTP account | Needs internet to send |
| Retry when internet returns | Yes for email and SMS; the Windows source is from 2014 [12] | **Present.** Server outbox for FTP and email (`src/Service/OutboxService.php`) | Yes, it waits |
| SMS | $10 a month extra [1] | **Missing** | No |

### Reliability and kiosk

| Feature | LumaBooth | This fork | Offline on Mini PC? |
| --- | --- | --- | --- |
| Camera unplugged | Clearer message and no crash since 8.1.8 and 8.3; auto reconnect not confirmed [4] | **Present.** Named errors, frozen-picture check, and automatic retry in `assets/js/preview.js` | Yes |
| Camera picker | Not confirmed | **Present.** On the test page `test/preview.php`, saved per browser | Yes |
| Idle attract screen | Start screen video [13] | **Present.** `assets/js/screensaver.js`: image, video, folder, or gallery | Yes |
| Return to start | Not confirmed | **Present.** `api.resetTimeOut` and `api.collageIdle` in `assets/js/core.js` | Yes |
| No lost or duplicate photos | Not confirmed | **Present.** One capture ID per shot (`CaptureResultService`) | Yes |
| PIN lock | Yes, with a delay after wrong tries [14] | **Partial.** PIN login in `login/index.php`, off by default. Leaving the kiosk browser is not covered. | Yes |
| Operator recovery menu | Not confirmed | **Missing.** Five taps open the login page (`assets/js/adminshortcut.js`), then the full admin panel | - |
| Resume a half-finished collage | Not confirmed | **Missing.** Step 4, not started | - |
| Copy photos to USB | Not confirmed | **Missing on Windows.** `assets/js/sync-to-drive.js` stops on Windows | - |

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
3. **The QR address set by hand.** `PathUtility::getPublicPath` uses the address shown in the booth's own browser. The booth must run on `http://localhost` for the camera, so set **QR → URL** (expert view) to `http://192.168.8.10/view.php?image=`. Add the subfolder if the booth has one. The same setting is used for a QR code on the print.
4. **A firewall rule** that lets the guest network reach the web server.
5. **FTP QR turned off** (`ftp.useForQr`), because that link needs the internet.

Guests must join the Wi-Fi first. Phones may warn about "no internet" or use mobile data instead. Test with an iPhone and an Android phone.

## Must-have parity and paid features

**Must have, offline and free**

- **Done:** capture, countdown, collage, filters, frames, camera recovery, safe reset, idle screen, branding, upload and email retry.
- **Works after manual setup:** QR that opens on phones without internet.
- **To verify, then fix:** printing on Windows, including copies.
- **To build:** retake in the default collage mode, an operator menu behind a PIN, and a consent notice.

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

Effort: S is one small PR, M is one normal PR, L is several. "Step" is the build order in the [ground rules](https://github.com/karmapolice13/photobooth/blob/dev/.agents/docs/kiosk-agents.md). `release-ci` adds docs and tests for each item.

### Now

Every item works offline and has no recurring fee.

| # | Upgrade | Impact | Effort | Owner | Step |
| --- | --- | --- | --- | --- | --- |
| 1 | Retry queue for FTP and email | High | M | `queue-resilience` | 5, done |
| 2 | Local QR: ask for the booth's network address, warn when the code says `localhost`, and add a Wi-Fi join code | High | S-M | `kiosk-pwa-imaging` | New |
| 3 | Windows printing. Built: 4x6 sheets, doubled strips, copies, and dialog-free browser printing. Open: a test on the HiTi P525L and a clear message when a print fails | High | M | `kiosk-pwa-imaging` | New |
| 4 | Retake in continuous collage mode | High | S | `kiosk-pwa-imaging` | New |
| 5 | Operator panel behind a PIN: camera, printer, retry waiting items, reload | High | M | `kiosk-pwa-imaging` | 7 |
| 6 | Optional consent notice before the first capture | Medium | S | `kiosk-pwa-imaging` | New |

### Next

| # | Upgrade | Impact | Effort | Owner | Step |
| --- | --- | --- | --- | --- | --- |
| 7 | Automatic photo backup to USB on Windows | High | M | `queue-resilience` | New |
| 8 | Save several named layouts in the editor | Medium | M | `kiosk-pwa-imaging` | New |
| 9 | Date and event placeholders in text | Medium | S | `kiosk-pwa-imaging` | New |
| 10 | Resume a collage after a crash or restart | Medium | M | `queue-resilience` | 4 |
| 11 | Separate photos and counts per event | Medium | M | `kiosk-pwa-imaging` | New |
| 12 | Optional delete after N days, never touching unsent items | Medium | M | `queue-resilience` | New |

### Later

| # | Upgrade | Impact | Effort | Owner |
| --- | --- | --- | --- | --- |
| 13 | Browser photo queue (rest of step 4). Browser and server share one PC, so it helps less than on a tablet. | Low | L | `queue-resilience` |
| 14 | Service worker and manifest (step 6), for the same reason | Low | M | `queue-resilience`, `kiosk-pwa-imaging` |
| 15 | GIF and boomerang from the webcam | Medium | L | `camera-recovery`, `kiosk-pwa-imaging` |
| 16 | Retake any shot from a review screen | Medium | M | `kiosk-pwa-imaging` |
| 17 | Share button on `view.php`. It needs HTTPS [17], so it will not work on a plain local network. | Low | S | `kiosk-pwa-imaging` |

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

- [ ] **Camera:** open the booth on `http://localhost`, allow the camera permanently, and pick it on the preview test page. Try 1920x1080 if the webcam supports it.
- [ ] **Camera recovery:** unplug it during a countdown and during a collage. The booth must continue by itself.
- [ ] **Printer:** select it, then print one photo and one strip. Check size, borders, colour, and rotation.
- [ ] **Copies:** keep the maximum at 1 until a Windows command with copies is tested.
- [ ] **Print failure:** empty the paper and switch the printer off. Note what the booth shows and whether the job prints later.
- [ ] **Layouts:** take a full session in every layout you sell. Check frame, text, and the cut line of 2x6 strips.
- [ ] **Retake:** turn continuous collage off if guests should be able to retake a shot.
- [ ] **QR:** follow [QR without internet](#qr-without-internet), then scan the screen and a print with an iPhone and an Android phone.
- [ ] **Access:** turn on the admin login with a strong password and PIN before guests join the network. Decide if guests may browse the gallery.
- [ ] **Windows:** turn off sleep, screen timeout, and notifications, and set update hours outside the event.
- [ ] **Restart:** pull the power once. The server and booth page must come back without a keyboard.
- [ ] **Long run:** take 50 sessions in a row and check free disk space.
- [ ] **Backup:** copy the photos to USB by hand after each event. Check the copy before you reset.

## Not confirmed

- Whether LumaBooth needs the internet to activate, or how long it runs offline. Vendor pages describe offline capture, but no current rule was found.
- What happens on screen when a LumaBooth subscription ends.
- Exact settings for offline QR in the current Windows version. Some support text points to LumaShare.
- Whether LumaBooth shows a template over the live picture, reconnects a webcam by itself, or deletes data after a set time.
- LumaBooth details in rows based on older sources [6], [9], and [12] may have changed.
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
