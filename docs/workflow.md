# Booth workflow

How the **Sulyap Talâ** booth works from the first tap to the printed strip. This page is the reference for every change to the booth. Written 2026-12-28 against `868eacb`.

**Rules for changes**

- Every agent checks its change against this page and lists each difference in its handoff.
- If code and page disagree, that is a finding. Do not silently change either one.
- Change this page first, in the same pull request, when the owner wants another behavior.
- Each part is marked **Built**, **Next**, or **Phase 2**. Only **Built** describes the code today.

Settings are written as in the config, for example `collage.cntdwn_time`. The [roadmap](roadmap-phases.md) has the order of work, and [Windows booth](faq/windows-booth.md) the devices and the test plan.

## Overview

```text
IDLE ──tap──> SELECT ──design chosen──> CAPTURE ──last photo──> REVIEW ──Looks good──> PROCESS ──> RESULT ──Done──> IDLE
  ^             │ only one design:         │  ^                    │  ^                                 │
  │             │ skipped                  │  └──retake one photo──┘  │                                 │
  │             └──X──> IDLE               └──X──> IDLE               └── a retake returns here         │
  └────────────────────────── Start over, idle timers, Done ──────────────────────────────────────────┘
```

| State | Status | Leaves with | Automatic exit |
| --- | --- | --- | --- |
| Idle | Built | Tap to start | Attract picture after `screensaver.timeout_minutes` (3) |
| Select | Built | A design, or X | `collage.idle_timeout` (120 s) |
| Capture | Built | Last photo, or X | `collage.idle_timeout` while the camera is missing or a question is open |
| Review | Built | Looks good, Start over, or one photo | Continues after `collage.review_time` (20 s) |
| Process | Built | Strip is ready, or an error | None, the server always answers or the request fails |
| Result | Built | Done, Retake, or Delete | `picture.time_to_live` (90 s) |

Values in brackets are the defaults.

## 1. Idle and attract

**Built**

- Cream background, unchanged Sulyap Talâ logo, and one large **Tap to start** button.
- After 3 minutes the attract picture appears: the whole brand banner with the opening hours, Tuesday to Sunday, 12PM to 7PM. The hours are part of the artwork. A tap returns to the start.
- Staff enter through a small, quiet lock in the corner, or six taps on the hidden corner. Both ask for the staff PIN and exist only while `login.staff_panel` is on.
- The camera closes 3 minutes after the last photo.

## 2. Strip design and number of photos

**Built**

- **Tap to start** opens cards. Each has a preview, a name, and the number of photos.
- Designs with the same `group` share one card. After the tap, guests choose the number of photos, for example 3 or 4. If all designs are in one group, this question comes first.
- **Only one design is on:** this state is skipped, and capture starts at once.
- **No design is on, or none is valid:** the booth uses `collage.layout`, today `1x4-02` with 4 photos. A broken design is left out and logged. It never stops the booth.
- **X** and `collage.idle_timeout` return to the start.
- **Retake** on the result page opens this state again.
- **Keys and remote buttons** open the cards too, but cannot choose. While the cards are open, only a tap, the Enter key on a card, or the rotary encoder chooses a design.
- The choice belongs to this strip only. The next guest starts without it.
- The server decides which designs exist and how many photos they need. It never trusts a layout or a number from the page.

Today the app has a simpler selection of built-in layouts in a pop-up (`collage.allow_selection`, `template/components/collageSelection.php`). It stays for other installations. Once at least one valid design exists, strip designs replace it and `collage.layout`.

## 3. Capture loop

**Built.** For each photo of the strip:

1. The camera opens, or continues if it is still open. It stays open between photos and for 3 minutes afterwards.
2. The countdown ring runs in the top right corner, away from faces. Photo 1 uses `collage.first_cntdwn_time`. The others and all retakes use `collage.cntdwn_time`. With 0, photo 1 uses the same time as the others.
3. The booth takes the photo and sends it to the server with its own `captureId`.
4. The photo is shown for `collage.continuous_time`, and its place in the filmstrip fills.

- **Filmstrip:** one place per photo of the chosen design. The next one has a white frame.
- **X:** before the first photo it returns to the start. Later it asks once. While a photo is being saved, it waits for the answer first. A canceled shot is never taken later.

| Problem | What guests see | What the booth does |
| --- | --- | --- |
| Camera starts slowly | First number of the countdown | Waits up to 2.5 s, then shows a message |
| Camera is unplugged or used by another program | Message with **Try again** and **Home** | Tries again by itself and continues with the same photo |
| Canon sleeps and sends a still picture | Message to wake the camera | `preview.detect_sleep` notices it and never takes that picture |
| Server does not answer | Nothing, or a retry message | Sends the photo again if `picture.retry_on_error` is above 0. The same `captureId` prevents doubles. |

## 4. Review and retake of one photo

**Built.** On when `collage.review` is on.

- All photos are shown. **Looks good** makes the strip.
- **Start over** discards them and returns to the start.
- A tap on a photo takes only that one again and returns here. The others stay. **X** during the retake keeps the old photo.

## 5. Result, share, and print

**Built**

- Calm cream page with the strip and a large **Print** button.
- **Copies:** guests choose if `print.max_multi` is above 1. The server refuses more.
- **Limits:** `print.session_limit` per guest and `print.limit` per event. The server counts. At the guest's limit, **Print** is off and a message points to the staff. At the event limit, printing is locked until staff unlock it.
- **A session** ends with Done, X, Start over, Delete, or an automatic return to the start. It does not end with a reload or **Retake**.
- **Automatic print:** with `print.auto`, each strip prints once, without the filter that guests choose later.
- **Print sheet:** 1200 x 1800 px at 300 DPI with two identical 600 x 1800 px strips. `PrintSheetUtility` is the only place that builds it, and prints are never repeated automatically.
- **QR code:** opens the photo over the local Wi-Fi. The button appears only when `qr.address` gives phones an address they can open.
- **Done** returns to the start. **Filter** and **Retake** are smaller. **Delete** is set apart and asks first.
- A standing line sends guests to the staff if no strip comes out, because the browser cannot see an empty paper tray.

## 6. Queue, recovery, and staff

**Built**

| Data | Kept where | After a failure |
| --- | --- | --- |
| Photo during upload | Memory of the page | Sent again with the same `captureId` |
| Finished photos and strips | Disk of the booth PC (`data/images`) | Survive reloads, power cuts, and updates |
| Making the strip | Server | Sent again twice after a lost connection, and the first result is returned |
| Online uploads, deletions, and e-mails | Outbox on disk (`OutboxService`) | Tried again after 30 s, then more slowly up to every 5 minutes. A job that the other server refuses 10 times stops until staff send it again. |
| Prints | Not queued | Never repeated. Staff print again from the staff panel. |

- **Reload and navigation:** the booth asks the server first. If it does not answer, the page stays and shows a waiting screen.
- **Staff panel:** restart or choose the camera, print one of the last strips again, send waiting items, reload, open the settings. It locks itself 10 minutes after the last action, or with **Lock**.
- **Leaving the booth:** Alt+F4 on a keyboard, then **Booth Setup**.
- **Updates:** only with **Update Booth**, never by themselves. The old version comes back if the new one does not work.

## Differences from the owner's request

| Request | What the booth does | Why |
| --- | --- | --- |
| IndexedDB queue in the browser | Queue on the disk of the booth PC | The server runs on the same PC. A second copy in the browser would hold guest photos that nobody deletes, and could print or send twice. |
| `beforeunload` warning | Checks the server before each reload | The warning is a browser pop-up. It can cover the kiosk until staff close it, and it does not protect against a power cut. |
| Hidden lock | Small visible lock and the hidden corner | The owner approved the visible lock in Phase 1. |

A photo that is being sent at the moment of a power cut is lost. An IndexedDB copy would only help in that second.

## Contract: strip design

**Built.** Each design has its own folder, `private/strips/<id>/`, with `strip.json` and its picture. Updates keep `private/`, and the updater backs it up.

```json
{
  "schemaVersion": 1,
  "id": "classic-4",
  "name": "Classic",
  "enabled": true,
  "group": "classic",
  "shotCount": 4,
  "canvas": { "width": 600, "height": 1800 },
  "overlayPng": "overlay.png",
  "slots": [
    { "index": 1, "x": 39, "y": 72, "w": 522, "h": 360, "fit": "cover" },
    { "index": 2, "x": 39, "y": 504, "w": 522, "h": 360, "fit": "cover" },
    { "index": 3, "x": 39, "y": 936, "w": 522, "h": 360, "fit": "cover" },
    { "index": 4, "x": 39, "y": 1368, "w": 522, "h": 360, "fit": "cover" }
  ]
}
```

| Field | Rule |
| --- | --- |
| `schemaVersion` | `1` |
| `id` | Same as the folder name. 1 to 40 characters: `a-z`, `0-9`, `-` |
| `name` | 1 to 40 characters, shown to guests |
| `enabled` | Optional, `true` if missing |
| `group` | Optional. Designs with the same value share one card. Each needs another `shotCount`. |
| `shotCount` | 1 to 6, and the same as the number of slots |
| `canvas` | Exactly 600 x 1800 |
| `overlayPng` | Optional. PNG file in the same folder, 600 x 1800 px, transparent where photos show |
| `slots[].index` | Number of the photo. Each number from 1 to `shotCount` exactly once. Photo 1 goes to the slot with `index` 1, wherever it is on the strip. |
| `slots[].x`, `y`, `w`, `h` | Whole pixels, inside the canvas, at least 50 px wide and high |
| `slots[].fit` | `cover` fills the slot and crops the edges. `contain` shows the whole photo with a white border. |

- Unknown fields are refused, so typing mistakes are noticed. `strip.json` may have 64 KB and the picture 10 MB.
- At least a tenth of each slot must be see-through in the overlay.
- If two designs share `group` and `shotCount`, only the first one by `id` is used.
- The first photo decides. The booth copies the design to `var/strips`, so changing or deleting it does not affect a strip that is being taken.
- The settings for frame, background, placeholder, polaroid effect, and text do not change a design. Filters, flipping, and turning by 90 degrees do.
- Drawing order: white canvas, photos, then the overlay on top.
- The filmstrip, the review, and the print all use this file. No size or count is repeated in code.
- `src/Collage.php` draws the strip as it does today. A design is translated into its layout format. There is no second renderer.
- A design changes only its own folder. `@page` rules, the print sheet, and the camera code stay as they are.

## Strip designs page

**Phase 2,** agent `admin-customizer`. A page in **Booth Setup** to import Canva PNGs and place the photos.

- **Import:** PNG only, 600 x 1800 px or the same shape and larger, then scaled down. It must have transparent areas. Anything else is refused with a clear reason.
- **Place photos:** drag and resize boxes on the picture, or type X, Y, W, and H. Snap, reset, and a suggestion from the transparent areas.
- **Order:** each box shows its photo number, and staff can swap them.
- **Preview:** drawn by the real renderer with sample photos, plus a test print.
- **Save:** writes the file above, checked by the same server code that reads it. The admin login and CSRF token are required.
- **Artwork:** the picture is stored unchanged. The built-in strip stays as the fallback and cannot be deleted.
