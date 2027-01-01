# Windows setup for Sulyap Talâ

Installs the booth on a Windows 10 or 11 Mini PC (64-bit) with a double-click.

**Tested so far:** the setup, strips with a webcam, **Update Booth**, **Backup Booth**, and **Restore Booth** work on a Windows laptop. The Mini PC, the Canon camera, and the HiTi printer are **not tested yet**. Keep `C:\photobooth\setup.log` if a script stops.

## Install

1. Save these files in **Downloads**, or in the folder `bundle` next to the script. The links are in [bundle/README.md](bundle/README.md).
    - `vc_redist.x64.exe`
    - `httpd-2.4…Win64….zip`
    - `php-8.4…x64.zip`, Thread Safe
    - `photobooth.zip`
2. Install [Google Chrome](https://www.google.com/chrome/).
3. Sign in as the Windows user of the booth and double-click **`setup-sulyaptala.cmd`**. Click **Yes** when Windows asks for permission.
4. Do the steps of the checklist at the end: camera, printer, and admin login.

If a file is missing, the script shows its link and stops before it changes anything. You can start it again at any time.

**Without internet:** copy this whole folder with a filled `bundle` to a USB drive and start it from there.

## Files

| File | Purpose |
|---|---|
| `setup-sulyaptala.cmd` | Double-click to install or repair |
| `setup-sulyaptala.ps1` | The setup and the updater |
| `start-booth.cmd` | Starts the booth for guests (shortcut **Photo Booth**) |
| `setup-booth.cmd` | Opens the admin panel and the camera test (shortcut **Booth Setup**) |
| `backup-booth.cmd` | Copies photos, settings, and private files to a USB drive (shortcut **Backup Booth**) |
| `restore-booth.cmd` | Brings a backup back, here or on another PC (shortcut **Restore Booth**) |
| `update-booth.cmd` | Looks for a new version and installs it (shortcut **Update Booth**) |
| `previous-booth.cmd` | Goes back to the version before the last update |
| `switch-paper.cmd`, `switch-paper.ps1` | Change between strips and whole 4x6 prints (shortcut **Switch Printer Paper**) |
| `php.ini` | PHP settings of the booth |
| `icons/` | Pictures of the shortcuts. The drawings and the script that builds them are in `icons/source`. |
| `bundle/` | Downloads for an installation without internet |

The setup copies all `.cmd` files, `setup-sulyaptala.ps1`, and `switch-paper.ps1` to `C:\photobooth`, and the icons to `C:\photobooth\icons`. Use them there.

## What the setup changes

| Place | Content |
|---|---|
| `C:\Apache24`, `C:\php` | Web server and PHP. Existing ones are kept. |
| `C:\Apache24\htdocs` | The booth |
| `C:\Apache24\htdocs-previous` | The version before the last update. The next update deletes it. |
| `C:\Apache24\conf\httpd.conf` | One `# Photobooth` block. The old file is kept as `httpd.conf.before-photobooth`. |
| `C:\Apache24\photobooth-private` | The keys of **QR Download**. The booth makes this folder when you save the keys. Setup and updates do not touch it, and it is not in the backups of the booth. |
| `C:\photobooth` | Launchers, icons, Chrome profile, `setup.log`, `backup`, and `update` |
| Google Chrome | Only after the first use of **Switch Printer Paper**: the policy `PrintPreviewUseSystemDefaultPrinter`, so Chrome prints on the default printer. Chrome then says that it is managed by your organization. That is normal. |
| Windows | Service `Apache2.4`, shortcuts, and power settings. During an update, also a task that repairs an interrupted update. |

Your settings in `config`, photos in `data`, and files in `private` are never replaced by the setup or an update. Only **Restore Booth** replaces them, and it keeps the old ones. Before every update, `config` and `private` are copied to `C:\photobooth\backup`. Photos are not copied, because they stay on the PC. These copies hold passwords, and they are never deleted by themselves. Remove old ones to free space.

If you changed `php.ini` or a launcher, for example to use Edge, the setup replaces it and puts your version in the same backup folder.

## Shortcuts

The folder **Sulyap Talâ Booth** on the desktop holds six shortcuts:

| Shortcut | Icon | Use |
|---|---|---|
| **Photo Booth** | Camera | For guests |
| **Booth Setup** | Gear | Admin panel and camera test |
| **Update Booth** | Two arrows | Installs a new version |
| **Backup Booth** | Drive with an arrow down | Copies photos and settings to a USB drive |
| **Restore Booth** | Drive with an arrow up | Brings a backup back |
| **Switch Printer Paper** | Two strips beside a whole print | Changes between strips and [whole 4x6 prints](../../docs/faq/windows-booth.md#whole-4x6-prints-without-a-cut). Only needed if you offer both |

**Photo Booth** also starts with Windows. That shortcut is in the folder that opens with **Win+R** and `shell:startup`.

The next update or setup moves the shortcuts of older versions from the desktop into the folder. It only removes those that open the files in `C:\photobooth`. Your own shortcuts stay.

### Check the icons

Right-click a shortcut and choose **Properties**, then **Change Icon** on the tab **Shortcut**. The path must start with `C:\photobooth\icons`.

Or paste this into **Windows PowerShell** to see all of them:

```powershell
$shell = New-Object -ComObject WScript.Shell
Get-ChildItem "$([Environment]::GetFolderPath('Desktop'))\Sulyap*Booth\*.lnk" | ForEach-Object {
    "$($_.Name): $($shell.CreateShortcut($_.FullName).IconLocation)"
}
```

Each line must end with a file from `C:\photobooth\icons` and `,0`, for example `Photo Booth.lnk: C:\photobooth\icons\booth-kiosk.ico,0`. Only `,0` means that the icon was missing. Double-click `C:\photobooth\setup-sulyaptala.cmd` to add it. If the command itself fails, use **Properties** instead.

If the path is right but Windows still shows an old picture, click the desktop and press **F5**. If that does not help, sign out of Windows and in again.

## Update

1. Close the booth. No guests should be waiting.
2. Open the folder **Sulyap Talâ Booth** on the desktop, double-click **Update Booth**, and click **Yes** when Windows asks.
3. The window shows the installed and the new version. Press **Y** and Enter.
4. Wait until it says that the update is finished. Do not switch off the PC.
5. Open **Photo Booth** and take a test strip.

The booth never updates by itself. Your photos and settings stay.

**If something is wrong afterwards:** double-click `C:\photobooth\previous-booth.cmd`. It brings back the version before the update. Do it again to return to the newer one.

**Without internet:** on another PC, download `photobooth-….zip` from the [newest release](https://github.com/karmapolice13/photobooth/releases/latest) and copy it to **Downloads** on the booth PC. Then start **Update Booth**. Such a file has no checksum to compare, so the window asks you first.

### What protects the booth

- The download is compared with its SHA-256 checksum. A damaged file is deleted, and nothing changes.
- The new version is built in its own folder and must load your settings before the old one stops.
- If the new version does not answer, the old one comes back by itself.
- If you close the window or the power fails, Windows puts the old version back within about two minutes, or at the next start.
- **Update Booth** also renews itself, the files in `C:\photobooth`, and `php.ini`. If you changed one of them, your version stays. If the new version changed the same file, yours goes to `C:\photobooth\backup`, and the window says so.

### Once only: get the updater on a booth that was set up before

1. Close the booth. Download `photobooth-….zip` from the [newest release](https://github.com/karmapolice13/photobooth/releases/latest) into **Downloads**.
2. Right-click it, choose **Extract All**, and click **Extract**.
3. In the new folder, open `resources`, then `windows`, and double-click **`setup-sulyaptala.cmd`**. Click **Yes**.

Photos and settings stay. The folder on the desktop now has **Update Booth**, and you do not need the setup again.

## Backup

Double-click **Backup Booth** in the folder on the desktop and enter the drive, for example `E:\`. It copies photos, settings, and private files.

The page **Automatic Backup** in the admin panel does the same every day while a USB drive stays plugged in. Its folders have the same form.

The keys of **QR Download** are not in the backup. Keep them in a safe place, or create a new token at Cloudflare after moving to another PC.

## Restore

Double-click **Restore Booth** in the folder on the desktop, choose a backup, and choose if photos come back, too. It works on the same PC and on another one with the same or a newer version.

- It finds folders named `booth-backup-…` on all drives. You can also type another folder that has `config` inside.
- The backup is copied to drive C first and compared. Only then the booth stops for a moment.
- The folders from before go to `C:\photobooth\backup`. After a restore with photos, this folder has guest photos. Delete it when you do not need them any more.
- If the booth does not work with the backup, or the power fails, the folders from before come back by themselves.
- A backup of a newer version is refused. Start **Update Booth** first.
- Uploads that are still waiting would lose their photos. The window says so before it changes anything.

**Restore Booth** was only checked on Linux with replacements for Windows itself.

## Windows warnings

The scripts, Apache, and PHP are not signed by a publisher that Windows knows, so warnings are normal. Continue only if the files come from the links above.

| What you see | What to do |
|---|---|
| "Windows protected your PC" (SmartScreen) | Click **More info**, then **Run anyway**. To avoid it, right-click the downloaded ZIP before you unpack it, choose **Properties**, tick **Unblock**, and click **OK**. |
| The window says that `setup-sulyaptala.ps1` is missing | The ZIP was only opened. Right-click it and choose **Extract All** first. |
| SmartScreen appears for **Update Booth** | It should not, because the setup marks these files as safe. If it does, click **More info**, then **Run anyway**. |
| Smart App Control blocks a file | It has no exception for single programs. Look at **Windows Security → App & browser control → Smart App Control**. The booth can only run with it turned off. On some Windows versions you cannot turn it on again without resetting Windows, so decide this before you start. |
| Defender reports or removes a file | Do not turn off Defender. Delete the file, download it again from the link above, and look at **Windows Security → Protection history**. |
| "Running scripts is disabled" | A company policy manages this PC. Ask its administrator. |
| Windows asks for the password of another account | The booth runs in an account [without administrator rights](../../docs/install/windows-kiosk-setup.md#8-lock-windows-for-guests). Enter the password of the owner. |
| Windows asks whether Apache may use the network | Choose **Cancel**. Phones are set up in step 5 of the guide. |

## Problems

| Message | What to do |
|---|---|
| "GitHub cannot be reached" | Check the internet connection. The booth itself works without it. |
| "The old version is back" | The update failed, but the booth works. Send `C:\photobooth\setup.log` to the person who looks after the booth. |
| "Windows cannot rename" | Close all Explorer windows that show `C:\Apache24`, then start the update again. |
| Port 80 is already used | The message names the program. Close or uninstall it. |
| `vc_redist.x64.exe` is too old | Download it again. Apache files named `VS18` need version 14.51 or newer. |
| A shortcut that you deleted is missing | Updates do not bring it back. Double-click `C:\photobooth\setup-sulyaptala.cmd`. |
| An icon is missing or old | See [Check the icons](#check-the-icons). |
| All shortcuts are missing | The setup was started with **Run as administrator** from another account. Sign in as the booth user and double-click `setup-sulyaptala.cmd` normally. |

The [step-by-step guide](../../docs/install/windows-kiosk-setup.md) explains every step, the camera, the printer, and troubleshooting.
