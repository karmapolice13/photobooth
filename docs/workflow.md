# Booth workflow

How the **Sulyap Talâ** booth works from the first tap to the printed strip. This page is the reference for every change to the booth. Written 2026-12-28 against `868eacb`.

**Rules for changes**

- Every agent checks its change against this page and lists each difference in its handoff.
- If code and page disagree, that is a finding. Do not silently change either one.
- Change this page first, in the same pull request, when the owner wants another behavior.
- Each part is marked **Built**, **Next**, or **Phase 2**. Only **Built** describes the code today.

Settings are written as in the config, for example `collage.cntdwn_time`. The [roadmap](roadmap-phases.md) has the order of work, and [Windows booth](faq/windows-booth.md) the devices and the test plan. The calls, fields, and errors behind each step are in [System calls](syscall.md).

## Where the booth is used

- **In the shop:** the daily use, Tuesday to Sunday, 12PM to 7PM. This page describes it.
- **At events:** the owner also wants to offer the booth for weddings, baptisms, birthdays, and similar events. Asked for on 2026-12-28.

The guest flow stays the same at events. Everything must work there without internet. Only the QR download waits until a connection is back.

| Need of an event | Status |
| --- | --- |
| Own strip design with names and date | Built: **Strip Designs**, from Canva or as a design file |
| Own guest screens | Built for 1.3.0: **Booth Screens** |
| Limit of prints for the event and for each guest | Built: `print.limit`, `print.session_limit` |
| Number of strips and prints | Built for 1.3.0: **Daily Summary**, by day. For each event, built for 1.5.0: **Events** |
| Buttons on the start page for the event | Built for 1.4.0: [start page switches](#contract-start-page-switches) |
| Photos of the event for its guests or its host | Built for 1.5.0: [copy on a USB stick](#contract-usb-copy-for-the-host) for the host. Later, if needed: gallery in the booth's Wi-Fi |
| One step to change between shop and event, and back | Built for 1.5.0: [event mode](#contract-event-mode) |

New features should keep events in mind: no fixed shop texts on guest screens, and photos of one event never appear at the next one.

## Overview

```text
IDLE ──tap──> SELECT ──design chosen──> CAPTURE ──last photo──> REVIEW ──Looks good──> LOOK ──> PROCESS ──> RESULT ──Done──> IDLE
  ^             │ only one design:         │  ^                    │  ^                                                        │
  │             │ skipped                  │  └──retake one photo──┘  │                                                        │
  │             └──X──> IDLE               └──X──> IDLE               └── a retake returns here                                │
  └────────────────────────── Start over, idle timers, Done ───────────────────────────────────────────────────────────────────┘
```

| State | Status | Leaves with | Automatic exit |
| --- | --- | --- | --- |
| Idle | Built | Tap to start | Attract picture after `screensaver.timeout_minutes` (3) |
| Select | Built | A design, or X | `collage.idle_timeout` (120 s) |
| Get ready | Built | Start now, or Back | Countdown after `collage.ready_seconds` (15 s). At 0, start page after 60 s |
| Capture | Built | Last photo, or X | `collage.idle_timeout` while the camera is missing or a question is open |
| Review | Built | Looks good, Start over, or one photo | Continues after `collage.review_time` (20 s) |
| Look | Built for 1.7.0 | Make my strip, or Back to photos | Continues after `collage.review_time` with the look that is chosen |
| Process | Built | Strip is ready, or an error | None, the server always answers or the request fails |
| Result | Built | Done, Retake, or Delete | `picture.time_to_live` (90 s) |

Values in brackets are the defaults.

## 1. Idle and attract

**Built**

- Cream background, unchanged Sulyap Talâ logo, and one large **Tap to start** button, or two buttons if single photos are on, too.
- After 3 minutes the attract picture appears: the whole brand banner with the opening hours, Tuesday to Sunday, 12PM to 7PM. The hours are part of the artwork. A tap returns to the start.
- During an event, the attract picture is the logo with the screen of the event and the line of the hosts, without the hours of the shop.
- Staff enter through a small, quiet lock in the corner, or six taps on the hidden corner. Both ask for the staff PIN while `login.staff_panel` is on. The lock can be hidden, see [start page switches](#contract-start-page-switches).
- With `ui.privacy_notice` on, the small button **Privacy** beside the lock opens the [privacy notice](#contract-privacy-notice). Off by default.
- The camera closes 3 minutes after the last photo.

### Contract: privacy notice

**Built for 1.8.1.** Tells guests what happens with their photos.

- **Settings:** in **Frontpage**, group **Privacy notice**: `ui.privacy_notice` (off by default), `ui.privacy_text` (own text, up to 300 characters and 8 lines), and `ui.privacy_contact` (up to 80 characters). Both texts are plain text and can be empty. Selfie mode does not have the notice.
- **Only facts:** the sentences come from what the booth does now, and staff cannot change them. Own text is added below. The notice never says that the shop follows a law.

| Sentence | Shown |
| --- | --- |
| Photos are taken to make and print the pictures | Always. Without printing, "and print" is left out |
| They stay on this booth for about some days | If the [photo cleanup](#contract-photo-cleanup) is on, the owner agreed to it, and no event runs |
| They stay on this booth until our staff delete them | In all other cases, also during an event |
| A copy goes online, with a random and private link for some days | If new strips get a link: **QR Download** is on and tested, or the event has it on |
| A copy goes to our own web server | If the older FTP upload is on |
| The line of the hosts | During an event with `host_line`, with the same words as on the start page |
| Guests can ask the staff to delete their photos | Always |

- **Window:** it opens only while the start page waits for guests. It closes with **Close**, a tap beside it, Escape, or by itself after 60 seconds. It never starts a photo.
- **Keys and remote buttons:** a key for photos closes the window, and its next press starts the photo. A remote button closes it and starts the photo at once.
- **Changes:** the notice is part of the version of the start page in `api/stripMenu.php`, so an open start page loads it again within half a minute, but never while somebody reads it.
- The button is hidden during the question after a crash and on the attract picture.

## 2. Strip design and number of photos

**Built**

- **Tap to start** opens cards. Each has a preview, a name, and the number of photos.
- **Folders:** if the owner made folders, guests first choose a theme, for example Plain or Summer. Each card shows the name, up to 3 strips, and how many strips the folder has. Designs without a folder are in **More strips**. With only one entry, this step is left out. A folder with one strip opens the next step at once.
- **Back** goes one step up. On the get ready page, it returns to the folder of the chosen strip.
- Designs with the same `group` share one card. After the tap, guests choose the number of photos, for example 3 or 4. If all designs are in one group, this question comes first.
- **Only one design is on:** this state is skipped, and the [get ready page](#contract-get-ready-page) opens. If that page is off, capture starts at once.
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
4. A short, soft white flash shows that the photo was taken (`ui.shutter_animation`). It needs `ui.animations`, too.
5. The photo is shown for `collage.continuous_time`, and its place in the filmstrip fills.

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

- All photos are shown. **Looks good** goes on to the [look](#contract-looks-for-guests), or makes the strip if that page is off.
- **Start over** discards them and returns to the start.
- A tap on a photo takes only that one again and returns here. The others stay. **X** during the retake keeps the old photo.

## 5. Result, share, and print

**Built**

- Calm cream page with the strip and a large **Print** button.
- **Copies:** guests choose if `print.max_multi` is above 1. The server refuses more.
- **Limits:** `print.session_limit` per guest and `print.limit` per event. The server counts. At the guest's limit, **Print** is off and a message points to the staff. At the event limit, printing is locked until staff unlock it with the staff PIN, the rental PIN, or the admin PIN. Without a staff or rental PIN, the button on the start page needs none.
- **A session** ends with Done, X, Start over, Delete, or an automatic return to the start. It does not end with a reload or **Retake**.
- **Automatic print:** with `print.auto`, each strip prints once, with the look that guests chose before. A look from the last page is not on this print.
- **Print sheet:** 1200 x 1800 px at 300 DPI with two identical 600 x 1800 px strips. `PrintSheetUtility` is the only place that builds it, and prints are never repeated automatically.
- **QR code:** with **QR Download** on, the code beside the strip opens it with mobile data ([contract](#contract-qr-download-with-mobile-data)). Without it, the code opens the photo over the local Wi-Fi, and its button appears only when `qr.address` gives phones an address they can open.
- **Done** returns to the start. **Filter** and **Retake** are smaller. **Delete** is set apart and asks first.
- A standing line sends guests to the staff if no strip comes out, because the browser cannot see an empty paper tray.
- After a print, guests see the [thank-you page](#contract-thank-you-page).

## 6. Queue, recovery, and staff

**Built**

| Data | Kept where | After a failure |
| --- | --- | --- |
| Photo during upload | Memory of the page | Sent again with the same `captureId` |
| Finished photos and strips | Disk of the booth PC (`data/images`) | Survive reloads, power cuts, and updates |
| Making the strip | Server | Sent again twice after a lost connection, and the first result is returned |
| Online uploads and deletions | Outbox on disk (`OutboxService`) | Tried again after 30 s, then more slowly up to every 5 minutes. |
| Prints | Not queued | Never repeated. Staff print again from the staff panel. |

- **Reload and navigation:** the booth asks the server first. If it does not answer, the page stays and shows a waiting screen.
- **Staff panel:** restart or choose the camera, print one of the last strips again, send waiting items, reload, change the paper counter, open the settings. It warns when the drive with the photos has less than 5 GB free, and more clearly below 1 GB (`DiskSpace`). It closes 2 minutes after the last action, or with **Lock**. The server also ends the access 10 minutes after the last request.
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

**Built.** Version 2 adds sheets, templates without holes, and settings for each photo. Files with version 1 stay valid.

Each design has its own folder, `private/strips/<id>/`, with `strip.json` and its pictures. Updates keep `private/`, and the updater backs it up.

```json
{
  "schemaVersion": 2,
  "id": "holidays",
  "name": "Happy Holidays",
  "enabled": true,
  "group": "holidays",
  "shotCount": 2,
  "sheetMode": "two-up-sheet",
  "renderLayer": "underlay",
  "canvas": { "width": 1200, "height": 1800 },
  "templateImage": "template.png",
  "slots": [
    { "index": 1, "x": 60, "y": 60, "w": 480, "h": 700, "fit": "cover" },
    { "index": 2, "x": 60, "y": 800, "w": 480, "h": 700, "fit": "cover", "zoom": 1.2, "panX": 0, "panY": -20 },
    { "index": 1, "x": 660, "y": 60, "w": 480, "h": 700, "fit": "cover" },
    { "index": 2, "x": 660, "y": 800, "w": 480, "h": 700, "fit": "cover", "rotation": 5, "flip": "horizontal", "filter": "grayscale" }
  ]
}
```

| Field | Rule |
| --- | --- |
| `schemaVersion` | `2`. Version 1 has `overlayPng` instead of `templateImage`, no `sheetMode` and `renderLayer`, and only the first six slot fields. It is read as a single strip with an overlay. |
| `id` | Same as the folder name. 1 to 40 characters: `a-z`, `0-9`, `-` |
| `name` | 1 to 40 characters, shown to guests |
| `enabled` | Optional, `true` if missing |
| `group` | Optional. Designs with the same value share one card. Each needs another `shotCount`. |
| `shotCount` | Number of photos that guests take, 1 to 6 |
| `sheetMode` | `single-strip`: one 2x6 inch strip, printed twice. `two-up-sheet`: the whole 4x6 inch sheet, printed as it is. Its two halves may look different. `full-sheet` (since version 3, only from the [Template Editor](#contract-template-editor)): the whole sheet [without a cut](#contract-whole-prints-without-a-cut). |
| `canvas` | 600 x 1800 for `single-strip`, 1200 x 1800 for `two-up-sheet`, 1200 x 1800 or 1800 x 1200 for `full-sheet` |
| `renderLayer` | `overlay`: photos first, then the template with see-through holes on top. `underlay`: the template first, then the photos in their boxes on top. |
| `templateImage` | PNG or JPG in the same folder, exactly the size of the canvas. An `overlay` must be a PNG. Optional for an `overlay`, required for an `underlay`. |
| `slots` | 1 to 12 entries. Each photo from 1 to `shotCount` is used at least once. |
| `slots[].index` | Number of the photo in this slot. Photo 1 goes to every slot with `index` 1, wherever it is. The same number in both halves of a sheet makes twin strips. |
| `slots[].x`, `y`, `w`, `h` | Whole pixels, inside the canvas, at least 50 px wide and high. On a sheet, a slot must not cross the cut at x = 600. |
| `slots[].fit` | `cover` fills the slot and crops the edges. `contain` shows the whole photo with a white border. |
| `slots[].zoom` | Optional, 1 to 4, default 1. Enlarges the photo inside its slot. |
| `slots[].panX`, `panY` | Optional, -100 to 100, default 0. Moves the photo by this share of the part that is cut off, so it never leaves a gap. -100 shows the left or upper edge, 100 the right or lower edge of the photo, after flipping and before turning. |
| `slots[].rotation` | Optional, -180 to 180 degrees clockwise, default 0. Turns the photo inside its slot. With `cover`, it is enlarged until no corner is empty. |
| `slots[].flip` | Optional: `none`, `horizontal`, `vertical`, or `both`. Applied after the camera setting `picture.flip`. |
| `slots[].filter` | Optional, one of the filters of the app. This slot keeps it, even if guests choose another filter. |
| `season` | Optional. When the design is offered, see [seasons](#contract-seasons). |
| `dates` | Optional. Boxes for the date, see [date on the strip](#contract-date-on-the-strip). |
| `artwork` | Optional, version 4. The items of the [Template Editor](#contract-template-editor). |

- Unknown fields are refused, so typing mistakes are noticed. `strip.json` may have 64 KB and each picture 10 MB.
- With an `overlay`, at least a tenth of each slot must be see-through.
- If two designs share `group` and `shotCount`, only one is used. Only designs that are on for today count. Own designs come before seasonal ones, then the first `id` wins.
- The first photo decides. The booth copies the design to `var/strips`, so changing or deleting it does not affect a strip that is being taken.
- The settings for frame, background, placeholder, polaroid effect, and text do not change a design. Filters, flipping, and turning by 90 degrees do.
- Drawing order: white canvas, then photos and template as `renderLayer` says. Nothing is ever drawn into the template file.
- The filmstrip shows `shotCount` places, not the number of slots. The filmstrip, the review, and the print all use this file. No size or count is repeated in code.
- `src/Collage.php` draws the strip. A design is translated into its layout format. There is no second renderer.
- A design changes only its own folder. `@page` rules, the print sheet, and the camera code stay as they are. A `two-up-sheet` already has the size of the print sheet, so `PrintSheetUtility` prints it unchanged, on the printer that is set for strips, because it needs the cut.

## Strip designs page

**Built.** A page in **Booth Setup** (`admin/strips`) to import templates and place the photos.

- **Import:** PNG or JPG in the shape of a strip (1:3) or a sheet (2:3). Up to 40 MB and 40 megapixels. Larger sizes are scaled down, smaller ones are refused. The sides may differ from the exact shape by 2%, and the picture is then stretched to fit. The page suggests `single-strip` or `two-up-sheet` from the shape, and `overlay` or `underlay` from the transparency. Pictures of another shape, such as a poster that shows strips, are refused with a clear reason.
- **Place photos:** drag and resize boxes on the template by touch or mouse, or type X, Y, W, and H. Snap, reset, and a suggestion from the see-through areas.
- **Two strips on a sheet:** places are linked across the halves (`linkedSlotId`), see [Canva sheets](#contract-canva-sheets-and-print-alignment). Without links, each half is edited on its own.
- **Order:** each box shows its photo number, and staff can change or swap them.
- **Each photo:** fit, zoom, pan, rotation, flip, and filter. The boxes show their number in a plain color, as in the Template Editor. **Sample photos** or **Move photo** shows photos in them.
- **Cut out photo areas:** an optional helper for a template without holes. It makes the boxes, or a plain-colored area inside them, see-through and saves the result as a new file. The imported picture stays as it is.
- **Preview:** drawn by the real renderer with sample photos, plus a test print.
- **Save:** checked by the same server code that reads the file. The admin login and CSRF token are required. Then the page goes back to the list and shows the design there.
- **Manage:** turn on or off, rename, duplicate, and delete after a question. A deleted design stays in `private/strips/.deleted` for 30 days. The built-in strip stays as the fallback and cannot be deleted.
- **Seasonal designs:** turn a season or a single design on or off, change its dates, or copy it to change it.
- **Date:** place the date of the visit on the strip.
- **Files:** download a design as a ZIP or as a picture, upload it again, or replace only its picture. See [design files](#contract-design-files).
- **Artwork:** an imported picture is never redrawn or recolored.

## Contract: Template Editor

**Built.** A page (`admin/templates`) to make a strip design from blank. It has its own entry in the menu, and its first page lists the designs that were made there. The result is a normal strip design. The booth, events, and prints do not know that it came from here.

- `strip.json` has version 4 with `artwork`: `background` (a color) and `items`, from the back to the front. Up to 60 items with the types `photo`, `picture`, `text`, `rect`, `ellipse`, `qr`, and `date`. The fields and limits are in `src/Utility/StripArtwork.php`. Every field is required, and unknown ones are refused. A design without `artwork` keeps version 2 or 3.
- **Who draws:** the browser draws the template with see-through places for the photos (`assets/js/admin/templateDraw.js`) and sends it as an imported picture. `renderLayer` is `overlay`. The booth uses only `templateImage`, `slots`, and `dates`. It never reads `artwork`, so it is not part of the version of a design.
- **Photos:** a turned photo box becomes an upright slot around it with the same `rotation`. Slots stay inside their strip. On a sheet, they never cross the cut.
- **While editing,** photo boxes are white with the number of their photo, so nothing distracts from the design. Staff can choose another color, or show photos in them with **Sample photos**. The choice stays in the browser (`photobooth-photo-boxes`) and is never part of the design. The preview always has them.
- **Date:** written by the booth in front of the template, one for each strip, not turned.
- **Pictures** of items are `art-<16 characters>.png` or `.jpg` in the folder of the design, up to 2400 px. Copies and design files include them. Pictures that no item uses are removed when the design is saved.
- **Fonts:** 14 fonts with the SIL Open Font License in `resources/fonts/templates`, and TTF files of the shop in `private/fonts`.
- **Layers:** the list shows the item in front first. Staff can drag layers, hide, lock, duplicate, and delete them. A hidden photo box is not taken.
- **Another picture:** if a design file or picture from another program replaces the template, `artwork` is dropped, because it no longer matches.
- Work that is not saved stays in the browser (`photobooth-template-draft`).
- The whole sheet [without a cut](#contract-whole-prints-without-a-cut) is one of the papers to start with.

## Contract: whole prints without a cut

**Built for 1.8.0, not tested on a HiTi yet.** Approved by the owner on 2026-12-29. The same HiTi is saved in Windows twice: "HiTi Strips" cuts, "HiTi Full 4x6" does not.

- **Design:** `sheetMode` is `full-sheet`. Photos and the date may cross the middle, there is one date at most, and boxes are never linked. A sideways design is turned for the print. `strip.json` needs `artwork`, because only the Template Editor can make and change it.
- **Which paper is in use:** `var/paper.json` with `{"paper": "strips"}` or `{"paper": "full"}`. Only the shortcut **Switch Printer Paper** writes it. Without the file, nobody has set up two printers, and strips are expected. Updates keep the file, and backups do not have it, because it belongs to the PC.
- **Never both:** guests see only designs for the paper in use (`StripDesignService::filterByPaper()`). If all designs that are on need the other paper, they are shown all the same, so guests can always start.
- **An event** has strips or whole prints, never both. The start names a wrong paper but does not stop, because staff can switch afterwards. While the paper is wrong, the **Events** page and the staff panel say so, also after the event, when the shop needs strips again.
- **The switch** (`resources/windows/switch-paper.ps1`) waits until the booth is closed, makes the other printer the default one, writes the file, and offers to open the booth. If one step fails, the printer from before is the default again. It never changes a printer or its settings.
- **Chrome** prints on the default printer of Windows because of the policy `PrintPreviewUseSystemDefaultPrinter`, which the switch sets once. The switch also clears the paper that Chrome remembers from a print dialog, so each printer uses its own.
- **Words:** guests read "print" instead of "strip" (`LanguageService::STRIP_TEXTS`).
- One whole print is one sheet in the paper counter.

## Contract: QR download with mobile data

**Built for 1.3.0.** The [plan](roadmap-phases.md#qr-download-with-mobile-data) has the reasons.

### Order

1. The strip is finished. The result page shows it at once, and guests can print.
2. The server gives the strip a random folder name with at least 128 bits, builds the signed link on the booth PC, and puts the upload into the outbox. No request that a guest waits for contacts the internet.
3. The code can be shown at once, because the same link works as soon as the upload is done. Until then, the page says that the download is on its way.
4. The outbox uploads the picture first and the small page last. So a page that opens is always complete.

### States

| State | Meaning | Result page |
| --- | --- | --- |
| `off` | Not set up, or no test succeeded | As today: local code if `qr.address` is set, or no button |
| `queued`, `uploading` | Waiting or on its way | Code with "Ready in a moment" |
| `delayed` | A try failed, for example without internet | Code with "Your photos will be online later. Take a picture of this code." |
| `synced` | Online | Code with the last day of the download |
| `canceled` | Deleted by the guest | No code |

A failure never stops the strip, the print, or the next guest. Waiting uploads survive a restart. An upload that can no longer be done before its link ends is dropped and counted for the staff.

### Files online

- `<random>/strip.jpg` and `<random>/index.html`, later also `<random>/strip.gif`. Nothing else, and no list of files.
- The page has the logo, the strip, a **Download** button, and the last day. It uses no outside files, no tracking, and asks search engines to stay away. Its links to the picture are signed, too, and end at the same time.
- The link is an S3 signature version 4 for `<account>.r2.cloudflarestorage.com`. The number of days is 1 to 7, and 3 by default. A change counts only for new strips.
- The booth deletes both files when the link has ended by the clock of the storage, or at the next chance. The rule of the bucket is the safety net for a booth that is off. The setup page explains it and checks the rule where the key allows it.
- The booth forgets a strip only when its deletion is done or impossible. A reset of the photos deletes online strips, too.
- If the clock of the booth was ahead, an upload waits as `delayed` until its link works. If the link starts more than 7 days ahead, the upload is dropped and counted.

### Safety

- Account ID, bucket, access key, and secret key are stored outside of the web folder. The secret is never sent to a browser, also not to the admin panel, and never appears in logs, themes, or exports. The setup page only says that a key is stored.
- Only the host of R2 over checked HTTPS. No other address can be entered.
- The signed link is a key to one guest's photos. It is not written to logs.
- Only staff with the admin login can change, test, or turn off the storage.

## Contract: seasons

**Built for 1.3.0.** The [plan](roadmap-phases.md#seasonal-designs) has the designs.

- **Shipped designs** are in `resources/strips/<id>/`, in the format of the [strip design contract](#contract-strip-design). An update may replace them. They are never written to `private/strips/`.
- **On or off:** shipped designs are off until staff turn them on in **Strip Designs**. This choice and changed dates are kept in `private/strips/seasonal.json`, so they survive updates. To change a shipped design, staff make a copy, and the copy is theirs.
- **Dates:** a design may have `"season": {"from": "MM-DD", "to": "MM-DD"}`. Both days count, every year, in the time zone of the booth. `from` after `to` goes past New Year. Without it, a design is offered all year. An own design can have dates, too.
- **During a strip** nothing changes. The dates count when a guest opens the menu. A page that stays open over midnight gets the designs of the new day from `api/stripMenu.php`. If no design is left, the booth uses `collage.layout` as without designs.
- **Screens:** a setting has the values `off`, `auto`, one look (`christmas-a` to `summer-c`), or an own screen (`own:<id>`). With `auto`, the look follows the dates of the season, and staff choose the look for each season. The server decides and writes it as `data-season` on `<html>`. `off` is the default and changes nothing.
- **Randomize theme** (built for 1.5.0): `ui.season_random`, a tick box on **Booth Screens**, off by default. The booth then shows all screens of the chosen theme in random order, instead of one. The theme is that of the chosen screen, or with `auto` the season of today. Own screens of that theme take part, broken or missing ones do not. The normal screens and own screens without a theme have nothing to mix, so the box is off and says why.
    - The screen changes after each visit, and after 10 minutes without one. It never changes during a visit, and the same screen never comes twice in a row if there is another. Each screen is shown once before one comes again.
    - The server decides, so a reload, another page, or a phone in the network does not change it. If that fails, guests see the chosen screen.
    - The chosen screen stays saved for when the box is turned off. An event shows its one screen, never a random one.
- **Animations:** `ui.animations` is on by default. It turns all movement of the guest screens and the flash after a photo on or off. Nothing waits for an animation, and nothing moves around the QR code while it is shown.

## Contract: folders of strips

**Built for 1.9.0.** Guests first choose a folder, for example Plain or Christmas, then a strip in it. The owner makes, names, sorts, and fills the folders on **Strip Designs**.

- **File:** `private/strips/folders.json` with `{"folders": [{"id": "0a1b2c3d", "name": "Summer", "designs": ["summer-a", "summer-a-3"]}]}`. The server makes the ID. A name has 1 to 40 characters of plain text. There are at most 20 folders. Only `StripFolderService` reads and writes it. `strip.json` knows nothing of folders.
- **Designs:** own and seasonal designs can be in a folder, each in one at most. Designs that are gone are ignored and dropped at the next save. A new design or a copy has no folder, also if it gets the ID of a deleted one. On the page, the versions of a seasonal design with 3 and 4 photos move together.
- **Guests** get the folders that have a design in the menu of today or of the event, in the order of the owner, so folders follow dates and events by themselves. After them comes one card **More strips** for designs without a folder. With fewer than two entries, this step is left out.
- **Never in the way:** without the file nothing changes. A broken file means no folders and is logged. The page never makes folders before the owner taps.
- **Saving** replaces all folders. A page with old folders is refused with `stale` and loads them again.
- The [activity log](#contract-activity-log) gets one entry with the number of folders, never their names.
- `private` moves with **Update Booth** and is part of **Backup Booth**, so the folders are, too.

## Contract: date on the strip

**Built for 1.3.0.** The [plan](roadmap-phases.md#date-on-the-strip) has the reasons.

A design may have `dates`, a list with 1 entry for a `single-strip` and up to 2 for a `two-up-sheet`. Without it, no date is drawn.

```json
"dates": [{ "x": 60, "y": 1700, "w": 480, "h": 48, "font": "dosis", "color": "#4b3420", "align": "center", "format": "long" }]
```

| Field | Rule |
| --- | --- |
| `x`, `y`, `w`, `h` | Whole pixels, inside the canvas, `w` at least 100 and `h` from 24 to 200. A box must not cross the cut at x = 600. |
| `font` | `dosis` or `script` (Great Vibes). Both come with the app. |
| `color` | `#` and six hex digits |
| `align` | `left`, `center`, or `right` |
| `format` | `long` (December 28, 2026), `short` (12.28.2026), or `day` (28 Dec 2026) |

- The server draws it last, over photos and template, as large as the box allows and never cut off.
- The date is the day of the first photo in the time zone of the booth. It is stored with the strip that is being taken, so midnight, a filter, or a reprint does not change it.
- Month names are English on every PC.
- A problem with the date never stops a strip. It is logged, and the strip comes without the date.

## Contract: paper counter and daily summary

**Built for 1.3.0.** The [plan](roadmap-phases.md#paper-counter) has the reasons.

### Paper counter

- One sheet is one 4x6 inch print, so one copy is one sheet with two strips.
- It counts where `PrintManagerService` records a print, under the same lock. That covers guests, automatic prints, staff reprints, and test prints from Strip Designs. A print that is taken back gives its sheets back.
- States: `off` (no number entered), `ok`, `low` (at or below the warning number), `empty` (0). It never goes below 0 and never stops a print. A problem with the counter never stops a print either.
- Only an open staff panel or the admin can read or change it. Guests see nothing.
- Resetting the print limit or the photos does not change it.

### Daily summary

- One entry for each day in the time zone of the booth: finished strips, printed sheets, retakes, and strips for each design. Each design is kept with its name, so it can still be read after the design is deleted.
- A strip counts once, on the day it is finished, also when the request is repeated or a filter is chosen later. A single photo that is taken again counts as a retake.
- Printed sheets are those of the paper counter, also while that counter is off.
- Counts only: no file names, times, links, or session IDs. They stay when photos are deleted. Staff with the admin login can read, export, and delete them.
- Counting never delays a guest and never stops a strip or a print. A lost count is logged.
- The CSV opens in Excel, and names cannot start a formula there.

## Contract: animation menu

**Built for 1.3.0.** The owner asked for it and approved the result on 2026-12-28. The animations are part of the app, and staff choose from them. Nothing can be uploaded.

The menu is on the **Booth Screens** page, under the switch **Animations**. Each choice shows its movement in a small preview. The first value is the default and equals the animations that the owner approved.

| Moment | Setting | Values |
| --- | --- | --- |
| Logo and start button appear | `ui.motion_start` | `fade`, `rise`, `zoom`, `none` |
| Start button invites to tap | `ui.motion_button` | `glow`, `pulse`, `bounce`, `shine`, `none` |
| Moving background of the start page | `ui.motion_scene` | `screen` (what the chosen screen brings), `snow`, `stars`, `confetti`, `bubbles`, `hearts`, `petals`, `none` |
| Cards of the strip menu | `ui.motion_cards` | `rise`, `fade`, `slide`, `flip`, `none` |
| Countdown number | `ui.motion_countdown` | `pop`, `fade`, `drop`, `flip`, `none` |
| Moment of the photo | `ui.motion_photo` | `flash`, `frame` (a white frame that closes in), `circle` (soft shutter in cream), `none` |
| Photo goes to the filmstrip | `ui.motion_filmstrip` | `glide`, `pop`, `none` |
| Finished strip | `ui.motion_strip` | `slide`, `develop` (appears slowly like an instant photo), `unroll`, `none` |

- **Sets:** four buttons fill in all choices at once: **Calm** (the default), **Playful**, **Elegant**, and **Simple**. A set only fills in the values. Changing one afterwards is shown as "Your own mix".
- **The switch stays.** Off, or less motion set in the computer, wins over every choice and keeps the choices.
- **Existing setting:** `ui.shutter_animation` off still means no effect at the moment of the photo.
- **Unknown values** in the settings count as the default. The server writes the choices as `data-motion-*` on `<html>`.
- **Rules for all of them:** only `transform` and `opacity` change. Nothing delays a tap, the countdown, the photo, or printing. Nothing moves near a QR code, over a face during the countdown, or on the start page after its rest time. No more than three flashes in one second. The logo moves as a whole and keeps its colors and shape.
- A tap plays and saves a choice. **Try a visit** plays a whole visit without saving.
- With `develop`, the QR code appears after about 1.5 seconds, when the strip is complete.
- Moving backgrounds are hidden while the camera or a QR code is on the start page.
- `snow` and the others use the colors of the chosen screen and stay behind logo, texts, and buttons. They never appear on photos or strips.

## Contract: continue after a crash

**Built for 1.4.0.** After a reload, a crash, or a power cut, the booth offers to continue the unfinished strip.

- **What counts as unfinished:** a strip with at least one saved photo that is neither made, canceled, nor discarded. The server keeps its own record beside the photos: strip, design, number of photos, and the time of the last photo. The page never decides which photos belong to it.
- **The question** appears once on the start page: "Continue your strip? 2 of 4 photos are taken." with **Continue** and **Start again**. It shows no photos and no names, because the next guest may read it.
- **Continue** goes on with the next photo and its normal countdown, or to the review if all photos are there. The design, its number of photos, and the guest's print limit stay. A design that is gone or changed since then ends the offer.
- **Start again**, 30 seconds without a tap, or the end of the offer discards the photos of the strip and shows the start page.
- **The offer ends** `collage.resume_minutes` after the last photo, 5 by default, 0 to 15. 0 turns it off. A clock that went back, or a time in the future, ends it, too.
- It never prints, never takes a photo, and never makes a strip without a tap. It is given only to the booth itself, never to phones in the network.
- X, Start over, Done, Delete, and the idle timers end the strip as before, and nothing is offered then.

## Contract: photo cleanup

**Built for 1.4.0.** The booth deletes guest photos after a number of days. Off by default, and only the admin login can change it.

- **What goes:** strips, photos, videos, and GIFs of guests, with all their copies: thumbnails, print sheets, single photos of a strip, and left-over temporary files, and their entries in the gallery.
- **What stays:** designs, screens, pictures that the owner uploaded, settings, counts, logs, and backups. The page says that backups can hold photos.
- **Strips online** follow their own number of days ([contract](#contract-qr-download-with-mobile-data)). A strip that still waits for its upload is kept until it is sent or dropped.
- **Days:** `cleanup.days`, 1 to 365, 30 by default, with `cleanup.enabled`. Age counts from when the photo was taken.
- **Before it is turned on** or the number gets smaller, the page says how many photos will be deleted now, and from which days. The answer counts only for this number of days. Without this question, nothing is deleted.
- **When:** at most a few files at a time while the start page waits, never during a visit, a print, or an update. It continues after a restart, and a visit never waits for it.
- **A wrong clock never deletes photos early.** This covers a clock that jumped ahead, one that went back, and photos taken while it was wrong. If in doubt, a photo stays longer.
- A file that Windows holds open is tried again later. Only files inside the photo folders are deleted, and links to other places are never followed.
- The page shows the last cleanup, how many photos it deleted, and the last problem. **Delete now** asks first.

## Contract: paying with cash

**Built for 1.11.0, without a real machine.** Guests pay before the first photo. Off by default, and only the admin login can change it. The [plan](roadmap-phases.md#phase-2k-pay-with-cash) has the hardware.

- **Prices:** `cash.price` for a visit with one print, `cash.extra_price` for each further print (0 sells none), and `cash.max_prints` for the most prints of a visit. Whole pesos. An open visit keeps its prices when they change.
- **Start page:** a card with the price, a bar, what is missing, and "This machine gives no change". A tap, a key, or a remote button without enough money only moves the card. The server checks again before the first photo.
- **Credit** is money that no visit uses yet. It is on the disk before the page shows it, so it survives a reload and a power cut. It stays until somebody starts or staff clear it.
- **Visit:** it begins with the first photo and takes the whole credit. More money adds prints. It ends with the print session, or when the start page is open again. Without a finished strip, the money is credit again. The question after a crash keeps the visit.
- **Prints:** the paid prints take the place of `print.session_limit`. The limit of an event still counts. In the question for copies, all paid prints are chosen. With the browser print, one tap can print them all, also above `print.max_multi`. The thank-you page comes after the last paid print.
- **Retake** uses a paid print that is left. Without one, the guest has to pay again. Gallery prints need a visit. Prints from the staff panel do not.
- **Refused:** the booth says that it takes no money while it could not deliver: camera missing, printing locked, paper counter at 0, disk almost full, booth page not open, during design choice and photos, and when the most prints are paid. The start page then sends guests to the staff.
- **Staff panel:** the credit, **Free visit** or **Free print** (what is missing for the next print), and **Clear credit**. Both are in the activity log.
- **Events** are free, unless **Guests pay with cash** is on in the event.
- **Report:** money in the box since it was last emptied, and for each day the bills, coins, visits, what staff gave, and test money. Test money and free prints are never money in the box. Days are kept for about two years.
- **Test money** on the page **Cash Payment** works like a machine and is refused like one. It is the only way to put in money until the machine exists.
- Only the browser on the booth PC can use the money. A phone in the Wi-Fi cannot start a strip while guests pay.

## Contract: automatic backup

**Built for 1.10.0.** The booth copies itself to a USB drive every day. Off by default, and only the admin login can change it. Not tested on Windows with a real drive yet.

- **What it has:** `data`, `config`, and `private`, in a folder `booth-backup-<time>` with `booth-version.json`, the same form as **Backup Booth**. So **Restore Booth** needs no change.
- **The drive** is chosen by the owner and known by its serial number, never by its letter. Another drive is never used, also if it has the same letter. The drive of Windows and the disk of the booth are not offered (`UsbDrives`).
- **When:** once a day after the chosen time, 19:00 by default, but only while the start page waits, never during a visit or a print. If the PC is off then, it starts the next day. The first one starts at once. Each step works for about 3 seconds and looks for guests five times a second.
- **Three backups stay.** The next one takes the oldest folder and changes only what is different, so it needs little time and a photo that was deleted on the booth leaves the drive, too. If the drive is too small for three, two stay. One complete backup is never touched while another one is made. If that is not possible, the backup stops with "too small".
- **Unfinished** folders have the name `booth-unfinished-<id>`. **Restore Booth** does not offer them. After a power cut or a pulled drive, the next backup goes on there. The new name comes last.
- **Only its own folders** are changed or deleted. They have the file `booth-auto-backup.json` with the random ID of this booth. Backups of **Backup Booth**, of another booth, and all other files stay. Links on the drive are not followed.
- **Each file** gets a temporary name, is flushed, read back, and compared. Then it gets its name. Files that change in the meantime are copied again. A folder of the booth that cannot be read stops the backup, so it is never taken for empty.
- **Warning:** the settings page and the staff panel say it if the last complete backup is more than 3 days old. The closed Monday is normal. After a problem, the booth tries again every 15 minutes.
- **Never in the way:** a backup that fails changes nothing on the booth, and photos, prints, and uploads go on.
- **Privacy:** the drive has photos of guests, so the page says to plug it in where guests cannot reach it. The privacy notice names the copy. The activity log has an entry when it is turned on or off and for each backup.
- The settings are in `var/backup`, which is not in a backup. After **Restore Booth** on another PC, it is off, and the new PC never changes the backups of the old one.

## Contract: activity log

**Built for 1.8.1.** The owner can check later who changed what on the booth, and when photos of guests were deleted or copied. It supports the duty to account for personal data under the Philippine Data Privacy Act (RA 10173). It is a help for the owner, not a legal certificate.

- **Entries:** logins and wrong logins, the staff panel, wrong PINs, and unlocked printing; saved settings; resets; photos deleted by hand, by an event, or by the cleanup; the switch and the days of the cleanup; copies on USB; the automatic backup and its switch; events created, changed, started, ended, or deleted; strip designs and booth screens saved or deleted; the folders of strip designs changed; the print counter set back; days of the Daily Summary deleted; the switch and the keys of the QR download; free visits, cleared credit, and the emptied cash box.
- **What an entry has:** time, action, who, and small facts: numbers, names of settings, and the ID of an event or a design. The ID of a design or a screen comes from its name, so it can have the names of the hosts.
- **Never in it:** values of settings, PINs, passwords, keys, names of guests, names of photo files, and network addresses.
- **Who:** `admin`, `staff`, `booth` for automatic work, and `unknown` for somebody without a login, for example a guest who deletes a photo. The booth has one admin login, so the log cannot tell which person used it.
- **Never in the way:** nothing is logged while guests take, filter, or print photos. An entry that cannot be written is only noted in the normal log.
- Wrong tries and photos deleted by hand within one minute become one entry with a number. A cleanup makes one entry when its run is done. A month has at most 2 MB, and the entries that everyone can cause may use only half of it.
- **Kept** for at least 24 months. Whole old months are removed by the waiting start page. A clock that jumped ahead cannot empty the log.
- **Read only:** the page and the endpoint cannot change or delete an entry, and a reset of the booth keeps the log. A person who can use the files on the PC still can. Entries that must be kept longer can be saved as a CSV for each month. RA 9470 is about records of the government.
- `data/activity` moves with an update and is part of **Backup Booth**. After **Restore Booth** with photos, the booth has the log of the backup.

## Contract: GIF from the strip photos

**Built for 1.4.0.** Guests also get a small moving picture of their strip photos on their phone.

- It is made on the booth from the photos of the strip, in their order, after the strip is ready. No extra shots, no outside program, and no outside service.
- **Where:** only on the page that the QR code opens, below the strip, with its own **Download** button. It needs **QR Download**. There is no second code, and it cannot be printed.
- **Picture:** longest side 480 px, half a second for each photo, endless, at most 3 MB. It uses the photos as they are on the strip, with the chosen filter and without the frame of the design.
- **Never in the way:** the strip, the print, and the code do not wait for it. If it cannot be made, the strip goes online without it, and the reason is logged.
- The page of the strip never shows a broken picture: the GIF is online before the page mentions it.
- It is deleted together with its strip, on the booth and online. A strip with one photo has no GIF.
- **Switch:** `download.gif`, on the **QR Download** page, on by default.

## Contract: start page switches

**Built for 1.4.0.** Staff choose on the **Booth Screens** page what guests see on the start page.

| Switch | Setting | Default |
| --- | --- | --- |
| Strip | `collage.enabled` | as it is |
| Single photo | `picture.enabled` | as it is |
| Gallery | `gallery.enabled` | as it is |
| Staff lock in the corner | `ui.start_lock` | on |
| Camera picture behind the start page | `preview.asBackground` | as it is |

- One of **Strip** and **Single photo** always stays on. The server refuses anything else.
- With the lock hidden, six taps on the hidden corner still open the PIN. The switch says so. It does not turn the staff panel off.
- The camera switch warns that the camera then runs all day, and that the Canon can get hot or sleep.
- A small picture of the start page shows the result at once. The booth follows within half a minute while the start page waits, without a restart.
- Video stays in the settings, because it needs another program. The switches change the same settings as the admin panel, and both show the same state.

## Contract: Canva sheets and print alignment

**Built for 1.4.0.** Asked for by the owner on 2026-12-28, with eight real sheets from Canva (1200 x 1800 px, 3 or 4 photos for each strip). It adds to the [strip design](#contract-strip-design).

### Sheets from Canva

- A whole sheet, 1200 x 1800 px, is used as it is. The middle line and the logos of the artwork are never moved, straightened, or removed. The page only tells the owner if a line near the cut is not straight or not at x = 600.
- **Boxes by themselves:** Canva fills empty photo frames with a picture of sky and hills, which is not see-through. The importer finds these areas in both halves, also with round corners, and suggests the boxes. It offers to make exactly these areas see-through, so that round corners and everything around them stay. The imported file is kept.
- If it is not sure, it suggests nothing and says why. Staff can always place the boxes by hand.
- **Photo numbers:** the same place in both halves gets the same number. Photo 1 goes to the first place on the left and on the right.

### Fields, version 3

Versions 1 and 2 stay valid and are not rewritten until the design is saved. All new fields are optional. A design that uses none of them is written as version 2, so older booths can read it.

| Field | Rule |
| --- | --- |
| `slots[].id` | 1 to 20 characters: `a-z`, `0-9`, `-`. Unique in the design. |
| `slots[].linkedSlotId` | `id` of the slot in the other half that is edited together with this one. Links go both ways, have the same `index`, and only exist on a sheet. Without links, each half is edited on its own. Position and photo settings are still written in both slots, so the renderer never follows a link. |
| `cutGuide` | `{ "safeZone": 24 }`: distance in pixels, 0 to 120, that text, logos, and boxes should keep from the edges and the cut. Default 24, which is 2 mm. The cut is always at x = 600. |
| `printCalibration` | `{ "offsetX": 0, "offsetY": 0, "bleedScale": 100 }`: a correction for this design only, on top of that of the printer. |

### Guides

The editor shows the cut, the safe zone, and with a print correction also the part that the printer cuts off. Guides are never printed or saved into a picture. A box or a photo that touches the safe zone gives a hint, never an error, because a background may reach the edge.

### Print alignment

- **For the printer:** `print.offset_x` and `print.offset_y`, -60 to 60 px (5 mm), and `print.bleed_scale`, 94 to 110 percent. Defaults 0, 0, and 100, which print exactly as before. Offsets of the printer and the design are added, and their scales are multiplied. The limits count for the result, too.
- Positive X moves the print to the right, positive Y down. The scale works from the middle of the sheet, so the cut stays in the middle of the design.
- **Edge fill:** `print.edge_fill`, on by default. Where the moved or smaller picture would leave a gap, the outermost pixels continue to the edge of the sheet. White never appears inside the sheet.
- **One place:** the correction happens once, in `PrintSheetUtility`, as the last step after both strips are on the sheet. It counts for guests, automatic prints, staff reprints, and test prints, with browser and command printing.
- **Never in other pictures:** boxes, the editor, the review, the result, the gallery, and the QR download use the coordinates of the template. The correction makes the paper look like them.
- **Whole photos** without the cut use the correction of the printer, too.
- **Paper size of the driver:** if the driver reports paper larger than 4 x 6 inch, no correction inside the picture can reach its edge. The print page must fill the paper that the browser gives it, without margins and without a second page. `print.page_size` chooses this: `paper` (default) fills the paper of the driver, and `4x6` asks for exactly 4 x 6 inch as in 1.3.0.
- **Test sheet:** staff print a page with scales at all four edges and at the cut, then type the first number that they can read at each edge. The page works out offset and scale and shows them before they are saved. It also has fields for direct values and a reset.

## Contract: get ready page

**Built for 1.4.0.** Asked for by the owner on 2026-12-28. After guests choose a strip, a page asks them to get ready and to take props. Guests see themselves on it. The photos start by themselves after some seconds, or at once with the button.

- **Place:** after the strip menu, and directly after the start if there is only one design. Before the first photo only: not before later photos, retakes, or a strip that continues after a crash. Single photos and videos do not have it.
- **Settings:** in **Strips and collages**, group **Get ready page**: `collage.ready_page` (on by default), `collage.ready_seconds` (15 by default, 5 to 60, or 0 to wait for the tap), `collage.ready_title` (up to 40 characters), `collage.ready_text` (up to 200 characters, line breaks allowed), and `collage.ready_button` (up to 24 characters). An empty text uses the default in the language of the booth.
- **Words during the photo** are not part of this page: `picture.cheese_text` (up to 40 characters, plain text) replaces "Cheeeeeeeese!" for strips and single photos. Asked for by the owner on 2026-12-28 for 1.5.0.
- **Defaults:** "Get your props ready!", "Pick a hat, glasses, or a sign, and get close together.", and "Start now".
- **Texts are plain text.** HTML is shown as text and never run.
- **Live picture:** the camera picture of the guests is large and clear, mirrored and rotated like the preview before a photo. Texts, button, and seconds stand beside or below it, or on a calm bar at its edge, and never over faces in the middle. The frame of a design is not shown. Without a camera picture, for example with another camera program, the page works without it.
- **Seconds:** the page counts down where everybody can see it, for example "Your photos start in 15". At 0, the countdown of the first photo starts, as with the button. The seconds start when the camera picture is visible, or after 5 seconds without one. They stop while a question or the staff panel is open.
- **Going on:** the button, Enter, the key for a strip, and the remote button for a strip start the countdown, once, even after fast double taps. **Back** goes to the strip menu, or to the start page without a menu.
- **0 seconds:** the page waits for the tap. After 60 seconds without one, the booth returns to the start page, shows the last 10 seconds, and takes no photo.
- **Camera:** the same open camera goes on into the countdown, without a black picture or a restart. It is closed like today when guests leave. If the camera has a problem, the usual message appears.
- **Look:** the background and colors of the chosen screen design (brand and all seasons), the font of the brand, a large button, and at most one simple drawing of props in the same style as the seasons. The logo and the artwork stay as they are. The page follows the choices of the animation menu and reduced motion.
- An unfinished strip, the print limit, and the numbers of the daily summary start with the first photo, not with this page.

## Contract: thank-you page

**Built for 1.8.0.** Asked for by the owner on 2026-12-29.

- **When:** after a print with the **Print** button. With `print.auto`, it comes when guests tap **Done**. Once for each print, and never after a print that failed or was refused. Selfie mode does not have it.
- **Settings:** in **Print**, group **Thank you page**: `print.thanks_page` (on by default), `print.thanks_seconds` (15 by default, 5 to 60), `print.thanks_title` (up to 40 characters), and `print.thanks_text` (up to 200 characters, line breaks allowed). An empty text uses the default in the language of the booth. Texts are plain text.
- **Going on:** **Done**, a key, the remote button, or the end of the time ends the visit and shows the start page. **Back to my photo** shows the photo again, for example for another print.
- **QR code:** with **QR Download** on, the code is on the page, too, and the page stays for at least 30 seconds.
- **Look:** the background and colors of the chosen screen and a simple drawing of a heart. The logo and the artwork stay as they are.

## Contract: looks for guests

**Built for 1.7.0.** Approved by the owner on 2026-12-29.

- **When:** after the review of the photos, or after the last photo if the review is off. Also after a single photo. Not for videos.
- **Choices:** the original and the looks that are on. `ImageFilterEnum::forGuests()` is the only place that decides it, also for the menu on the last page. **Dreamy blur** is off at first, because it can blur people at the edge of a group photo.
- **One look for the whole strip.** A photo with its own filter in the design keeps it. The frame, the logo, and the texts of the design never change.
- **True preview:** the server makes the previews with the same code as the print, in a small size (`api/looks.php`, `StripGifService::createLooks()`). It cuts each photo once for all looks, and starts while guests check their photos. It stores nothing.
- **Never in the way:** without the previews, guests see their photos and choose by name. Without a touch, the booth goes on after `collage.review_time`.
- Each guest starts with `filters.defaults`.
- **Switches:** `filters.page` for the page, `filters.looks` for each look, and `filters.enabled` for the button on the last page. The older filters stay in the app for strip designs that use them.

## Contract: settings as a list

**Built for 1.4.0.** Asked for by the owner on 2026-12-28. The settings of the admin panel (`admin/`) are a list in groups instead of a grid of cards with four columns. Only the look and the order on the page change.

- **Column:** one column, at most 960 px wide, on the cream background. Rows are divided by thin lines, without a box of the same height around each setting. Two short switches that belong together may share a row on wide screens.
- **Row:** name and a short help text on the left, the control on the right. Long fields, lists, and tables use the full width below the name. On narrow screens the control goes below the text.
- **Groups:** settings that belong together stand together under a small heading, for example the title of the start page with its switch, the subtitle with its switch, and the details in the log files with the button of the Debug Panel. A setting without a group stays visible at the end of its section, so nothing can get lost.
- **Help:** a short gray text below the name instead of the round **?** button. The switch **Show descriptions** at the top turns all of them on or off and is remembered on this computer. Long texts show their first sentence and **More**. A screen reader gets the text with the control, also when it is hidden.
- **THEME** stays as a small, quiet mark beside the name.
- **Menu:** two parts with headings, **Booth tools** (Template Editor, Strip Designs, Print Alignment, Booth Screens, QR Download, Daily Summary, Photo Cleanup, Activity Log, and later pages of the owner) and **Settings** (all sections). Since 1.5.0, a tap on a heading folds its part, and the computer remembers it. Each entry has a vector icon in front. Only one entry is marked as active, and it follows while the page scrolls. The search works as before and finds old names, too.
- **Footer:** **Discard changes** and **Save** stay at the bottom. It says how many settings are changed and not saved yet. Leaving the page with changes asks first.
- **Unchanged:** the names of the settings in the files, saved values, `api/admin.php`, saving, resetting, themes, the views (Basic, Advanced, Expert), and the logo.
- Touch targets have at least 44 x 44 px, everything can be reached with the keyboard, and texts keep their contrast.

## Contract: event mode

**Built for 1.5.0.** Staff start an event with one tap and end it with one tap. The [plan](roadmap-phases.md#event-mode) has the reasons.

### Data

`private/events/<id>/event.json`, so backups include it and updates keep it. The ID is random (8 hex characters). It is part of file names and online addresses, so it never holds the names of the hosts.

| Field | Values |
| --- | --- |
| `version` | `1` |
| `name` | 1 to 60 characters. Staff and the USB folder see it, guests never do |
| `kind` | `wedding`, `baptism`, `birthday`, `other` |
| `date` | `YYYY-MM-DD` |
| `designs` | IDs of strip designs, at least one, all for the same [paper](#contract-whole-prints-without-a-cut). Their season dates do not count during the event |
| `screen` | `off` or one look, own screens too. Never `auto` |
| `animations` | The values of the [animation menu](#contract-animation-menu), or empty for those of the shop |
| `print_limit`, `guest_limit` | 0 to 9999 sheets, 0 has no limit |
| `start_page` | The first four [start page switches](#contract-start-page-switches). Strip or single photo stays on |
| `download` | QR download on or off. On needs a working connection test in the shop setup |
| `shop_texts` | Built for 1.10.0. Off, also for older events: the start page hides the title, the subtitle, the names, and the QR code of the shop. The logo stays |
| `paid` | Built for 1.11.0. Off, also for older events: the event is free. On: guests [pay with cash](#contract-paying-with-cash), if the shop has it on |
| `host_line` | Text on the start page, up to 120 characters. Empty shows nothing |

`private/events/running.json` holds the ID of the running event and when it began. It survives a restart and an update. If this file or the event is missing or damaged, the booth runs with the shop setup, and the admin panel says so.

### Settings

- The values of the event are laid over the shop settings when a page or an endpoint reads them. `config/my.config.inc.php` never changes through an event.
- **Everything that saves settings reads and writes the shop settings without the event.** This includes the admin panel, **Strip Designs**, **Booth Screens**, and **QR Download**. While an event runs, these pages say that changes count for the shop.
- Only the fields above can differ. Camera, printer, alignment, login, and all other settings are always those of the shop.
- A change of the running event counts from the next visit, never in the middle of one.

### Start and end

- Only with the admin login, and only by hand. The staff panel shows the running event but cannot start or end it.
- Not possible until 2 minutes after the last photo or print, or during an update. Staff see why, and can try again.
- An unfinished strip is ended first. The booth reloads its start page by itself.
- Before the start, the page shows what guests will see, and names every problem: a design that is missing or broken, a screen that is missing, or another date. A missing design blocks the start if no other is left. Another date only asks.
- An event can be started again, for example after it was ended by mistake. Its photos and counts go on.
- The running event cannot be deleted.

### Photos and counts

- Each event has its own photo list, `event-<id>`, and its photos start with this name. The list of a photo follows from its file name, never from the event that runs when the request arrives. So a late request can't put it in the wrong list.
- Gallery, screensaver, slideshow, last strips of the staff panel, and strips to continue show only photos of the running event, and in the shop only those of the shop. This holds without a photo list (`database.enabled` off), too.
- Links to a photo and QR codes that were already given out keep working.
- **Limits:** prints of the event have their own counter and lock. The shop's counter and lock are as before when it ends.
- **Counts:** strips, printed sheets, and retakes of the event as a whole, from its first start, also past midnight. Daily summary and paper counter go on as before.
- Waiting uploads are sent after the event ended, too, and also when the next event has the download off.

### Keeping and deleting

- Photos of an event stay until staff delete them. The [photo cleanup](#contract-photo-cleanup) leaves them alone. After 30 days, **Events** reminds staff.
- **Delete photos** says how many there are, and if they were copied to a USB stick. It asks once more if they were not.
- Counts stay when the photos are deleted. An event can only be deleted when it has no photos.
- Strips online keep their own number of days.

## Contract: USB copy for the host

**Built for 1.5.0.** The owner copied to a real stick on 2026-12-29. For Windows, without extra programs or internet, and only with the admin login.

- Staff choose the event, the stick, and **Strips**, **Single photos**, or both. The page names each stick with its letter, name, and free space. Only USB drives are offered, never the disk of the booth or a network drive. The server checks that again for every step.
- **Folder:** `<date> <name>` with `Strips` and `Photos` in it. Characters that Windows does not allow are replaced. Print sheets and thumbnails are not copied. Single photos of a strip are the originals without a filter, unless `collage.keep_single_images` is on.
- **It only adds.** Nothing on the stick is changed or deleted. A file with the same name and content is skipped. With other content, the new file gets a number.
- The free space is checked first. FAT32, exFAT, and NTFS work.
- Each file is copied under a temporary name, read back and compared, and then renamed. A file with its final name is always complete.
- In small steps, so a visit or a print never waits. It stops for them and goes on by itself.
- If the stick is pulled out or full, the page says so. The next copy goes on with the missing files.
- At the end, the page says how many files are on the stick, and that it can be removed only after **Eject** in Windows.
- The event remembers when it was copied and what. New photos after that count as not copied.

## Contract: Restore Booth

**Built for 1.5.1,** and tested by the owner on a Windows laptop. The task `Restore` in `resources/windows/setup-sulyaptala.ps1` brings a folder of **Backup Booth** back.

- **What comes back:** `config` and `private`, and `data` if the owner wants the photos. `var` and the keys in `photobooth-private` stay as they are on this PC.
- **Order:** copy to `htdocs-restore`, compare names and sizes, stop Apache, rename folder by folder, test the booth, then clean up. The old folders go to `C:\photobooth\backup\<time>` and are never deleted.
- **Interrupted:** `state.txt` says `restore <time>`, and the task of the updater puts the old folders back. After the test it says `restored <time>`, and only the cleaning up is left.
- **Version:** **Backup Booth** writes `booth-version.json` last. Without it, the window says that the backup may not be complete. A backup of a newer version is refused.

## Contract: design files

**Built for 1.3.0.** The [plan](roadmap-phases.md#designs-and-screens-as-files) has the reasons.

### Rules for both kinds

- One design is one ZIP file with a JSON file and its pictures, all at the top level. Names in the ZIP are only `a-z`, `0-9`, `-`, `_`, and `.`. Anything else in it is refused, and nothing is unpacked before all checks pass.
- Pictures from a design file are PNG or JPG and are saved again as PNG by the server. A single picture in the right size stays as it is, so artwork does not change. SVG, CSS, HTML, and scripts are never accepted. Only looks that come with the app may use SVG.
- An upload never overwrites a design without a question. If the ID exists, staff choose between replacing it and adding it under a new name. Designs that come with the app are never replaced. An upload of a changed one is added as an own design.
- A download has no guest photos, no settings of the booth, and no names of folders or people.
- Admin login and CSRF token as on the other pages.

### Strips

- `strip-<id>.zip`: `strip.json` as in the strip design contract, and the pictures that it names. It is checked by `StripDesignService` like a saved design.
- An uploaded design is off until staff turn it on.
- **Picture only:** the template as PNG or JPG, for editing. Uploading a picture for an existing own design replaces its template and keeps the boxes, if the size fits.

### Screens

Each look has its own folder, `resources/screens/<id>/` for those of the app and `private/screens/<id>/` for own ones, with `screen.json`:

```json
{
  "schemaVersion": 1,
  "id": "fiesta",
  "name": "Fiesta",
  "season": "summer",
  "colors": { "background": "#efe8d2", "text": "#4b3420", "button": "#b8472a", "buttonText": "#ffffff" },
  "logo": "original",
  "pictures": { "start": "start.png", "menu": "menu.png", "result": "result.png" },
  "layers": [{ "picture": "start-stars.png", "motion": "twinkle" }]
}
```

| Field | Rule |
| --- | --- |
| `id`, `name` | As for strips |
| `season` | Optional: `christmas`, `halloween`, or `summer`. With "Change by date", the look can be chosen for this season. |
| `colors` | Six hex digits each. Text and buttons need a contrast of at least 4.5:1. The page names the pair that fails. |
| `logo` | `original`, `cream`, `cream-gold`, `cream-orange`, or `none`. The app has these files, and an upload cannot change the logo. |
| `pictures` | Optional for each screen. 1920 x 1080 px behind everything else, cut evenly at the edges on other screens. Without one, the background color is shown. |
| `layers` | Optional, up to 6 see-through PNGs of the same size for the start page, each with one `motion`: `none`, `twinkle`, `fall`, `sway`, `drift`, or `wave`. A layer needs its own picture. |

- `schemaVersion` is `1`. `season`, `pictures`, and `layers` are optional, everything else is required, and unknown fields are refused.
- A replaced or deleted screen stays in `private/screens/.deleted` for 30 days.
- Logo, buttons, texts, and QR code are drawn by the booth and stay where they are. Pictures lie behind them. The QR code stays black on white.
- The review shows only the background color, so the photos stay the center.
- **Turn off** returns to the normal screens. There is no field for it.
- Downloads of the app's looks are pictures that match them. Some motions differ from the original.
- A broken or missing look is logged, and the booth shows the normal screens.
- The normal screens are part of the theme and can be neither replaced nor deleted.
