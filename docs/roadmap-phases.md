# Roadmap in three phases

What **Sulyap Talâ** takes over from LumaBooth (dslrBooth), and when. Written 2026-12-28. The [booth workflow](workflow.md) defines how each step behaves, and changes must follow it. The [feature benchmark](feature-benchmark.md) compares both apps in detail.

| Phase | Content | Status |
| --- | --- | --- |
| 1 | Guest flow, timing, and print controls | Merged into `dev` |
| 1b | Desktop folder with icons, and strip designs for guests to choose | Merged into `dev` |
| 2 | Strip designs page, help buttons, and admin fixes (1.2.0) | Released on 2026-12-28 |
| 2b | QR download with mobile data, paper counter, daily summary, date on the strip, seasonal designs and screens, and animations (1.3.0) | Released on 2026-12-28 |
| 2c | Continue after a crash, photo cleanup, GIF from the strip photos, start screen switches, Canva sheets, print alignment, get ready page, and settings as a list (1.4.0) | Released on 2026-12-28. Camera and printer are not tested yet |
| 2d | Event mode, a USB copy for the host, and random screens of a theme (1.5.0) | Released on 2026-12-29. The owner tested the USB copy on the laptop. |
| 2e | User manual and **Restore Booth** (1.5.1) | Released on 2026-12-29. The owner tested backup and restore on the laptop. |
| 2f | Looks for guests (1.7.0) | Released |
| 2g | **Template Editor**: strip designs from blank (1.7.0) | Released |
| 2h | Whole 4x6 prints without a cut, with two saved printers (1.8.0) | Released on 2026-12-29. Pending hardware verification on the HiTi |
| 2i | Thank-you page after the print (1.8.0) | Released on 2026-12-29 |
| 2j | Numbered boxes in the editors, [Activity Log, privacy notice, disk warning](#phase-2j-records-privacy-and-speed-181), and a faster start page (1.8.1) | Built, not released. Waits for tests on the laptop |
| 2k | [Pay with cash](#phase-2k-pay-with-cash): bills and coins start the booth | The software is built for 1.11.0, with test money. The machine waits for its model and the test day |
| 2, later | Local event gallery, screen customizer, printer state | Deferred, see [Phase 2: later](#phase-2-later) |
| 3 | Video, sending by e-mail or SMS, LED, cloud templates, AI | Deferred |

## Rules for every phase

- No photobooth subscription, and no internet needed to take, show, or print a strip. Only the QR download with mobile data needs it.
- The Sulyap Talâ logo and artwork stay unchanged and are always the default.
- The strip layout `1x4-02` (600 x 1800 px) and the print sheet (1200 x 1800 px at 300 DPI, two identical strips) stay unchanged.
- The booth takes over ideas, not LumaBooth's design, artwork, or templates.
- New options keep today's behavior until someone changes them.
- Printing never repeats by itself.
- Canon EOS 2000D, HiTi P525L, and the Mini PC count as tested only after a test on the real devices.

## Events

The owner plans to offer the booth for weddings, baptisms, and similar events, too. The [workflow](workflow.md#where-the-booth-is-used) lists what an event needs and what exists. The plan for 1.5.0 is in [Phase 2d](#phase-2d-events-150).

## Phase 1: guest flow and print controls

### Capture screen (`ui-theme-screens`)

- **Countdown ring:** light number and ring on a dark disc, away from faces. It waits for a camera that starts slowly.
- **Filmstrip:** one slot per photo at the bottom, four for `1x4-02`. Each slot fills after its shot. A retake replaces only its own slot.
- **X button:** cancels and returns to the start page. It asks once if photos were already taken. During a single retake it keeps the old photo.

### Result screen (`ui-theme-screens`)

- Cream background, larger strip, and a big **Print** button.
- **Done** returns to the start page. **Retake** starts a new strip and keeps the finished one, because it may be printed already.
- **QR code** appears once the booth has a network address (`qr.address`), so guests never get a code their phone cannot open.
- **Filter** is smaller, and **Delete** is set apart.
- A standing line tells guests to ask the staff if no strip comes out.

### Timing (`print-imaging-hw` for the settings)

| Setting | Today | Phase 1 |
| --- | --- | --- |
| Countdown before photo 1 | Same value for all photos | New setting. Uses the value for the other photos until it is set. |
| Countdown before the other photos | `collage.cntdwn_time` | Clearer name |
| Time each photo is shown | `collage.continuous_time` | Clearer name |
| Time to check all photos | `collage.review_time` | Unchanged |

### Print settings (`print-imaging-hw`)

| Setting | Today | Phase 1 |
| --- | --- | --- |
| Print automatically | `print.auto`, but silently ignored while filters are on | Works as the setting says, or explains why it cannot |
| Show print button | `print.from_result` | Clearer name |
| Copies | `print.max_multi`. Guests are asked when it is more than 1. | The server also refuses more than `max_multi` |
| Limit per event | `print.limit` locks printing until staff unlock it | Clearer name, counter visible |
| Limit per session | Missing | New setting. A session ends with **Done** or the automatic reset. A retake stays in the same session. |
| Reset | Counter in the reset page, lock in the print settings | Counter and reset together in the print settings |

Rules for the limits:

- The server counts and decides. Reloading the page must not give more prints.
- Automatic prints count like any other.
- Canceling and every other normal way back to the start page also end a session, so the next guest never inherits a used limit.
- Reprints by staff count for the event, but not for the guest's session.
- An automatic print has no filter, because guests choose it afterwards. They can print the filtered strip themselves.
- A print that fails before it reaches the printer does not count. The browser cannot tell whether paper came out.

### Operator lock (`ui-theme-screens`)

A small lock icon on the start page opens the PIN window of the staff panel. It appears only while the staff panel is on. Tapping the hidden corner six times still works.

### Done when

- A full strip with a retake, automatic and manual printing, copies, and both limits works in Chrome with `--kiosk-printing`, without JavaScript errors.
- Canceling works in every step, and the next strip starts clean.
- The print sheet is still exactly 1200 x 1800 px.
- Unit and browser tests cover the new behavior.

## Phase 1b: desktop folder and strip choice

### Desktop folder and icons (`print-imaging-hw`)

- The shortcuts move into one folder on the desktop, **Sulyap Talâ Booth**: **Photo Booth**, **Booth Setup**, **Update Booth**, and **Backup Booth**. Since 1.5.1 also **Restore Booth**. The automatic start stays as it is.
- Each has its own icon from `resources/windows/icons/`. Without the file, Windows shows its normal icon.
- Existing installations get the folder with the next update. Only shortcuts that the setup made itself are removed from the desktop.

### Strip choice (`print-imaging-hw`, then `ui-theme-screens`)

- The server reads and checks the designs in `private/strips/` and draws them with the existing collage code.
- **Tap to start** opens the cards when more than one design is on. With one design, nothing changes for guests.
- The [design file](workflow.md#contract-strip-design) is fixed before both agents start.

Done when a 3-photo and a 4-photo design each run from the choice to a correct 1200 x 1800 px sheet, a broken design is skipped, and a booth without designs works as before.

## Phase 2b: download, paper, sales, and seasons (1.3.0)

Approved by the owner on 2026-12-28. The contracts go into the [booth workflow](workflow.md) before anyone builds.

### QR download with mobile data

Guests scan one code with their own mobile data. They do not join the shop's Wi-Fi. A phone cannot reach a computer in the shop this way, so the strip goes to the owner's own online storage first.

- **Storage:** a private Cloudflare R2 bucket in the owner's account, through its S3 interface. No public bucket, no gallery, and no web address to buy.
- **Link:** a signed link for each strip, valid for up to 7 days, which is the limit of [R2](https://developers.cloudflare.com/r2/api/s3/presigned-urls/). It opens a small Sulyap Talâ page with the strip and a **Download** button. File names are random. The page tells until when the strip is available.
- **Deleting:** a [lifecycle rule](https://developers.cloudflare.com/r2/buckets/object-lifecycles/) of the bucket deletes files after the same number of days, also while the booth is off.
- **Order:** the strip is finished and can be printed first. The upload runs in the background, and the code appears as soon as the strip is online.
- **Without internet:** photos and prints work as before. The result page says that the download comes later and shows the code with a note. The strip waits in the existing outbox, and the same code works after the upload.
- **Uploaded:** only the finished strip, later also its GIF. Single photos stay in the shop. A canceled strip or one that guests delete is not uploaded, or is deleted online too.
- **Keys:** entered in the admin panel, limited to this one bucket, stored outside of the web folder, never shown again, and never in logs, exports, or the browser.
- **Setup page:** a guide in simple steps, a **Test connection** button that uploads, opens, and deletes a test picture, and a hint about waiting uploads.
- **Costs:** the owner keeps the account. R2 has a [free monthly amount](https://developers.cloudflare.com/r2/pricing/). The page shows how much the booth uploaded this month and warns well before the limit.
- Off until the test succeeds. It replaces the FTP upload. The QR code over the local Wi-Fi stays as an option.
- **To test on the real booth:** the size of the code on the screen with an iPhone and an Android phone, a slow connection, and a cut connection.
- **Owner:** `queue-resilience`, and `ui-theme-screens` for the pages.

### Paper counter

- Staff enter how many 4x6 inch sheets they loaded. The staff panel shows how many are left and warns at a number they choose.
- The server subtracts every sheet that was sent to the printer, also reprints and test prints. The booth cannot read the printer, so staff can correct the number.
- Guests see no number. Off until staff enter the first one. An empty counter only warns and never stops printing.
- **Owner:** `print-imaging-hw` for counting, `ui-theme-screens` for the staff panel.

### Daily summary

- Strips, printed sheets, retakes, and the most chosen designs for each day, with a CSV export. It replaces "Local event dashboard".
- Counts only, no photos and no personal data. They stay when photos are deleted.
- **Owner:** `queue-resilience` for the counts, `ui-theme-screens` for the page.

### Date on the strip

- Optional for each design, and off by default. Staff choose place, size, font, color, and format in the Strip Designs editor.
- The date is that of the capture, in the time zone of the booth. A reprint keeps the old date.
- **Owner:** `print-imaging-hw` for drawing, `admin-customizer` for the editor.

### Seasonal designs

- A design can have a start and an end day that repeat every year. Outside of these days guests do not see it. A range may go past New Year.
- Nine designs come with the app, three for each season. The owner approved the artwork on 2026-12-28:
  - **Christmas:** parol and snow with "Maligayang Pasko", mistletoe, and Santa's sleigh under the moon.
  - **Halloween:** corner web with "Happy Halloween", moon, and star web.
  - **Summer:** sun, surf, and beach. No words.
- They are new artwork made for this project. On dark strips the owner allows the Sulyap Talâ logo in reversed colors (cream, with a gold or orange camera on black). Its shapes and lettering stay as they are, and it is never redrawn. The normal booth keeps the original colors.
- They are off until staff turn them on. Staff can copy and change them, and an update never overwrites what staff changed.
- Each design has a version for 3 and one for 4 photos. The owner approved the 3-photo versions on 2026-12-28.
- **Seasonal booth screens:** start page, strip menu, capture, review, and result page can wear the same season as the strips, on the same dates. Style is minimal: one motif and one accent color, with today's layout and buttons. Nothing covers the camera picture. Off until staff turn it on. Each season has three looks that match its strips. Staff choose the look, and whether it follows the dates or stays on, in the settings.
- **Owner:** `print-imaging-hw` for dates and files, `admin-customizer` for the page.

### Designs and screens as files

Asked for by the owner on 2026-12-28, together with the approval of the nine seasonal screens.

- Strip designs and booth screens are files, not code. Staff download them, change the pictures in a program such as Canva, and upload them again. Nobody needs a new version of the app for a new design.
- **Strip Designs:** download a design as one file, or only its picture, and upload both. The seasonal ones can be downloaded, too.
- **Booth Screens:** each look is a set of pictures, colors, and a logo. The nine seasonal looks use the same format as those of the owner. Staff download a look, upload it, or make a new one from pictures.
- A file from another person is checked like any other upload. It can hold pictures and settings, never code.
- **Owner:** `admin-customizer` for strips, `ui-theme-screens` for screens.

### Animations and transitions

- **Start page:** logo and button fade in, and the button pulses gently.
- **Between screens:** a short fade.
- **Strip menu:** the cards rise in one after another, and the chosen card grows slightly.
- **Countdown:** each number pops in while the ring runs down.
- **After each photo:** the photo glides into its place in the filmstrip.
- **Result:** the finished strip slides out from the top.
- **Seasonal screens:** slow snow for Christmas, twinkling stars for Halloween, and moving waves for Summer. Only on the start page.
- **Limits:** a change of screens takes about 250 ms and never delays a tap, the countdown, or the capture. Nothing moves over the camera picture except the countdown and the filmstrip. Only `transform` and `opacity` are animated, and nothing keeps running on a hidden page. One setting turns all of it off, and so does the reduced motion setting of Windows.
- The owner approves a video before the release.
- **Owner:** `ui-theme-screens`.
- **Animation menu:** staff choose the animation for each moment, or a set for all. Asked for by the owner on 2026-12-28. The [contract](workflow.md#contract-animation-menu) lists them.

## Phase 2c: recovery, privacy, and GIF (1.4.0)

Approved by the owner on 2026-12-28. Work started on 2026-12-28, after the release of 1.3.0. The [workflow](workflow.md#contract-continue-after-a-crash) has the contracts, and they win over the notes here.

### Continue after a crash

- After a reload or a power cut, the booth offers to continue the unfinished strip with the photos already taken, or to start again.
- The offer ends after a few minutes, so the next guest never sees photos of someone else. It never prints or takes a photo by itself.
- **Owner:** `queue-resilience`, `ui-theme-screens` for the question.

### Photo cleanup

- Deletes guest photos after a number of days that staff choose. Off by default.
- Before it is turned on, the page says how many photos will be deleted. Backups, designs, settings, and counts stay.
- Strips that still wait for their upload are kept until they are sent.
- **Owner:** `queue-resilience`.

### GIF from the strip photos

See below. It moves to this phase.

### Start screen switches

Approved by the owner on 2026-12-28. See "Start screen options" below. It moves to this phase.

### Canva sheets and print alignment

Asked for by the owner on 2026-12-28. See the [contract](workflow.md#contract-canva-sheets-and-print-alignment).

- **Order and owners:** `print-imaging-hw` first (fields, finding the frames of Canva, print correction, test sheet, settings), then `admin-customizer` (import, guides, links, and the alignment page), then `copy-schema-audit`.
- **Needs the real printer:** the right values, and how much the HiTi P525L cuts off, can only be found with test prints.

### Get ready page

Asked for by the owner on 2026-12-28. See the [contract](workflow.md#contract-get-ready-page).

- **Owner:** `ui-theme-screens`.

### Settings as a list

Asked for by the owner on 2026-12-28. See the [contract](workflow.md#contract-settings-as-a-list).

- **Owner:** `ui-theme-screens`, then `copy-schema-audit` for names and help texts.

## Phase 2d: events (1.5.0)

Approved by the owner on 2026-12-28. The rules are in the [workflow](workflow.md#contract-event-mode). Where this plan is shorter or different, they count.

### Event mode

- **What staff do:** save an event once, start it with one tap, and end it with one tap. The shop setup is back at once.
- **An event has:** name, kind (wedding, baptism, birthday, other), date, strip designs, guest screen, animations, print limit for the event and for each guest, start page buttons, and QR download on or off.
- **New page Events** in the admin panel: list, new, copy an old event, preview, start, end, summary, USB copy. The staff panel shows the running event, so nobody opens the shop with a wedding design.
- **Shop settings are never overwritten.** The values of the event are laid over them while it runs. They are kept in `private/events/<id>/event.json`, so backups include them and updates keep them. Ending an event, or a damaged file, always gives the shop setup.
- **Start and end only by hand.** The booth reminds staff when the date does not fit, but never changes by itself in front of guests. An event may go past midnight.
- **Photos stay apart.** Each event has its own photo list. The gallery, the screensaver, and the last strips in the staff panel show only the running event, and in the shop no event. An unfinished strip is ended before a change.
- **Counts:** strips and prints of each event as a whole, also past midnight. The daily summary goes on as before.
- **Works without internet.** QR codes of an event upload later, also after it has ended.

### USB copy for the host

- **What:** put in a USB stick, choose the event and the stick, tap **Copy**. The stick then has a folder with the name and date of the event, with `Strips` and, if chosen, `Photos`.
- **Safe:** it only copies. Before it starts, it checks the free space, and afterwards each file. If the stick is pulled out, the next copy goes on where it stopped. Nothing on the stick is deleted or overwritten.
- **Not possible today:** the existing USB sync (`docs/faq/usb-sync.md`) needs Linux. This is a new, small part for Windows, without extra programs.
- **While guests use the booth:** the copy waits for captures and prints, or staff do it after the event.
- **Admin login** needed, because it gives out the photos of all guests.
- **Afterwards:** the page offers to delete the photos of the event from the booth, with a question. The photo cleanup of 1.4.0 leaves them alone, because they stay until staff delete them.

### Order and owners

1. Contract for `event.json`, photo lists, and changing between shop and event (main session).
2. Photo lists, counts, and USB copy (`queue-resilience`). Settings of an event (`queue-resilience`, `print-imaging-hw` for the limits).
3. Page **Events** (`admin-customizer`), guest screens and staff panel (`ui-theme-screens`).
4. Texts and guides (`copy-schema-audit`), then the release (`release-ci`).

### Tests on real devices

- A full rehearsal on the Mini PC with the Canon and the HiTi, without internet: start an event, 20 strips, end it, and check that the shop looks as before.
- USB sticks with FAT32 and exFAT, a full stick, and a stick that is pulled out.

### Decided by the owner

| Question | Decision |
| --- | --- |
| Does the host get only the strips, or the single photos, too? | Both, with a choice for each copy |
| How long do photos of an event stay on the booth? | Until staff delete them. A reminder after 30 days. |
| Do guests know that the host gets all photos? | A short line on the start page of the event that can be turned off, for example "The hosts receive a copy of all photos" |

## Phase 2j: records, privacy, and speed (1.8.1)

Owners in brackets. The [workflow](workflow.md) has the rules of each part.

- **Activity Log** (`admin-customizer`): who changed what, and when photos of guests were deleted or copied. It supports the owner's duties under the Data Privacy Act (RA 10173). It is no legal certificate. RA 9470 is about records of the government. A month can be saved as a CSV file for longer keeping.
- **Privacy notice** (`ui-theme-screens`): a button on the start page, off until the owner turns it on. What it says about the photos comes from the settings, so it cannot promise something else.
- **Disk warning** (`ui-theme-screens`): in the staff panel and on the settings page, below 5 GB and below 1 GB.
- **Faster start page** (`queue-resilience`): fewer texts, smaller scripts and styles.
- **Numbered boxes** (`admin-customizer`): in place of the sample photos in both editors.
- **Checks without the devices** (`camera-recovery`, `print-imaging-hw`): camera failures with a simulated camera, and the exact pixels of every kind of sheet.

## Phase 2k: pay with cash

**Step 1 is built for 1.11.0,** see the [contract](workflow.md#contract-paying-with-cash). The machine is still planned. Guests put in bills or coins, and the booth starts when the price is paid. It works without the internet and without a payment provider.

### Decided by the owner

- Bills and coins.
- Extra money becomes extra prints.

### For guests

1. The start page shows the price, what it includes, and "This machine gives no change". **Tap to start** is locked.
2. Each bill or coin counts up at once, for example "₱100 of ₱150".
3. When the price is paid, **Tap to start** opens. More money adds prints, and the page says what is missing for the next one.
4. The result page shows how many prints are paid. Guests can put in more money there for more prints.
5. After the visit, the booth locks again.

| Example with a price of ₱150 and ₱50 for each extra sheet | Result |
| --- | --- |
| ₱150 | 1 sheet with 2 strips |
| ₱200 | 2 sheets |
| ₱220 | 2 sheets, and "₱30 more for another print" |

These prices only explain the rule. The owner sets the real ones.

### Rules

- **The server counts, never the page.** Each payment is stored before the screen shows it, so it survives a reload, a crash, and a power cut. Each one has a number, so none counts twice.
- **Paid prints use the print limit of the guest** that exists today (`print.session_limit`, `PrintManagerService`), with the paid sheets in place of the fixed number. A failed print gives the sheet back, as today.
- **No money when the booth cannot deliver:** the machine refuses bills and coins while the camera is missing, printing is locked, the paper counter is at zero, the disk is full, an update runs, or the booth is off. It also refuses them during the photos, and when the highest number of prints is paid. A running test has to show that it refuses in each case.
- **Money without a visit stays** until someone starts or staff clear it.
- **Staff panel:** a free visit, credit for a guest, and clearing credit. Each is in the Activity Log.
- **Cash report:** the amount and the number of bills and coins for each day, and the amount since the box was last emptied, for comparing with the box.
- **Events:** each event can be free or paid. New events are free.
- **Off by default.** Without it, the booth works as today.

### Hardware

| Part | Needs |
| --- | --- |
| Bill acceptor | Accepts Philippine pesos, also the polymer bills, and can be told to refuse |
| Coin acceptor | Accepts the current peso coins, and can be told to refuse |
| USB board | Counts the signals of both and sends them to the Mini PC. It keeps its count until the PC confirms it |
| Power, case, and locked cash box | Built and wired by someone with experience |

The models are not chosen. The signals, voltages, and accepted bills must come from the data sheet of the model before anyone buys it.

A small program on the Mini PC reads the board and sends each payment to the booth on the same PC. So money also counts while the page loads again.

### Steps

1. **Built:** payments, credit, prices, start page, staff panel, and cash report, tested with a pretend machine on the settings page. This needs no hardware. (`queue-resilience`, `ui-theme-screens`, `admin-customizer`)
2. Choose the models from their data sheets. (owner, `print-imaging-hw`)
3. Program for the board and for Windows. (`print-imaging-hw`)
4. Test with real money: each bill and coin, a jam, a pulled cable, a power cut while a bill goes in, and a day of visits compared with the box.

### Open

- The real prices, and the highest number of prints for one visit. The defaults are ₱150, ₱50, and 5 prints.
- What the tax office needs for a machine that takes cash. The owner asks an accountant.

## Phase 2: later

| Item | Why it waits |
| --- | --- |
| Tests with the Mini PC, the Canon EOS 2000D, and the HiTi P525L | Pending hardware verification. The [test plan](faq/windows-booth.md#test-plan) comes before the shop's PC gets an update. |
| Printer state in the staff panel | First check on the HiTi what its driver reports to Windows |
| Local event gallery in the booth's Wi-Fi | Only when an event needs it. Off by default, password checked by the server, and guests cannot delete, print, or open the booth page. Without HTTPS the password is not encrypted on the way. |
| Screen customizer | Own [booth screens as files](#designs-and-screens-as-files) and the theme settings are enough today. It must keep a button that restores the Sulyap Talâ design. |
| GIF or boomerang mode | Little use for a strip shop, and more work for the Mini PC. The GIF from the strip photos exists. |
| Removing the older FTP upload | After the QR download has worked in the shop for some weeks |

## Phase 3: deferred

| Feature | Why it waits |
| --- | --- |
| Video, 360, and slow motion | Large files, special hardware, and no use for a strip shop |
| E-mail | Removed in 1.2.0. It needs a mail account and the internet, and the QR code is enough. |
| SMS and WhatsApp | Need the internet and an outside provider, usually paid. They also store guests' phone numbers. |
| LED lighting in step with the booth | Needs a controller that is not chosen yet |
| Cloud template browser | Needs the internet and an online account |
| AI portraits | Removed in 1.2.0. They need paid outside services. |
| Background removal | The green screen and the `rembg` option were removed in 1.2.0, because the booth does not use them. |
