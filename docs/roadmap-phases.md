# Roadmap in three phases

What **Sulyap Talâ** takes over from LumaBooth (dslrBooth), and when. Written 2026-12-28. The [booth workflow](workflow.md) defines how each step behaves, and changes must follow it. The [feature benchmark](feature-benchmark.md) compares both apps in detail.

| Phase | Content | Status |
| --- | --- | --- |
| 1 | Guest flow, timing, and print controls | Merged into `dev` |
| 1b | Desktop folder with icons, and strip designs for guests to choose | Merged into `dev` |
| 2 | Strip designs page for Canva PNGs, GIF, start screen options, screen customizer, local event gallery and dashboard | Planned, needs approval before building |
| 3 | Video, sending by e-mail or SMS, LED, cloud templates, AI | Deferred |

## Rules for every phase

- No subscription, and no internet needed to take, show, or print a strip.
- The Sulyap Talâ logo and artwork stay unchanged and are always the default.
- The strip layout `1x4-02` (600 x 1800 px) and the print sheet (1200 x 1800 px at 300 DPI, two identical strips) stay unchanged.
- The booth takes over ideas, not LumaBooth's design, artwork, or templates.
- New options keep today's behavior until someone changes them.
- Printing never repeats by itself.
- Canon EOS 2000D, HiTi P525L, and the Mini PC count as tested only after a test on the real devices.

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

- The shortcuts move into one folder on the desktop, **Sulyap Talâ Booth**: **Photo Booth**, **Booth Setup**, **Update Booth**, and **Backup Booth**. The automatic start stays as it is.
- Each has its own icon from `resources/windows/icons/`. Without the file, Windows shows its normal icon.
- Existing installations get the folder with the next update. Only shortcuts that the setup made itself are removed from the desktop.

### Strip choice (`print-imaging-hw`, then `ui-theme-screens`)

- The server reads and checks the designs in `private/strips/` and draws them with the existing collage code.
- **Tap to start** opens the cards when more than one design is on. With one design, nothing changes for guests.
- The [design file](workflow.md#contract-strip-design) is fixed before both agents start.

Done when a 3-photo and a 4-photo design each run from the choice to a correct 1200 x 1800 px sheet, a broken design is skipped, and a booth without designs works as before.

## Phase 2: planned

Each item is its own step and needs approval first.

### Strip designs page

- **Status:** requested by the owner on 2026-12-28, being built.
- **What:** import seasonal templates from Canva as PNG or JPG, for one strip or a whole 4x6 inch sheet. Place the photo boxes, set which photo goes where, and adjust each photo. The [workflow](workflow.md#strip-designs-page) has the details.
- **Exists already:** the collage generator (`admin/generator`) edits one single layout. It cannot manage several designs or check a PNG.
- **Until then:** a design can be added by hand as a folder in `private/strips/`.
- **Order:** first in Phase 2. Renderer and saving (`print-imaging-hw`), previews for guests (`ui-theme-screens`), then the page.
- **Owner:** `admin-customizer`.

### GIF from the strip photos

- **What:** make a small animated GIF from the photos of a finished strip. No extra shots.
- **How:** in the browser, from the photos already taken, after the strip is ready. Printing must not wait for it. No outside service.
- **Exists already:** the video mode can make GIFs with ffmpeg (`api/applyVideoEffects.php`). It needs a recorded video, so it does not fit here.
- **To decide:** picture size, speed, and where guests get it. It needs the QR code or the gallery, because a GIF cannot be printed.
- **Owner:** `ui-theme-screens`, and `queue-resilience` for saving it.

### GIF or boomerang mode

- **What:** its own button next to the strip button on the start page, taking several quick frames.
- **How:** after "GIF from the strip photos", which provides the encoder.
- **Owner:** `camera-recovery`, `ui-theme-screens`.

### Start screen options

- **What:** switches for Photo, GIF, Gallery, Lock, and live view on one page.
- **Exists already:** photo, collage, video, and gallery can be switched off (`picture.enabled`, `collage.enabled`, `video.enabled`, `gallery.enabled`), and `preview.asBackground` shows the camera behind the page.
- **Watch out:** live view on the start page keeps the camera open all day. Test heat, sleep, and battery with the Canon first.
- **Owner:** `ui-theme-screens`.

### Screen customizer

- **What:** one simple page with a preview for background colour or image, main colour, title, subtitle, and an optional looping MP4 while the booth waits.
- **Exists already:** colours, backgrounds, title and subtitle (`start_screen`), and an idle video (`screensaver.mode` set to `video`). They are spread over several admin pages.
- **Not planned:** free placement of text and shapes. It is a large editor, and the shop has one brand design.
- **Must have:** one button that restores the Sulyap Talâ design, and a check that text stays readable on the chosen colour.
- **Owner:** `ui-theme-screens`.

### Local event gallery

- **What:** guests on the booth's Wi-Fi open the photos of the event on their phone. Optional password, and an optional "Download all".
- **Exists already:** a gallery on the booth, and single photos by QR code.
- **Must have:** off by default. The password is checked on the server. Guests on the network cannot delete photos, print, or open the booth page.
- **Watch out:** without HTTPS, the password travels unencrypted over the Wi-Fi. A shop should not show all guests' photos to everyone, so this fits private events.
- **Owner:** `queue-resilience` for access and downloads, `ui-theme-screens` for the pages.

### Local event dashboard

- **What:** event name and date with counts for sessions, strips, GIFs, and prints, plus export and reset.
- **Exists already:** a print list with date and time (`data/printed.csv`), and a photo reset in the admin panel.
- **Must have:** a reset asks first and offers the export before anything is deleted. Counts contain no personal data.
- **Order:** before the event gallery, because it defines what an event is.
- **Owner:** `queue-resilience`, `ui-theme-screens`.

### Suggested order

1. Strip designs page
2. Start screen options
3. Local event dashboard
4. GIF from the strip photos
5. Screen customizer
6. Local event gallery
7. GIF or boomerang mode

## Phase 3: deferred

| Feature | Why it waits |
| --- | --- |
| Video, 360, and slow motion | Large files, special hardware, and no use for a strip shop |
| E-mail | The app has it already, off by default. It needs a mail account, and sending needs the internet. |
| SMS and WhatsApp | Need the internet and an outside provider, usually paid. They also store guests' phone numbers. |
| LED lighting in step with the booth | Needs a controller that is not chosen yet |
| Cloud template browser | Needs the internet and an online account |
| AI portraits | The app has optional AI themes. They need paid outside services. |
| Background removal | The app has a green screen mode and an optional `rembg` command. Speed on the Mini PC is unknown. |
