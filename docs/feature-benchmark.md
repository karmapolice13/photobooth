# Feature benchmark

What this fork has compared with LumaBooth / dslrBooth on a Windows Mini PC, and what to build next. Updated 2026-12-28 against `1269b3b`, the state on the way to 1.3.0.

The [roadmap](roadmap-phases.md) holds what the owner approved and wins where the two differ. Backlog items without approval are marked **not approved**.

## Summary

- **For a shop that sells photo strips, no important guest feature is missing.** Several designs, 3 or 4 photos, retake, two strips per sheet, print limits, paper counter, daily summary, seasons, and QR download are in the code.
- **The real booth is not tested.** The setup and one strip worked on a Windows laptop with its own webcam. Nothing has been tested on the Mini PC, the Canon EOS 2000D, or the HiTi P525L. This is the biggest open risk.
- **LumaBooth is still ahead** in three points that matter for a strip shop: a finished product with vendor support, direct control of the camera with full-size photos, and a moving picture (GIF or MP4) from the strip photos. The last one is approved for 1.4.0.
- **Three gaps in daily work remain:** a power cut loses the unfinished strip, guest photos stay until staff delete them, and the booth cannot see an empty or stopped printer. The first two are approved for 1.4.0.
- **New in 1.3.0 and counted as present:** animations, a new admin look with search, and guest screens as files.
- **Cost:** LumaBooth for Windows is listed at $17 a month billed yearly (about $204 a year), or $49.99 month to month [1]. This fork has no licence fee. The optional QR download uses the owner's own storage account, which has a free monthly amount [21].

## Names and method

- **LumaBooth for Windows** was called **dslrBooth** until version 8.0 in March 2026 [2]. It is the baseline, and "LumaBooth" below means this app. The newest version found is 8.5.4 from December 9, 2026 [4].
- **LumaBooth for iPad, iPhone, and Mac** is a separate app with its own subscription [1]. **LumaShare** is a companion app for a sharing station [3].
- Fork scores come from reading the code. A setting counts only when code uses it. This review tested no booth, printer, phone, or storage account.
- **Present**, **Partial**, and **Missing** describe the code. **Being built** means work in progress. **Out of scope** means that the owner does not want it.
- "Setup" below means the settings that `resources/windows/setup-sulyaptala.ps1` writes for a new booth.
- The browser and the PHP server run on the same Mini PC, so "offline" means "no internet", not "no server".
- LumaBooth claims come from vendor pages **read through search summaries**. The pages could not be opened directly, and the product was not tested. **Not confirmed** means no source was found, not that the feature is absent.

## Feature matrix

### Capture modes

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Photo strip | Yes [5] | **Present.** 1 to 6 photos per design (`StripDesignService`), `1x4-02` without a design | Yes |
| Guests choose design and number of photos | Yes, a template screen in older release notes [4] | **Present.** `api.stripMenu` in `assets/js/core.js`, from two designs on | Yes |
| Retake the latest photo | Yes [6] | **Present.** `api.collageReview`, on in the setup | Yes |
| Retake any earlier photo | Not confirmed | **Present**, same screen | Yes |
| USB webcam | Yes [5] | **Present.** `preview.mode=device_cam` with `preview.camTakesPic`, 1280x720 by default | Yes |
| Canon, Nikon, Sony | Yes, live control [5] | **Partial.** The Canon EOS 2000D is used as a webcam, untested. Direct control runs an outside command (`CommandsConfiguration.php`). | Yes |
| Single photo | Yes [5] | **Present**, off in the setup (`picture.enabled`) | Yes |
| Moving picture from the strip photos | Yes [19] | **Missing.** Approved for 1.4.0 | - |
| GIF, boomerang, video | Yes [5], [7] | **Partial.** `api/applyVideoEffects.php` needs ffmpeg and a video command. The Windows command is empty. | Only with an own command |
| Filters | Yes [4] | **Present.** A page with 13 looks for guests (`ImageFilterEnum::looks()`), and 25 older filters for each photo of a design | Yes |
| AI and green screen | Yes [1], [4] | **Out of scope.** Removed in 1.2.0 | - |

### Timing

| Setting | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Countdown before the first photo | Yes, source is the Apple guide [13] | **Present.** `collage.first_cntdwn_time` | Yes |
| Countdown before the other photos | Yes, same source [13] | **Present.** `collage.cntdwn_time` | Yes |
| How long each photo is shown | Yes, same source [13] | **Present.** `collage.continuous_time` (5 s) | Yes |
| Time to check all photos | Not confirmed | **Present.** `collage.review_time` (20 s) | Yes |
| Return to the start | Not confirmed | **Present.** `picture.time_to_live` on the result page, `collage.idle_timeout` during a strip | Yes |
| Idle picture or video | Start screen video [13] | **Present.** `screensaver.timeout_minutes`, `assets/js/screensaver.js` | Yes |

### Layouts, seasons, and screens

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Design editor | Yes [8] | **Present.** **Strip Designs** page (`admin/strips/`): import a PNG or JPG, place and adjust photos, test print | Yes |
| Two identical 2x6 strips on 4x6 | Yes, for any template size since 8.5 [18] | **Present.** `sheetMode: single-strip` and `PrintSheetUtility::create`. The printer driver makes the cut. | Yes, untested on the HiTi |
| Two different strips on one sheet | Not confirmed | **Present.** `sheetMode: two-up-sheet` | Yes, untested on the HiTi |
| Artwork in front of or behind the photos | Not confirmed | **Present.** `renderLayer` in `strip.json` | Yes |
| Ready-made designs | 820+ templates [2] | **Partial.** 9 seasonal designs with 3 or 4 photos (`resources/strips/`), and the built-in strip. Own artwork is the plan. | Yes |
| Designs by date | Not confirmed | **Present.** `season` in the design, repeats every year (`StripDesignService::isInSeason`) | Yes |
| Date on the strip | Yes [9] | **Present.** `dates` in the design, off by default | Yes |
| Designs as files | Event sync online [2] | **Present.** ZIP or picture, down and up (`DesignPackage`) | Yes |
| Seasonal guest screens | Screen editor [8] | **Present.** 9 looks, by hand or by date (`SeasonLookService`, `admin/screens/`), off by default | Yes |
| Own guest screens as files | Screen editor [8] | **Present.** ZIP or pictures, up and down (`ScreenDesignService`, `admin/screens/`) | Yes |
| Animations between screens | Not confirmed | **Present.** `ui.animations`, on by default (`_motion.scss`) | Yes |

### Print and limits

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| 300 DPI | Yes; 600 DPI layouts at 600 DPI since 8.5.4 [4] | **Present.** Sheets of 1200x1800 px at 300 DPI (`PrintSheetUtility::DPI`) | Yes |
| Print without a dialog | Not confirmed | **Present.** `print.method=browser` with `--kiosk-printing` (`start-booth.cmd`) | Yes, untested on the HiTi |
| Print automatically | Not confirmed | **Present.** `print.auto`, off in the setup | Yes |
| Copies per print | Yes, no longer capped at 5 [4] | **Present.** `print.max_multi`, checked by the server. The setup allows 2 sheets, which are 4 strips. | Yes |
| Limit per event | Yes [17] | **Present.** `print.limit`, with counter and reset | Yes |
| Limit per guest session | Yes [17] | **Present.** `print.session_limit`, counted by `PrintManagerService`. A reload gives no extra prints. | Yes |
| Print an earlier strip again | Not confirmed | **Present.** The last eight photos in the staff panel | Yes |
| Paper left | On iPad and Mac over USB, also for the HiTi P525L [20]. Not confirmed for Windows | **Partial.** `PaperCounterService` counts sent sheets and warns staff. It cannot read the printer. | Yes |
| Message when a print fails | Not confirmed | **Partial.** Known errors get a clear message, and the result page always says "No strip? Please ask our staff." The browser does not notice empty paper or a printer that is off. | Yes |

### Dashboards

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Counts per day | Statistics for the event, contents not confirmed [4] | **Present.** Strips, sheets, retakes, and designs (`DailySummaryService`, `admin/summary/`) | Yes |
| Export for Excel | Not confirmed | **Present.** CSV | Yes |
| Manage the booth from elsewhere | Online dashboard [2] | **Out of scope.** Needs an outside service | - |
| Explained settings | Not confirmed | **Present.** A text below every setting | Yes |
| Search in the settings, one look for all pages | Not confirmed | **Present.** `assets/js/admin/search.js` and `assets/sass/admin/_parts.scss` | Yes |

### Sharing

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| QR download with mobile data | Yes, fotoShare Cloud [1] | **Present.** Private storage in the owner's account, signed link for 1 to 7 days (`DownloadService`). Off until its test succeeds. Never tried with a real account or phone. | No. The strip waits and is uploaded later. |
| QR over the local Wi-Fi | Yes [10] | **Present.** `qr.address`, `QrLinkUtility`. Untested on phones | Yes, with a router |
| QR to join the Wi-Fi | Yes, in LumaShare [11] | **Present.** `webserver.wifi_qr` | Yes, with a router |
| Retry when the internet returns | Yes for email and SMS, source from 2014 [12] | **Present.** `OutboxService`, also after a restart | Yes, it waits |
| Email, SMS, public gallery | Yes [1], [12] | **Out of scope** | - |

### Recovery and staff

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Camera unplugged or busy | Clearer message and no crash since 8.1.8 and 8.3; auto reconnect not confirmed [4] | **Present.** Named errors and automatic retry (`assets/js/preview.js`). Photos already taken are kept. | Yes |
| Camera asleep | Not confirmed | **Present.** `preview.detect_sleep`, untested on the Canon | Yes |
| No lost or double photos | Not confirmed | **Present.** One capture ID per shot (`CaptureResultService`) | Yes |
| Server stops for a moment | Not confirmed | **Present.** `sw.js` shows `offline.html`, then continues | Yes |
| Continue a strip after a crash | Not confirmed | **Missing.** Approved for 1.4.0 | - |
| Staff panel | Not confirmed | **Present.** Camera, reprint, paper, uploads, reload (`assets/js/staffpanel.js`, `api/staff.php`). Staff turn it on. It shows no printer state and no free disk space. | Yes |
| PIN lock | Yes, with a delay after wrong tries [14] | **Partial.** Admin login and staff PIN, both off until staff set them. Leaving the browser with a keyboard is not covered. | Yes |
| Install, start, and update on Windows | Not confirmed | **Present.** `resources/windows/`. The updater compares a checksum and brings the old version back after a failure. Not tested on Windows. | Yes, with a ZIP in Downloads |
| Backup | Not confirmed | **Partial.** By hand with **Backup Booth** | Yes |

### Privacy

| Feature | LumaBooth | This fork | Offline? |
| --- | --- | --- | --- |
| Photos stay in the shop | Not confirmed | **Present.** Only a finished strip leaves the booth, and only with the QR download on | Yes |
| Online photos end by themselves | Not confirmed | **Present**, if the owner sets the rule in the storage account. The setup page explains it. | - |
| Delete local photos after N days | Not confirmed | **Missing.** Only the reset in `api/admin.php`. Approved for 1.4.0 | - |
| Consent text for guests | Yes, disclaimer [15] | **Missing.** A printed sign does the same | - |
| Guest photos in statistics | Not confirmed | **Present.** The daily summary has no photos, times, or guest data | Yes |
| Photos separated per event | Yes [6] | **Missing.** Little use for a shop | - |

## What LumaBooth still has

| Point | Matters for a strip shop? | Plan |
| --- | --- | --- |
| Finished product with vendor support | **Yes** | Test plan on the real booth |
| Direct camera control and full-size photos | **Some.** A strip photo is about 522x360 px on paper, so 1280x720 is enough. Real camera focus and flash are lost. | Test the Canon first |
| Moving picture from the photos | **Some.** Nice with the QR download | Approved for 1.4.0 |
| Disclaimer screen | **Some** | Printed sign first |
| 820+ templates | Little. The shop has its own brand and artwork. | Own designs |
| Card and QR payments, with a 5% fee [22] | Little. Staff take the money. | Skip |
| Cloud gallery, SMS, email, AI, 360, online dashboard | No | Skip |

## Backlog

Effort: S is one small PR, M is one normal PR, L is several. Owners are listed in the [ground rules](https://github.com/karmapolice13/photobooth/blob/dev/.agents/docs/kiosk-agents.md). `release-ci` adds docs and tests for each item. No item has a recurring fee.

### Now

| # | Upgrade | Impact | Effort | Owner | Approval |
| --- | --- | --- | --- | --- | --- |
| 1 | Run the [test plan](#before-opening-the-shop) on the Mini PC, Canon, and HiTi. It decides whether the booth can open. | High | S, no code | Booth owner. Defects go to `print-imaging-hw` or `camera-recovery`. | Approved |
| 2 | Release 1.3.0. Animations, admin look with search, and screens as files are built. Check slow PCs and reduced motion. | Medium | L | `ui-theme-screens`, `admin-customizer`, then `release-ci` | Approved |
| 3 | [Continue a strip after a crash](roadmap-phases.md#continue-after-a-crash) | High | M | `queue-resilience`, `ui-theme-screens` | Approved, after 1.3.0 |
| 4 | [Photo cleanup](roadmap-phases.md#photo-cleanup) after N days. Must not delete strips that wait for upload. | High | M | `queue-resilience` | Approved, after 1.3.0 |

### Next

| # | Upgrade | Impact | Effort | Owner | Approval |
| --- | --- | --- | --- | --- | --- |
| 5 | Printer state and stuck jobs from the Windows print queue in the staff panel. Check with the HiTi first what its driver reports. | High | M | `print-imaging-hw`, `ui-theme-screens` | **Not approved** |
| 6 | [GIF from the strip photos](roadmap-phases.md#gif-from-the-strip-photos), offered with the QR download | Medium | M | `ui-theme-screens`, `queue-resilience` | Approved, 1.4.0 |
| 7 | Warning in the staff panel when the disk is almost full | Medium | S | `queue-resilience` for the value, `ui-theme-screens` | **Not approved** |
| 8 | Guide to lock Windows, so a keyboard cannot leave the booth | Medium | S, docs | `release-ci` | **Not approved** |
| 9 | Automatic backup to a USB drive | Medium | M | `print-imaging-hw` | **Not approved** |

### Later

| # | Upgrade | Impact | Effort | Owner | Approval |
| --- | --- | --- | --- | --- | --- |
| 10 | Start screen options | Low | M | `ui-theme-screens` | Planned, **not approved** |
| 11 | Screen customizer. Decide after screens as files, which may be enough. | Low | M | `ui-theme-screens` | Planned, **not approved** |
| 12 | Consent notice before the first photo | Low | S | `ui-theme-screens` | **Not approved** |
| 13 | Local event gallery. For private events, not for the shop. | Low | L | `queue-resilience`, `ui-theme-screens` | Planned, **not approved** |
| 14 | GIF or boomerang mode | Low | L | `camera-recovery`, `ui-theme-screens` | Planned, **not approved** |

## Skip for now

| Feature | Reason |
| --- | --- |
| SMS, WhatsApp, email | Not wanted by the owner. They need outside services and store contact data. |
| Public cloud gallery, online dashboard | Not wanted. The private QR download and the daily summary replace them. |
| AI and green screen | Removed in 1.2.0 at the owner's wish |
| Card payments | Need the internet, an outside service, and fees |
| 360, slow motion, video | Special hardware or large files, no use for strips |
| Surveys | Extra guest data to protect |
| Photo queue in the browser | Browser and server share one PC, so it adds a second copy without a benefit |
| Photos and counts per event | The shop has days, not events |

## QR codes for guests

| | QR download with mobile data | QR over the local Wi-Fi |
| --- | --- | --- |
| Guests need | Mobile data | The guest Wi-Fi of the shop |
| Shop needs | Internet and a storage account | A router, no internet |
| Without internet | The same code works after the upload | Works |
| Costs | 10 GB of storage a month are free, downloads are free [21]. More is billed by the provider. | None |

The [Windows guide](faq/windows-booth.md) explains both. The booth itself always stays on `http://localhost`, because the camera needs it.

## Before opening the shop

Run the [Windows booth test plan](faq/windows-booth.md#test-plan) on the real Mini PC. Keep a second way to take photos until it passes. These points decide:

- [ ] **Camera:** the Canon gives a clean picture, stays awake for 45 minutes, and comes back after it was unplugged in the middle of a strip.
- [ ] **Print:** one sheet gives two equal strips with the cut in the middle, and the colours are right.
- [ ] **Copies and limits:** two copies give four strips. A guest cannot get more after a reload.
- [ ] **Print failure:** empty the paper and switch the printer off. Note what the booth shows and whether the job prints later.
- [ ] **Designs:** take a strip in every design you sell, with 3 and 4 photos and with the date.
- [ ] **Paper counter:** the number matches the printer after 20 strips and one test print.
- [ ] **QR:** an iPhone and an Android phone download a strip, also one that was taken without internet.
- [ ] **Access:** the admin login has a strong password, and the staff PIN is set.
- [ ] **Restart:** pull the power once. The booth comes back without a keyboard.
- [ ] **Long run:** take 50 strips in a row and check speed and free disk space.
- [ ] **Update:** run **Update Booth** once, then go back with `previous-booth.cmd`.

## Not confirmed

- Whether anything works on the Mini PC, the Canon, or the HiTi. No test has been reported.
- Whether the QR download works with a real storage account and real phones.
- What the HiTi driver tells Windows about paper and errors. Item 5 depends on it.
- Whether the Windows version of LumaBooth shows the remaining paper. Only the Apple version has a source [20].
- Whether LumaBooth for Windows has the same timing settings as the Apple guide [13].
- What the statistics of LumaBooth contain, and whether they can be exported.
- Whether LumaBooth continues a strip after a crash, reconnects a webcam by itself, or deletes photos after a set time.
- Whether LumaBooth needs the internet to activate, how long it runs offline, and what happens when a subscription ends.
- LumaBooth details based on older sources [6], [9], [12], and [19] may have changed.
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
