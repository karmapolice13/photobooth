# Sulyap Talâ booth: user manual

How to use the booth every day, change its look, prepare an event, and move it to another PC. No computer knowledge is needed.

**On the booth PC,** open the folder **Sulyap Talâ Booth** on the desktop. It has five shortcuts:

| Shortcut | Use |
|---|---|
| **Photo Booth** | Opens the booth for guests in full screen. It also starts with Windows. |
| **Booth Setup** | Opens the settings, called the admin panel. Log in with the owner's name and password. |
| **Update Booth** | Installs a new version |
| **Backup Booth** | Copies photos and settings to a USB drive |
| **Restore Booth** | Brings a backup back, on this PC or on another one |

## Every day

### Open the shop

1. Switch on the printer and the camera first, then the PC. The booth opens by itself.
2. Check that there is enough paper and ribbon.
3. Take one test strip and look at the picture and the print.

### What guests do

1. Tap the start button and choose a strip design. With only one design, the booth goes straight on.
2. Get ready. The photos start after 15 seconds, or at once with **Start now**.
3. Look at the photos. Tap one to take it again, or tap **Looks good**.
4. Choose a look, for example **Black & white** or **Warm**, and tap **Make my strip**.
5. Print the strip, and scan the QR code to get it on the phone, if QR download is on.
6. Read the thank-you page. The booth goes back to the start by itself.

### Close the shop

1. Wait until the last print is finished.
2. Press **Alt+F4**, then choose **Start → Power → Shut down**. Never pull the plug.
3. Switch off the camera and the printer.

## Help guests: the staff panel

Tap the **small lock** in a corner of the start page and enter the staff PIN. If you see no lock, tap the **bottom right corner** six times within five seconds.

| Problem | Tap |
|---|---|
| The picture is black or frozen | **Restart camera** |
| A print failed, or a guest wants one more | The strip under **Print again** |
| You loaded new paper | **New paper loaded** under **Paper** |
| Strips wait for the internet | **Send now** |
| A guest should not pay, or paid for nothing | **Free visit** or **Free print** under **Payment** |
| The booth behaves strangely | **Reload booth** |

The booth counts its prints but cannot see a paper jam or an empty ribbon. Look at the printer before you print again.

More: [Staff panel](install/windows-kiosk-setup.md#staff-panel)

## Change something: the admin panel

Press **Alt+F4** to leave the full screen, then open **Booth Setup**. To go back to guests, close all Chrome windows and open **Photo Booth**.

| You want to | Open in the menu | More |
|---|---|---|
| Add or change a strip design, also from Canva | **Strip Designs** | [Strip designs](faq/windows-booth.md#strip-designs-from-canva) |
| Make a strip design from blank, without Canva | **Template Editor** | [Make a design from blank](faq/strip-designs.md#make-a-design-from-blank) |
| Change or turn off the thank-you page | **Print**, **Thank you page** | [Thank-you page](faq/windows-booth.md#thank-you-page) |
| Change the look for Christmas, Halloween, or summer | **Booth Screens** | [Booth screens](faq/windows-booth.md#booth-screens) |
| Change the animations or the get ready page | **Booth Screens** | [Animations](faq/windows-booth.md#animations) |
| Prepare a wedding or a party | **Events** | [Events](faq/events.md) |
| Correct prints that are cut in the wrong place | **Print Alignment** | [Print alignment](faq/windows-booth.md#print-alignment) |
| Let guests download their strip with mobile data | **QR Download** | [QR download](faq/windows-booth.md#qr-download-with-mobile-data) |
| See how many strips and sheets you made | **Daily Summary** | [Daily summary](faq/windows-booth.md#daily-summary) |
| Let guests pay with cash, and see the money | **Cash Payment** | [Cash payment](faq/windows-booth.md#cash-payment) |
| Delete old photos by itself | **Photo Cleanup** | [Photo cleanup](faq/windows-booth.md#photo-cleanup) |
| Back up the booth every day by itself | **Automatic Backup** | [Automatic backup](faq/windows-booth.md#automatic-backup) |
| See who changed what, and when photos were deleted | **Activity Log** | [Activity log](faq/windows-booth.md#activity-log) |
| Change a password or the staff PIN | **Login** | [Protect the booth](install/windows-kiosk-setup.md#5-protect-the-booth-and-connect-phones) |

You do not have to know where a setting is: type a word into **Search settings** at the top of the menu. In the long list of settings, nothing changes until you tap **Save**.

## Events

1. **Before:** make the strip designs, then tap **Events → New event** and choose the designs, the screen, and the limits.
2. **On the day:** tap **Start event** and take one test strip.
3. **Afterwards:** tap **End event**. The shop setup is back.
   If the event has whole 4x6 prints without a cut, use **Switch Printer Paper** on the desktop after the start, and again after the end. It needs [some steps once](faq/windows-booth.md#whole-4x6-prints-without-a-cut).
4. **For the hosts:** put in a USB stick and tap **Copy to USB**. If several sticks are connected, choose the right one by its name and free space.
5. In Windows, **Eject** the stick, then open it on another computer to check the photos.
6. Tap **Delete photos** only when the hosts have everything.

More: [Events](faq/events.md)

## Update the booth

1. Close the booth when no guests are waiting.
2. Double-click **Update Booth** and click **Yes** when Windows asks.
3. The window shows the installed and the new version. Press **Y** and Enter.
4. Wait until it is finished, then take a test strip.

The booth looks for the new version on the internet, but only when you start **Update Booth**. Photos and settings stay. Afterwards you can delete the downloaded `photobooth-….zip`.

If the new version has a problem, double-click `C:\photobooth\previous-booth.cmd` to go back.

## Back up the booth

The booth can do this [every day by itself](faq/windows-booth.md#automatic-backup), if a USB drive stays plugged in. Make a backup by hand every week and before an event, and keep that drive at another place.

1. Plug in a USB drive.
2. Double-click **Backup Booth** and enter the letter of the drive, for example `E:\`.
3. Wait until it says that the backup is finished, then eject the drive.

The backup has photos of guests and passwords, so keep the drive safe. The keys of **QR Download** are not in it.

### Bring a backup back

Everything on the booth becomes as it was in the backup. The booth keeps the settings and photos from before in `C:\photobooth\backup`.

1. End a running event and close the booth. Plug in the USB drive.
2. Double-click **Restore Booth** and click **Yes** when Windows asks.
3. Enter the number of the backup. The newest one is at the top.
4. Enter **1** for everything, or **2** for only the settings, designs, and events.
5. Read what will be replaced, press **Y** and Enter, and wait until it is finished.
6. Take a test strip.

If the booth does not work with the backup, or the power fails, the settings and photos from before come back by themselves.

## Install the booth on another PC

You need a PC with Windows 10 or 11 (64-bit). Copying the folder of the booth from one PC to another does not work, because Windows also needs the web server, the service, and the shortcuts. The setup does all of this.

### Make the USB drive

1. On a PC with internet, download `photobooth-….zip` from the [newest release](https://github.com/karmapolice13/photobooth/releases/latest). Right-click it and choose **Extract All**.
2. In the new folder, open `resources` and copy the folder `windows` to the USB drive.
3. Put these files into the folder `bundle` inside it. The links are in the file `README.md` there.
    - the same `photobooth-….zip`, not extracted
    - `vc_redist.x64.exe`
    - `httpd-2.4…Win64….zip`
    - `php-8.4…x64.zip`, Thread Safe
4. Add the installers of Google Chrome, the camera, and the printer. They must be the offline versions if the new PC has no internet.

### Install it

1. Install Google Chrome and the programs of the camera and the printer. Restart Windows.
2. On the USB drive, double-click **`setup-sulyaptala.cmd`** and click **Yes**. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.
3. Follow the list at the end. The USB drive is not needed any more.

From now on, **Update Booth** gets new versions from the internet on this PC, too.

### Bring your settings and photos

Without these steps, the new PC starts with the normal settings and no photos.

1. On the old PC, end a running event, close the booth, and run **Backup Booth**.
2. On the new PC, double-click **Update Booth**, so it has the same version as the old one, or a newer one.
3. Plug in the USB drive and double-click **Restore Booth**. See [Bring a backup back](#bring-a-backup-back). For a second booth, choose **2**, so the photos of your guests stay on the old PC.
4. In **Booth Setup**, choose the camera, enter the keys under **QR Download** again, and turn on **Photo Cleanup** again if you use it.
5. Set up the printer in Windows and take a test strip.

**Restore Booth** works on a Windows laptop. A move to another PC was not tried yet. Keep the old PC until the new one works.

More: [Step-by-step setup](install/windows-kiosk-setup.md)

## If something is wrong

| Problem | Try this first |
|---|---|
| Black or frozen picture | **Restart camera** in the staff panel. Check the cable and the power of the camera. |
| Nothing prints | Look at the printer, then at the print queue in Windows |
| A whole print is cut, or strips are not cut | Close the booth and use **Switch Printer Paper** on the desktop |
| "One moment, please" stays | Restart the PC |
| The QR code does not open | Check the internet of the booth. The code works after the upload. |
| Settings or designs look old | Tap **Reload booth** in the staff panel |

More: [Troubleshooting](install/windows-kiosk-setup.md#troubleshooting)
