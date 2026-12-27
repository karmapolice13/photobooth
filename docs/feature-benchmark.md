# Feature benchmark

How this fork compares with established photobooth apps, and what to build next. Written 2026-12-27 against `fef2ca8`.

**Status: awaiting user pick.** Nothing in the backlog is approved yet.

## Method

- Scores come from reading this repository. A setting counts only when code uses it.
- Compared with [LumaBooth](https://dslrbooth.com/dslrBooth-Photo-Booth-Software) (formerly dslrBooth), [Breeze Booth](https://www.breezesoftware.com/breeze-booth), [Simple Booth HALO](https://www.simplebooth.com/ipad-photo-booth-app), [Booth.Events](https://apps.apple.com/ms/app/id1519464692), and the open source [photobooth-app](https://pypi.org/project/photobooth-app/).
- Product claims come from vendor pages and store listings, read through search summaries. None of the products were tested.
- The booth is a self-hosted PHP app. GitHub Pages can host only its docs, so effort is judged against the PHP and jQuery code.

## Scores

### Capture and session flow

| Capability | Score | Evidence in this fork | Elsewhere |
| --- | --- | --- | --- |
| Countdown | Present | `api.countdown` in `assets/js/core.js`; separate times for photo, collage, video, and custom; sounds and cheese image | Not compared |
| GIF and boomerang | Partial | `api/applyVideoEffects.php` makes both with ffmpeg, but needs a server-side `take_video` command. The browser camera cannot record. | LumaBooth, HALO (GIF), photobooth-app |
| Burst | Partial | Continuous collage in `assets/js/core.js`; four video frames to a strip in `api/applyVideoEffects.php` | Not confirmed |
| Retake one shot | Partial | `collageRetake` in `assets/js/core.js`. Latest shot only, and hidden when `collage.continuous` is on, which is the default. | LumaBooth has retake; per-shot retake not confirmed |
| Filters | Present | 25 filters plus "plain" in `src/Enum/ImageFilterEnum.php` | Not compared |
| Beauty and LUT filters | Missing | None found | Not confirmed |
| Live frame preview | Partial | `preview.showFrame`, only with the `contain` and `scale-down` preview styles (`assets/js/core.js`) | Not confirmed |

### Layouts, branding, and output

| Capability | Score | Evidence in this fork | Elsewhere |
| --- | --- | --- | --- |
| Declarative templates | Present | JSON layouts in `template/collage/`; editor in `admin/generator/index.php` | LumaBooth template editor |
| Frames and event text | Present | `applyFrame` and `applyText` in `src/Image.php` | LumaBooth |
| Date stamp | Missing | Text lines are fixed strings with no date placeholder | Not confirmed |
| QR and email | Present | `api/qrcode.php`, `api/sendPic.php`, guest page `view.php` | LumaBooth, Breeze Booth, HALO |
| Phone share sheet | Missing | `view.php` offers download only | LumaBooth and HALO use native sharing |
| Print controls | Present | Frame, text, QR, crop, copies, and limit in `api/print.php` | LumaBooth prints 4x6 and 2x6 strips |
| DPI and bleed | Partial | Built-in layouts are 1800x1200 px, which is 6x4 in at 300 DPI. Guides exist only on the test pages (`Image::PRINT_GUIDE_VERTICAL_BLEED`). | Not confirmed |

### Reliability and kiosk operations

| Capability | Score | Evidence in this fork | Elsewhere |
| --- | --- | --- | --- |
| Offline capture queue | Missing | No IndexedDB or service worker | Breeze Booth can run fully offline |
| Retry of uploads and mail | Missing | FTP and mail are sent once. `mail.send_all_later` stores addresses only. | LumaBooth supports offline sharing |
| Scan queue | Out of Scope | No scanner exists | Not compared |
| Camera fallback and switching | Missing | `assets/js/preview.js` treats all errors alike and has no `deviceId` | photobooth-app supports several cameras |
| Wake Lock | Missing | None found | Not confirmed |
| Attract screen | Present | `assets/js/screensaver.js` with image, video, folder, and gallery modes | Not compared |
| Locked operator menu | Partial | Hidden tap shortcut (`assets/js/adminshortcut.js`) and admin PIN login (`login/index.php`), but login is off by default and there is no recovery panel | LumaBooth lock screen |
| Auto-reset | Partial | `api.resetTimeOut` in `assets/js/core.js`. It does not run while a collage waits for the next shot. | Not compared |

### Event operations and compliance

| Capability | Score | Evidence in this fork | Elsewhere |
| --- | --- | --- | --- |
| Guest consent | Missing | Only an AI upload notice in `template/components/ai.modal.php` | Booth.Events consent screen; Breeze Booth consent data |
| Data retention | Partial | Manual reset in `api/admin.php`. No schedule, and it does not remove FTP copies. | Not confirmed |
| Usage counters | Partial | Print count (`src/Service/PrintManagerService.php`), file counts (`lib/configsetup.inc.php`), AI usage. No shot count per event and no pending queue. | Not confirmed |

## Where this fork is already strong

Server-side DSLR and Pi camera capture, hardware buttons and rotary encoder, chroma keying, background removal, AI themes, print limits, theme import and export, and USB sync. Protect these while adding features.

## Backlog

Effort: S is one small PR, M is one normal PR, L is several. "Step" is the build order in the [ground rules](https://github.com/karmapolice13/photobooth/blob/dev/.agents/docs/kiosk-agents.md).

### Now

| # | Upgrade | Impact | Effort | Owner | Step |
| --- | --- | --- | --- | --- | --- |
| 1 | Never lose, swap, or duplicate a photo on the server; protect stored guest data | High | M | `queue-resilience` | 1 |
| 2 | Never reload while the server is unreachable; time out abandoned collages | High | M | `kiosk-pwa-imaging` | 2 |
| 3 | Named camera errors, unplug detection, and camera picker | High | M | `camera-recovery` | 3 |
| 4 | Optional consent and privacy notice before the first capture | High | S | `kiosk-pwa-imaging` | New |
| 5 | Retake in continuous collage mode | Medium | S | `kiosk-pwa-imaging` | New |

### Next

| # | Upgrade | Impact | Effort | Owner | Step |
| --- | --- | --- | --- | --- | --- |
| 6 | Browser queue and collage resume | High for tablets, low when browser and server share a machine | L | `queue-resilience` | 4 |
| 7 | Retry queue for FTP and mail | High | M | `queue-resilience` | 5 |
| 8 | Operator panel behind a PIN, with pending count, camera picker, and Wake Lock | High | M | `kiosk-pwa-imaging` | 7 |
| 9 | Optional auto-delete after N days, never touching unsent items | Medium | M | `queue-resilience` | New |
| 10 | Date and event placeholders in photo, collage, and print text | Medium | S | `kiosk-pwa-imaging` | New |
| 11 | Share button on `view.php` | Medium | S | `kiosk-pwa-imaging` | New |

The share button needs HTTPS on the guest's phone, so it falls back to download on a plain local network.

### Later

| # | Upgrade | Impact | Effort | Owner |
| --- | --- | --- | --- | --- |
| 12 | Service worker and manifest polish (step 6) | Medium | M | `queue-resilience`, `kiosk-pwa-imaging` |
| 13 | Boomerang and GIF from the browser camera | Medium | L | `camera-recovery`, `kiosk-pwa-imaging` |
| 14 | Retake any shot from a collage review screen | Medium | M | `kiosk-pwa-imaging` |
| 15 | LUT filters loaded from files | Low | M | `kiosk-pwa-imaging` |
| 16 | Shots, prints, and failures per event | Low | S | `kiosk-pwa-imaging` |
| 17 | Bleed and safe-area guides in the layout editor | Low | M | `kiosk-pwa-imaging` |

`release-ci` adds tests and docs for each item.

## Skip for now

| Feature | Reason |
| --- | --- |
| DSLR control from the browser | The server already does this |
| SMS sharing | Needs a paid gateway and stores phone numbers |
| More cloud AI services | Several are already supported |
| Beauty filters | Needs face detection, which is slow on a Raspberry Pi |
| Direct posting to social networks | Needs app approval and guest logins; the share sheet covers it |
| 3D wigglegrams | Needs a multi-camera rig |
| Remote fleet dashboard | Needs a hosted service |
| QR or ticket scanning | No use case defined yet |
