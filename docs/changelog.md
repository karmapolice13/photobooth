# What is new

**Update Booth** installs the newest version. How it works is in the [user manual](instructions.md#update-the-booth).

## 1.11.0 (not released yet)

**Features**

- **Cash Payment:** the booth can wait until guests have paid. The start page shows the price and how much is still missing, and more money adds prints, also on the last page. Set the prices on the new page **Cash Payment** in the admin panel. It is off until you turn it on.
- **It cannot use a real machine yet.** The page has buttons with test money, so you can try everything before you buy a machine for bills and coins.
- **Money report:** the page shows the money in the box and each day with its bills, coins, and visits.
- **Staff panel:** staff can give a free visit or print, and clear credit. The Activity Log notes both.
- Events stay free for guests. To change that, turn on **Guests pay with cash** in the event.

See [Cash payment](faq/windows-booth.md#cash-payment).

**Changes**

- The title and the opening hours of the shop are now easy to read on the Christmas screen with the sleigh and the beach screen with the surfboard.

## 1.10.0 (31.12.2026)

**Features**

- **Automatic Backup:** the booth copies itself to a USB drive every day, while the drive stays plugged in. Choose the drive and the time on the new page **Automatic Backup** in the admin panel. It is off until you turn it on. The drive keeps 3 backups, and **Restore Booth** finds them. The settings page and the staff panel warn you if there was no backup for more than 3 days. See [Automatic backup](faq/windows-booth.md#automatic-backup).
- While it is on, the **Privacy notice** tells guests that a copy goes to the backup drive.
- **Events hide the texts of the shop:** during an event, the start page no longer shows the title, the subtitle, and the QR code of the shop. The logo stays. This is also so for events that you saved before. To show the texts, turn on **Texts of the shop** in the event. See [Events](faq/events.md).

**Changes**

- Less work for the booth PC: the small pictures of the looks need less computing, and the files of the gallery only load while the gallery is on.

## 1.9.1 (31.12.2026)

**Changes**

- New page [Test day](hardware-day.md) in the guide: a list to tick when the Mini PC, the Canon, and the HiTi are ready.
- If the disk is full, guests read "Please call our staff" and not "Please try it again".
- When all prints of the event are used, guests read "No more prints right now. Please ask our staff." and not "Print locked." If you wrote your own text under **Notification if print is locked**, it stays.
- The menu after the login no longer links to the chat group of the original project. It shows **Gallery** and **Slideshow** only if the gallery is on.

## 1.9.0 (30.12.2026)

**Features**

- **Folders for guests:** guests can choose a folder first, for example **Plain**, **Summer**, or **Christmas**, and then a strip in it. Make, name, sort, and fill the folders on **Strip Designs**, or let the booth make the first ones with one tap. Without folders, all stays as it was. See [Folders for guests](faq/strip-designs.md#folders-for-guests).

**Changes**

- **Template Editor** has its own entry in the menu of the admin panel, above **Strip Designs**. Its first page lists the designs that you made there, so you can open them again with one tap.
- **Strip Designs** goes back to the list of all designs after you save.
- On low screens, both lists of the menu scroll together, so **Settings** always has space.

## 1.8.1 (30.12.2026)

**Features**

- New page **Activity Log** in the admin panel: who changed what on the booth, and when photos of guests were deleted or copied, with a CSV for Excel. It has no values of settings, no PINs, no names of guests, and no photos. Entries stay for at least 24 months, and updates and **Backup Booth** include them. See [Activity log](faq/windows-booth.md#activity-log).
- New **privacy notice** for guests, off until you turn it on under **Frontpage**, **Privacy notice**: a small button **Privacy** on the start page says what the photos are for, how long they stay, and if a copy goes online. The booth takes this from your settings, and you can add your own text and a contact. See [Privacy notice](faq/windows-booth.md#privacy-notice).
- The staff panel and the settings page warn when the disk is almost full: below 5 GB, and more clearly below 1 GB.

**Changes**

- **Strip Designs** and the **Template Editor** show white boxes with a number in place of the sample photos while you edit. Choose another color for them under **Photo boxes**. The new button **Sample photos** brings the photos back, for example to set the zoom or the filter. Both editors remember your choice on this PC, and the color is never printed. The list of designs and the preview still show the finished picture with sample photos.
- The start page loads much less, so the booth is ready for the next guests sooner: only the texts that guests need, smaller scripts and styles, and no files that this booth does not use.
- The Windows guide shows how to [lock Windows for guests](install/windows-kiosk-setup.md#8-lock-windows-for-guests): an account without administrator rights, no keyboard, no messages, and how staff leave the booth.
- The welcome page and the manual link to the guide of this booth.

**Bugfixes**

- **Delete** now really deletes a picture, with its single photos and printed sheets. Before, these copies stayed in `data/tmp/deleted` and `data/print` until **Photo Cleanup** removed them.
- If the chosen camera is unplugged and the PC has another webcam, the other webcam takes the photos only until the chosen camera is back. Before, it also took all other photos of the strip.
- Files of new strips now say that they have 300 DPI. Before, other programs could print a strip from the USB stick or from a phone about three times too large. Prints of the booth were always right.

## 1.8.0 (29.12.2026)

**Features**

- New **thank-you page**: after guests print, they see "Thank you!" with a few words from you, and the booth goes back to the start by itself after 15 seconds. **Back to my photo** returns to the photo. If the QR download is on, the code is on this page, too. Change the words and the time, or turn the page off, under **Print**, **Thank you page**. See [Thank-you page](faq/windows-booth.md#thank-you-page).
- **Whole 4x6 prints without a cut**, for example for events. In the **Template Editor**, start with **Whole 4 x 6 print**, upright or sideways, with 1 to 4 photos or empty. These prints need the HiTi in Windows a second time, without the cut. See [Whole 4x6 prints without a cut](faq/windows-booth.md#whole-4x6-prints-without-a-cut).
- New shortcut **Switch Printer Paper** in the booth folder on the desktop: it changes between strips and whole prints in one step. Guests never see designs for the other paper. The **Events** page and the staff panel remind you to switch before an event and after it.

**Bugfixes**

- Guests can no longer unlock printing after the print limit: the unlock button on the start page asks for the **staff PIN** now, also if no rental PIN is set.
- The connection test of the older FTP upload needs the admin login now, like the rest of the admin panel.

## 1.7.0 (29.12.2026)

**Features**

- New **Template Editor**: make a strip design in the booth, from blank, without Canva and without the internet. Open **Strip Designs** and tap **Create from blank**. Start with a strip or with a sheet of two different strips, then add photo boxes, pictures, the logo, text, the date, shapes, and QR codes. Items can be dragged, resized, turned, locked, hidden, and put in front of each other in the list of layers. There are 14 free fonts, and you can add your own. See [Make a design from blank](faq/strip-designs.md#make-a-design-from-blank).
- New page **Choose your look**: after the photos, guests see them in 13 looks, for example **Black & white**, **Warm**, **Vintage**, or **Soft glow**, and choose one with a tap. The print, the download, and the moving picture get it. The frame and the logo of the design never change. Turn the page or single looks off under **Pictures**, **Looks for guests**.
- The button **Filter** on the last page has the same looks. The older, stronger filters are only for the photos of a strip design now.

## 1.5.1 (29.12.2026)

**Features**

- The **Guide** only has pages about this booth now, with the logo and colors of *Sulyap Talâ*. The pages about Linux, the Raspberry Pi, and the original project are gone from it.
- There is a [user manual](instructions.md) for every day, events, updates, backups, and moving the booth to another PC. It is also in the guide of the booth.
- New shortcut **Restore Booth** on Windows: it brings a backup back with a double-click, on the same PC or on another one, with or without the photos. The files from before are kept, and come back by themselves if something goes wrong.

**Bugfixes**

- Another website can no longer change settings in a browser that is logged in to the admin panel. The two pages for go2rtc ask before they save, and the collage generator and the button that rebuilds the photo list check where a request comes from.

## 1.5.0 (29.12.2026)

**Features**

- New page **Events** in the admin panel, for weddings, baptisms, and parties: prepare an event with its own strip designs, screen, animations, start page, and print limits, start it with one tap, and end it with one tap. The shop setup never changes and is back when the event ends. Before the start, the page shows what guests will see and names every problem. Photos of an event stay until you delete them, with a reminder after 30 days. It needs the admin login. See [Events](faq/events.md).
- Each event has its own gallery, counts, and print limits. Guests see no photos of the shop or of another event, and the name of the event is only for staff.
- **Copy to USB** for the hosts, on Windows: strips, single photos, or both. The booth only adds files, checks each one, waits for guests, and goes on with the missing files if the stick was pulled out.
- While an event runs, the start page can show a line of the hosts, for example that they receive a copy of all photos. The picture after 3 minutes is the logo with the screen of the event, without the opening hours of the shop.
- The staff panel says which event is running, or "Shop". The settings, **Strip Designs**, **Booth Screens**, and **QR Download** say that changes count for the shop while an event runs.
- The words "Cheeeeeeeese!" on the camera picture can be changed: **Pictures**, **Message while a photo is taken**, up to 40 characters.
- The two parts of the menu in the admin panel, **Booth tools** and **Settings**, can be folded, and every entry has an icon.
- **Randomize theme** on the page **Booth Screens**: the booth shows all screens of the chosen theme in random order, also your own screens of that theme. The next one comes after each visit, or after 10 minutes without one. Off by default, and an event always shows its one screen.

**Bugfixes**

- The button **Guide**, the FAQ in the menu, and every link between the guides work on Windows. Before, they showed "Forbidden".
- **Update Booth** takes the ZIP with the newest version from **Downloads**. Before, it took the one with the newest file date, so it could miss a new version if an older ZIP was there, too. It also no longer calls a newer test build "already installed" when both builds carry the same list of commits.
- Only the booth itself can raise the print limit with the remote button. Before, every device in the network could do it without a login.

## 1.4.0 (28.12.2026)

**Features**

- Guests also get a small moving picture (GIF) of their strip photos: it is below the strip on the page that the QR code opens, with its own **Download** button. It shows each photo for half a second, with the chosen filter and without the frame of the design. The booth makes it after the strip is online, so the strip, the print, and the code never wait for it, and deletes it together with the strip. The switch **Moving picture (GIF)** on the **QR Download** page turns it off. See [Moving picture](faq/windows-booth.md#moving-picture).
- Continue after a crash: if the booth stops in the middle of a strip, the start page asks "Continue your strip?" and guests go on with the next photo. The photos, the design, and the print limit of the guest stay. It works for 5 minutes after the last photo, or 0 to 15 as you choose in **Strips and collages**. Photos that a power cut damaged are taken again. See [If the booth stops in the middle of a strip](faq/windows-booth.md#if-the-booth-stops-in-the-middle-of-a-strip).
- Switches for the start page on the page **Booth Screens**: turn the photo strip, the single photo, the gallery, the lock for staff, and the camera picture behind the start page on or off. A small picture shows the result at once, and the booth follows within half a minute while the start page waits. The photo strip or the single photo always stays on, also in the settings. Without the lock, six taps on the hidden corner open the staff PIN. See [Start page](faq/windows-booth.md#start-page).
- The start page shows two or more buttons to start as large buttons of the same size, named **Photo strip** and **Single photo**. With the camera picture behind the start page, the logo and the buttons leave the middle free, so guests see themselves.
- New page **Photo Cleanup** in the admin panel: the booth deletes the photos of guests with all copies after 1 to 365 days, 30 by default. It is off until you turn it on, and first says how many photos will be deleted and from which days. It works while the start page waits, never during a visit or a print. A wrong clock does not delete photos early: if in doubt, they stay longer. Designs, own pictures, settings, counts, and backups stay. It needs the admin login. See [Photo cleanup](faq/windows-booth.md#photo-cleanup).
- New **get ready page**: after guests choose a strip, they see themselves large on the screen with "Get your props ready!". The photos start by themselves after 15 seconds, or at once with **Start now**. Under **Strips and collages**, choose 5 to 60 seconds or 0 to wait for a tap, write your own title, message, and button, or turn the page off. See [Get ready page](faq/windows-booth.md#get-ready-page).
- The settings of the admin panel are a list that is easy to read instead of a grid of boxes: one column, related settings together under small headings, the name and a short description on the left, and the control on the right. **More** shows the rest of a long description, and **Show descriptions** at the top turns all of them on or off on this computer. The bar at the bottom says how many settings are changed and not saved yet. The menu has the two parts **Booth tools** and **Settings**. All settings keep their names and values. See [Settings in the admin panel](faq/windows-booth.md#settings-in-the-admin-panel).
- Taking back a change with the yellow arrow also works for chosen layouts, lists, and pictures.
- Sheets from Canva are ready in three steps: upload the PNG, tap **Make them see-through**, and save. The booth finds the empty photo frames (sky and hills) by itself, also with round corners, and places the boxes on both strips. Everything around the frames stays, and artwork in front of a frame too, if at least three frames have the same size. If nothing is found, the page says why and what to do. See [Strip designs from Canva](faq/windows-booth.md#strip-designs-from-canva).
- The strip editor shows where the printer cuts and a safe zone for text and faces. The boxes of the two strips are linked: a change of one also changes the other, but each keeps its distance from the left. Links can be removed for one box or for all.
- New page **Print Alignment** in the admin panel, for printers that cut off too much or not in the middle: print the test sheet, type the numbers you see at its edges, look at the result, and save. It can also move the print, change its size, and fill the edges with color with your own numbers. A single strip design can have its own correction. If your prints look good, you do not have to change anything. The pictures on the screen never change. See [Print alignment](faq/windows-booth.md#print-alignment).
- Prints from the browser now fill the paper of the printer driver, also if it is a bit larger than 4x6 inch. **Page size in the browser** brings back the exact 4x6 inch of earlier versions.

**Bugfixes**

- With **Use sample pictures instead of the camera** on, photos of earlier guests and finished strips could appear as sample pictures. The samples now come only from `private/images/demo` or from the pictures that the program brings.
- The small photos during a strip stay small, also when a picture is very tall. A finished strip as sample picture made them cover the camera picture.

## 1.3.0 (28.12.2026)

**Features**

- QR download with mobile data: finished strips can be uploaded to the owner's own private Cloudflare R2 bucket, and guests open them with one QR code for 3 days, or 1 to 7 as you choose, without the Wi-Fi of the shop. The strip and the print never wait for the upload, uploads survive a restart and a lost connection, and a strip that a guest deletes is deleted online too. **Delete images and videos** under **Reset** deletes all strips online, also later when there was no internet. The booth deletes each strip online by itself when its code ends, also after it was off. The keys are stored next to the web folder, `C:\Apache24\photobooth-private` on the Windows booth, and are not part of backups. It is off until the test of the connection succeeds.
- The result page shows the code for this download next to the strip, without a tap, and says when it is ready or comes later. The code is as large as the screen allows and always sharp. On small or upright screens, a large button opens it.
- New page **QR Download** in the admin panel: a guide in simple steps, a test of the connection, a switch, and the waiting uploads, the strips that are online, the last problem, the deleting rule, and the amount uploaded this month. It needs the admin login. See [QR download with mobile data](faq/windows-booth.md#qr-download-with-mobile-data).
- The staff panel says why uploads wait and how many came too late this month.
- Nine seasonal strip designs come with the app: three each for Christmas, Halloween, and summer, all with 3 or 4 photos. Turn on a season with one switch on the **Strip Designs** page, and guests see its designs only on its days, every year. Updates keep your choice. See [Seasonal designs](faq/strip-designs.md#seasonal-designs).
- Strip designs are files now: download each design, also the seasonal ones, as a design file (ZIP) or only its picture, change it in a program such as Canva, and upload it again. **Replace picture** changes the artwork of your own design and keeps the places of the photos. The page shows every upload before it is saved, never overwrites a design without a question, keeps the old version of a replaced design for 30 days, and says which file in a ZIP is the problem. See [Download, change, and upload](faq/strip-designs.md#download-change-and-upload).
- Nine seasonal looks for the guest screens: three each for Christmas, Halloween, and summer, matching the strip designs. The start page, the strip menu, the review, and the result page change. Pop-ups, the staff panel, and the QR code do not. The logo appears in cream on dark pages. They are off until you choose one. See [Booth screens](faq/windows-booth.md#booth-screens).
- New page **Booth Screens** in the admin panel: choose the normal Sulyap Talâ screens or a seasonal look with one tap on its picture, look at it in large first, or let the booth change its look by date. The booth follows within half a minute on the start page, without a reload.
- Own booth screens: download a seasonal look as a design file (ZIP), change its pictures in a program such as Canva, and upload it as your own screen, or make a new one from pictures on the **Booth Screens** page. Choose the colors, one of the logo versions or none, pictures for the start page, the strip menu, and the result, and up to six layers that move. The page shows every screen before it is saved, refuses colors that guests could not read, and keeps the old version of a replaced screen for 30 days. If the files of a screen are broken, guests see the normal screens. See [Your own screens](faq/windows-booth.md#your-own-screens).
- One calm look for all pages of the owner, as on **Booth Screens**: the admin panel, the login, the debug panel, the file uploader, the layout generator, the disk usage, the manual, and the tests have a cream background, white cards, green switches, and the font Inter, which comes with the app. The Sulyap Talâ logo and the version number are at the top. A test build says "Test build" and shows its full version with a tap.
- **Strip Designs**, **Booth Screens**, **QR Download**, and **Daily Summary** are together at the top of the menu in the admin panel and stay in sight while the sections scroll.
- Search in the admin panel, above the menu. It finds settings by their name, their help text, and common words such as "wifi", "copies", or "paper", opens the section, and marks the setting. It also finds settings of another view and says how to show them. Settings for strips come before others that match equally well. Ctrl+K or / jumps to the search.
- Clearer names in the admin panel: the section **Collage** is now **Strips and collages**, and its settings name both. **Loglevel** is **Details in the log files**, **Use Demo Images** is **Use sample pictures instead of the camera**, **Debug Panel** is **Show log files (Debug Panel)**, **Open Photobooth files uploader** is **Upload your own files**, and **Show disk space utilization** is **Show used disk space**. **Shutter animation** is **Flash on the screen after each photo**, and the start screen is now called the start page everywhere. The search still finds the old names, and saved settings stay as they are.
- Passwords and PINs in the settings are hidden while you type. The eye button there and on the login page shows and hides them.
- Messages for guests while a strip is made no longer say "collage".
- The switches of the admin panel can be reached with the Tab key, and the login says when the name or password is wrong. **Revert** on a changed switch no longer leaves an empty value.
- Calm animations on the guest screens: the logo and the button fade in, the cards of the strip menu rise, each number of the countdown pops in, photos glide into the filmstrip, and the finished strip slides out. On the start page, snow falls, stars twinkle, waves move, and the start button glows softly. They never delay a tap, the countdown, or the photo, and nothing moves while the QR code is shown. The switch **Animations** on the **Booth Screens** page turns all of them off, also the flash after a photo, and so does the setting for less motion of the computer. See [Animations](faq/windows-booth.md#animations).
- Animation menu on the **Booth Screens** page, below the switch **Animations**: choose a set (Calm, Playful, Elegant, or Simple) or the animation of each moment, for example snow, confetti, or petals behind the start page, a countdown that drops, or a strip that appears like an instant photo. Each choice plays in a small preview, and **Try a visit** plays a whole visit before anything is saved. Nothing changes until you choose. See [Animations](faq/windows-booth.md#animations).
- A short, soft white flash replaces the black and white shutter circle after each photo. It takes half as long. The setting **Flash on the screen after each photo** turns it off.
- Print the date on the strips: in the **Strip Designs** editor, turn on **Show the date**, drag it to its place, and choose format, font, color, and alignment. It is the day of the first photo in the time zone of the booth, and a filter, a reprint, or midnight does not change it. It is off for all designs until staff turn it on. See [Date on the strip](faq/strip-designs.md#date-on-the-strip).
- A test print from the **Strip Designs** page counts as one sheet in the paper counter and the daily summary, but not as a print of a guest.
- Every strip design can have dates, for example from 16 November to 6 January. The menu changes at midnight in the time zone of the booth, without a restart.
- The **Strip Designs** page says how many designs guests see today, and that the menu appears from two designs on.
- Paper counter in the staff panel: staff enter how many sheets are loaded, and every counted print subtracts its copies. A print that fails gives its sheets back. The counter warns at a chosen number and never stops a print. It is off until the first number is entered. While paper is low, the lock on the start page has a small dot, and guests never see a number. See [Paper counter](faq/windows-booth.md#paper-counter).
- New page **Daily Summary** in the admin panel: finished strips, printed sheets, photos taken again, and the chosen designs of each day, with a CSV for Excel. It holds only numbers and names of designs, stays when photos are deleted, and is kept in `data/counts`, so updates and **Backup Booth** include it. See [Daily summary](faq/windows-booth.md#daily-summary).
- The staff panel fits on small screens without scrolling, also while uploads wait. The last eight photos are in one row.
- Updates are about half as large, because the release no longer contains tools for developers.

## 1.2.0 (28.12.2026)

**Features**

- Strip designs can be whole 4x6 inch sheets with two different strips, use artwork without holes, show a photo in several places, and zoom, move, turn, flip, or filter it there. Designs from before still work. See [Strip designs](faq/strip-designs.md).
- New page **Strip Designs** in the admin panel: import a PNG or JPG from Canva, place the photos by mouse or touch, adjust each photo, see the finished picture, and print a test sheet. Unsaved work is kept in the browser. See [Strip designs](faq/strip-designs.md).
- Every setting in the admin panel has a **?** button that explains what it does, by mouse, touch, or keyboard. The explanation always stays inside the window, and many texts are clearer and name the value for the Windows booth. Other languages keep their texts until they are translated.
- The cards of the strip designs show a 4x6 inch sheet as two strips with a gap, and all previews have the same height.
- Removed AI styles, e-mail, Magic Greenscreen, and the green screen (chroma keying). Guests get their photos with the QR code. A booth with these settings keeps working. They stay in `config/my.config.inc.php` without effect, and your files stay in place. Custom scripts no longer get the photo style `chroma` or `$vars['isChroma']`.
- The admin panel asks before you leave with unsaved changes: with the home button, a link in the menu, the back button of the browser, or when closing the tab.
- The menu of the admin panel marks the section on the screen, also short sections and the last one. The back button of the browser leaves the page instead of going through all sections.
- After saving, the admin panel lists the settings that were turned off because they need another setting, for example the logo without a picture.
- Clear messages in the admin panel: a refused setting is shown and marked in red, deleting a theme, reboot, and shutdown ask first, and a failed reset, rebuild, theme import, or version check says so.
- With an empty screensaver folder, guests stay on the start page, and the preview explains how to add pictures.
- The admin panel names the setting when something cannot be saved, for example a login without a password or PIN, a PIN that does not have 4 digits, or a number field without a number. Nothing is saved until it is corrected.
- The file uploader accepts names with spaces and special characters, videos for the screensaver, and TTF fonts. Files get a safe name, never replace other files, and every refused file shows the reason. The size and the number of files are checked before the upload starts.
- The admin panel on Windows no longer shows the settings and buttons that only work on Linux: hardware buttons, USB sync, reboot, and shutdown. Stored values stay.
- The Windows setup takes the time zone from Windows for a new booth. Existing settings stay.
- Fixed the text color of the buttons on the online gallery page.

**Bug fixes**

- **Capture screenshot** stays on when another preview mode is chosen for a while, so the device cam takes photos again afterwards.
- The screensaver folder can be written with backslashes or with its full path. A missing or empty folder no longer shows sample pictures, and the reason is in the log.
- Save a photo rotation below 0, and an empty collage frame, which turns the frame off.

Older changes are in the [source code](https://github.com/karmapolice13/photobooth/blob/dev/docs/changelog-older.md).
