# Test day: Mini PC, Canon, and HiTi

A checklist for the day when the shop's devices are ready. Print it and tick the boxes. **About 3 hours**, best on a Monday, when the shop is closed.

**Stop at any time.** The shop's old photo booth program stays installed. If something does not work, start the old program and open the shop as always.

You do not need all devices at once. The Canon and the HiTi can be tested on the laptop, too: do part 2 or part 3 there.

## Bring

- [ ] USB drive with the setup, see [Make the USB drive](instructions.md#make-the-usb-drive), with the installers of Chrome and **EOS Webcam Utility**
- [ ] A second, empty USB drive for the backup
- [ ] Paper and ribbon for at least 40 sheets
- [ ] USB cable and mains adapter of the Canon
- [ ] A ruler, a pen, an iPhone, and an Android phone

## 1. Install (30 minutes)

- [ ] Close the old photo booth program. Only one program can use the camera.
- [ ] Write down the paper and all settings of the HiTi in **Printing preferences**, or take photos of them. The old program needs them again.
- [ ] Install Chrome and **EOS Webcam Utility**, then restart Windows.
- [ ] Double-click `setup-sulyaptala.cmd` on the USB drive. The list at the end shows no error.
- [ ] Open **Booth Setup**. The version at the top is the newest one.

**If the setup stops:** take a photo of the window and open the old program. Nothing of it was changed.

## 2. Camera (45 minutes)

Set the camera as in [Canon EOS 2000D](install/windows-kiosk-setup.md#3-canon-eos-2000d): movie mode, **MF**, automatic power off and Wi-Fi off.

- [ ] `http://localhost/test/preview.php` shows the Canon, sharp and without camera information in the picture.
- [ ] Take a strip. The live picture is smooth, and all photos are sharp and bright enough.
- [ ] Pull the USB cable during a countdown and plug it in again. The booth goes on by itself.
- [ ] Pull it after the second photo. The first two photos are kept.
- [ ] Switch the Canon off during a countdown. The booth says that the camera is asleep, and takes no black photo. Switch it on again.
- [ ] Write down the time and do part 3 with the camera on. After **45 minutes**, take a strip without touching the camera. It still works.

| Problem | Try this first |
|---|---|
| No Canon in the list | Close EOS Utility and the old program. Plug the camera into the PC itself, not into a hub. |
| The booth says "asleep" while the camera works | Turn off **Pause while the camera sends a still picture** in the settings, and write it down. |
| The camera stops after 30 minutes | Write down the minutes. This decides if the Canon can stay on USB. |

## 3. Printer (45 minutes)

- [ ] The HiTi is the default printer with `4x6-2 split`, and **Let Windows manage my default printer** is off. See [Driver](install/windows-kiosk-setup.md#41-driver).
- [ ] Print one strip **with** the dialog, as in [Test with the print dialog](install/windows-kiosk-setup.md#42-test-with-the-print-dialog).
- [ ] Print one strip in **Photo Booth**. **No dialog** appears.
- [ ] One sheet gives **two equal strips**. Lay them on each other: the cut is in the middle, and no text or face is cut off.
- [ ] The colors of the Sulyap Talâ logo look right.
- [ ] Two copies give two sheets, four strips, and no empty page.
- [ ] Print one Christmas strip and one of your own strips. No white edge.
- [ ] Take the paper out and print. Write down what the booth and Windows show. Put the paper in: is the strip printed now, or lost?
- [ ] Switch the printer off, print, and switch it on again. Write down the same.
- [ ] Enter `5` sheets in the staff panel and print one strip. The panel shows 4.

If the cut or the edges are not right, use [Print Alignment](faq/windows-booth.md#print-alignment) and write down the four numbers.

**Only for events with whole 4x6 prints:** set up the second printer name as in [Whole 4x6 prints](faq/windows-booth.md#whole-4x6-prints-without-a-cut). A whole print comes out uncut, and after switching back a strip is cut again.

## 4. Guests and phones (30 minutes)

- [ ] Four people stand in front of the booth. Everybody is in the picture, and the seconds can be read from there.
- [ ] Choose a folder, a strip, and a look by touch. Every button is easy to hit.
- [ ] Take one photo again. Only that photo changes.
- [ ] Scan the QR code with both phones, with **mobile data only**. Both save the strip.
- [ ] Unplug the internet and take a strip. The booth is as fast as before. Plug it in again: after some minutes, the same code works.
- [ ] Take **20 strips** in a row. The last one is as fast as the first one, and all are printed.

## 5. Power and closing (30 minutes)

- [ ] Restart Windows. The booth opens by itself in full screen.
- [ ] Pull the power after the second photo of a strip. After the start, the booth offers to continue. The finished strip has all photos in the right order.
- [ ] Open the staff panel with a wrong PIN, then with the right one.
- [ ] Open **Daily Summary**. The strips and sheets are what you counted.
- [ ] Run **Backup Booth** with the empty USB drive.
- [ ] Open **Automatic Backup**, choose the same drive, turn on the switch, and tap **Back up now**. The page says that the backup is finished, and the drive has one more folder `booth-backup-…`.
- [ ] Close the booth. In **Printing preferences**, set the HiTi as you wrote it down in part 1.
- [ ] Open the old program. It still takes and prints a strip.
- [ ] **If the shop opens with the old program tomorrow:** press **Win+R**, type `shell:startup`, press Enter, and move **Photo Booth** from there to the desktop. Otherwise the new booth opens over the old program and takes the camera. Restart Windows once to check. Move it back later when you switch.

## Write down

| | |
|---|---|
| Date and version | |
| Windows version and display scaling (100%, 125%, 150%) | |
| Name of the split paper in the HiTi driver | |
| Print alignment: top, bottom, left, right | |
| Seconds from the last photo to the finished strip | |
| Seconds from **Print** to the paper | |
| Minutes until the camera sleeps, or "never" | |
| Without paper: printed later, or lost? | |

## Can the shop use it?

**Yes,** if all of these are ticked. If one is missing, keep the old program for now and send the notes and photos of the problem.

- [ ] The camera stayed awake for 45 minutes and came back after the cable was pulled.
- [ ] Every sheet gave two equal strips, without a dialog.
- [ ] 20 strips in a row worked.
- [ ] The booth came back after the power was pulled.
- [ ] Both phones got the strip.
- [ ] The old program still works, as a second way for the first week.

More tests for later: [Test plan](faq/windows-booth.md#test-plan).
