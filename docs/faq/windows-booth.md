# Windows booth: Canon EOS 2000D and HiTi P525L

For a new Mini PC, start with the [step-by-step setup](../install/windows-kiosk-setup.md). This page explains the details.

Setup and test plan for a booth that runs the browser and the Photobooth server on one Windows Mini PC in landscape.

Points marked **check** come from product pages or user reports. They still have to be confirmed on the real booth.

## Settings at a glance

| Admin setting | Value | Why |
|---|---|---|
| Preview mode | *from device cam* | The camera appears as a webcam |
| Capture screenshot | on | The photo is taken from the live picture |
| Pause while the camera sends a still picture | on | Notices a sleeping Canon, see below |
| Device cam picture size | 1280 × 720 | Raise it only if the preview test page shows a real improvement |
| Print with | *This browser* or *Print command on the server* | See [Two ways to print](#two-ways-to-print) |
| Print format | *4x6 inch at 300 DPI* | Always used when printing in the browser |
| Collage orientation and layout | landscape, `1x4-02` | One strip of 600 × 1800 px |

## Camera

### Connection

Use **EOS Webcam Utility** over USB. Canon lists the EOS 2000D (Rebel T7) as supported [1].

An HDMI capture card also works as a webcam. Canon's forum moderators say this camera has no clean HDMI output [2], so focus boxes and camera information can end up in the photos. **Check** this before you buy a card.

Pick the camera once in `/test/preview.php` in the browser of the booth. The choice is stored in that browser.

### On the camera

- Turn **Auto power off** off and use a mains adapter instead of the battery.
- Turn **Wi-Fi** off. It can block USB [3].
- Set the lens to manual focus and focus on the place where guests stand. Autofocus is reported not to work with the webcam software [3].
- Use movie or manual mode with fixed exposure and white balance.
- **Check** whether the picture stops after about 30 minutes. That is the limit for recording [2].
- Close EOS Utility, digiCamControl, Teams, and the Windows Camera app. Only one program can use the camera.

### What the booth does when something goes wrong

| Situation | Reaction |
|---|---|
| USB cable unplugged | Shows a message, frees the camera, and continues by itself once it is back. If the PC has another webcam, that one takes the photos until the next photo after the chosen camera is back. **Check** this with EOS Webcam Utility: its driver may stay and send a still picture, which counts as asleep. |
| Another program uses the camera | Shows a message and tries again |
| Browser gets no more pictures | Restarts the camera after 6 seconds |
| Camera asleep or switched off, but the software still sends a still picture | Pauses after 2 seconds, takes no photo, and continues when the picture moves again |
| Anything else | **Try again** reconnects with one tap |

A collage keeps the photos already taken. See [Webcam recovery](webcam.md) for all messages.

The still picture check compares pictures and looks for a complete standstill. It is off by default, because it was made for this kind of setup. If the booth ever pauses while the camera works, turn it off and report it. A standby picture that moves is not noticed.

## Printer

The HiTi P525L prints at 300 DPI on 4x6 inch paper and can cut a sheet into two 2x6 inch strips [4].

| File | Size | Used for |
|---|---|---|
| Strip | 600 × 1800 px | Gallery, download, and QR code |
| Print sheet | 1200 × 1800 px, marked as 300 DPI | Two identical strips side by side, or one photo |

- **Strips** are doubled when they are printed. Frame, text, and QR code from the print settings are placed on each strip.
- **Photos** are turned to fill the sheet. Nothing is cropped, so a 16:9 webcam photo has white borders at two sides.

### Strip layouts

For your own artwork, use **Strip Designs** in the admin panel. It replaces the layouts below as soon as one design is on for today. See [Strip designs](strip-designs.md).

Copy one of these files from `template/collage/community/` to `private/collage/layouts/landscape/`, then choose the layout in the admin panel:

- `1x4-02.json`: four photos with even margins
- `1x3-01.json`: three photos with free space below for a logo or text

`1x4-01.json` places the last photo on the edge of the paper, where the printer may cut it.

Do not use the `2x3` and `2x4` layouts for automatic cutting. They draw a dashed line where the sheet is cut, and in some of them the two halves are not in exactly the same place.

### Windows driver

1. Install the HiTi driver and set the paper to 4x6 inch.
2. Set the cut for 2x6 inch strips in **Printing preferences**. **Check** the name of the option in your driver version.
3. The driver may enlarge the picture a little to print without borders. Print a test strip and keep text away from the edges.

The cut setting belongs to the printer entry in Windows, so it applies to every print. If you sell strips **and** full 4x6 photos, add the printer to Windows twice: once with the cut and once without.

### Whole 4x6 prints without a cut

For an event, you can print one large picture instead of two strips. The HiTi has to be in Windows twice, with two names and two papers. The booth then only changes the name.

**Not tested on a HiTi yet. Try all steps some days before the event.**

**Set it up once:**

1. Open **Settings → Bluetooth & devices → Printers & scanners**, choose the HiTi, then **Printer properties**. Write down the port that is ticked on the tab **Ports**, for example `USB001`.
2. On the tab **General**, change the name to `HiTi Strips`. Keep the paper with the cut.
3. Go back to **Printers & scanners** and tap **Add device**, wait a moment, then **Add manually**. Choose **Add a local printer or network printer with manual settings**.
4. Choose **Use an existing port** and the port from step 1. Choose the HiTi driver and **Use the driver that is currently installed**. Enter the name `HiTi Full 4x6`. Do not share it, and do not make it the default.
5. Open **Printer properties** of `HiTi Full 4x6`. Choose the plain 4x6 paper **without** the words split, cut, or 6x2, in **Preferences** and also under **Advanced → Printing Defaults**.
6. Check that `HiTi Strips` still has the paper with the cut. Print a Windows test page on both: one must be cut, the other not.

Both names must be written exactly like this. The switch works with Google Chrome, not with Edge.

After a switch, **Print again** uses the paper of now, too. An older strip then comes out as a sheet that is not cut.

**Change the paper:**

1. Close the booth with **Alt+F4**.
2. Open the folder **Sulyap Talâ Booth** on the desktop, then **Switch Printer Paper**.
3. Enter `2` for whole prints or `1` for strips. The first time, Windows asks for permission. Tap **Yes**.
4. Enter `Y` to open the booth, and print one photo before guests come.

Make the design in the [Template Editor](strip-designs.md#make-a-design-from-blank). Guests only see designs for the paper that the printer has now. A design for the other paper waits, and its card on **Strip Designs** says so.

| Problem | What to do |
|---|---|
| **This PC has no printer with the name** | Compare the names in Windows with the two names above. |
| A whole print is cut, or strips are not cut | Look at the paper of the printer with this name, as in steps 5 and 6. Then use **Switch Printer Paper** again. |
| Windows makes only one HiTi, or the second one stays offline | Compare the ports. Both need the same one. If the HiTi was plugged into another USB socket, its port can be a new one. |

### Two ways to print

| | This browser | Print command on the server |
|---|---|---|
| Page size | Fills the paper of the printer driver, without margins | Decided by the command |
| Copies | Works | Not with the default Windows command |
| Strips and photos on separate printer entries | No, always the default printer | Yes, with **Printer for strips** |
| Print dialog | Skipped with `--kiosk-printing` | None |

**Printing in the browser:**

1. Turn off **Let Windows manage my default printer**, then make the HiTi the default.
2. Start the browser of the booth once **without** `--kiosk-printing`. Print a strip, choose the HiTi and 4x6 inch paper in the dialog, and leave the scale at 100%.
3. Start it with `--kiosk-printing`. Without this option the normal print dialog opens, which is the fallback.

### Print alignment

**Do your prints look good? Then you do not have to change anything.** Every printer cuts off a tiny bit. This is only for prints that lose too much at an edge, or that are not cut in the middle. You do it once for each printer, and again after a new driver.

On the booth, open the admin panel and choose **Print Alignment** in the menu:

1. Tap **Print test sheet**. It uses one sheet of paper and is always printed without a correction.
2. Look at the edges of the paper. If one is white, choose **White border** and read the next part first.
3. At each edge, find the first line that you can still see, and type its number. If the sheet was cut, choose the line at the cut, too.
4. Tap **Show the result**. The page shows the sheet before and after. Nothing is saved yet.
5. Tap **Save**. **Print it with these values** prints a sheet with the correction, to check it.

**A white border comes from the printer driver.** The printer leaves this part empty, and no correction of the booth can print there. In the **Printing preferences** of Windows, choose the 4x6 inch paper without borders that is cut into two strips (4x6-2 or Split). Turn margins off and leave the scale at 100%. Then print the test sheet again.

You can also type the values yourself: 12 px are about 1 mm. **Fill the edges with color** should stay on. **No correction** goes back to the normal print.

The correction counts for all prints, also when an older strip is printed again. Photos on the screen, the QR download, and the gallery never change. If only one design is printed wrong, open it on the page **Strip Designs** and choose **Template**, then **Advanced**.

If your guests print with the command instead of the browser, the correction needs the format *4x6 inch*. If prints are wrong since version 1.4.0, set **Page size in the browser** to *Exactly 4x6 inch* and reload the booth. This is how earlier versions printed.

The browser does not report an empty or switched off printer. The booth counts the print anyway, so check the Windows print queue.

## Strip designs from Canva

1. In Canva, make a design with a custom size of 1200 x 1800 px: two strips side by side, each 600 px wide. Put an empty photo frame on each place for a photo, 1 to 6 on each strip.
2. Do not draw a line where the paper is cut. The printer cuts there, and a line that is not exact stays on the strips.
3. Download it as **PNG**. A JPG is not exact enough. You do not need a see-through background.
4. In the admin panel, open **Strip Designs** and choose **Upload picture or design**.
5. The boxes are already on the photo areas. Tap **Make them see-through**, look at the finished picture, and tap **Save**. Then reload the booth.

Keep text, logos, and faces inside the **Safe zone**, the dashed frame in the editor. A sticker in front of a photo area stays in front of the photo, if at least three photo areas have the same size. The page says so if it was lost.

If no photo areas are found, the page says why. Your picture is never changed: under **Template**, **Back to the original** brings it back. More is under [Strip designs](strip-designs.md).

## Paper counter

The booth can count the sheets in the printer and warn staff before the paper runs out. One sheet is one 4x6 inch print and makes two strips.

1. Tap the lock on the start page and enter the staff PIN. The staff panel is turned on under **Admin → Login**.
2. Tap **Count paper** and enter how many sheets are in the printer.
3. Tap **Warn at** to choose when the booth warns. It starts with 20 sheets.

- **The warning:** the lock on the start page gets a small dot. Guests see no number and no message. The number is only in the staff panel. If the lock is hidden, the dot appears alone in the corner that you tap six times.
- **New paper loaded** replaces the number. **Correct the number** is for a wrong count, for example after a paper jam.
- **It never stops a print**, also at 0. It counts what the booth sends to the printer, because it cannot ask the printer. A print from another program is not counted.
- The dot is updated when the start page loads, which happens after every guest.

## Daily summary

**Daily Summary** at the top of the menu in the admin panel shows the finished strips, printed sheets, photos taken again, and most chosen designs of today, the last 7 or 30 days, or your own dates.

- **Save for Excel** downloads the days as a CSV file.
- **Delete** removes the counts of the days on the screen after a question. Photos and the paper counter stay.
- It holds only numbers and the names of designs. The counts stay when photos are deleted, and **Backup Booth** includes them.
- If a file was damaged, for example by a power cut, the page names the month. The other months are right.

## Photo cleanup

**Photo Cleanup** at the top of the menu in the admin panel deletes the photos of guests by itself after some days. It is off until you turn it on, and it needs the admin login.

1. Enter the number of days, from 1 to 365, and turn on the switch.
2. The page shows today's date, how many photos will be deleted now, and from which days. Check the date and the number, then agree or choose **Cancel**. The page asks again when you choose fewer days.
3. The booth deletes a few photos at a time while the start page waits. **Delete now** does it at once after a question.

- Strips, photos, videos, and GIFs go with all copies and their places in the gallery. Designs, screens, your own pictures, settings, counts, and logs stay.
- Backups stay and can hold photos of guests. Delete those of **Backup Booth** yourself. In the [automatic ones](#automatic-backup), deleted photos are gone after 3 more backups.
- Strips online have their own number of days under **QR Download**. A strip that waits for its upload stays until it is sent or dropped. Copies on your own FTP server are deleted only if deleting is turned on in the FTP settings.
- Photos in use stay for now, for example if they were printed within the last day. A file that Windows holds open is tried again after an hour.
- If the booth was off for more than two days, or its date jumped, photos stay longer. The page then asks if the date is right. One tap on **The date is right** and the normal question end this.
- On another computer, or if a backup or another change brings a different number of days, nothing is deleted until you turn it on again on this page. On the same computer with the same number of days, the cleanup goes on after a backup is copied back. Photos that come back while it is on get the full number of days again.
- The booth knows photos of guests by their names, for example `20261228_153000.jpg`. Do not keep your own pictures with such names in `data/images`.

## Cash payment

Guests can pay with bills and coins before they start. Open **Cash Payment** in the menu.

!!! warning "There is no machine yet"
    The booth cannot use a real machine for bills and coins yet. Until then, use the test money on the page. Do not buy a machine before its model is checked.

### Set it up

1. Enter the **Price of a visit**, for example 150. It has one print, and one print has two strips.
2. Enter the **Price of each extra print**, for example 50. With 0, guests cannot buy more.
3. Enter the **Most prints for one visit**.
4. Tap **Save**, then turn on **Guests pay with cash**.

### What guests see

| Paid, with the prices above | The booth |
| --- | --- |
| ₱100 | Says that ₱50 more is needed. **Tap to start** does not work yet. |
| ₱150 | Starts, with 1 print |
| ₱220 | Starts, with 2 prints, and says that ₱30 more gives another print |

- Guests can also pay for more prints on the last page, next to their strip.
- The booth gives no change, and says so.
- Money is saved at once, also if the power goes off. Guests who get no strip keep their credit for a new try.
- If the camera is missing, the paper counter is at 0, printing is locked, or the disk is full, guests read "No payment at the moment. Please ask our staff."

### Try it

1. Open the booth in one window and **Cash Payment** in a second window on the same PC.
2. Tap the bills and coins under **Test money** and watch the start page.

Test money starts the booth, but it is never counted as money in the box.

### Staff

The staff panel shows what guests have paid. **Free visit** or **Free print** gives what is missing for the next print. **Clear credit** sets the credit to ₱0, for example if somebody left. The activity log notes both.

### The box

Count the money, compare it with **Money in the box**, and tap **I emptied the box**. Below, you see each day with its bills, coins, and visits.

Ask your accountant what you need for a machine that takes cash, for example receipts.

## Automatic backup

**Automatic Backup** at the top of the menu in the admin panel copies the booth to a USB drive every day. If the disk of the PC breaks, **Restore Booth** brings everything back. It is off until you turn it on, and it needs the admin login.

1. Plug in a USB drive that can stay in the PC, at a place that guests cannot reach. For a normal shop, 128 GB or more is a good size.
2. Open **Automatic Backup**, choose the drive, and enter a time, for example when the shop closes.
3. Turn on the switch and tap **Back up now**. The first backup copies everything, so it takes a while. The next ones copy only what is new.

- The booth copies only while the start page waits, and stops as soon as a guest takes a photo. If the PC is off at that time, the backup runs the next day.
- The drive keeps 3 backups. Then the next one takes the place of the oldest. Your own files and the backups of **Backup Booth** on it are never changed.
- In it: photos and strips, settings, strip designs, booth screens, events, counts, and the activity log. Not in it: the keys of **QR Download**. Keep them in a safe place.
- The booth knows the drive by its serial number, not by its letter. Another drive is not used. After you format the drive, choose it again.
- If there was no complete backup for more than 3 days, the settings page and the staff panel say so. The page names the problem, for example that the drive is not plugged in or too small.
- Photos that you delete on the booth are still in the older backups. They are gone from the drive after 3 more backups. The **Privacy notice** tells guests about the copy.
- After **Restore Booth** on another PC, turn on the automatic backup again. It then makes new folders, and those of the old PC stay until you delete them.
- Fire, water, or a thief take the PC and the drive together. So also use **Backup Booth** from time to time, and keep that drive at another place.

This was only checked on Linux with a folder in place of the drive. Test it once on the booth: make a backup, then look for the folder `booth-backup-…` on the drive.

## Warning when the disk is almost full

The staff panel and the settings page warn when the drive with the photos has less than 5 GB free. Below 1 GB, the warning is stronger, because the booth soon cannot save new photos. Guests do not see these warnings. Only if the disk is full and a photo cannot be saved, they read "Please call our staff". The booth goes on by itself when there is space again.

Turn on **Photo Cleanup**, or copy old photos to another drive and then delete them on the booth.

## Activity log

**Activity Log** at the top of the menu in the admin panel shows who changed what on the booth, and when photos of guests were deleted or copied. It helps you to answer questions about the data of your guests, for example under the Data Privacy Act (RA 10173). It is not a legal certificate.

- Choose a month, and under **Show** the kind of entries. **Save for Excel** downloads the month as a CSV file.
- It says **Admin**, **Staff**, **The booth itself** for automatic work, or **Not logged in**, for example for a guest who deletes a photo. It cannot tell which person used the admin login or the staff PIN. It goes by the login of the browser, so log out and lock the staff panel before guests use the booth. If the admin login is off, your own changes count as **Not logged in**, too.
- For saved settings, it shows only their names, never the values. PINs, keys, names of guests, and photos are never in it. Strip designs and booth screens appear with their ID, which comes from their name. So a name of the hosts in the name of a design is also in the log.
- The booth keeps entries for at least 24 months. If you must keep records longer, save each month as a CSV file.
- Nobody can change or delete entries in the admin panel, and a reset of the booth keeps them. A person who can use the files on this PC still can.
- Updates keep the log, and **Backup Booth** includes it.

## QR download with mobile data

Guests scan one code on the result page and open their strip with their own mobile data. They do not join your Wi-Fi. The booth uploads each finished strip to a private storage, a Cloudflare R2 bucket in your own account. Photos and prints never wait for it.

1. Turn on the admin login under **Login**. Without it, everyone in your Wi-Fi could change the storage.
2. In the admin panel, open **QR Download** at the top of the menu and follow the steps there. You need about 15 minutes, an e-mail address, and maybe a payment card. 10 GB are free, which is enough for thousands of strips.
3. Paste the account ID, the name of the bucket, and both keys. Choose **Save**, then **Test connection**.
4. Take a strip and scan the code with a phone whose Wi-Fi is off.

| The page shows | Meaning |
|---|---|
| Ready in a moment | The strip is being uploaded. The code already works a few seconds later. |
| Your photos will be online later | There is no internet, for example. Guests take a picture of the code, and it works after the upload. |
| Online until January 4 | The strip can be downloaded until this day. |

- **Keys:** they are stored in `C:\Apache24\photobooth-private` and never shown again. They are not in the backup, so keep them in a safe place or create a new token after moving to another computer.
- **Deleting:** the booth deletes each strip online when its code ends, normally after 3 days. You can choose 1 to 7 days. If the booth is off or has no internet then, it does this the next time. The rule in Cloudflare deletes strips too if the booth is off or was replaced. The booth can usually not see this rule, so check it in Cloudflare. The setup page shows how many strips are online and when the next one is deleted.
- **Other number of days:** it counts only for new strips. Older codes work until the day that guests were told. The rule in Cloudflare also deletes older strips, so change it to fewer days only when the older codes have ended.
- **Deleting all photos:** **Reset** > **Delete images and videos** in the admin panel cancels waiting uploads and deletes the strips that are online too. Without internet, this happens later, while the booth is open. If the keys are not there any more, the strips stay online until their last day. So reset first, wait until nothing is waiting, and then forget the keys.
- **Waiting uploads:** the setup page and the staff panel say how many wait and why. They continue by themselves while the booth is open, also after a restart.
- **Clock:** the links need the right date and time. Turn on **Set time automatically** in Windows. If the clock was ahead when a strip was made, its code starts to work only at that time. Until then, the page says that the photos will be online later.
- **To stop:** use the switch on the setup page. **Forget keys** deletes them from the booth. Delete the token in Cloudflare too.

Names of buttons at Cloudflare can change. The download works with a real Cloudflare account and a phone. The moving picture was not tried on real phones yet.

### Moving picture

The page that the QR code opens also has a small moving picture (GIF) of the strip photos, one after the other. It is on from the start and needs nothing else than the QR download.

- It comes a few seconds after the strip. A guest who opened the page before that loads it again to see the moving picture.
- **To save it on an iPhone**, press and hold the moving picture. The **Download** button puts it into the app *Files*. On Android, use **Download**.
- It has the photos as they are on the strip, with the filter that the guest chose, but without the frame. It cannot be printed. A strip with one photo has none.
- It is deleted together with its strip, on the booth and online.
- **Moving picture (GIF)** on the **QR Download** page turns it off for new strips. Strips from before the update stay as they are.
- If the booth cannot make it, guests still get their strip, and the reason is in the log of the outbox. This happens, for example, if the single photos were deleted before the internet came back. If **Keep original images in tmp folder** and **Add the single photos of strips and collages to the gallery** are both off, there is no moving picture.

## QR codes without internet

Guests join a Wi-Fi that needs no internet, then open their photo from the Mini PC.

1. Set up a small router with its own guest Wi-Fi and connect the Mini PC with a cable. Windows Mobile hotspot may not start without an internet connection.
2. Reserve a fixed address for the Mini PC in the router, for example `192.168.8.10`. Turn off client isolation if phones cannot reach it.
3. In the admin panel under **QR Code**, enter:

    | Setting | Value |
    |---|---|
    | Network address of the booth | `192.168.8.10`. Add the port if it is not 80. |
    | Wireless network name | The exact name of the guest Wi-Fi |
    | Show a QR code to join the Wi-Fi | on |
    | Wi-Fi password | The guest password, or empty for an open network |

4. Save, reload the admin panel, and read **Can phones open the QR code?**. It warns about `localhost` and about an address that this computer does not have. It cannot check the firewall, so always test with a phone.
5. Let phones reach the web server. In an administrator PowerShell:

    ```powershell
    New-NetFirewallRule -DisplayName "Photobooth" -Direction Inbound -Protocol TCP -LocalPort 80 -Action Allow
    ```

Keep the booth itself on `http://localhost`. The camera does not work on the network address without HTTPS.

**Before guests join:** everyone in the Wi-Fi can open the booth address. Turn on the admin login with a strong password, and decide whether guests may see the gallery. The Wi-Fi code contains the password in readable form, so never use a private network.

The Wi-Fi code appears in the QR window only. A QR code on the print opens the photo, but only while the guest is in the Wi-Fi and the photo is on the Mini PC.

## Start the booth

Chrome, in one line:

```
"C:\Program Files\Google\Chrome\Application\chrome.exe" --kiosk http://localhost --kiosk-printing --user-data-dir="C:\photobooth-profile" --no-first-run --disable-features=Translate
```

- Use the same address as in the browser, for example `http://localhost/photobooth`. The camera only works on `localhost` or over HTTPS.
- The own `--user-data-dir` makes the options work even when another Chrome window is open. It also keeps the camera choice and permission.
- An installed app ignores `--kiosk-printing` unless its shortcut contains it.
- Edge accepts the same options. Its kiosk mode uses a private session, so the camera choice is lost at every start. Allow the camera with the `VideoCaptureAllowedUrls` policy.
- Windows display scaling changes the screen only. Photos and prints keep their size.

In Windows, turn off sleep, notifications, and **USB selective suspend**. Set the update hours outside the event.

### Get ready page

After guests choose a strip, they see themselves and the message "Get your props ready!". The photos start after 15 seconds, or at once with **Start now**. **Back** returns to the strips. Later photos, photos that are taken again, and single photos do not have this page.

Change it in the admin panel under **Strips and collages**, **Get ready page**:

- **Get ready page before the first photo** turns it on or off.
- **Start the photos by themselves after:** 5 to 60 seconds. At 0, the booth waits for the tap. Without a tap, it goes back to the start page after 60 seconds and takes no photo.
- **Title**, **message**, and **text on the button** are yours. Up to 40, 200, and 24 characters fit, and the message can have 8 lines. A long text is shown smaller. An empty field uses the normal text.

The seconds begin when the camera picture is visible, or after 5 seconds without one. They stop while staff enter their PIN. A booth on the start page shows new texts within half a minute.

### Looks for the photos

After the photos, guests choose a look on the page **Choose your look**. They see their own photos in it before the strip is made. The print, the download, and the moving picture get it. Your strip design does not change.

Change it in the admin panel under **Pictures**, **Looks for guests**:

- **Guests choose a look for their photos** turns the page on or off.
- Each look has its own switch. **Dreamy blur** is off at first, because in a group photo it can also blur people at the edge.
- **Look that is chosen first** is for guests who choose nothing.

Paper can look different from the screen, so print each look once before you use it.

### Thank-you page

After guests tap **Print**, they see "Thank you!" and a few words. The booth goes back to the start page after 15 seconds, or at once with **Done**. **Back to my photo** returns to the photo, for example to print again. If the booth prints by itself, the page comes when guests tap **Done**.

Change it in the admin panel under **Print**, **Thank you page**. You can turn it off, choose 5 to 60 seconds, and write your own title (up to 40 characters) and message (up to 200 characters, 8 lines). An empty field uses the normal text. If the QR download is on, the code is on this page, too, and it stays for at least 30 seconds.

### Words while a photo is taken

The camera picture says "Cheeeeeeeese!" at the moment of each photo. For your own words, open **Pictures** in the admin panel and change **Message while a photo is taken**. Up to 40 characters fit. An empty field uses the normal words. Strips and single photos have the same message.

### If the booth stops in the middle of a strip

After a crash, a power cut, or a reload, the start page asks: "Continue your strip? 2 of 4 photos are taken."

- **Continue** takes the next photo, or shows all photos if none is missing.
- **Start again** throws the strip away. The same happens if nobody answers within 30 seconds. Its photos are moved to `data/tmp/deleted`, where **Photo Cleanup** deletes them later. They are deleted at once only if **Keep original images in tmp folder** is off. It is on from the start, and visible in *Expert View*.
- The question ends 5 minutes after the last photo. Change this under **Strips and collages**, **Continue a strip or collage after a crash for**. 0 turns it off.
- There is no question if the design was changed or turned off, or if the clock of the computer went back.
- The lock for staff works while the question is open. **Reload** in the staff panel keeps the question.
- If the strip was already finished, there is no question. Print it again from the staff panel.
- Only the booth itself asks, never a phone. Open the booth with `http://localhost`, as in the command above.

## Booth screens

The guest screens can wear a look for Christmas, Halloween, or summer. Open **Booth Screens** in the menu of the admin panel. The first picture is *Sulyap Talâ*, the normal screens. They are used until you choose something else.

- **One look every day:** tap its picture. It is saved at once and marked *In use*. **View large** shows it in large first.
- **Change by date:** turn on the switch, then tap one look for each season. The page shows the dates and which look guests see today. Outside of the seasons, the booth shows the normal screens.
- **Randomize theme:** tick the box, and the booth shows all screens of the chosen theme in random order, instead of one. With **Change by date**, the theme is the season of today. Your own screens of that theme take part, too. The next screen comes after each visit, or after 10 minutes without one, and each screen comes once before one comes again. The normal screens have nothing to mix. Open the booth with `http://localhost`, as in the command above, because phones and other computers never change the screen. An event always shows its one screen.

When guests see it:

- The booth shows a new look within half a minute, when it is on the start page. A reload shows it at once.
- It never changes while guests take a strip. A booth that stays on over midnight changes its look the next time it is on the start page.

About the dates:

- They are those of the seasonal strips on the **Strip Designs** page, so a change there also changes the screens. If strips of one season have different dates, every day of any strip that is on counts. If none is on, the dates of all strips of the season count.
- Strips that are offered all year have no dates, so they do not count. Your own designs do not count either.
- If two seasons overlap, the one that began last is shown.

What stays the same:

- Pop-ups, the PIN page, and the staff panel keep their normal colors, and nothing is drawn on the camera picture or the QR code. The label of the countdown takes the color of the look.
- Seasonal looks and your own screens are not shown while the camera picture is behind the start page (see [Start page](#start-page)).
- Your own logo gets a white card on the dark looks, so it stays readable.

### Start page

Under **Start page** on **Booth Screens**, five switches choose what guests see. The small picture shows the result at once, and the booth follows within half a minute while the start page waits. The switches are the same settings as in the admin panel.

- **Photo strip** and **Single photo:** one of them always stays on. With only one, the button says *Tap to start*.
- **Gallery:** the photos of all guests on the booth.
- **Lock for staff:** without it, tap the corner that the page names six times within 5 seconds, then enter the staff PIN. The staff panel stays on.
- **Camera picture behind the start page:** it is off. If you turn it on, the camera runs all day. The Canon can get hot or go to sleep, so use the power adapter and look at the booth from time to time.

Video has no switch here, because it needs another program.

### Privacy notice

A small button **Privacy** on the start page can tell guests what happens with their photos. It is off until you turn it on in the admin panel under **Frontpage**, **Privacy notice**.

- **The booth writes the facts by itself** from your settings: that photos are made and printed, how long they stay, if a copy goes to the backup drive, if a copy goes online for the QR code, and the line of the hosts during an event. If you change **Photo Cleanup**, **Automatic Backup**, or **QR Download**, the notice changes, too.
- **Your own text** is added below, up to 300 characters. Write what the booth cannot know, for example that you keep backups with photos, or that you ask before you post a photo.
- **Contact for questions** is an e-mail address or a phone number. Everybody at the booth can read it.
- The notice says that guests can ask your staff to delete their photos. So your staff need to know how: with **Delete** on the last page or in the gallery. It deletes the picture with its single photos and printed sheets, and an online copy as soon as the booth has internet. Copies on a USB stick or in a backup stay.
- It closes by itself after 60 seconds.

Read the notice on the start page after you turn it on. It informs guests, but it does not replace advice about the Data Privacy Act.

### Your own screens

On **Booth Screens**, make a screen from your own pictures, for example for a fiesta or a wedding:

1. Tap **Download** on any look. The ZIP has its pictures and `screen.json` with its name and colors. **Copy** makes your own version of it on the booth instead.
2. Change the pictures in a program such as Canva and keep their names. Each picture has 1920 x 1080 px. Larger ones in the same shape work too. The guide pictures under **Make a screen in Canva** show where the logo, the buttons, and the strip are. Leave these places calm.
3. Tap **Upload screen** and choose the ZIP. Check the picture of every page, then tap **Add screen**. To start with pictures only, tap **New screen**.
4. Tap the new screen to use it. For a screen that belongs to a season, turn on **Change by date** and choose it there.

What a screen can have:

- **Colors** for the background, the text, the button, and the text on the button. Text that guests could not read cannot be saved. The page says which color to change.
- **The logo** in its original colors, in cream, in cream and gold, or in cream and orange for dark pictures, or no logo. Its shape always stays the same.
- **Pictures** for the start page, the strip menu, and the result. The photo review shows only the background color.
- **Up to six moving layers** on the start page: PNG pictures with a see-through background, in the full size of the page. They can twinkle, fall, swing, float, or move like waves. The **Animations** switch turns the motion off.

Good to know:

- If a file has the name of one of your screens, the page asks if it should replace the screen or add another one. The old version of a replaced or deleted screen stays in `private/screens/.deleted` for 30 days.
- **Turn off** brings back the normal screens, or the first look of the season with **Change by date**. The screen stays in the list.
- Your screens are in `private/screens`. Updates never change them, and the backup of the booth includes them.
- If the files of a screen are broken, guests see the normal *Sulyap Talâ* screens, and the page marks it with *Cannot be used*. The log says which file is the problem.
- The downloads of the nine looks are made of pictures, so they move a little differently than the looks themselves. The strip menu and the result of *Maligayang Pasko* and *Mistletoe* are red in the download.

### Animations

The switch **Animations** on the same page is on from the start. It turns all movement of the guest screens on or off, and a booth on the start page follows within half a minute.

- **What moves:** at first, screens fade in, cards rise, the countdown runs down, photos glide into the filmstrip, and the strip slides out. On the start page, the button glows softly, and the seasonal looks have slow snow, stars, or waves.
- **What does not:** the pages work from the first moment, so guests never wait for a movement. Nothing moves around the QR code while it is shown. The code appears when the strip has arrived, about half a second after the result, or one and a half seconds with *Instant photo*.
- **Rest:** the start page stops moving after 3 minutes without a touch, and behind the attract picture. The next touch starts it again.
- **Off:** the screens look the same without movement. The light after a photo is off, too, and so is the moving background that you chose.

Choose your own animations below the switch:

- **A set** fills in everything with one tap: *Calm* (from the start), *Playful* with confetti, *Elegant* with quiet stars and a strip that appears like an instant photo, or *Simple* with only short fades and the flash. **Try a visit** plays all sets in small first, and nothing is saved until you tap **Use this set**.
- **Choose each animation** shows every moment with small pictures: the start page, its button and its background, the strip menu, the countdown, the photo, the filmstrip, and the finished strip. Tap a picture to use it. It plays once and is saved at once. The menu then says *Your own mix*.
- **Moving background:** *From the screen* moves what the chosen look brings. Snow, stars, confetti, bubbles, hearts, and petals work with every look and take its colors. The look itself then stays still. They keep away from the logo, the button, and a QR code on the start page, and they are not shown while the camera picture is behind it.
- **Photo is taken:** *White flash*, *White frame*, or *Round shutter*. **Flash on the screen after each photo** in the settings has to be on for all of them.
- The booth follows on the start page within half a minute. It never changes while guests take a strip.

Turn the switch off if the screen stutters. If nothing moves although the switch is on, look in Windows under **Settings > Accessibility > Visual effects > Animation effects**. The booth follows this setting as well.

## Settings in the admin panel

The settings are one long list. The menu on the left has the **Booth tools**, such as **Strip Designs**, at the top, and all sections of the **Settings** below them. Tap **Booth tools** or **Settings** to fold that part of the menu, and tap again to open it. This computer remembers it. The green entry shows where you are.

- **Find a setting:** type a word into **Search settings**. The page opens the section and marks the setting.
- **Descriptions:** the gray text below a name says what the setting does. **More** shows the rest. When you know the settings, turn off **Show descriptions** at the top for a shorter list. This computer remembers it.
- **Changes:** a yellow line marks each changed setting, and the bar at the bottom says how many are not saved yet. The yellow arrow takes back one change, **Discard changes** takes back all, and **Save** saves all. The page asks before you leave it with changes.
- **More settings:** **Admin Options** in **General** chooses how many settings you see. Save after you change it.

## Updates

Open the folder **Sulyap Talâ Booth** on the desktop and double-click **Update Booth**. It shows the installed and the new version and asks before it installs anything. Photos and settings stay, and the old version comes back if the new one does not work. The booth never updates by itself, and it needs the internet only for this step.

`C:\photobooth\previous-booth.cmd` goes back to the version before the last update. The [setup README](https://github.com/karmapolice13/photobooth/blob/dev/resources/windows/README.md#update) has all steps.

The setup, strips with a webcam, **Update Booth**, **Backup Booth**, **Restore Booth**, the USB copy, and the QR download work on a Windows laptop. The Mini PC, the Canon, and the HiTi are not tested yet.

## Test plan

For the first day with the real devices, use the shorter [test day](../hardware-day.md). Run this full list on the real booth later, with the internet unplugged.

### Camera

Pending hardware verification: every point needs the real Canon. A missing, busy, blocked, or sleeping camera was only tested with a simulated webcam.

- [ ] The preview test page shows the Canon and no camera information in the picture
- [ ] Unplug USB during a countdown, then plug it back in. The booth continues.
- [ ] Unplug USB after the second photo of a strip. The first two photos are kept.
- [ ] Unplug USB on the get ready page, on the page with all photos, and while one photo is taken again. Plug it back in each time. The booth continues, and no photo is black.
- [ ] Switch the camera off during a countdown. The booth says that it is asleep and takes no photo.
- [ ] Switch it on again. The booth continues, or it does after **Try again**.
- [ ] Open the Windows Camera app first, then the booth. The booth says that the camera is in use. Close the app. The booth continues.
- [ ] Leave the booth alone for 45 minutes, then take a photo
- [ ] The get ready page shows the guests without a delay, and its seconds can be read from where guests stand. The picture stays when the countdown begins.
- [ ] Take 50 photos in a dark room and in bright light. The booth never pauses without a reason.
- [ ] Only if you want the camera picture behind the start page: turn it on under **Booth Screens** and leave the booth for some hours. The Canon stays awake and does not get too hot.

### Print

- [ ] One strip gives two pieces of 2x6 inch that look the same
- [ ] The cut is in the middle, and no text or face is cut off
- [ ] One photo gives an uncut 4x6 inch print, if you offer photos
- [ ] Two copies give two sheets and no empty page
- [ ] Only if you offer whole prints: with **Switch Printer Paper**, a whole design comes out uncut, upright and sideways. After switching back, a strip is cut again.
- [ ] The thank-you page comes after a print and goes back to the start by itself
- [ ] Upload a design from Canva as PNG, tap **Make them see-through**, and save. Print it: the photos fill their places on both strips.
- [ ] No edge of the paper is white, and nothing of the design is missing at the edges. If not, see [Print alignment](#print-alignment).
- [ ] No print dialog appears with `--kiosk-printing`
- [ ] The dialog appears without it
- [ ] Empty the paper and switch the printer off. Note what guests see and what the print queue does afterwards.
- [ ] Enter 5 sheets in the staff panel and print one strip. The panel shows 4, and the printer used one sheet.
- [ ] The lock on the start page has a small dot, and staff can see it from where they stand

### QR code

- [ ] The admin panel shows the network address and no warning
- [ ] An iPhone and an Android phone join the Wi-Fi with the first code
- [ ] Both open and save the photo with the second code, with mobile data on
- [ ] The admin panel asks a phone for a password
- [ ] With the QR download on, an iPhone and an Android phone with mobile data only scan the code from the place where guests stand
- [ ] Both open the page and save the strip
- [ ] Below the strip, the photos play as a moving picture. Both phones save it, and it still moves in their photo app. Choose a filter, load the page again, and the moving picture has the filter too.
- [ ] Unplug the internet and take a strip. The page says that the photos come later. Plug it in again, and the same code works.
- [ ] After a restart of the router and the Mini PC, the code still works

### Update

- [ ] The desktop has the folder **Sulyap Talâ Booth** with five shortcuts and five different icons. The old shortcuts on the desktop are gone, and your own are still there.
- [ ] **Photo Booth** still starts with Windows
- [ ] **Update Booth** installs a new version. Photos, settings, PIN, and the camera choice are still there.
- [ ] `previous-booth.cmd` goes back, and a second run returns to the newer version
- [ ] Close the window during "Switching the version". The booth works again within two minutes.
- [ ] Do the same with the power switch. The booth works after the restart.
- [ ] Without internet, the updater says so and changes nothing

### Settings

- [ ] The settings are easy to read and to tap on the touchscreen, also at 125% and 150% display scaling
- [ ] A changed setting is counted at the bottom, and it is still changed after **Save**
- [ ] **Show descriptions** stays off after the browser was closed

### Computer

- [ ] Text and buttons fit at the display scaling you use, for example 100%, 125%, and 150%
- [ ] Under **Booth Screens**, turn on **Single photo** and turn off the lock. Within half a minute, the start page shows two buttons and no lock, and six taps on the hidden corner ask for the staff PIN. Turn both back.
- [ ] Text is easy to read in the seasonal look you use, also in the light of the shop
- [ ] Pull the power once. The server, the booth page, the camera, and the printer come back.
- [ ] Pull the power after the second photo of a strip and start again within 5 minutes. The start page asks to continue, and the finished strip has the right photos in the right order.
- [ ] Take 50 strips in a row. The booth stays fast.
- [ ] Before you turn on **Photo Cleanup**, compare the number and the days in its question with your photos. Turn it on, take a strip right away, and check that the booth stays fast and the new strip stays.

## Sources

Read through search results on 2026-12-27. Canon's and HiTi's own pages could not be opened.

1. [Canon: compatible cameras](https://www.usa.canon.com/digital-cameras/eos-webcam-utility/compatibility)
2. [Canon forum: Rebel T7 HDMI](https://community.usa.canon.com/t5/EOS-DSLR-Mirrorless-Cameras/Canon-Rebel-t7-issues/td-p/319761) and [30 minute limit](https://community.usa.canon.com/t5/EOS-DSLR-Mirrorless-Cameras/Remove-the-30-minute-tax-limit-on-my-Rebel-T7-How/td-p/406527)
3. [Canon forum: Rebel T7 as a webcam](https://community.usa.canon.com/t5/EOS-DSLR-Mirrorless-Cameras/EOS-Rebel-T7-Webcam-Functionality/td-p/416918) and [no connection](https://community.usa.canon.com/t5/EOS-Webcam-Utility-Pro/EOS-Webcam-Utility-Pro-Rebel-T7-no-connection/m-p/478360)
4. [HiTi P525L, Imaging Spectrum](https://imagingspectrum.com/products/hiti-p525l-photo-booth-printer-88-d2035-01at) and [hitiprinters.com](https://hitiprinters.com/products/hiti-p525l-photo-printer)
