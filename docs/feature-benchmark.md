# Feature benchmark

What this fork has compared with LumaBooth / dslrBooth on a Windows Mini PC, and what to build next. Updated 2026-12-29 against 1.8.1, which is not released yet.

The [roadmap](roadmap-phases.md) holds what the owner approved and wins where the two differ.

## Summary

- **For a shop that sells photo strips, no important guest feature is missing.** New since 1.3.0: moving picture, looks, get ready and thank-you pages, Template Editor, and whole 4x6 prints. Events have their own setup, gallery, and USB copy.
- **The gaps in daily work are closed in the code,** except one: the booth continues a strip after a crash, deletes old photos if the owner wants it, and warns when the disk is almost full. It still cannot see an empty or stopped printer.
- **The real booth is not tested.** The Mini PC, the Canon EOS 2000D, and the HiTi P525L are all **pending hardware verification**. This is the main risk.
- **Confirmed by the owner on a Windows laptop:** the strip flow with a webcam, **Update Booth**, the USB copy, **Backup Booth**, **Restore Booth**, the QR download with a real account and phone, and that the Template Editor opens.
- **LumaBooth is still ahead** in two points that matter for a strip shop: a finished product with vendor support, and direct control of the camera with full-size photos.
- **Cost:** LumaBooth for Windows is listed at $17 a month billed yearly (about $204 a year), or $49.99 month to month [1]. This fork has no licence fee. The optional QR download uses the owner's own storage account, which has a free monthly amount [21].

## Names and method

- **LumaBooth for Windows** was called **dslrBooth** until version 8.0 in March 2026 [2]. It is the baseline, and "LumaBooth" below means this app. The newest version found is 8.5.4 from December 9, 2026 [4].
- **LumaBooth for iPad, iPhone, and Mac** is a separate app with its own subscription [1]. **LumaShare** is a companion app for a sharing station [3].
- Fork scores come from reading the code. A setting counts only when code uses it. No device was tested for this page.
- **Present**, **Partial**, and **Missing** describe the code, not a test. **Out of scope** means that the owner does not want it.
- "Setup" below means the settings that `resources/windows/setup-sulyaptala.ps1` writes for a new booth.
- The browser and the PHP server run on the same Mini PC, so "offline" means "no internet", not "no server".
- LumaBooth claims come from vendor pages **read through search summaries**. The pages could not be opened directly, and the product was not tested. **Not confirmed** means no source was found, not that the feature is absent.

## Feature matrix

### Capture modes

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Photo strip | Yes [5] | **Present.** 1 to 6 photos per design (`StripDesignService`), `1x4-02` without a design | Yes |
| Guests choose design and number of photos | Yes, a template screen in older release notes [4] | **Present.** `api.stripMenu` in `assets/js/core.js`, from two designs on | Yes |
| Retake a photo | Yes, the latest one [6]. Any earlier one not confirmed | **Present** for each photo. `api.collageReview`, on in the setup | Yes |
| USB webcam | Yes [5] | **Present.** `preview.mode=device_cam` with `preview.camTakesPic`, 1280x720 by default | Yes |
| Canon, Nikon, Sony | Yes, live control [5] | **Partial.** The Canon EOS 2000D is used as a webcam, pending hardware verification. Direct control runs an outside command (`CommandsConfiguration.php`). | Yes |
| Single photo | Yes [5] | **Present**, off in the setup (`picture.enabled`) | Yes |
| Moving picture from the strip photos | Yes [19] | **Present.** A GIF on the page of the QR download (`StripGifService`), on by default | No, it needs the QR download |
| GIF, boomerang, video | Yes [5], [7] | **Partial.** `api/applyVideoEffects.php` needs ffmpeg and a video command. The Windows command is empty. | Only with an own command |
| Filters and looks | Yes [4] | **Present.** 13 looks for guests (`ImageFilterEnum::looks()`), 25 older filters for designs | Yes |
| AI and green screen | Yes [1], [4] | **Out of scope.** Removed in 1.2.0 | - |

### Timing

| Setting | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Get ready page before the photos | Not confirmed | **Present.** `collage.ready_page`, 15 s by default (`ReadyPageUtility`) | Yes |
| Countdown before the first and the other photos | Yes, source is the Apple guide [13] | **Present.** `collage.first_cntdwn_time` and `collage.cntdwn_time` | Yes |
| How long each photo is shown | Yes, same source [13] | **Present.** `collage.continuous_time` (5 s) | Yes |
| Time to check all photos | Not confirmed | **Present.** `collage.review_time` (20 s) | Yes |
| Thank-you page after the print | Not confirmed | **Present.** `print.thanks_page`, back to the start after 15 s (`ThanksPageUtility`) | Yes |
| Return to the start | Not confirmed | **Present.** `picture.time_to_live` on the result page, `collage.idle_timeout` during a strip | Yes |
| Idle picture or video | Start screen video [13] | **Present.** `screensaver.timeout_minutes`, `assets/js/screensaver.js` | Yes |

### Layouts, seasons, and screens

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Design editor | Yes [8] | **Present.** **Strip Designs** (`admin/strips/`) takes a PNG or JPG and places the photos. The **Template Editor** (`admin/templates/`) makes a design from blank. Both show numbered boxes. | Yes |
| Two identical 2x6 strips on 4x6 | Yes, for any template size since 8.5 [18] | **Present.** `sheetMode: single-strip` and `PrintSheetUtility::create`. The printer driver makes the cut. | Yes, pending on the HiTi |
| Two different strips on one sheet | Not confirmed | **Present.** `sheetMode: two-up-sheet` | Yes, pending on the HiTi |
| Whole 4x6 prints without a cut | Not confirmed | **Present.** `sheetMode: full-sheet` and **Switch Printer Paper** (`switch-paper.ps1`) | Yes, pending on the HiTi |
| Artwork in front of or behind the photos | Not confirmed | **Present.** `renderLayer` in `strip.json` | Yes |
| Ready-made designs | 820+ templates [2] | **Partial.** 9 seasonal designs with 3 or 4 photos (`resources/strips/`), and the built-in strip | Yes |
| Designs by date | Not confirmed | **Present.** `season` in the design, repeats every year (`StripDesignService::isInSeason`) | Yes |
| Date on the strip | Yes [9] | **Present.** `dates` in the design, off by default | Yes |
| Designs as files | Event sync online [2] | **Present.** ZIP or picture, down and up (`DesignPackage`) | Yes |
| Seasonal guest screens | Screen editor [8] | **Present.** 9 looks, by hand or by date (`SeasonLookService`, `admin/screens/`), off by default | Yes |
| Own guest screens as files | Screen editor [8] | **Present.** ZIP or pictures, up and down (`ScreenDesignService`) | Yes |
| Animations | Not confirmed | **Present.** `ui.animations`, on by default | Yes |

### Print and limits

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| 300 DPI | Yes; 600 DPI layouts at 600 DPI since 8.5.4 [4] | **Present.** Sheets of 1200x1800 px at 300 DPI (`PrintSheetUtility::DPI`). Strip files say 300 DPI, too. | Yes |
| Print without a dialog | Not confirmed | **Present.** `print.method=browser` with `--kiosk-printing` (`start-booth.cmd`) | Yes, pending on the HiTi |
| Print automatically | Not confirmed | **Present.** `print.auto`, off in the setup | Yes |
| Copies per print | Yes, no longer capped at 5 [4] | **Present.** `print.max_multi`, checked by the server. The setup allows 2 sheets, which are 4 strips. | Yes |
| Limit per event | Yes [17] | **Present.** `print.limit`, with counter and reset | Yes |
| Limit per guest session | Yes [17] | **Present.** `print.session_limit`, counted by `PrintManagerService`. A reload gives no extra prints. | Yes |
| Correct the position on the paper | Not confirmed | **Present.** **Print Alignment** page (`PrintAlignmentUtility`) | Yes, pending on the HiTi |
| Print an earlier strip again | Not confirmed | **Present.** The last eight photos in the staff panel | Yes |
| Paper left | On iPad and Mac over USB, also for the HiTi P525L [20]. Not confirmed for Windows | **Partial.** `PaperCounterService` counts sent sheets and warns staff. It cannot read the printer. | Yes |
| Message when a print fails | Not confirmed | **Partial.** Known errors get a clear message, and the result page always says "No strip? Please ask our staff." The browser does not notice empty paper or a printer that is off. | Yes |

### Dashboards

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Counts per day | Statistics for the event, contents not confirmed [4] | **Present.** Strips, sheets, retakes, and designs with CSV (`DailySummaryService`, `admin/summary/`) | Yes |
| Who changed what | Not confirmed | **Present.** **Activity Log** with CSV, no guest names or photos (`ActivityLogService`, `admin/activity/`) | Yes |
| Manage the booth from elsewhere | Online dashboard [2] | **Out of scope.** Needs an outside service | - |
| Explained settings with a search | Not confirmed | **Present.** `assets/js/admin/search.js` | Yes |

### Events

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Own setup for an event | Not confirmed | **Present.** Start and end with one tap, and the shop setup returns (`EventService`, `admin/events/`) | Yes |
| Photos separated per event | Yes [6] | **Present.** Own gallery, counts, and print limits | Yes |
| Copy for the hosts on USB | Not confirmed | **Present.** Checks each file and goes on after a break (`UsbCopyService`) | Yes |

### Sharing

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| QR download with mobile data | Yes, fotoShare Cloud [1] | **Present.** Private storage in the owner's account, signed link for 1 to 7 days (`DownloadService`). Off until its test succeeds. | No. The strip waits and is uploaded later. |
| QR over the local Wi-Fi | Yes [10] | **Present.** `qr.address`, `QrLinkUtility`. Not confirmed on phones | Yes, with a router |
| QR to join the Wi-Fi | Yes, in LumaShare [11] | **Present.** `webserver.wifi_qr` | Yes, with a router |
| Retry when the internet returns | Yes for email and SMS, source from 2014 [12] | **Present.** `OutboxService`, also after a restart | Yes, it waits |
| Email, SMS, public gallery | Yes [1], [12] | **Out of scope** | - |

### Recovery and staff

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Camera unplugged or busy | Clearer message and no crash since 8.1.8 and 8.3; auto reconnect not confirmed [4] | **Present.** Named errors and automatic retry (`assets/js/preview.js`). Photos already taken are kept. | Yes |
| Camera asleep | Not confirmed | **Present.** `preview.detect_sleep`, pending on the Canon | Yes |
| No lost or double photos | Not confirmed | **Present.** One capture ID per shot (`CaptureResultService`) | Yes |
| Server stops for a moment | Not confirmed | **Present.** `sw.js` shows `offline.html`, then continues | Yes |
| Continue a strip after a crash | Not confirmed | **Present.** For 5 minutes after the last photo (`UnfinishedStripService`, `collage.resume_minutes`) | Yes |
| Staff panel | Not confirmed | **Present.** Camera, reprint, paper, uploads, reload (`assets/js/staffpanel.js`, `api/staff.php`). Staff turn it on. It shows no printer state. | Yes |
| Disk almost full | Not confirmed | **Present.** Warning for staff below 5 GB and below 1 GB (`DiskSpace`) | Yes |
| PIN lock | Yes, with a delay after wrong tries [14] | **Partial.** Admin login and staff PIN, both off until staff set them | Yes |
| Keep guests out of Windows | Not confirmed | **Present** as a [guide](install/windows-kiosk-setup.md#8-lock-windows-for-guests), pending on the Mini PC | Yes |
| Install, start, and update on Windows | Not confirmed | **Present.** `resources/windows/`. The updater compares a checksum and brings the old version back after a failure. Works on the owner's laptop. The way back was only tested on Linux. | Yes, with a ZIP in Downloads |
| Backup and restore | Not confirmed | **Present.** By hand with **Backup Booth** and **Restore Booth**, also on another PC | Yes |

### Privacy

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Photos stay in the shop | Not confirmed | **Present.** Only finished strips and their moving pictures go online, and only with the QR download on. An older FTP upload exists and is off. | Yes |
| Online photos end by themselves | Not confirmed | **Present.** The booth deletes each strip when its code ends. A rule in the storage account is a second safety. | - |
| Delete local photos after N days | Not confirmed | **Present.** 1 to 365 days, off by default (`PhotoCleanupService`, `admin/cleanup/`) | Yes |
| Privacy text for guests | Yes, disclaimer [15] | **Partial.** A **Privacy** button on the start page, off by default (`PrivacyNoticeUtility`). It does not ask guests to agree. | Yes |
| Guest photos in statistics | Not confirmed | **Present.** The daily summary has no photos, times, or guest data | Yes |

## What LumaBooth still has

| Point | Matters for a strip shop? | Plan |
| --- | --- | --- |
| Finished product with vendor support | **Yes** | [Test plan](#before-opening-the-shop) on the real booth |
| Direct camera control and full-size photos | **Some.** A strip photo is about 522x360 px on paper, so 1280x720 is enough. One photo on a whole 4x6 print looks softer. Real camera focus and flash are lost. | Test the Canon first |
| Disclaimer that guests accept | Little. The privacy notice and a printed sign inform them. | Skip |
| Boomerang and video | Little. The moving picture is enough. | Later |
| 820+ templates | Little. The shop has its own brand and artwork. | Own designs |
| Card and QR payments, with a 5% fee [22] | Little. Staff take the money. | [Skip](#skip-for-now), like cloud, SMS, and AI |

## Backlog

Everything approved up to 1.8.1 is in the code. Items 3 to 8 are deferred by decision. None has a recurring fee. Owners are listed in the [ground rules](https://github.com/karmapolice13/photobooth/blob/dev/.agents/docs/kiosk-agents.md). Effort: S is one small PR, M is one normal PR, L is several.

### Now

| # | Upgrade | Impact | Effort | Owner |
| --- | --- | --- | --- | --- |
| 1 | Run the [test plan](#before-opening-the-shop) on the Mini PC, the Canon EOS 2000D, and the HiTi P525L. **Pending hardware verification.** | High | S, no code | Booth owner. Defects go to `print-imaging-hw` or `camera-recovery`. |
| 2 | Check and release 1.8.1 | Medium | S | `release-ci` |

### Next

| # | Upgrade | Why it waits | Impact | Effort | Owner |
| --- | --- | --- | --- | --- | --- |
| 3 | Printer state from the Windows print queue in the staff panel | Needs the HiTi, to see what its driver reports | High | M | `print-imaging-hw`, `ui-theme-screens` |

### Later

| # | Upgrade | Why it waits | Impact | Effort | Owner |
| --- | --- | --- | --- | --- | --- |
| 4 | Remove the older FTP upload | First use the QR download in the shop for some weeks | Low | M | `queue-resilience` |
| 5 | Wi-Fi gallery for an event | Only when an event needs it. The USB copy covers the hosts. | Low | L | `queue-resilience`, `ui-theme-screens` |
| 6 | Automatic backup to a USB drive | Guest photos would be on a drive that can get lost | Medium | M | `print-imaging-hw` |
| 7 | Boomerang mode | Little use, more load on the Mini PC | Low | L | `camera-recovery`, `ui-theme-screens` |
| 8 | Larger screen customizer | Little use, more load on the Mini PC. Own screens as files exist. | Low | M | `ui-theme-screens` |

## Skip for now

| Feature | Reason |
| --- | --- |
| SMS, WhatsApp, email | Not wanted by the owner. They need outside services and store contact data. |
| Cloud gallery, online dashboard | Not wanted. The QR download and the daily summary replace them. |
| AI and green screen | Removed in 1.2.0 at the owner's wish |
| Card payments | Need the internet, an outside service, and fees |
| 360, slow motion, video | Special hardware or large files |
| Surveys | Extra guest data to protect |
| Photo queue in the browser | No benefit, because browser and server share one PC |

## QR codes for guests

| | QR download with mobile data | QR over the local Wi-Fi |
| --- | --- | --- |
| Guests need | Mobile data | The guest Wi-Fi of the shop |
| Shop needs | Internet and a storage account | A router, no internet |
| Without internet | The same code works after the upload | Works |
| Costs | 10 GB of storage a month are free, downloads are free [21]. More is billed by the provider. | None |

The [Windows guide](faq/windows-booth.md) explains both.

## Before opening the shop

Run the [Windows booth test plan](faq/windows-booth.md#test-plan) on the real Mini PC. Keep a second way to take photos until it passes. All points are **pending hardware verification**. These decide:

- [ ] **Camera:** the Canon gives a clean picture, stays awake for 45 minutes, and comes back after it was unplugged in a strip.
- [ ] **Print:** one sheet gives two equal strips with the cut in the middle and the right colours. Two copies give four strips.
- [ ] **Whole prints,** if you offer them: they come out uncut, and strips are cut again after switching back.
- [ ] **Print failure:** empty the paper and switch the printer off. Note what the booth shows and whether the job prints later.
- [ ] **QR:** an iPhone and an Android phone download a strip, also one that was taken without internet.
- [ ] **Access:** the admin login has a strong password, the staff PIN is set, and nobody reaches the desktop without a keyboard.
- [ ] **Restart:** pull the power in the middle of a strip. The booth comes back and offers to continue.
- [ ] **Long run:** take 50 strips in a row. Check speed, disk space, and the paper counter.
- [ ] **Update:** run **Update Booth** once, then go back with `previous-booth.cmd`.

## Not confirmed

- Whether the QR download works on both iPhone and Android. One phone worked.
- What the HiTi driver tells Windows about paper and errors. Item 3 depends on it.
- Whether the Windows version of LumaBooth shows the remaining paper. Only the Apple version has a source [20].
- Whether LumaBooth for Windows has the same timing settings as the Apple guide [13].
- What the statistics of LumaBooth contain, and whether they can be exported.
- Whether LumaBooth continues a strip after a crash, reconnects a webcam by itself, or deletes photos after a set time.
- Whether LumaBooth needs the internet to activate, how long it runs offline, and what happens when a subscription ends.
- Whether details from older sources [6], [9], [12], and [19] still count.
- Whether the default Windows print command reports errors. `rundll32` is reported to always return success [16]. The setup prints in the browser instead.

## Sources

Read through search summaries. Those marked with * were checked again on 2026-12-28, the others on 2026-12-27.

1. [LumaBooth pricing](https://dslrbooth.com/pricing) and [vendor comparison](https://dslrbooth.com/compare)*
2. [dslrBooth is now LumaBooth for Windows](https://dslrbooth.com/blog/dslrbooth-is-now-lumabooth-for-windows-introducing-version-8-0)
3. [LumaShare](https://dslrbooth.com/lumashare-sharing-print-slideshow-app)
4. [LumaBooth for Windows release notes](https://dslrbooth.com/releases/lumabooth_windows/)*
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
16. [ReactOS CORE-9477](https://jira.reactos.org/browse/CORE-9477) and [scripting notes](https://www.robvanderwoude.com/2kprintcontrol.php)
17. [v8.2.0: limits per event and per session](https://dslrbooth.com/releases/lumabooth_windows/v8.2.0/)*
18. [v8.5.0: two copies on a page for any template size](https://dslrbooth.com/releases/lumabooth_windows/v8.5.0/)*
19. GIF from the photos: [v3.11](https://dslrbooth.com/blog/dslrbooth-for-windows-v3-11-11-2-animated-gifs-full-screen-password)* and [v5.23](https://dslrbooth.com/releases/lumabooth_windows/v5.23.0502/)*, which moved to MP4
20. [USB printing on iPad and Mac, with the remaining prints](https://dslrbooth.com/blog/usb-direct-printing-ipad)*
21. [Cloudflare R2 pricing](https://developers.cloudflare.com/r2/pricing/)*, [signed links](https://developers.cloudflare.com/r2/api/s3/presigned-urls/)*, and [lifecycle rules](https://developers.cloudflare.com/r2/buckets/object-lifecycles/)*
22. [Pay per print](https://dslrbooth.com/pay_per_print_cashless_payments)*
