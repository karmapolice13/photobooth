# Questions and answers

## The booth

### How do I leave the full screen?

Press **Alt+F4** on a keyboard. To go back to guests, close all Chrome windows and open **Photo Booth**.

### How can staff fix a problem without the owner's password?

With the staff panel. Tap the small lock on the start page and enter the staff PIN. See [Staff panel](../install/windows-kiosk-setup.md#staff-panel).

### What happens when the camera is unplugged?

The booth shows a message and goes on by itself when the camera is back. The photos already taken for the strip stay. See [Webcam recovery](webcam.md) for all messages.

### What do guests see when nobody uses the booth?

After 3 minutes, the booth shows a picture. You can change it under **Screensaver** in the settings.

### Does the booth need the internet?

No. Photos, strips, and prints work without it. Only **QR Download**, **Update Booth**, and links to other websites need it.

## Photos and phones

### How do guests get their strip on the phone?

- **With mobile data:** guests scan a code and open the strip with their own mobile data. The booth needs the internet. See [QR download with mobile data](windows-booth.md#qr-download-with-mobile-data).
- **In the Wi-Fi of the booth:** this works without the internet. See [QR codes without internet](windows-booth.md#qr-codes-without-internet).

### What happens to the QR download when the internet is down?

The strips wait on the booth and are sent when the internet is back. Guests keep taking photos, and the code that they scanned works after that. The start page has to stay open. The staff panel and the page **QR Download** show how many wait.

### Where are the photos on the PC?

In `C:\Apache24\htdocs\data\images`. Do not rename or move them there. To get copies, use **Backup Booth**, or **Copy to USB** on the page **Events** for the photos of an event.

### Are the photos deleted by themselves?

Only if you turn on [Photo Cleanup](windows-booth.md#photo-cleanup). Strips online are deleted after the number of days under **QR Download**.

## Settings

### Where do I find a setting?

Type a word into **Search settings** at the top of the menu in the admin panel.

### How do I change the language?

In the admin panel, search for **language**.

### How can I look at a strip without taking photos?

Open **Strip Designs** in the admin panel, open a design, and choose **Finished picture**.

### I forgot the staff PIN

Log in to the admin panel and enter a new one under **Login**. After ten wrong PINs, wait five minutes.

## If something goes wrong

### "Something went wrong" appears after a photo

Tap **Restart camera** in the staff panel, then take a test strip. If it comes again, open the admin panel, choose **Debug panel**, and look at the last lines of the log. They say what failed.

### Can I open the booth to the internet?

No. The booth is made for its own PC and your own network. Never let people reach it from the internet, for example with a port forward in the router. **QR Download** does not need that.

More problems and answers are under [Troubleshooting](../install/windows-kiosk-setup.md#troubleshooting).
