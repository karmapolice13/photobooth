# System calls

Every call between the parts of the **Sulyap Talâ** booth: pages, server, camera, printer, disk, and Windows. It is for the agents in `.claude/agents/`, and for anyone who looks after the booth PC. Written 2026-12-29 for 1.8.1.

- **Look here before you add a call.** If something here already does the job, use it. Do not add a second route, setting, or file for it.
- `tests/Unit/SyscallReferenceTest.php` compares this page with the code. It fails if an endpoint, action, error reason, launcher, setting, or file is missing here or does not exist.
- This page is for the source code. It is not part of the guide on the booth.

| Section | Owner |
| --- | --- |
| [1. Conventions](#1-conventions-and-authority) | All |
| [2. Camera and media](#2-camera-and-media-calls) | `camera-recovery` |
| [3. Strip designs](#3-strip-manifest-and-slot-editor-calls) | `print-imaging-hw` (server), `admin-customizer` (pages) |
| [4. Capture, render, queue, print](#4-render-queue-and-print-calls) | `print-imaging-hw`, `queue-resilience` |
| [5. Settings, counters, locks](#5-admin-settings-counters-and-lock-calls) | `admin-customizer`, `ui-theme-screens` |
| [6. Windows](#6-windows-mini-pc-and-launcher-hooks) | `print-imaging-hw`, `release-ci` |
| [7. Audit and drift](#7-audit-and-drift-rules) | `copy-schema-audit`, `release-ci` |

## 1. Conventions and authority

### Which page decides

| Question | Page |
| --- | --- |
| What guests and staff see, and why | [workflow.md](workflow.md) |
| Which call does it, with which fields and errors | This page |
| Who may change which file | [kiosk agent ground rules](../.agents/docs/kiosk-agents.md) |
| What is planned | [roadmap-phases.md](roadmap-phases.md) |

If this page and `docs/workflow.md` disagree about behavior, `docs/workflow.md` wins. If a page and the code disagree, report it. Do not silently change either one.

**`[PLANNED]`** marks a call that does not exist. Never call it, and never write code that expects it. Everything without this mark is in the code today.

### Requests

- All endpoints are files in `api/`. Build their address from `environment.publicFolders.api`, never by hand, so a booth in a subfolder works.
- POST data are form fields. A field that holds a structure is JSON text in a form field. Only `api/themes.php` also reads a JSON body.
- **CSRF:** the token is in the session of the browser. Pages get it from `api/settings.php` or `api/csrf.php` and send it as `csrf`. Use `photoboothTools.ajaxWithCsrf()`. It adds the token, and after a refused one it gets a new token and tries once more.
- **Access,** as in the [list of endpoints](#all-endpoints):

| Access | Meaning |
| --- | --- |
| Open | Everyone who can reach the booth |
| Booth page | As the start page, `checkBoothAccessOrFail()`: 401 if `protect.index` asks for a login |
| Booth PC | Only a browser or program on the booth itself, `UnfinishedStripService::isBooth()` |
| Staff | An open staff panel, or the admin login |
| Admin | The admin login, if `login.enabled` is on |
| Admin, always | As Admin, but refused with `login_off` while `login.enabled` is off |

- Endpoints that load `admin/admin_boot.php` answer without a login with a redirect (302) to the login page. The newer ones answer 401 with `login`. For a new endpoint, use 401.
- A long endpoint calls `session_write_close()` after its checks, so other requests of the same browser do not wait. After that, it must not write to `$_SESSION`.

### Answers

There are three forms. New endpoints use the first one.

| Form | Success | Error |
| --- | --- | --- |
| Pages of the owner | An object with named parts, for example `{"design": {...}}` | HTTP status, and `{"error": "for the log", "reason": "for_the_page"}`. Some add `detail`, `field`, or `data`. |
| Guest flow (`capture.php`, `applyEffects.php`, `print.php`, `deletePhoto.php`) | The result | **HTTP 200** with `{"error": "..."}`. Always check `error`, too. `capture.php` and `applyEffects.php` add `reason: disk_full` if they fail while less than 20 MB are free. A refused token is 403 here as well, except in `api/print.php`: it answers a wrong token and too many prints with 200, `status: error`, and no `reason`. |
| Older admin calls (`admin.php`, `themes.php`) | `{"status": "success"}` | `{"status": "error"}` with `message`, some with HTTP 422 or 500. Settings that changed at the same time: 409 with `{"status": "conflict"}`. |

Pages show their own text for a `reason`, from `resources/lang/en.json`. `error` is English for the log and never shown to guests. The names of hosts, keys, PINs, and secret links never go into a log.

| HTTP status | Meaning | What the page does |
| --- | --- | --- |
| 400 | Unknown action or a wrong field | Nothing, it is a mistake in the page |
| 401 | Login needed | Go to the login |
| 403 | `csrf`, `login_off`, wrong PIN, or staff panel locked | New token once, or ask for the PIN |
| 404 | Design, screen, event, or file is gone | Load the list again |
| 405 | Wrong method | Nothing, it is a mistake in the page |
| 409 | Someone else changed it, it is busy, or a question must be answered first | Load again, or ask and send again |
| 413 | Larger than PHP allows (`upload_limit`) | Say so |
| 422 | The content is not valid | Show the reason |
| 429 | Too many attempts or requests | Wait |
| 500 | Disk or program error | Say so, and look at the log |

### Repeating a request

| Call | Safe to repeat? | How |
| --- | --- | --- |
| `api/capture.php` | Yes, with the same `captureId` | 16 to 64 characters, `A-Z a-z 0-9 -`. The page makes one for each shot. `CaptureResultService::run()` returns the first result for a day. Without `captureId`, a repeat takes another photo. |
| `api/applyEffects.php` | Yes | While the first request runs, or after its photos are used up, the first result comes back (`CaptureResultService::findProcessed()`). Otherwise the strip is made again under the same name. It counts once and keeps its link. |
| Saving a design, screen, or event | Refused | `token` is the state that the page has loaded. Another state gives 409 with `stale`. |
| Saving settings | Refused | `configuration_revision`, 409 with `conflict` |
| `api/outbox.php` | Yes | Only one request sends at a time. The others return at once. |
| `api/print.php` | **Never** | Each call is a print. It is a GET, so never preload, cache, or repeat it. |
| `printed` of a test sheet | **Never** | Each call counts one sheet |

### Retry times

| What | When |
| --- | --- |
| Photo | Up to `picture.retry_on_error` times, `picture.retry_timeout` seconds apart, 0 is off. The request ends after 25 s. |
| Making the strip | 2 more times after 1 s and 3 s, only if the connection was lost |
| Camera | 4 times after 1 s, then every 5 s |
| Outbox, failed item | After 30 s, then slower, up to every 5 minutes. It never gives up. |
| Outbox, call from the page | Every 30 s while something waits, otherwise every 5 minutes |
| Reload of the page | Asks `api/csrf.php` every 3 s, and only leaves when it answers |

### Offline rules

- The server, the photos, and the queue are on the booth PC. Photos, strips, and prints never need the internet.
- **A request that a guest waits for never contacts the internet.** Only three calls do: `api/outbox.php`, `api/downloadStorage.php` with `test`, and `api/checkVersion.php`. `api/testFtpConnection.php` is the fourth, for the older FTP upload.
- No subscription and no outside service is needed. **QR Download** uses the owner's own storage and is off until it is set up.
- `sw.js` stores only program files and the waiting page `offline.html`. It never stores answers of `api/`, photos, settings, or admin pages.

### Where data stay

"Update" says what **Update Booth** does with it. Paths are inside `C:\Apache24\htdocs`.

| Path | Holds | Written by | Update | In Backup Booth |
| --- | --- | --- | --- | --- |
| `config/my.config.inc.php` | Settings that differ from the defaults | `ConfigurationService` | Copied | Yes |
| `private/strips/<id>/` | `strip.json` and pictures of a design | `StripDesignEditorService` | Copied | Yes |
| `private/strips/seasonal.json` | Switches and dates of the built-in designs | `StripDesignEditorService` | Copied | Yes |
| `private/strips/folders.json` | Folders of strip designs for guests | `StripFolderService` | Copied | Yes |
| `private/screens/<id>/` | `screen.json` and pictures of an own screen | `ScreenDesignService` | Copied | Yes |
| `private/events/<id>/` | `event.json`, `state.json`, `copied.json` | `EventService` | Copied | Yes |
| `private/events/running.json` | The running event | `EventService` | Copied | Yes |
| `private/strips/.pictures`, `private/screens/.pictures` | Pictures of designs that are not saved yet, for 7 days | The same as above | Copied | Yes |
| `private/strips/.deleted`, `private/screens/.deleted` | Deleted and replaced designs, for 30 days | The same as above | Copied | Yes |
| `private/themes/` | Saved sets of settings | `ThemeService` | Copied | Yes |
| `private/images/`, `private/collage/layouts/` | Own pictures and layouts | The owner, and the setup | Copied | Yes |
| `private/fonts/` | Fonts of the shop | `api/strips.php` with `font` | Copied | Yes |
| `data/images`, `data/thumbs` | Photos and strips of guests | `api/applyEffects.php`, `api/applyVideoEffects.php`, `api/selfie.php` | Moved | Yes |
| `data/tmp` | Photos of the strip that is being taken | `api/capture.php` | Moved | Yes |
| `data/print` | Print sheets | `api/print.php` | Moved | Yes |
| Text files in `data`, one for the shop and one for each event | Lists of the photos | `DatabaseManagerService` | Moved | Yes |
| `data/printed.csv`, `data/print.count`, `data/print.lock` | Print list, counter, and lock of the shop. Those of an event are in `data/counts`. | `PrintManagerService` | Moved | Yes |
| `data/counts` | Daily summary, paper counter, counts of events, and `cash.php` with the credit, the visit, and the cash report | `CountStore` | Moved | Yes |
| `data/activity` | Activity log, one file for each month | `ActivityLogService` | Moved | Yes |
| `var/outbox` | One file for each upload or deletion | `OutboxService` | Moved | No |
| `var/captures` | Results for repeated requests, for a day | `CaptureResultService` | Moved | No |
| `var/downloads` | Random folder and time of each online strip | `DownloadService` | Moved | No |
| `var/strips` | Copy of the design that a strip was taken with | `StripDesignService` | Moved | No |
| `var/cleanup`, `var/usb-copy` | State of the photo cleanup and the USB copy | `PhotoCleanupService`, `UsbCopyService` | Moved | No |
| `var/backup` | Drive, time, and state of the automatic backup | `BackupService` | Moved | No |
| `var/run/` | Unfinished strip, what the booth page shows (`cash_page.php`), prints of each guest, PIN attempts, locks | Several | Moved | No |
| `var/log/` | Logs | `LoggerService` | Moved | No |
| `var/paper.json` | The paper in use, `strips` or `full` | `resources/windows/switch-paper.ps1` only | Moved | No |
| `C:\Apache24\photobooth-private` | Keys of **QR Download**, outside the web folder | `DownloadSettingsService` | Not touched | No |
| `C:\Apache24\sessions` | Logins of the browsers | PHP | Not touched | No |

Rules:

- What the owner makes goes to `private/`, settings to `config/`, photos and counts to `data/`, and what may be lost to `var/`. A file anywhere else can be gone after an update.
- Write to a new file and rename it, so a power cut never leaves half a file. `ProtectedJsonFile` and `PrivateJsonFile` do that or lock the file. Do not write JSON with your own code.
- `FileLock` protects what belongs together: `FileLock::acquireForPhoto()` for the files of a photo or strip, and named locks such as `print`, `camera`, `events`, and `downloads`. While you hold another lock, only try the lock of a photo with `FileLock::tryAcquireForPhoto()`. Waiting for it could stop both requests.
- `localStorage` holds only small choices of one browser: the camera, open menus, the look of the photo boxes in the Strip Designs and Template Editor pages, and drafts of the editors. Never photos.

## 2. Camera and media calls

Owner: `camera-recovery`. The Canon EOS 2000D is a normal webcam for the browser, through EOS Webcam Utility or an HDMI adapter. All calls are in `assets/js/preview.js`. **No other script may call `getUserMedia`.** Cameras need `localhost` or HTTPS.

### Opening and closing

| Call | What it does |
| --- | --- |
| `photoboothPreview.prepare()` | Opens the camera early, without showing it. Returns `false` if no picture can be expected. |
| `photoboothPreview.startVideo()` | Shows the camera for one of `CameraDisplayMode`: start page, countdown, or test. `INIT` shows nothing and only runs `commands.preview`. |
| `photoboothPreview.initializeMedia()` | The only place that asks for a camera. Calls at the same time share one request. |
| `photoboothPreview.pausePreview()` | After a shot: hides the picture and keeps the camera open for 3 minutes, or longer while the staff panel is open. Closes at once if a camera command is set or `preview.camTakesPic` is off. |
| `photoboothPreview.stopVideo()` | Closes: stops every track, cancels waiting retries, and also discards a camera that is still starting |
| `photoboothPreview.stopPreview()` | As `stopVideo()`, and runs `commands.preview_kill` if it is set |
| `photoboothPreview.hasPicture()` | True only if a photo taken now would show what is in front of the camera. **Ask it right before each shot.** |
| `photoboothPreview.retry()` | Starts again at once, for **Try again** |

`initializeMedia()` tries in this order: the chosen camera, the direction in `preview.camera_mode`, then any camera. If the chosen camera is `busy`, no other one is tried. The size is `preview.videoWidth` by `preview.videoHeight`, for strips `preview.videoWidth_collage` by `preview.videoHeight_collage` if set.

### Camera state

`photoboothPreview.state` is `{status, error}`. Each change sends the event `photobooth:camera` on `document`, with the state in `detail`.

| `status` | Meaning |
| --- | --- |
| `idle` | Closed |
| `starting` | Opening |
| `live` | Sends a picture |
| `failed` | See `error` |

| `error` | Cause | What the booth does |
| --- | --- | --- |
| `insecure` | No `localhost` and no HTTPS | Stops. Only another address helps. |
| `denied` | Permission refused | Stops, so the question is not repeated. Goes on by itself when the permission is given in the browser. If not, **Try again** asks once more. |
| `busy` | Another program uses the camera | Tries again |
| `missing` | Unplugged, or no camera | Tries again, also when Windows reports a new device. If the PC has another camera, that one takes over. |
| `frozen` | No new picture for 6 s | Closes and tries again |
| `asleep` | The same picture for 2 s: the Canon sleeps, or HDMI has no signal | **Stays open.** It goes on by itself when the camera wakes up. Needs `preview.detect_sleep`. |
| `unknown` | Anything else | Tries again |

A sleeping Canon looks like a working camera to the browser. So `readyState` of a track is never enough, use `hasPicture()`.

### Choosing a camera

- `photoboothPreview.listCameras()` lists the cameras. `photoboothPreview.selectCamera()` stores the choice as `photobooth.camera` in `localStorage`, with ID and name, because browsers can give a new ID. `photoboothPreview.getPreferredCamera()` reads it.
- If another camera took over while the chosen one was unplugged, the next shot opens the chosen one again. It never replaces a working picture during a countdown.
- The choice belongs to this browser. It is not a setting and not in a backup. Staff choose in the staff panel or on `/test/preview.php`.

### From the picture to the server

1. `photoBooth.stopPreviewAndCaptureFromVideo()` draws the video into one canvas that is used again for each photo. There are no `Blob` or object URLs to free.
2. `photoBooth.takePic()` sends the canvas as `canvasimg` to `api/capture.php`.
3. The answer replaces the copy in memory. Only this photo is lost if the PC loses power now.

### Without a camera

- **Sample photos:** with `dev.demo_images` on, `PhotoboothCapture::captureDemo()` takes a picture from `private/images/demo` or `resources/img/demo` instead of the camera. It is for tests and screenshots. It is off by default, and must be off in the shop.
- There is no upload in place of a camera in the guest flow. `api/selfie.php` lets phones send a photo, only with `ui.selfie_mode`. The shop does not use it.
- `api/previewCamera.php` with `play` and `pid` starts and stops a camera program (`commands.preview`). It is for cameras without a webcam driver, mostly on Linux. The answer is `isRunning` and `pid`.

## 3. Strip manifest and slot editor calls

Owner: `print-imaging-hw` for the server, `admin-customizer` for the pages `admin/strips/` and `admin/templates/`. The rules of each field are in [the contract](workflow.md#contract-strip-design), and guides for staff in [strip designs](faq/strip-designs.md).

Only `StripDesignService` reads and checks `strip.json`, and only `StripDesignEditorService` writes it. `StripFolderService` does both for `folders.json`. The guest page sends the ID of a design, never slots or a number of photos.

### `api/strips.php`

| Action | Fields | Answer |
| --- | --- | --- |
| `list` (GET) | | `designs`, also those that are off or broken, `folders` with their designs, `foldersToken` |
| `get` (GET) | `id` | `design` |
| `download` (GET) | `id`, `only`, `version` | The design file (ZIP), or with `only=picture` the picture. `version=2` for booths before 1.4.0. |
| `import` | file `template`, `sheet` | `picture`: a PNG or JPG in the shape of a strip or a sheet. `sheet=full` for a whole print. |
| `package` | file `template` | `package`: content of a design file, not saved yet |
| `propose` | `id`, `picture` | The design with another picture, not saved yet |
| `suggest` | `picture`, `id` | Boxes from holes or from the empty frames of Canva, with `source`, `problem`, `front` |
| `cut` | `picture`, `boxes`, `mode`, `radius`, `tolerance`, `id` | `picture`: a new file with see-through places. The import stays. |
| `preview` | `data`, `sheet` | A JPG from the real renderer. With `sheet=1` as it is printed. |
| `save` | `data`, `token`, `keep` | `design`. Without `token`, a new one. |
| `duplicate` | `id`, `name` | `design` |
| `enable` | `id`, `enabled`, `token` | `design` |
| `season` | `id`, `season`, `token` | `design` |
| `seasonal` | `ids`, and `enabled` or `season` | `changed` |
| `delete` | `id`, `token` | `deleted`. It stays 30 days in `private/strips/.deleted`. |
| `folders` | `folders`, `token` | `folders`, `foldersToken`. Saves all folders. A new one has no `id` yet. `token` is the `foldersToken`. |
| `printed` | | `counted`: one test sheet left the printer |
| `art` | file `template` | `picture` for the Template Editor, any shape |
| `font` | file `template` | `fonts`, `name`. A TTF for `private/fonts/`. |
| `qr` | `link` | `rows` of a QR code for the artwork |

**Order for a Canva sheet:** `import`, `suggest`, maybe `cut` with `mode=frames`, `preview`, `save`, test print, `printed`, `enable`.

An uploaded picture waits in `private/strips/.pictures` for 7 days, until `save` moves it to its design. The largest upload is 40 MB and 40 megapixels. PHP allows 64 MB (`resources/windows/php.ini`).

### Fields that are often mixed up

| Field | Values | Note |
| --- | --- | --- |
| `sheetMode` | `single-strip` | 600 x 1800 px, printed twice |
| | `two-up-sheet` | 1200 x 1800 px, both halves, cut in the middle |
| | `full-sheet` | 1200 x 1800 or 1800 x 1200 px, no cut, only from the Template Editor |
| `renderLayer` | `overlay` | Photos behind the template, which has holes |
| | `underlay` | Photos in front of the template |
| `slots[]` | `index`, `x`, `y`, `w`, `h`, `fit` | `index` is the photo, 1 to 6. The same number in both halves gives twin strips. |
| | `zoom`, `panX`, `panY`, `rotation`, `flip`, `filter` | How the photo lies in its slot |
| | `id`, `linkedSlotId` | The slot in the other half that is edited together with it. The renderer never follows a link, both slots hold all values. |
| `cutGuide` | `safeZone` | Only a guide in the editor |
| `printCalibration` | `offsetX`, `offsetY`, `bleedScale` | For this design only, on top of the printer |

`printCalibration` is in `strip.json`, and the correction of the printer in the settings `print.offset_x`, `print.offset_y`, `print.bleed_scale`, `print.edge_fill`, and `print.page_size`. No number for a printer or a design is in the program code, so an update keeps all of them.

### Reasons

- `StripDesignException`: `invalid`, `not_found`, `stale`, `exists`, `picture_missing`, `picture_type`, `picture_damaged`, `picture_too_large`, `picture_too_small`, `picture_shape`, `picture_format`, `no_area`, `storage`.
- `DesignPackageException`, with the file in `detail`: `package_type`, `package_damaged`, `package_encrypted`, `package_too_large`, `package_too_many_files`, `package_compression`, `package_name`, `package_folder`, `package_link`, `package_double_name`, `package_nested`, `package_extra_file`, `package_missing_file`, `package_json`, `package_picture_type`, `package_newer`.
- From the endpoint: `login`, `csrf`, `method`, `request`, `upload_limit`, `upload_failed`, `font`, `server`.

A reason is stable. Texts and tests depend on it, so never rename one.

## 4. Render, queue, and print calls

Owner: `queue-resilience` for capture, making the strip, and the queue. `print-imaging-hw` for drawing and printing.

### Guest flow

| Step | Call | Fields | Answer |
| --- | --- | --- | --- |
| Which designs are there | `api/stripMenu.php` | `waiting=1` while nobody uses the page | `designs` with their `folder`, `folders`, `seconds` until tomorrow, `season`, `animations`, `motion`, `start` |
| Take a photo | `api/capture.php` | `style` (`photo`, `collage`, `custom`, `video`), `captureId`, `canvasimg`, `file`, `collageNumber`, `collageLimit`, `stripDesign`, `collageLayout` | `success`, `file`, and for a strip `collage_file`, `current`, `limit`, `stripDesign` |
| Show the looks | `api/looks.php` | `file`, `style`, `collageLayout`, `stripDesign` | `looks`: small pictures in each filter. Stores nothing. |
| Make the strip | `api/applyEffects.php` | `file`, `filter`, `style`, `collageLayout`, `stripDesign` | `file`, `images` |
| Make a video | `api/applyVideoEffects.php` | `file` | `file`, `images` |
| Continue after a crash | `api/unfinishedStrip.php` | `action` (`status`, `continue`, `discard`, `end`), `file` | `strip`, or null |
| Delete | `api/deletePhoto.php` | `file` | `success`, `deletedImages`. Also cancels the upload, and deletes the single photos, printed sheets, and kept copies in `data/tmp/deleted`. |

- `collageNumber` starts at 0. The first photo decides on the design, and its copy in `var/strips` counts until the strip is made. A later change of the design does not matter.
- The server decides how many photos a design needs. `collageLimit` from the page only counts without a design.
- `api/unfinishedStrip.php` gives an offer only to the booth PC, for `collage.resume_minutes`.

### Drawing

| Call | Rule |
| --- | --- |
| `StripDesignService::forStrip()` | Which design a strip uses |
| `StripDesignService::applyTo()` | Puts the design into the settings of the collage |
| `StripDesignService::toLayout()` | Translates `strip.json` into the layout format of `src/Collage.php` |
| `Collage::createCollage()` | **The only renderer,** for designs and for layouts such as `1x4-02` |
| `PrintSheetUtility::create()` | **The only place that makes a print sheet:** 1200 x 1800 px, 300 DPI, two strips or one whole print, with the correction of the printer as the last step |

Without a valid design, the booth uses the layout in `collage.layout`. The setup writes `1x4-02`, which is `template/collage/community/1x4-02.json`. Own layouts go to `private/collage/layouts/`.

### Queue

**There is no queue in the browser and no IndexedDB.** The server runs on the same PC, so the queue is on its disk. `docs/workflow.md` has [the reasons](workflow.md#differences-from-the-owners-request).

| Call | What it does |
| --- | --- |
| `OutboxService` in `src/Service/OutboxService.php` | One file for each item in `var/outbox`. Types: `online_upload`, `online_gif`, `online_delete`, and `upload` and `delete` for FTP. |
| `DownloadService::register()` | Gives a finished strip its link and queues the upload. Never throws, so a strip never fails because of it. |
| `api/outbox.php` with `waiting` | Sends what is due. With `waiting=1`, it first runs the photo cleanup, and in the end a step of the automatic backup. It also removes months of the activity log that are too old. Answer: `pending`, `cleanup`, and `backup` while a backup goes on, so the page calls again after a second. |
| `api/staff.php` with `retry` | Makes everything due now. The page then calls `api/outbox.php`, which sends it. |
| `api/downloadStatus.php` with `file` | `state` (`off`, `queued`, `uploading`, `delayed`, `synced`, `canceled`) and `ends`. Never contacts the internet. |

Fields of an item: `type`, `file`, `folder`, `created`, `next`, `attempts`, `error`, `failed`. `failed` is always false. It is only there for a step back to 1.1.0. Items of **QR Download** also have `revision`, and deletions have `storage` and `after`. Prints are never in a queue.

### QR codes

| Call | Answer |
| --- | --- |
| `api/qrcode.php` with `filename` | The code as a picture. With **QR Download** on, the secret link that works with mobile data. Otherwise the photo on the booth, for phones in the same Wi-Fi, if `qr.address` is set. 404 after the guest deleted the strip. |
| `api/qrcode.php` with `type=wifi` | A code to join the Wi-Fi, only with `webserver.wifi_qr` |
| `api/download.php` with `image`, `inline` | A photo from `data/images`, for phones in the same Wi-Fi |

- `QrLinkUtility` is the only place that makes these links. Never use the address of the browser, because it is `localhost`.
- `api/downloadStorage.php` sets up the storage: `save` (`account`, `bucket`, `key_id`, `secret`, `days` from 1 to 7), `test`, `enable` and `gif` (both with `enabled`, `1` or `0`), `forget`. The answer is `storage`, and after `test` also `test`. Keys are never sent back, and an empty one keeps the stored one. Reasons: `not_set_up`, `account`, `bucket`, `key`, `access`, `days`, `folder`, `offline`, `certificate`, `clock`, `server`, `page`, `file`, `changed`.
- **GIF from the photos:** `download.gif` turns it on. `StripGifService::describe()` notes the photos when the strip is made. The outbox makes the GIF after the upload of the strip. No call makes one for a guest who waits.
- `[PLANNED]` **Gallery for the guests of an event in the booth's Wi-Fi.** Only the gallery on the booth exists (`gallery.enabled`). See the [roadmap](roadmap-phases.md).

### Printing

`api/print.php`, GET with `filename`, `copies`, `csrf`, and `staff=1` from the staff panel. In this order:

1. Token, and at most 10 prints in a minute for each browser.
2. The strip exists, and `copies` is at most `print.max_multi`.
3. The limits: `print.limit` for the shop or the event, and `print.session_limit` for each guest. Checked again under the lock `print`, so two prints can't both take the last sheet.
4. `PrintSheetUtility::create()` writes the sheet to `data/print`.
5. The print counts for the limits, the paper counter, and the daily summary.

| `status` | Meaning |
| --- | --- |
| `ok` | The sheet is ready |
| `locking` | Ready, and it was the last one of `print.limit`. Staff must unlock. |
| `queued` | Only with a print command that queues by itself |
| `error` | Not printed. `reason` is `copies`, `session_limit`, `event_limit`, or `locked`, or missing. |

The answer also has `count`, `remaining`, and with `print.method` on `browser` a `sheet` with `url`, `copies`, and `id`.

**On the booth, the browser prints.** `photoboothTools.printImage()` asks for the sheet, and `photoboothTools.printSheet()` puts it into a hidden frame and prints it. Chrome runs with `--kiosk-printing`, so there is no dialog, and the default printer of Windows gets it: the HiTi P525L. The cut into two strips (`4x6-2 split`) is a setting of its driver. The booth can't see or change it.

- The browser never learns if paper came out. `ok` means that the sheet was handed over.
- If the frame can't print, the page calls `api/printDB.php` with `printFailed` and the `id` of the sheet. Within 2 minutes, this takes the count back.
- After a print, the page sends the event `photobooth:print` with the answer. The thank-you page and the limit message use it.
- Never change `@page` or the size of the sheet for one design. Use `print.page_size` and the correction.

| `api/printDB.php` | Fields | Answer |
| --- | --- | --- |
| `getPrintCount` (GET) | `csrf`, `staff` | `count`, `locked`, `remaining`, `reason`. 429 after 30 requests in a minute. |
| `endSession` | | `success`. The next guest starts with a full limit. |
| `printFailed` | `id` | `success` |
| `unlockPrint` | `pin`, if `StaffAccessService::getPrintPins()` has one | `success`, 403 for a wrong PIN, 429 after 10 attempts in 5 minutes |

`api/printLimit.php` with `increaseCount` raises the limit. Only programs on the booth PC may call it, for remote buttons.

`api/printAlignment.php`: `sheet` (GET, the test sheet), `measure` (`left`, `right`, `top`, `bottom`, `cut`, `whiteBorder`: a proposal, not saved), `save` (`offsetX`, `offsetY`, `bleedScale`, `edgeFill`, `pageSize`), `reset`, `printed`. GET without an action returns `values`, `defaults`, and `limits`, and so do `save` and `reset`. `sheet` takes the values of `save`, to try them first. `measure` returns `values`, and `printed` returns `counted`. Reasons: `invalid`, `too_far`, and `white_border` (422), `changed` (409), `request` (400), and `login`, `csrf`, `method`, `server`.

## 5. Admin settings, counters, and lock calls

Owner: `admin-customizer` for the owner's pages, `ui-theme-screens` for the settings form.

### Settings

`config/my.config.inc.php` holds only what differs from the defaults in `src/Configuration/Section/`. In the running booth, only `ConfigurationService` writes it. The Windows setup writes the first one.

`api/admin.php`, POST with `type`:

| `type` | Fields | Answer |
| --- | --- | --- |
| `config` | The whole form, `configuration_revision`, `theme_caption_settings` | `status`, `turnedOff`. 409 with `conflict`, 422 with `setting` for a wrong value. |
| `reset` | `reset[remove_media]`, `reset[remove_print_db]`, `reset[remove_config]` | `status`. Photos of events stay. `remove_media` also deletes the online copies of the strips. |
| `resetPrintCount` | | `success` |
| `unlockPrint` | | `success` |

**A setting that is missing in `config` goes back to its default.** So a new setting needs one of these two, or the next save of the form deletes it:

1. A field in `lib/configsetup.inc.php`.
2. If another page saves it: a line in `api/admin.php` that keeps the value. This is done for the looks (`SeasonLookService::SETTINGS`), the animations (`MotionUtility`), `download.gif`, and `cleanup`.

To save one setting from another page, do not call `api/admin.php`:

```php
$configuration = ConfigurationService::getInstance();
$data = $configuration->getProcessedConfiguration();
$data['print'] = array_replace($data['print'], $values);
if (!$configuration->update($data, $configuration->getConfigurationRevision())) {
    // 409: the settings changed at the same time
}
```

- `ConfigurationService::getProcessedConfiguration()` and `ConfigurationService::getShopConfiguration()` are the shop. `ConfigurationService::getConfiguration()` has the running event over it, and saving that is refused.
- Empty passwords and PINs in the form keep the old ones. They are stored as hashes.
- Browser scripts only get the settings in `src/Configuration/FrontendConfiguration.php`, through `api/settings.php`. Never add a secret there.

### Start page and screens

`api/screens.php` saves one setting with `name` and `value`:

| `name` | Setting |
| --- | --- |
| `start_strip`, `start_photo`, `start_gallery`, `start_lock`, `start_camera` with `on` or `off` | `collage.enabled`, `picture.enabled`, `gallery.enabled`, `ui.start_lock`, `preview.asBackground`. Strip or photo stays on, else 422 with `start_empty`. |
| `season`, `season_christmas`, `season_halloween`, `season_summer`, `season_random`, `animations` | The look of the screens (`ui.season` and the others) |
| `motion_set`, or `motion_` and a moment | The animations |

With `action`, for own screens:

| Action | Fields | Answer |
| --- | --- | --- |
| `picture` | file `file`, `layer` | `picture` |
| `package` | file `file` | `package`: content of a screen file, not saved yet |
| `save` | `data`, `token` | The overview, and `saved` with the ID |
| `copy` | `id`, `app`, `name` | The overview, and `saved` with the ID |
| `delete` | `id`, `token` | The overview |
| `download` (GET) | `id`, `app` | The screen file (ZIP) |

The open start page follows within half a minute through `api/stripMenu.php`. `api/screenStyle.php` with `look` returns the styles of an own screen.

Reasons of `ScreenDesignException`: `invalid`, `name`, `contrast_text`, `contrast_button`, `stale`, `exists`, `not_found`, `picture_missing`, `layer_covers`, `storage`. From the endpoint: `value` (400), `changed` (409), `start_empty` (422), `login`, `csrf`, `method`, `upload_limit`, `upload_failed`, `server`. Pictures can also give the reasons of `StripDesignException`, and screen files those of `DesignPackageException`.

### Events

`api/events.php`. GET, and every action that changes something, answer with `events`, `running`, `problem`, `paper`, and `defaults`.

| Action | Fields | Note |
| --- | --- | --- |
| `save` | `data`, `id`, `token` | A new event without `id` |
| `copy`, `delete` | `id` | Only an event without photos that does not run can be deleted |
| `problems` | `id` | What is in the way of a start |
| `start` | `id`, `confirmed` | Not until 2 minutes after the last photo or print. Discards an unfinished strip. |
| `end` | | The shop setup is back. The same waiting time as `start`. |
| `photos`, `summary` | `id` | Photos, or `strips`, `sheets`, `retakes`, `designs`, `copied` |
| `delete_photos` | `id`, `confirmed` | Without `confirmed=1` always `confirm`, with `photos` and `copied` in `data`, so the page can say what is not on a USB stick. While the event runs, the same waiting time as `start`. |

Reasons of `EventException`: `invalid`, `too_long`, `unknown`, `mixed_paper`, `start_empty`, `download_not_ready`, `not_found`, `damaged`, `stale`, `running`, `other_running`, `confirm`, `no_design`, `visit`, `printing`, `photos`, `storage`. After `confirm`, ask staff and send the same request with `confirmed=1`. Status: 404 for `not_found`, 500 for `storage`, 409 for `stale`, `running`, `other_running`, `confirm`, `visit`, `printing`, and `photos`, otherwise 422.

`save` and `copy` also answer with `saved`, and `delete_photos` with `deleted`.

**Event counts can't be reset.** They stay after the photos are deleted, and go only with the event itself. A copy of the event starts at 0.

`api/usbCopy.php`: `drives`, `start` (`event`, `drive`, `strips`, `photos`), `step` (copies for about a second, the page repeats it), `status`, `cancel`. Reasons of `UsbCopyException`: `choice`, `event`, `nothing`, `drive`, `drives_failed`, `read_only`, `full`.

- `drives` answers with `drives` and `reason`. The others answer with `copy`, and its `state`: `none`, `copying`, `waiting`, `stopped`, or `done`.
- `waiting` says why: `visit`, `print`, or `busy`. Go on with `step`.
- After `stopped`, `reason` is `gone`, `changed`, `full`, `read_only`, `write_failed`, `verify_failed`, `folder`, or `drives_failed`.
- Status: 400 for `choice`, 404 for `event`, otherwise 409. `full` adds `needed` and `free`.

### Counters and cleanup

| Call | Fields | Answer |
| --- | --- | --- |
| `api/summary.php` GET | `from`, `to`, `format=csv` | `days`, `totals`, and `today` with strips, sheets, and retakes, or a CSV file. The last 30 days without a range. |
| `api/summary.php` with `delete` | `from`, `to` | `deletedDays` |
| `api/paper.php` | `sheets`, `warning`, `off` as `action`, with the number in the field of the same name | `state` (`off`, `ok`, `low`, `empty`), `sheets` (null while it is off), `warning`, `damaged`. Reasons: `number` (400), `locked` (403), `damaged` (409). |
| `api/cleanup.php` GET | `preview` with `days` | How many photos would go |
| `api/cleanup.php` | `on` with `days` and `asked`, `off`, `run` with `first` | `status`, or `run` with `state` (`done`, `more`, `busy`), `deleted`, and `left` |
| `api/backup.php` GET | | `status` with `state` (`off`, `ready`, `running`, `problem`), `time`, `drive`, `last`, `due`, `old`, `problem`, and `progress` |
| `api/backup.php` | `drives`; `on` with `time` and `drive` (a letter, or empty to keep it); `off`; `run` | `drives` and `reason`, or `status`. `run` works for some seconds and also answers with `run`: `more` and `waiting` (`visit`, `busy`). The page repeats it. |
| `api/activity.php` GET | `month` (this month if left out), `format=csv` | `month`, `months`, `entries` (`at`, `kind`, `by`, `text`), and `broken` (lines that cannot be read), or a CSV file. Reasons: `login` (401), `method` (405), `month` (400), `server` (500). |

Reasons of `CashException`: `payment` (from `api/capture.php`, HTTP 200), `price`, `extra_price`, `max_prints`, `amount` (400), `refused`, `changed` (409).

Reasons of `PhotoCleanupException`: `days`, `question`, `more`, `changed`. `asked` is the number that the owner has seen. Without it, `on` is refused with `question`, unless the owner agreed before and `days` does not get smaller. `more` means that more photos are due than `asked`.

Reasons of `BackupException`: `time` (400), `drive`, `drives_failed`, `read_only`, `off` (409). `problem` has `at` and a `reason`: `gone`, `full` (with `needed` and `free`), `read_only`, `write_failed`, `read_failed` (with `file`), `drives_failed`, `platform`, or `failed`.

`DailySummaryService`, `EventCountService`, and `PaperCounterService` count on the server when a strip is made or a sheet is printed. A page never sends a count.

`ActivityLogService::add()` writes one entry into the activity log. It never throws. For a new entry, add a constant for the action with its kind, a text `activity:<action>` in `en.json`, and one call after the work is done. Only numbers, IDs, and names of settings get in. `by` is `admin` or `staff` by the login of the request, `booth` for automatic work, and otherwise `unknown`. `ConfigurationService` logs the names of changed settings for every page that saves them.

### Paying with cash

Only while `cash.enabled` is on. The rules are in [workflow.md](workflow.md#contract-paying-with-cash). All numbers are whole pesos.

| Call | Fields | Answer |
| --- | --- | --- |
| `api/cash.php` with `status` | `page` (`start`, `question`, `photos`, `result`), `camera` | `cash`, or null while guests do not pay. The booth page sends it every second while guests can pay, and every 5 seconds during the photos. |
| `api/cash.php` with `give` or `clear` | An open staff panel | `cash`, `amount` |
| `api/cashBox.php` GET | | `settings`, `report`, `cash` |
| `api/cashBox.php` | `save` with `enabled`, `price`, `extra_price`, `max_prints`; `empty` with the `amount` that the page showed; `test` with `amount` and `id`; `clear` | The same |

- `cash` has `price`, `extra`, `credit`, `prints`, `missing` (null if no more can be paid), `visit`, and `refused`.
- `refused` says why no money may go in now: `off`, `disk`, `locked`, `paper`, `page` (the booth page is not open), `busy`, `camera`, `enough`, or null. A program for a real machine must refuse bills and coins while it is not null.
- `CashService::startVisit()` in `api/capture.php` uses the credit before the first photo. `CashService::markMade()` runs when the strip is ready. `PrintManagerService::getUsage()` gets the paid prints in place of `print.session_limit`.
- `CashService::insert()` counts each `id` once, so a payment can be sent again after a lost answer.
- `[PLANNED]` A call for the program of a real machine. Nothing calls `CashService::insert()` with `bill` or `coin` yet.

### PINs and locks

| PIN | Setting | Call | Also accepts |
| --- | --- | --- | --- |
| Admin | `login.pin` | `api/controller.php` with `controller=keypadLogin` and `pin`: `state`, `blocked`, `retry_after`, always HTTP 200 | The rental PIN, with `login.rental_keypad` |
| Staff | `login.staff_pin` | `api/staff.php` with `unlock` and `pin`: 403 for a wrong PIN, 429 when blocked, 404 while the staff panel is off | The admin PIN, with `login.keypad` |
| Rental | `login.rental_pin` | `api/printDB.php` with `unlockPrint`: 403 and 429 | The staff PIN, while the staff panel is on, and the admin PIN |

Each allows 10 attempts in 5 minutes. For `unlockPrint`, all browsers share them.

- `api/staff.php`: `unlock`, `status`, `retry`, `lock`. It answers with `event`, `event_problem`, `paper`, `outbox`, `disk`, `backup_old`, and `photos`. `backup_old` is true if the automatic backup is on and the last one is more than 3 days old. `disk` has `state` (`ok`, `low` below 5 GB, `very_low` below 1 GB) and `free` in bytes for the drive with `data/images`, or it is null if the drive does not answer. The limits are in `DiskSpace`. `lock` only answers with `success`. The panel stays open for 10 minutes after the last request. It never opens the admin pages.
- **Print lock:** set by the server at `print.limit`. `unlockPrint` ends it, with a PIN in `api/printDB.php` if a staff or rental PIN is set, or with the login in `api/admin.php`.
- `api/shellCommand.php` with `mode`: `pre-command` and `post-command` around a photo, `reboot` and `shutdown` for the PC. `post-command` also needs `filename`. The last two need `sudo`, which is for Linux. A refusal is HTTP 200 with `success` as the **text** `"false"`, so compare it with `=== true`.

## 6. Windows Mini PC and launcher hooks

Owner: `print-imaging-hw` for the files, `release-ci` for the packages. The files are in `resources/windows/`, and the guide is [Windows booth](faq/windows-booth.md). They run with Windows PowerShell 5.1: plain ASCII, CRLF line ends, no syntax of version 7.

### Files

| File | What it does | Administrator |
| --- | --- | --- |
| `setup-sulyaptala.cmd` | Task `Install`: Apache 2.4, PHP 8.4 Thread Safe, the booth, service, shortcuts | Yes |
| `setup-sulyaptala.ps1` | All tasks: `Install`, `Update`, `Back`, `Restore`, `Repair`, `Launchers` | Yes |
| `start-booth.cmd` | Waits for the server, then opens the booth in Chrome | No |
| `setup-booth.cmd` | Opens the admin panel, the camera test, and the start page in a normal window | No |
| `update-booth.cmd` | Task `Update` | Yes |
| `previous-booth.cmd` | Task `Back`: the version before the last update | Yes |
| `backup-booth.cmd` | Copies `data`, `config`, and `private` to `booth-backup-<time>` | No |
| `restore-booth.cmd` | Task `Restore`: brings a backup back | Yes |
| `switch-paper.cmd`, `switch-paper.ps1` | Changes between "HiTi Strips" and "HiTi Full 4x6" | Only the first time, for a policy of Chrome |

Exit code 0 is success or nothing to do, and 1 is an error with a message in the window.

A script that needs an administrator asks Windows for the permission. If another account gives it, `-Downloads`, `-Desktop`, and `-Startup` still name the folders of the user who is signed in. So the booth can run in a [normal account](install/windows-kiosk-setup.md#8-lock-windows-for-guests).

### Server

| Need | How |
| --- | --- |
| Start and stop | Service `Apache2.4`: `Start-Service Apache2.4`, `Stop-Service Apache2.4`. It starts with Windows. There is no script of its own for it. |
| Is it healthy | `Get-BoothProblem` in `setup-sulyaptala.ps1`: `api/csrf.php` answers 200 with `"token":`, and the start page is complete. An empty result means yes. |
| Is it safe | `http://localhost/config/my.config.inc.php` must answer 403. The setup only warns if it does not. |

Use the same check for a new script. `api/csrf.php` needs no login and changes nothing.

### Kiosk start

- `start-booth.cmd` asks `http://localhost/` with `curl.exe`. After 15 tries, it says what to do, and goes on waiting.
- Chrome starts with `--kiosk http://localhost --kiosk-printing --user-data-dir="C:\photobooth\chrome"`. `setup-booth.cmd` uses the same folder, so camera permission and login count for both.
- `Install-Launchers` puts the files into `C:\photobooth`, icons into `C:\photobooth\icons`, and these shortcuts into `%USERPROFILE%\Desktop\Sulyap Talâ Booth\`: **Photo Booth**, **Booth Setup**, **Update Booth**, **Backup Booth**, **Restore Booth**, **Switch Printer Paper**. `shell:startup` gets **Photo Booth**, so the booth opens after the login to Windows.
- In an update, a shortcut that the owner changed or removed stays that way. A changed launcher stays until its original changes too, then the old one goes to `C:\photobooth\backup`. A removed launcher comes back. `C:\photobooth\update\shipped.json` knows what came from the setup.

### Update

1. Downloads a newer version from GitHub and compares its checksum, or takes a ZIP from **Downloads**. That one has no checksum.
2. Unpacks the new version into `htdocs-new`. Copies `config` and `private` to `C:\photobooth\backup` and into the new version, and also files that the owner added between the program files. The new version must load the settings before anything stops.
3. Stops Apache, renames `htdocs` to `htdocs-old` and `htdocs-new` to `htdocs`, and moves `data` and `var` over with everything inside, also new folders such as `data/activity`. A `php.ini` that the owner did not change is renewed.
4. Checks the booth. If it does not answer, the old version comes back.
5. The old version stays as `htdocs-previous` for the task `Back`. Its `config` and `private` stay in it as they were.
6. Renews the files in `C:\photobooth` with the task `Launchers` of the new version.

### Restore

1. Copies `config`, `private`, and if wanted `data` from the backup to `htdocs-restore`, and compares names and sizes. A backup of a newer version is refused.
2. Stops Apache, moves the folders from before to `C:\photobooth\backup`, and puts the copies in their place. `var` stays.
3. Checks the booth. If it does not answer, the folders from before come back.

**Never touch these from another script or page.** The updater needs them to repair itself after a power cut:

| Path or name | Meaning |
| --- | --- |
| `C:\photobooth\update\state.txt` | `swap`, `done`, `restore`, or `restored`, and a folder |
| `C:\photobooth\update\lock` | Only one setup, update, or restore at a time |
| `C:\photobooth\update\php.ini.new`, `.before`, `.previous` | The next `php.ini`, the one from before the switch, and the one for the task `Back` |
| `C:\photobooth\update\repair.ps1` | Copy of the updater for the task below |
| `htdocs-new`, `htdocs-old`, `htdocs-previous`, `htdocs-restore` | Next to `htdocs`. Only folders with `made-by-booth-updater.txt` may be deleted. |
| Task "Photo booth update repair" | Runs the task `Repair` after an interruption |

- The updater runs from the **new** version for the task `Launchers`. Do not rename a task or a file in `resources/windows/`.
- A new file in the main folder must be in the list of `scripts/pack-build.js`, or it is missing in the ZIP. A new launcher must be in `Install-Launchers`.
- The automatic backup of `BackupService` makes folders of the same form. Its unfinished ones have another name.
- `backup-booth.cmd` writes `booth-version.json` last. A backup without it is not complete.

`api/checkVersion.php` only tells the admin panel if there is a newer version: `updateAvailable`, `currentVersion`, `availableVersion`, `checked`, `canUpdate`. No page can start an update.

### Paper

`switch-paper.ps1` changes the default printer of the user who is signed in and writes `var/paper.json`. If the second step fails, the printer from before comes back. It also stops Windows from choosing the default printer, sets the Chrome policy `PrintPreviewUseSystemDefaultPrinter` once, and clears the paper that Chrome remembers. `PrinterPaper` in `src/Utility/PrinterPaper.php` only reads the file. Not tested on a HiTi yet.

## 7. Audit and drift rules

### A new call or field

The owner of the file does this in the same change:

1. Look for an existing call in this page first.
2. Follow [the conventions](#1-conventions-and-authority): token, access, the first form of answers, `session_write_close()`, and an exception class with constants for the reasons.
3. Say if it is safe to repeat. If not, give it an ID or a `token`.
4. Store its data in one of the [known places](#where-data-stay).
5. Write it into this page, in its section and in the [list of endpoints](#all-endpoints).
6. If guests or staff see a difference, change `docs/workflow.md` first, with the consent of the owner.

### What `copy-schema-audit` checks

| Added | Check |
| --- | --- |
| Endpoint or action | It is on this page with method, access, token, and fields. A test calls it without login and without token. |
| Error reason | A text for it is in `resources/lang/en.json`, and the page shows it |
| Setting | Default in `src/Configuration/Section/`, field in `lib/configsetup.inc.php` or a line in `api/admin.php`, group in `lib/settingsgroups.inc.php`, `src/Configuration/FrontendConfiguration.php` if a browser script reads it, and label and help text |
| Field in `strip.json`, `screen.json`, or `event.json` | Checked by the service, a default for older files, in `docs/workflow.md`, and in the design file. A new `schemaVersion` if older booths can't read it. |
| File or folder | In the table [where data stay](#where-data-stay), with update and backup |
| Setting that an event changes | It is in the contract of event mode, and saving during an event does not write it into the shop |
| Launcher, task, or shortcut | In `Install-Launchers`, on this page, and in the Windows guide |

### What `release-ci` checks

- `tests/Unit/SyscallReferenceTest.php` passes. Correct the page or the code, never the test.
- `sw.js` has a new `VERSION` if its files changed.
- The links of the unpacked ZIP open with the Apache settings of Windows: `tests/smoke/links.cjs`.
- No outside service is needed for photos, strips, and prints. No logo or artwork of the brand was changed.

### All endpoints

"Token" is the CSRF token. Actions in this table are complete.

| Endpoint | Method | Access | Token | Actions or modes | Section |
| --- | --- | --- | --- | --- | --- |
| `api/activity.php` | GET | Admin | No | | 5 |
| `api/admin.php` | POST | Admin | Yes | `config`, `reset`, `resetPrintCount`, `unlockPrint` | 5 |
| `api/applyEffects.php` | POST | Open | Yes | | 4 |
| `api/applyVideoEffects.php` | POST | Open | Yes | | 4 |
| `api/backup.php` | GET, POST | Admin, always | Yes | `drives`, `on`, `off`, `run` | 5 |
| `api/capture.php` | POST | Open | Yes | `photo`, `collage`, `custom`, `video` | 4 |
| `api/checkVersion.php` | GET | Admin | No | | 6 |
| `api/cleanup.php` | GET, POST | Admin, always | Yes | `preview`, `on`, `off`, `run` | 5 |
| `api/controller.php` | POST | Open | Yes | `keypadLogin` | 5 |
| `api/cash.php` | POST | Booth PC | Yes | `status`, `give`, `clear` | 5 |
| `api/cashBox.php` | GET, POST | Admin, always | Yes | `save`, `empty`, `test`, `clear` | 5 |
| `api/csrf.php` | GET | Open | No | | 1 |
| `api/customCss.php` | GET | Open | No | Own styles, `ui.custom_css` | 5 |
| `api/deletePhoto.php` | POST | Booth page | Yes | | 4 |
| `api/download.php` | GET | Open | No | | 4 |
| `api/downloadStatus.php` | GET | Booth page | No | | 4 |
| `api/downloadStorage.php` | GET, POST | Admin, always | Yes | `save`, `test`, `enable`, `gif`, `forget` | 4 |
| `api/events.php` | GET, POST | Admin, always | Yes | `save`, `copy`, `delete`, `problems`, `start`, `end`, `photos`, `summary`, `delete_photos` | 5 |
| `api/gallery.php` | GET | Open | No | Size of the photo list (`status`), so a gallery notices new photos | 4 |
| `api/getCollageLayouts.php` | GET | Open | No | Built-in and own layouts for `collage.layout` | 4 |
| `api/looks.php` | POST | Open | Yes | | 4 |
| `api/outbox.php` | POST | Open | Yes | | 4 |
| `api/paper.php` | GET, POST | Staff | Yes | `sheets`, `warning`, `off` | 5 |
| `api/previewCamera.php` | POST | Open | Yes | `start`, `stop` | 2 |
| `api/print.php` | GET | Open | Yes | | 4 |
| `api/printAlignment.php` | GET, POST | Admin | Yes | `sheet`, `measure`, `save`, `reset`, `printed` | 4 |
| `api/printDB.php` | GET, POST | Open | Yes | `getPrintCount`, `unlockPrint`, `endSession`, `printFailed` | 4 |
| `api/printLimit.php` | GET | Booth PC | No | | 4 |
| `api/qrcode.php` | GET | Open | No | `wifi` | 4 |
| `api/randomImg.php` | GET | Open | No | A random picture of a folder (`dir`): `gif`, `png`, `jpeg`, `jpg`, `svg` | 4 |
| `api/rebuildImageDB.php` | GET | Admin | Yes | Makes the photo list again from the files | 5 |
| `api/screenStyle.php` | GET | Open | No | | 5 |
| `api/screens.php` | GET, POST | Admin | Yes | `download`, `picture`, `package`, `save`, `copy`, `delete` | 5 |
| `api/selfie.php` | POST | Booth page | Yes | | 2 |
| `api/serverInfo.php` | GET | Admin | No | Debug panel: `nav-devlog`, `nav-remotebuzzerlog`, `nav-synctodrivelog`, `nav-outbox`, `nav-outboxlog`, `nav-remotestoragelog`, `nav-myconfig`, `nav-serverprocesses`, `nav-bootconfig`, `nav-installlog`, `nav-githead`, `nav-printdb` | 5 |
| `api/settings.php` | GET | Open | No | JavaScript with `config`, `environment`, and `csrf` | 5 |
| `api/shellCommand.php` | POST | Open for a photo. For the PC: admin or rental PIN, with `login.enabled` | Yes | `pre-command`, `post-command`, `reboot`, `shutdown` | 5 |
| `api/sounds.php` | GET | Open | No | List of the sounds | 4 |
| `api/staff.php` | POST | Staff PIN | Yes | `unlock`, `status`, `retry`, `lock` | 5 |
| `api/stripMenu.php` | GET | Open | No | | 4 |
| `api/strips.php` | GET, POST | Admin | Yes | `list`, `get`, `download`, `import`, `package`, `propose`, `suggest`, `cut`, `preview`, `printed`, `save`, `duplicate`, `enable`, `season`, `seasonal`, `delete`, `folders`, `art`, `font`, `qr` | 3 |
| `api/summary.php` | GET, POST | Admin | Yes | `delete` | 5 |
| `api/testFtpConnection.php` | POST | Admin | Yes | Test of the older FTP upload | 4 |
| `api/themes.php` | GET, POST | Admin | Yes | `list`, `get`, `export`, `import`, `save`, `delete` for saved sets of settings | 5 |
| `api/translations.php` | GET | Open | No | All texts, or with `for=guests` only those of the pages for guests, with "print" for "strip" while whole prints are in use | 5 |
| `api/unfinishedStrip.php` | POST | Booth page | Yes | `status`, `continue`, `discard`, `end` | 4 |
| `api/usbCopy.php` | POST | Admin, always | Yes | `drives`, `start`, `step`, `status`, `cancel` | 5 |

`api/cameracontrol.py` and `api/cameracontrol-legacy.py` are no endpoints. They are programs for cameras on Linux.

`assets/js/remotebuzzer-server.js` and `assets/js/sync-to-drive.js` are separate services for buttons and USB sync. They never start on Windows (`ProcessService`), so the shop does not have them.
