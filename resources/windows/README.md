# Windows setup for Sulyap Talâ

Installs the booth on a Windows 10 or 11 Mini PC (64-bit) with a double-click.

**Not tested on a real Windows PC yet.** The setup was checked on Linux with the real Apache 2.4.72 and PHP 8.4.29 files and with replacements for Windows itself. Watch the first run, and keep `C:\photobooth\setup.log` if it stops.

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
| `setup-sulyaptala.ps1` | The setup itself, also used for updates |
| `start-booth.cmd` | Starts the booth for guests (shortcut **Photo Booth**) |
| `setup-booth.cmd` | Opens the admin panel and the camera test (shortcut **Booth Setup**) |
| `backup-booth.cmd` | Copies photos, settings, and private files to a USB drive |
| `update-booth.cmd` | Installs a new `photobooth.zip` from Downloads |
| `php.ini` | PHP settings of the booth |
| `bundle/` | Downloads for an installation without internet |

The setup copies the four booth files and `setup-sulyaptala.ps1` to `C:\photobooth`. Use them there.

## What the setup changes

| Place | Content |
|---|---|
| `C:\Apache24`, `C:\php` | Web server and PHP. Existing ones are kept. |
| `C:\Apache24\htdocs` | The booth |
| `C:\Apache24\conf\httpd.conf` | One `# Photobooth` block. The old file is kept as `httpd.conf.before-photobooth`. |
| `C:\photobooth` | Launchers, Chrome profile, `setup.log`, and `backup` |
| Windows | Service `Apache2.4`, three shortcuts, and power settings |

Your settings in `config`, photos in `data`, and files in `private` are never replaced. Before a new build is unpacked, the setup copies all three to `C:\photobooth\backup`. These copies hold guest photos and passwords, and they are never deleted by themselves. Remove old ones to free space.

If you changed `php.ini` or a launcher, for example to use Edge, the setup replaces it and puts your version in the same backup folder.

## Backup and update

- **Backup:** double-click `C:\photobooth\backup-booth.cmd` and enter the drive, for example `E:\`.
- **Update:** delete the old `photobooth.zip` in Downloads, save the new one there, close the booth, and double-click `C:\photobooth\update-booth.cmd`. It copies `config` and `private` first. Photos are not touched, so make a backup on a USB drive before.

An update does not change the files in `C:\photobooth`. To renew them, start `C:\Apache24\htdocs\resources\windows\setup-sulyaptala.cmd`.

## Windows warnings

The scripts, Apache, and PHP are not signed by a publisher that Windows knows, so warnings are normal. Continue only if the files come from the links above.

| What you see | What to do |
|---|---|
| "Windows protected your PC" (SmartScreen) | Click **More info**, then **Run anyway**. To avoid it, right-click the downloaded ZIP before you unpack it, choose **Properties**, tick **Unblock**, and click **OK**. |
| The window says that `setup-sulyaptala.ps1` is missing | The ZIP was only opened. Right-click it and choose **Extract All** first. |
| Smart App Control blocks a file | It has no exception for single programs. Look at **Windows Security → App & browser control → Smart App Control**. The booth can only run with it turned off. On some Windows versions you cannot turn it on again without resetting Windows, so decide this before you start. |
| Defender reports or removes a file | Do not turn off Defender. Delete the file, download it again from the link above, and look at **Windows Security → Protection history**. |
| "Running scripts is disabled" | A company policy manages this PC. Ask its administrator. |
| Windows asks whether Apache may use the network | Choose **Cancel**. Phones are set up in step 5 of the guide. |

## Problems

| Message | What to do |
|---|---|
| Port 80 is already used | The message names the program. Close or uninstall it. |
| `vc_redist.x64.exe` is too old | Download it again. Apache files named `VS18` need version 14.51 or newer. |
| The shortcuts are missing | The setup was started with **Run as administrator** from another account. Sign in as the booth user and double-click `setup-sulyaptala.cmd` normally. |

The [step-by-step guide](../../docs/install/windows-kiosk-setup.md) explains every step, the camera, the printer, and troubleshooting.
