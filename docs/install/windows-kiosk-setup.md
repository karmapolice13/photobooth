# Sulyap Talâ: set up the Windows booth

Step-by-step setup for one Windows Mini PC with a Canon EOS 2000D and a HiTi P525L that prints 2x6 inch strips.

Plan two to three hours. You need internet, a keyboard, and a mouse for the setup. The booth itself runs without internet.

**Not tested on your hardware yet:** the server steps were checked on a Linux test system, not on the real Mini PC, camera, or printer. Points marked **check** depend on your driver or software version.

**How to use the commands:** right-click **Start**, choose **Terminal (Admin)**, and paste one grey block at a time. If a block shows red text, stop and read [Troubleshooting](#troubleshooting).

## Quick way: the setup script

`setup-sulyaptala.cmd` does steps 1.3 to 2.2 for you. Use the steps below if you want to do it by hand, or if the script stops.

1. Do steps 1.1 and 1.2, but do not run `vc_redist.x64.exe`. Install Chrome from step 2.1.
2. Copy the folder [resources/windows](https://github.com/karmapolice13/photobooth/tree/dev/resources/windows) to the Mini PC. It is also inside the inner ZIP of `photobooth.zip`.
3. Double-click `setup-sulyaptala.cmd` and click **Yes**.
4. Continue with the Windows settings at the end of step 2.2, then with step 3.

Its [README](https://github.com/karmapolice13/photobooth/blob/dev/resources/windows/README.md) explains Windows warnings, installation from a USB drive, backups, and updates.

## 1. Install the booth software

### Where it runs

The booth is a PHP program, so it needs a web server on the Mini PC. **GitHub Pages cannot run it.** Pages only shows fixed files, and this fork has no Pages site.

You do not need WSL or Docker. The browser uses the camera and the printer, so a normal Apache and PHP installation is enough and starts with Windows.

### 1.1 Get the booth ZIP

GitHub builds a ready-made ZIP. Do not use the green **Code → Download ZIP** button, because that file is not built.

Open the [newest release](https://github.com/karmapolice13/photobooth/releases/latest) and save `photobooth-….zip` in **Downloads**.

### 1.2 Download the web server

Save these three files in **Downloads**:

| Program | Page | File |
|---|---|---|
| Visual C++ | <https://aka.ms/vc14/vc_redist.x64.exe> | `vc_redist.x64.exe` |
| Apache | <https://www.apachelounge.com/download/> | `httpd-2.4…Win64….zip` |
| PHP 8.4 | <https://windows.php.net/download> | **VS17 x64 Thread Safe**, Zip |

PHP must be **8.4** and **Thread Safe**. The file name must not contain `nts`.

Run `vc_redist.x64.exe` first. Apache files named `VS18` need version 14.51 or newer, so do not use an older copy of it.

### 1.3 Unpack everything

```powershell
$downloads = "$HOME\Downloads"
Expand-Archive -Path "$downloads\httpd-2.4*.zip" -DestinationPath "C:\"
Expand-Archive -Path "$downloads\php-8.4*.zip" -DestinationPath "C:\php"
Remove-Item "C:\Apache24\htdocs\index.html" -ErrorAction SilentlyContinue
Expand-Archive -Path "$downloads\photobooth-*.zip" -DestinationPath "C:\Apache24\htdocs"
Test-Path "C:\Apache24\bin\httpd.exe", "C:\php\php8apache2_4.dll", "C:\Apache24\htdocs\index.php"
```

The last line must print `True` three times.

### 1.4 Connect Apache and PHP

```powershell
Copy-Item "C:\Apache24\htdocs\resources\windows\php.ini" "C:\php\php.ini"
Add-Content -Path "C:\Apache24\conf\httpd.conf" -Encoding Ascii -Value @'

# Photobooth
ServerName localhost:80
LoadModule php_module "C:/php/php8apache2_4.dll"
PHPIniDir "C:/php"
<FilesMatch \.php$>
    SetHandler application/x-httpd-php
</FilesMatch>
<Directory "C:/Apache24/htdocs">
    Options -Indexes +FollowSymLinks
    AllowOverride All
    DirectoryIndex index.php index.html
</Directory>
<LocationMatch "^/(config|var)/">
    Require all denied
</LocationMatch>
'@
```

Paste this block only once. It also hides file lists, logs, and settings from phones in the Wi-Fi.

### 1.5 Load the settings of this booth

```powershell
$booth = "C:\Apache24\htdocs"
New-Item -ItemType Directory -Force "$booth\private\collage\layouts\landscape" | Out-Null
Copy-Item "$booth\template\collage\community\1x4-02.json" "$booth\private\collage\layouts\landscape\"
Set-Content -Path "$booth\config\my.config.inc.php" -Encoding Ascii -Value @'
<?php

$config = [
    'ui' => ['skip_welcome' => true],
    'preview' => ['mode' => 'device_cam', 'camTakesPic' => true, 'detect_sleep' => true],
    'picture' => ['enabled' => false, 'naming' => 'random'],
    'collage' => [
        'enabled' => true,
        'orientation' => 'landscape',
        'layout' => '1x4-02',
        'allow_selection' => false,
        'keep_single_images' => false,
        'review' => true,
    ],
    'textoncollage' => ['enabled' => false],
    'print' => [
        'method' => 'browser',
        'from_result' => true,
        'from_gallery' => false,
        'max_multi' => 2,
    ],
    'gallery' => ['enabled' => false],
];
'@
```

This sets up strips of four photos, retakes, browser printing, and the check for a sleeping camera. Single photos and the gallery are off. You can change everything later in the admin panel. The gray text below each setting says what it does.

The setup script also takes the time zone from Windows. If you use this block instead, choose **General → Timezone** in the admin panel after step 1.6. Windows has one time zone for Singapore, Kuala Lumpur, and Manila. The setup script uses `Asia/Manila` for it.

Use this block only for a new installation. It replaces existing settings.

### 1.6 Start the server

```powershell
cd C:\Apache24\bin
.\httpd.exe -t
.\httpd.exe -k install
.\httpd.exe -k start
Set-Service Apache2.4 -StartupType Automatic
```

- `httpd.exe -t` must say `Syntax OK`.
- If Windows asks about the firewall, choose **Cancel** for now. Phones are set up in step 5.

Open <http://localhost> in a browser. You should see the Sulyap Talâ start page.

## 2. Start the booth like an app

### 2.1 Install Chrome and create the shortcuts

Use Google Chrome: <https://www.google.com/chrome/>. Edge also works, but its kiosk mode forgets the camera choice at every start.

This block creates two shortcuts in the folder **Sulyap Talâ Booth** on the desktop and starts the booth with Windows. Run it in **Terminal (Admin)** while signed in as the Windows user of the booth:

```powershell
New-Item -ItemType Directory -Force "C:\photobooth" | Out-Null

Set-Content -Path "C:\photobooth\start-booth.cmd" -Encoding Ascii -Value @'
@echo off
title Starting the photo booth
:wait
curl.exe -s -o nul http://localhost/ && goto start
timeout /t 2 /nobreak >nul
goto wait
:start
start "" "C:\Program Files\Google\Chrome\Application\chrome.exe" --kiosk http://localhost --kiosk-printing --user-data-dir="C:\photobooth\chrome" --no-first-run --no-default-browser-check --disable-features=Translate --hide-crash-restore-bubble --disable-pinch --overscroll-history-navigation=0
'@

Set-Content -Path "C:\photobooth\setup-booth.cmd" -Encoding Ascii -Value @'
@echo off
start "" "C:\Program Files\Google\Chrome\Application\chrome.exe" --user-data-dir="C:\photobooth\chrome" --no-first-run --no-default-browser-check --new-window http://localhost/admin http://localhost/test/preview.php http://localhost
'@

$folder = "$([Environment]::GetFolderPath('Desktop'))\Sulyap Tal$([char]0xE2) Booth"
New-Item -ItemType Directory -Force $folder | Out-Null
$shell = New-Object -ComObject WScript.Shell
$links = @{
    "$folder\Photo Booth.lnk" = "C:\photobooth\start-booth.cmd"
    "$folder\Booth Setup.lnk" = "C:\photobooth\setup-booth.cmd"
    "$([Environment]::GetFolderPath('Startup'))\Photo Booth.lnk" = "C:\photobooth\start-booth.cmd"
}
foreach ($link in $links.Keys) {
    # Windows cannot always save a shortcut directly in a folder with an accent in its name.
    $shortcut = $shell.CreateShortcut("C:\photobooth\new-shortcut.lnk")
    $shortcut.TargetPath = $links[$link]
    $shortcut.WindowStyle = 7
    $shortcut.Save()
    Copy-Item "C:\photobooth\new-shortcut.lnk" $link -Force
    Remove-Item "C:\photobooth\new-shortcut.lnk"
}
```

| Shortcut | Use |
|---|---|
| **Photo Booth** | For guests: full screen, prints without a dialog |
| **Booth Setup** | For you: normal window with the admin panel, the camera test, and the start page. Prints with a dialog. |

Close one before you open the other. Both share the same Chrome profile, and Chrome only reads the options when it starts.

To check automatic start, press **Win+R**, type `shell:startup`, and press Enter. **Photo Booth** must be in the folder.

The setup script also adds **Update Booth**, **Backup Booth**, **Restore Booth**, **Switch Printer Paper**, and an [icon for each shortcut](https://github.com/karmapolice13/photobooth/blob/dev/resources/windows/README.md#shortcuts).

**Edge instead of Chrome:** replace the last line of `start-booth.cmd` with this one. Edge starts a private session, so it uses the first camera it finds.

```bat
start "" "C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe" --kiosk http://localhost --edge-kiosk-type=fullscreen --kiosk-printing --no-first-run
```

Allow the camera for Edge once in **Terminal (Admin)**:

```powershell
$key = "HKLM:\SOFTWARE\Policies\Microsoft\Edge\VideoCaptureAllowedUrls"
New-Item -Path $key -Force | Out-Null
New-ItemProperty -Path $key -Name "1" -Value "http://localhost" -PropertyType String -Force | Out-Null
```

### 2.2 Keep Windows awake

```powershell
powercfg /change standby-timeout-ac 0
powercfg /change hibernate-timeout-ac 0
powercfg /change monitor-timeout-ac 0
powercfg /setacvalueindex SCHEME_CURRENT 2a737441-1930-4402-8d77-b2bebba308a3 48e6b7a6-50f5-4782-a5d4-53bb8f07e226 0
powercfg /setactive SCHEME_CURRENT
```

The fourth line stops Windows from switching off USB ports. Then, in Windows **Settings**:

- **System → Notifications:** off.
- **Windows Update → Advanced options → Active hours:** your opening hours, 12 PM to 7 PM plus some time before and after.
- **Accounts → Sign-in options:** set the booth to sign in without a password only if the Mini PC is locked away. Otherwise somebody signs in after each start.

## 3. Canon EOS 2000D

### 3.1 On the camera

| Setting | Value |
|---|---|
| Power | Mains adapter that replaces the LP-E10 battery: Canon ACK-E10 with DC coupler DR-E10, or a dummy battery made for the EOS 2000D |
| Auto power off | Off |
| Wi-Fi | Off. It can block USB. |
| Mode dial | Movie. Set exposure and white balance by hand for your lights. |
| Lens switch | **MF**. Focus on the spot where guests stand. Autofocus is reported not to work as a webcam. |

Connect the camera to a USB port on the Mini PC itself, not to a hub.

### 3.2 On the Mini PC

1. Install **EOS Webcam Utility** from Canon: <https://www.usa.canon.com/cameras/eos-webcam-utility>. The free version is enough for one camera. Restart Windows afterwards.
2. Do not run EOS Utility, digiCamControl, Teams, Zoom, or the Windows Camera app at the same time. Only one program can use the camera.
3. Press **Win+R**, type `ms-settings:privacy-webcam`, and press Enter. Turn on **Camera access** and **Let desktop apps access your camera**.

**HDMI capture card:** use it only if USB does not work. Canon forum moderators say this camera has no clean HDMI output, so camera information can end up in the photos.

### 3.3 Choose the camera

1. Switch the camera on and open **Booth Setup**.
2. Go to the tab `http://localhost/test/preview.php`. Click **Allow** when Chrome asks for the camera.
3. Choose **EOS Webcam Utility** in the camera list. You should see the live picture.

Chrome remembers both for the booth.

## 4. HiTi P525L

### 4.1 Driver

1. Install the Windows driver from HiTi, <https://www.hiti.com>. Load the 4x6 inch paper and ribbon, connect USB, and switch the printer on.
2. Open **Settings → Bluetooth & devices → Printers & scanners**. Turn off **Let Windows manage my default printer**.
3. Open the HiTi P525L and click **Set as default**.
4. Click **Printing preferences** and set:

    | Setting | Value |
    |---|---|
    | Paper | 4x6 inch with split. HiTi calls it `4x6-2 split (2x6*2, cut)`. **Check** the name in your driver. |
    | Orientation | Portrait |
    | Borders | Borderless, if the driver offers it |
    | Scaling | None or 100% |

5. Open **Printer properties → Advanced → Printing Defaults** and set the same values there.

The booth sends a finished sheet of 1200 × 1800 px at 300 DPI with the strip on it **twice**. If the driver offers to duplicate a strip, leave that off.

### 4.2 Test with the print dialog

1. Close the booth and open **Booth Setup**. Go to the tab `http://localhost`.
2. Take a strip and tap **Print**. The Chrome dialog opens.
3. Set **Destination** to the HiTi, and under **More settings** set the 4x6 inch split paper, **Margins: None**, and **Scale: Default** or 100. Print.

Chrome remembers these choices for silent printing.

### 4.3 Test silent printing

1. Close all booth windows and open **Photo Booth**.
2. Take a strip and tap **Print**. No dialog may appear.
3. Lay the two strips on top of each other. They must look the same, with even side borders.

| Result | Fix |
|---|---|
| Sheet is not cut | Choose the split paper in both places in step 4.1, then repeat step 4.2 |
| Cut is not in the middle, or one side is wider | Scaling must be 100% and margins **None**. If it stays, open **Print Alignment** in the admin panel, see [Print alignment](../faq/windows-booth.md#print-alignment). |
| White border around the sheet | Turn on borderless and set margins to **None** |
| Edges are cut off | Borderless printing enlarges the picture a little. Lower that amount in the driver, if it offers it, or use **Print Alignment** in the admin panel. |
| Four strips from one print | Turn off duplicating in the driver |

## 5. Protect the booth and connect phones

Do this before guests join the Wi-Fi.

1. Open **Booth Setup**, go to the admin panel, and choose **Login**. Turn on **Login enabled**, enter your own **Username** and a strong **Password**, and save.
2. On the same page, turn on **Staff panel** and enter a **Staff PIN** with 4 digits, then save. Give this PIN only to your staff. See [Staff panel](#staff-panel).
3. Choose how guests get their strips on their phones:

    - **With their own mobile data:** follow [QR download with mobile data](../faq/windows-booth.md#qr-download-with-mobile-data). The booth needs internet, but phones do not join your Wi-Fi. Skip step 4.
    - **Through the Wi-Fi of the booth, without internet:** follow [QR codes without internet](../faq/windows-booth.md#qr-codes-without-internet) to set up the router and the QR settings, then do step 4.

4. Only for the Wi-Fi of the booth, let phones reach the booth:

    ```powershell
    New-NetFirewallRule -DisplayName "Photobooth" -Direction Inbound -Protocol TCP -LocalPort 80 -Action Allow
    ```

Without QR codes, skip steps 3 and 4. Without step 4, phones in your Wi-Fi cannot reach the booth.

## 6. Check everything

Unplug the internet for these tests.

- [ ] Restart Windows. The booth opens by itself in full screen.
- [ ] Take a strip. The countdown shows a sharp live picture.
- [ ] Tap one photo on the review screen and take it again. Only that photo changes.
- [ ] Unplug the camera during a countdown, then plug it in. The booth continues.
- [ ] Switch the camera off during a countdown. The booth says that it is asleep. Switch it on again.
- [ ] Leave the booth alone for 45 minutes, then take a strip.
- [ ] Print two copies. You get two sheets, four strips, and no dialog.
- [ ] Take the paper out and print. Note what guests see, then refill it.
- [ ] Stop the web server as shown below. The booth shows a waiting message, then continues after you start it.
- [ ] Scan the QR code with an iPhone and an Android phone. For QR Download, plug the internet in again and turn off Wi-Fi on the phones.
- [ ] Open the staff panel with a wrong PIN, then with the right one. Restart the camera and print the last strip again.
- [ ] If you did step 4 of part 5, open `http://192.168.8.10/admin` on a phone in the Wi-Fi, with your own address. It must ask for a password.

**About offline use:** all pages come from the Mini PC, so the booth works without internet. Chrome also keeps the program files and a waiting page. If the Apache service stops, guests see "One moment, please", and the booth continues by itself once the service runs again. It cannot take photos without the service.

Test the waiting page in **Terminal (Admin)**. Tap **Home** or open the booth again between the two commands:

```powershell
Stop-Service Apache2.4
Start-Service Apache2.4
```

The full list is in the [Windows booth test plan](../faq/windows-booth.md#test-plan).

## 7. Daily work

### Staff panel

The staff panel fixes common problems without a keyboard. Tap the **small lock** in a corner of the start page, enter the staff PIN, and tap **Open**.

You can also tap the **bottom right corner** of the start page **six times within five seconds**. Nothing is visible in that corner.

| Button | Use it when |
|---|---|
| **Restart camera** | The picture is frozen or black. Choose another camera in the list above it if the wrong one is shown. |
| A strip under **Print again** | A print failed or a guest wants more. The last eight photos are shown. You choose the number of copies. |
| **Paper** | You want to know how many sheets are left, or you load new paper. Tap **Count paper** once to start. See [Paper counter](../faq/windows-booth.md#paper-counter). |
| **Send now** | Uploads are waiting. This is only shown if you use them. |
| **Reload booth** | The booth behaves strangely. If a strip was not finished, the start page asks afterwards if guests want to continue it. |
| **Settings** | You need the admin panel. It asks for the owner password. |

The panel closes by itself after two minutes, and guests cannot start a strip while it is open. After ten wrong PINs, wait five minutes. **Paper** counts the sheets that the booth prints, but it cannot look into the printer. It does not notice a paper jam, an empty ribbon, or another printer error, so check the printer itself before you print again.

If there is no lock, check that **Staff panel** is on under **Login** in the admin panel, and **Lock for staff** on the page **Booth Screens**. While the lock is hidden, the hidden corner always works. If the lock is shown and the corner does nothing, check **Show Admin Shortcut** under **Frontpage**. It is visible in *Expert View*, which you choose under **Admin Options**. If you forget the PIN, enter a new one under **Login**.

### Other tasks

| Task | How |
|---|---|
| Leave the full screen | Press **Alt+F4** on a keyboard. If nothing happens, tap the screen once and try again. |
| Change settings | **Alt+F4**, then **Booth Setup** |
| Prepare, start, or end a wedding or party | **Booth Setup → Events**, see [Events](../faq/events.md) |
| Go back to guests | Close all Chrome windows, then **Photo Booth** |
| Restart the server | Terminal (Admin): `Restart-Service Apache2.4` |
| Stuck prints | **Settings → Printers & scanners → HiTi → Open print queue**, then cancel them |
| Shut down | **Alt+F4**, then **Start → Power → Shut down**. Never pull the plug during a print. |

If you used the setup script, double-click **Backup Booth** in the folder on the desktop instead of the block below.

**Backup:** plug in a USB drive and change `E:` to its letter:

```powershell
$target = "E:\booth-backup-$(Get-Date -Format yyyy-MM-dd)"
foreach ($folder in "data", "config", "private") {
    Copy-Item "C:\Apache24\htdocs\$folder" "$target\$folder" -Recurse -Force
}
```

The backup contains guest photos and passwords, so keep the drive safe. The keys of **QR Download** are not in it. Keep them in a safe place, or create a new token at Cloudflare if you ever need them again.

To bring a backup back, here or on another PC, double-click **Restore Booth**. See the [user manual](../instructions.md#bring-a-backup-back).

**Update:** open the folder **Sulyap Talâ Booth** on the desktop and double-click **Update Booth**. It looks for a new version and asks before it installs anything. Your photos and settings stay, and the old version comes back if the new one does not work.

If you installed the booth without the setup script, or before **Update Booth** existed, follow [Once only: get the updater](https://github.com/karmapolice13/photobooth/blob/dev/resources/windows/README.md#once-only-get-the-updater-on-a-booth-that-was-set-up-before).

## 8. Lock Windows for guests

Do this last, when the booth, the camera, and the printer work. It keeps guests in the booth, and Windows quiet. All steps are for Windows 10 and 11, Home and Pro, unless a step says **Pro**.

**Not tested on the Mini PC yet.** The names of the menus can differ a little between versions of Windows. Points marked **check** need a try on your booth.

### 8.1 A booth account without administrator rights

The account that you used for the setup knows the camera, the printer, and the shortcuts, so it stays the account of the booth. You make a second account for yourself, then take the administrator rights away from the first one.

1. In **Settings → Accounts → Other users** (Windows 10: **Family & other users**), click **Add account** or **Add someone else to this PC**.
2. Choose **I don't have this person's sign-in information**, then **Add a user without a Microsoft account**. Enter a name, for example `Owner`, a strong password, and the answers to the three questions. Write them down and keep them at home. Without them, nobody can change this PC any more.
3. Click the new account, then **Change account type**, choose **Administrator**, and click **OK**.
4. Sign out, sign in as `Owner`, and open **Terminal (Admin)**. **Continue only if this works.**
5. Still as `Owner`, go back to the list of accounts. Click the account of the booth, then **Change account type**, choose **Standard User**, and click **OK**.
6. Restart Windows and sign in with the booth account. Open **Photo Booth**, take a strip, and print it.

From now on, Windows asks for the password of `Owner` when you start **Update Booth**, **Restore Booth**, or the setup. Start them in the booth account, not as `Owner`, so that the shortcuts stay in the right place. **Photo Booth**, **Booth Setup**, and **Backup Booth** do not ask. **Switch Printer Paper** asks only the first time. The gray blocks for **Terminal (Admin)** in parts 1 and 2 would now use the folders of `Owner`, so use the setup script instead.

The normal account protects Windows, but not the files of the booth. Anybody who reaches the desktop can still open and delete photos.

**To undo it:** sign in as `Owner` and make the account of the booth **Administrator** again.

Sign out of `Owner` before guests come. If the booth account has a password, only staff should know it.

### 8.2 No keyboard and no mouse

This is the most important step. With a keyboard, guests can leave the full screen, also in a normal account.

- Unplug the keyboard and the mouse and lock them away. Do not leave a wireless keyboard near the booth.
- Put the Mini PC where guests cannot reach its USB ports and its power button.
- In **Settings → Accessibility → Keyboard** (Windows 10: **Ease of Access → Keyboard**), open **Sticky keys**, **Filter keys**, and **Toggle keys**. Turn off all three and their **keyboard shortcut**. Otherwise a question appears over the booth after five taps on Shift.

### 8.3 No messages, no sleep, no surprise restart

Do this in the booth account. The steps for power and active hours are in [2.2 Keep Windows awake](#22-keep-windows-awake).

- **System → Notifications:** turn off **Notifications**. Under **Additional settings** (Windows 10: on the same page), untick everything about welcome pages, tips, and suggestions.
- **Personalization → Lock screen → Screen saver:** choose **None**.
- **Windows Update:** turn off **Get the latest updates as soon as they're available**, and under **Advanced options** also **Get me up to date**, if you see them.
- Do not turn off updates, because they protect the PC. On your closed day, look for updates, restart Windows, and take a test strip. Before a large event, use **Pause updates** for one week.

### 8.4 Swipes on a touchscreen

A swipe from the edge of the screen can open a part of Windows over the booth.

1. Windows 11, in the booth account: open **Settings → Bluetooth & devices → Touch**. Turn off **Three- and four-finger touch gestures**. If you see **Touch screen edge gestures**, turn off the left and the right edge, too. Older versions do not have it.
2. **Pro**, Windows 10 and 11: sign in as `Owner`, press **Win+R**, and enter `gpedit.msc`. Open **Computer Configuration → Administrative Templates → Windows Components → Edge UI**, open **Allow edge swipe**, choose **Disabled**, and restart Windows. Windows Home does not have this program.
3. **Check:** open **Photo Booth** and swipe from all four edges, with one finger and with three. Some Windows versions still show the taskbar or a menu. A tap on the booth closes it. A frame over the edge of the screen helps, too.

Do not use values for the registry from the internet for this. A wrong one can lock you out.

### 8.5 How staff leave the booth

1. Most tasks need no keyboard: use the [staff panel](#staff-panel).
2. For anything else, plug in the keyboard and press **Alt+F4**. The desktop appears.
3. When you are done, open **Photo Booth**, take the keyboard away, and check that the start page is in full screen.

If the screen does not react, press **Ctrl+Alt+Del** and choose the power button in the corner, then **Restart**. The booth opens by itself after the sign-in.

The kiosk mode of Windows (**Assigned Access**) is not needed. Windows Home does not have it, and it opens one program without waiting for the web server, so the booth does not use it.

### 8.6 Check it

- [ ] Restart Windows. The booth opens in the normal account.
- [ ] Without a keyboard, nobody in your team can reach the desktop.
- [ ] Print a strip, and make a backup with **Backup Booth**.
- [ ] Start **Update Booth**. Windows asks for the password of `Owner`.

## Troubleshooting

| Problem | Try this |
|---|---|
| `httpd.exe -t` shows an error | Check that PHP is 8.4 **Thread Safe** and in `C:\php`, and that Visual C++ is installed |
| `VCRUNTIME140.dll` is missing or too old | Install the newest Visual C++ from step 1.2 and restart Windows |
| Apache does not start | Another program may use port 80. Run `Get-NetTCPConnection -LocalPort 80 -State Listen` and compare **OwningProcess** with Task Manager → Details. |
| You see code instead of a page | The block from step 1.4 is missing in `C:\Apache24\conf\httpd.conf` |
| "One moment, please" stays | The web server is not running. In Terminal (Admin): `Start-Service Apache2.4` |
| Old design after an update | Tap the reload button, or press **Ctrl+F5** in **Booth Setup** |
| Blank page | Read the last lines of `C:\Apache24\logs\error.log` |
| "Camera asleep" while the camera works | Turn off **Pause while the camera sends a still picture** in the admin panel and report it |
| Camera is in use | Close all other programs that use a camera, then tap **Try again** |
| No camera at all | Check the USB cable, the camera's Wi-Fi setting, and step 3.2. Test on `http://localhost/test/preview.php`. |
| Camera is blocked | The address must be `http://localhost`. In **Booth Setup**, click the icon left of the address and allow the camera. |
| Print dialog appears | Chrome was already open. Close all Chrome windows, then open **Photo Booth**. |
| Nothing prints | Open the Windows print queue. The booth cannot see paper or printer errors. |
| Wrong printer | The HiTi must be the Windows default. Repeat step 4.2. |
| QR code for mobile data does not open (**QR Download**) | If the screen says that the photos will be online later, check the internet of the booth. The code works after the upload. Otherwise, open **QR Download** in the admin panel and choose **Test connection**. |
| QR code for the Wi-Fi of the booth does not open | The phone must be in that Wi-Fi. Follow [QR codes without internet](../faq/windows-booth.md#qr-codes-without-internet). |
