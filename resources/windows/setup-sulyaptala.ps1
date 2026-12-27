<#
.SYNOPSIS
    Installs or updates the photo booth on a Windows Mini PC.

.DESCRIPTION
    Double-click setup-sulyaptala.cmd to start this script.
    It follows steps 1.3 to 2.2 of docs/install/windows-kiosk-setup.md and can run again at any time.
    Existing photos, settings, and private files are never replaced.

    Keep this file in plain ASCII and free of PowerShell 7 syntax. Windows PowerShell 5.1 runs it.

.PARAMETER Task
    Install sets up everything. Update only replaces the booth program (used by update-booth.cmd).

.PARAMETER Force
    Unpacks the booth again, even if this build is already installed.

.PARAMETER NoPause
    Does not wait for a key at the end.
#>
param(
    [ValidateSet('Install', 'Update')]
    [string]$Task = 'Install',
    [switch]$Force,
    [switch]$NoPause,

    # Filled in when the script restarts itself as administrator, which can be a different Windows user.
    [string]$Downloads,
    [string]$Desktop,
    [string]$Startup
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

$Brand = 'Sulyap Tal' + [char]0xE2
$ApacheDir = 'C:\Apache24'
$PhpDir = 'C:\php'
$ToolsDir = 'C:\photobooth'
$BoothDir = "$ApacheDir\htdocs"
$HttpdExe = "$ApacheDir\bin\httpd.exe"
$HttpdConf = "$ApacheDir\conf\httpd.conf"
$ServiceName = 'Apache2.4'
$BundleDir = "$PSScriptRoot\bundle"
$BackupDir = "$ToolsDir\backup\$(Get-Date -Format 'yyyy-MM-dd_HHmmss')"
# Files in these folders belong to the owner of the booth.
$OwnFolders = 'config', 'data', 'private'

$Links = @{
    VcRedist = 'https://aka.ms/vc14/vc_redist.x64.exe'
    Apache   = 'https://www.apachelounge.com/download/  (Win64 ZIP, for example httpd-2.4...Win64....zip)'
    Php      = 'https://windows.php.net/download  (PHP 8.4, VS17 x64 Thread Safe, Zip)'
    Booth    = 'https://github.com/karmapolice13/photobooth/actions/workflows/package.yml  (open the newest run, Artifacts: photobooth)'
}

$ApacheBlock = @'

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
    DirectoryIndex index.php
</Directory>
<LocationMatch "^/(config|var)/">
    Require all denied
</LocationMatch>
'@

$BoothConfig = @'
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

# ---------------------------------------------------------------- Messages

function Write-Step([string]$Text) { Write-Host "`n== $Text" -ForegroundColor Cyan }
function Write-Done([string]$Text) { Write-Host "   OK    $Text" -ForegroundColor Green }
function Write-Skip([string]$Text) { Write-Host "   KEEP  $Text" -ForegroundColor Gray }
function Write-Note([string]$Text) { Write-Host "   NOTE  $Text" -ForegroundColor Yellow }

# Ends the script with a message for the operator.
function Stop-Setup([string]$Text) {
    throw (New-Object System.OperationCanceledException $Text)
}

# ---------------------------------------------------------------- Helpers

# Runs a program and returns its exit code and text. Text on the error channel is not an error by itself.
function Invoke-Program([string]$Path, [string[]]$Arguments) {
    $ErrorActionPreference = 'Continue'
    $global:LASTEXITCODE = 0
    $text = & $Path @Arguments 2>&1 | ForEach-Object { "$_" }

    return [pscustomobject]@{ ExitCode = $LASTEXITCODE; Text = ($text -join "`n").Trim() }
}

function Test-Administrator {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()

    return (New-Object Security.Principal.WindowsPrincipal $identity).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Get-DownloadsPath {
    # The folder can be moved to another drive.
    try {
        $path = (New-Object -ComObject Shell.Application).NameSpace('shell:Downloads').Self.Path
        if ($path) {
            return $path
        }
    } catch {
        Write-Verbose "Shell folder is not available: $_"
    }

    return "$HOME\Downloads"
}

# Newest file first. Searches the bundle folder and Downloads.
function Find-File([string]$Filter, [string]$Match = '.', [string]$NotMatch = '^$') {
    $folders = @($BundleDir, $Downloads) | Where-Object { $_ -and (Test-Path -LiteralPath $_) }
    if (-not $folders) {
        return
    }

    Get-ChildItem -LiteralPath $folders -Filter $Filter -File |
        Where-Object { $_.Name -match $Match -and $_.Name -notmatch $NotMatch } |
        Sort-Object LastWriteTime -Descending
}

function Get-ZipNames([string]$Path) {
    try {
        $zip = [IO.Compression.ZipFile]::OpenRead($Path)
    } catch {
        Stop-Setup "Cannot open $Path. The download is probably incomplete. Delete the file and download it again."
    }
    try {
        return @($zip.Entries | ForEach-Object { $_.FullName.Replace('\', '/') })
    } finally {
        $zip.Dispose()
    }
}

function Read-ZipText([string]$Path, [string]$Name) {
    $zip = [IO.Compression.ZipFile]::OpenRead($Path)
    try {
        $entry = $zip.GetEntry($Name)
        if (-not $entry) {
            return ''
        }
        $reader = New-Object IO.StreamReader $entry.Open()
        try {
            return $reader.ReadToEnd().Trim()
        } finally {
            $reader.Dispose()
        }
    } finally {
        $zip.Dispose()
    }
}

# A file name in a ZIP must not lead to another folder.
function Get-ZipTarget([string]$Root, [string]$Name) {
    $target = [IO.Path]::GetFullPath([IO.Path]::Combine($Root, $Name))
    if (-not $target.StartsWith($Root)) {
        Stop-Setup "The ZIP contains an unsafe file name: $Name"
    }

    return $target
}

# Unpacks the files below $Prefix. Existing files in the folders of $Keep stay as they are.
# The file $Last is written at the end, so it shows that everything before it is complete.
function Expand-Zip([string]$Path, [string]$Destination, [string]$Prefix = '', [string[]]$Keep = @(), [string]$Last = '') {
    $root = [IO.Path]::GetFullPath($Destination).TrimEnd('\', '/') + [IO.Path]::DirectorySeparatorChar
    $zip = [IO.Compression.ZipFile]::OpenRead($Path)
    try {
        # Apache does not start without its empty folder "logs".
        foreach ($entry in @($zip.Entries | Where-Object { $_.FullName -match '[\\/]$' })) {
            $name = $entry.FullName.Replace('\', '/')
            if ($name.StartsWith($Prefix)) {
                [void][IO.Directory]::CreateDirectory((Get-ZipTarget $root $name.Substring($Prefix.Length)))
            }
        }
        $files = @($zip.Entries | Where-Object { $_.Name -ne '' })
        if ($Last) {
            $files = @($files | Where-Object { $_.FullName -ne $Last }) + @($files | Where-Object { $_.FullName -eq $Last })
        }
        foreach ($entry in $files) {
            $name = $entry.FullName.Replace('\', '/')
            if (-not $name.StartsWith($Prefix)) {
                continue
            }
            $name = $name.Substring($Prefix.Length)
            $target = Get-ZipTarget $root $name
            if (($Keep -contains $name.Split('/')[0]) -and (Test-Path -LiteralPath $target)) {
                continue
            }
            [void][IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($target))
            [IO.Compression.ZipFileExtensions]::ExtractToFile($entry, $target, $true)
        }
    } finally {
        $zip.Dispose()
    }
}

function Test-SameFile([string]$First, [string]$Second) {
    return (Get-FileHash -LiteralPath $First).Hash -eq (Get-FileHash -LiteralPath $Second).Hash
}

# Copies a file. A different older file goes to the backup folder first.
function Copy-WithBackup([string]$Source, [string]$Target) {
    $name = Split-Path $Target -Leaf
    if (Test-Path -LiteralPath $Target) {
        if (Test-SameFile $Source $Target) {
            Write-Skip "$Target is up to date"
            return
        }
        New-Item -ItemType Directory -Force $BackupDir | Out-Null
        Copy-Item -LiteralPath $Target "$BackupDir\$name" -Force
        Write-Note "Your old $name is in $BackupDir"
    }
    Copy-Item -LiteralPath $Source $Target -Force
    Write-Done $Target
}

function Backup-Folders([string[]]$Folders) {
    $existing = @($Folders | Where-Object { Test-Path -LiteralPath "$BoothDir\$_" })
    if (-not $existing) {
        return
    }

    $size = 0
    foreach ($folder in $existing) {
        $size += (Get-ChildItem -LiteralPath "$BoothDir\$folder" -Recurse -Force -File | Measure-Object Length -Sum).Sum
    }
    $free = (New-Object IO.DriveInfo 'C').AvailableFreeSpace
    if ($size + 2GB -gt $free) {
        Stop-Setup ("Drive C: has too little space for a backup of {0:N1} GB. Copy the booth to a USB drive with backup-booth.cmd, make space, and try again." -f ($size / 1GB))
    }

    foreach ($folder in $existing) {
        $result = Invoke-Program 'robocopy.exe' @("$BoothDir\$folder", "$BackupDir\$folder", '/E', '/R:2', '/W:2', '/NP', '/NFL', '/NDL', '/NJH')
        if ($result.ExitCode -ge 8) {
            Stop-Setup "The backup of $folder failed. Nothing was changed.`n$($result.Text)"
        }
    }
    Write-Done ("Backup of {0} ({1:N0} MB) in {2}" -f ($existing -join ', '), ($size / 1MB), $BackupDir)
}

# ---------------------------------------------------------------- Checks before anything is changed

function Test-Port80 {
    $connections = @(Get-NetTCPConnection -LocalPort 80 -State Listen -ErrorAction SilentlyContinue)
    foreach ($id in @($connections | Select-Object -ExpandProperty OwningProcess -Unique)) {
        $process = Get-Process -Id $id -ErrorAction SilentlyContinue
        if ($process -and $process.Path -eq $HttpdExe) {
            continue
        }
        $hint = ''
        if ($id -eq 4) {
            $hint = ' This is Windows itself, usually the web server IIS. Stop it with: Stop-Service W3SVC; Set-Service W3SVC -StartupType Disabled'
        }
        Stop-Setup "Port 80 is already used by $($process.ProcessName) (process ID $id) $($process.Path).$hint`nClose or uninstall that program, then start the setup again."
    }
}

function Test-ApacheService {
    $service = Get-CimInstance Win32_Service -Filter "Name='$ServiceName'"
    if ($service -and $service.PathName -notlike "*$HttpdExe*") {
        Stop-Setup "There is already another service named ${ServiceName}: $($service.PathName)`nUninstall that Apache first."
    }

    return [bool]$service
}

# Returns the ZIP that has index.php at its top. GitHub puts it into a second ZIP.
function Find-BoothZip {
    $file = Find-File 'photobooth*.zip' | Select-Object -First 1
    if (-not $file) {
        return
    }
    $names = Get-ZipNames $file.FullName
    $inner = @($names | Where-Object { $_ -match '^photobooth-[^/]+\.zip$' })
    $path = $file.FullName

    if ($names -notcontains 'index.php' -and $inner.Count -eq 1) {
        $temp = "$ToolsDir\temp"
        Expand-Zip $file.FullName $temp
        $path = "$temp\$($inner[0])"
        $names = Get-ZipNames $path
    }
    foreach ($required in 'index.php', 'vendor/autoload.php', 'resources/js/core.js', 'resources/windows/php.ini') {
        if ($names -notcontains $required) {
            Stop-Setup "$($file.FullName) is not a finished booth ZIP ($required is missing).`nThe green button 'Code > Download ZIP' gives the wrong file. Delete it and get the right one here:`n$($Links.Booth)"
        }
    }

    return [pscustomobject]@{
        Path  = $path
        Label = "$($file.Name) from $($file.LastWriteTime.ToString('yyyy-MM-dd HH:mm'))"
        Build = Read-ZipText $path 'HEAD'
    }
}

function Find-ApacheZip {
    $file = Find-File 'httpd-2.4*.zip' -Match 'win64' | Select-Object -First 1
    if ($file -and (Get-ZipNames $file.FullName) -notcontains 'Apache24/bin/httpd.exe') {
        Stop-Setup "$($file.FullName) does not contain Apache24\bin\httpd.exe. Download it from $($Links.Apache)"
    }

    return $file
}

function Find-PhpZip {
    $file = Find-File 'php-8.4*.zip' -Match 'x64' -NotMatch 'nts' | Select-Object -First 1
    if (-not $file) {
        if (Find-File 'php-8.4*.zip' -Match 'nts') {
            Write-Note 'The PHP file here is "nts" (Non Thread Safe). Apache needs the Thread Safe one.'
        }
        return
    }
    # Only the Thread Safe build has the Apache module.
    if ((Get-ZipNames $file.FullName) -notcontains 'php8apache2_4.dll') {
        Stop-Setup "$($file.FullName) is not the Thread Safe build of PHP. Download it from $($Links.Php)"
    }

    return $file
}

function Get-InstalledVcVersion {
    $runtime = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64' -ErrorAction SilentlyContinue
    if ($runtime -and $runtime.Installed -eq 1) {
        return [version]"$($runtime.Major).$($runtime.Minor)"
    }

    return [version]'0.0'
}

# Apache builds named VS18 need a newer Visual C++ than VS17 builds.
function Get-RequiredVcVersion($ApacheZip) {
    if ($ApacheZip -and $ApacheZip.Name -match 'VS(\d+)' -and [int]$Matches[1] -ge 18) {
        return [version]'14.51'
    }

    return [version]'14.44'
}

# ---------------------------------------------------------------- Installation steps

function Install-VcRedist($File) {
    # This file runs with full rights, so make sure that it really comes from Microsoft.
    $signature = Get-AuthenticodeSignature -LiteralPath $File.FullName
    if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Subject -notmatch 'O=Microsoft Corporation') {
        Stop-Setup "$($File.FullName) has no valid Microsoft signature. Delete it and download it from $($Links.VcRedist)"
    }
    $process = Start-Process -FilePath $File.FullName -ArgumentList '/install', '/quiet', '/norestart' -Wait -PassThru
    # 1638: a newer version is installed. 3010: works after a restart.
    if (@(0, 1638, 3010) -notcontains $process.ExitCode) {
        Stop-Setup "Visual C++ could not be installed (code $($process.ExitCode)). Double-click $($File.FullName) to see the reason."
    }
    if ($process.ExitCode -eq 3010) {
        Write-Note 'Visual C++ asks for a restart. If Apache does not start, restart Windows and run the setup again.'
    }
    Write-Done 'Visual C++ is installed'
}

function Install-Booth($Zip) {
    New-Item -ItemType Directory -Force $BoothDir | Out-Null
    # The test page of Apache
    $page = "$BoothDir\index.html"
    if ((Test-Path -LiteralPath $page) -and (Get-Content -LiteralPath $page -Raw) -match 'It works!') {
        Remove-Item -LiteralPath $page
    }
    Write-Host '   Unpacking the booth. This can take some minutes...'
    Expand-Zip $Zip.Path $BoothDir -Keep $OwnFolders -Last 'HEAD'
    Write-Done "$BoothDir ($($Zip.Label))"
}

function Get-InstalledBuild {
    if (Test-Path -LiteralPath "$BoothDir\HEAD") {
        return "$(Get-Content -LiteralPath "$BoothDir\HEAD" -Raw)".Trim()
    }

    return ''
}

function Set-ApacheConfig {
    $text = [IO.File]::ReadAllText($HttpdConf)
    if ($text -match '(?m)^\s*LoadModule\s+php\w*_module') {
        Write-Skip "$HttpdConf already loads PHP"
        return
    }
    Copy-Item -LiteralPath $HttpdConf "$HttpdConf.before-photobooth" -Force
    [IO.File]::AppendAllText($HttpdConf, "$ApacheBlock`r`n")
    Write-Done "Added the Photobooth block to $HttpdConf"
}

function Set-BoothSettings {
    $layoutDir = "$BoothDir\private\collage\layouts\landscape"
    if (Test-Path -LiteralPath "$layoutDir\1x4-02.json") {
        Write-Skip 'Strip layout'
    } else {
        New-Item -ItemType Directory -Force $layoutDir | Out-Null
        Copy-Item -LiteralPath "$BoothDir\template\collage\community\1x4-02.json" $layoutDir
        Write-Done 'Strip layout'
    }

    $config = "$BoothDir\config\my.config.inc.php"
    if (Test-Path -LiteralPath $config) {
        Write-Skip 'Your booth settings'
    } else {
        New-Item -ItemType Directory -Force "$BoothDir\config" | Out-Null
        [IO.File]::WriteAllText($config, "$BoothConfig`r`n")
        Write-Done 'Booth settings for strips'
    }
}

function Start-Apache {
    $test = Invoke-Program $HttpdExe @('-t')
    if ($test.ExitCode -ne 0) {
        Stop-Setup "Apache reports a problem:`n$($test.Text)`nIf Windows blocked a file, read the notes on Smart App Control in README.md."
    }
    Write-Done 'Apache settings: Syntax OK'

    if (-not (Test-ApacheService)) {
        $install = Invoke-Program $HttpdExe @('-k', 'install', '-n', $ServiceName)
        if (-not (Get-Service $ServiceName -ErrorAction SilentlyContinue)) {
            Stop-Setup "The service $ServiceName could not be installed:`n$($install.Text)"
        }
    }
    Set-Service $ServiceName -StartupType Automatic
    try {
        # A restart loads changed settings.
        Restart-Service $ServiceName -Force -WarningAction SilentlyContinue
    } catch {
        Stop-Setup "The service $ServiceName does not start. $($_.Exception.Message)`n$(Get-ApacheLog)"
    }
    Write-Done "The service $ServiceName runs and starts with Windows"
}

function Get-ApacheLog {
    $log = "$ApacheDir\logs\error.log"
    if (Test-Path -LiteralPath $log) {
        return "Last lines of ${log}:`n" + ((Get-Content -LiteralPath $log -Tail 8) -join "`n")
    }

    return ''
}

function Get-HttpStatus([string]$Url) {
    return (Invoke-Program 'curl.exe' @('-s', '-L', '--noproxy', '*', '--max-time', '10', '-o', 'NUL', '-w', '%{http_code}', $Url)).Text
}

function Test-Booth {
    $status = ''
    foreach ($try in 1..10) {
        $status = Get-HttpStatus 'http://localhost/api/csrf.php'
        if ($status -eq '200') {
            break
        }
        Start-Sleep -Seconds 1
    }
    $page = (Invoke-Program 'curl.exe' @('-s', '-L', '--noproxy', '*', '--max-time', '10', 'http://localhost/api/csrf.php')).Text
    # Without the PHP module, Apache would send the program code.
    if ($status -ne '200' -or $page -notmatch '"token":') {
        Stop-Setup "http://localhost does not answer as expected (status $status).`n$(Get-ApacheLog)"
    }
    Write-Done 'http://localhost answers'

    if ((Get-HttpStatus 'http://localhost/config/my.config.inc.php') -ne '403') {
        Write-Note "The folder config is not blocked. Compare the Photobooth block in $HttpdConf with step 1.4 of the guide before phones join the Wi-Fi."
    }
}

function Install-Launchers {
    New-Item -ItemType Directory -Force $ToolsDir | Out-Null
    foreach ($name in 'start-booth.cmd', 'setup-booth.cmd', 'backup-booth.cmd', 'update-booth.cmd', 'setup-sulyaptala.ps1') {
        $source = "$PSScriptRoot\$name"
        if (-not (Test-Path -LiteralPath $source)) {
            Stop-Setup "$name is missing next to this script. Copy the whole folder resources\windows again."
        }
        if ($PSScriptRoot -ne $ToolsDir) {
            Copy-WithBackup $source "$ToolsDir\$name"
        }
        # Otherwise Windows asks at every start whether the downloaded file is safe.
        Unblock-File -LiteralPath "$ToolsDir\$name"
    }

    $shell = New-Object -ComObject WScript.Shell
    $shortcuts = @(
        @("$Desktop\Photo Booth.lnk", 'start-booth.cmd'),
        @("$Desktop\Booth Setup.lnk", 'setup-booth.cmd'),
        @("$Startup\Photo Booth.lnk", 'start-booth.cmd')
    )
    foreach ($item in $shortcuts) {
        $shortcut = $shell.CreateShortcut($item[0])
        $shortcut.TargetPath = "$ToolsDir\$($item[1])"
        $shortcut.WorkingDirectory = $ToolsDir
        $shortcut.Save()
        Write-Done $item[0]
    }
}

function Set-PowerSettings {
    $commands = @(
        @('/change', 'standby-timeout-ac', '0'),
        @('/change', 'hibernate-timeout-ac', '0'),
        @('/change', 'monitor-timeout-ac', '0'),
        # USB selective suspend
        @('/setacvalueindex', 'SCHEME_CURRENT', '2a737441-1930-4402-8d77-b2bebba308a3', '48e6b7a6-50f5-4782-a5d4-53bb8f07e226', '0'),
        @('/setactive', 'SCHEME_CURRENT')
    )
    $failed = $false
    foreach ($arguments in $commands) {
        $result = Invoke-Program 'powercfg.exe' $arguments
        if ($result.ExitCode -ne 0) {
            $failed = $true
            Write-Note "powercfg $($arguments -join ' ') failed: $($result.Text)"
        }
    }
    if (-not $failed) {
        Write-Done 'Windows, the screen, and USB ports stay on'
    }
}

function Test-Chrome {
    foreach ($root in $env:ProgramFiles, ${env:ProgramFiles(x86)}, $env:LOCALAPPDATA) {
        if ($root -and (Test-Path -LiteralPath "$root\Google\Chrome\Application\chrome.exe")) {
            return $true
        }
    }

    return $false
}

function Show-Checklist {
    Write-Host "`n============================================================" -ForegroundColor Green
    Write-Host " $Brand is installed. These steps are left for you:" -ForegroundColor Green
    Write-Host "============================================================" -ForegroundColor Green
    $steps = @()
    if (-not (Test-Chrome)) {
        $steps += 'Install Google Chrome: https://www.google.com/chrome/'
    }
    $steps += @(
        'Install Canon EOS Webcam Utility, then restart Windows: https://www.usa.canon.com/cameras/eos-webcam-utility'
        'Windows camera permission: press Win+R, enter  ms-settings:privacy-webcam  and turn on "Camera access" and "Let desktop apps access your camera".'
        'Install the HiTi P525L driver (https://www.hiti.com) and make it the default printer. Set the paper to  4x6-2 split (2x6*2, cut)  in Printing preferences AND in Printer properties > Advanced > Printing Defaults. The name can differ in your driver.'
        'Open "Booth Setup" on the desktop. In the tab /test/preview.php, click Allow and choose EOS Webcam Utility.'
        'In the start page tab of "Booth Setup", take a strip and print it once with the dialog: HiTi, split paper, Margins None, Scale 100.'
        'In the tab /admin, open Login, turn on "Login enabled", and set your own username and a strong password. Also turn on "Staff panel" and set a 4-digit "Staff PIN". Do this before guests join the Wi-Fi.'
        'Close all Chrome windows, open "Photo Booth", and print again. No dialog may appear, and both strips must look the same.'
    )
    $number = 0
    foreach ($step in $steps) {
        $number++
        Write-Host "  [ ] $number. $step"
    }
    Write-Host "`nDetails: $BoothDir\docs\install\windows-kiosk-setup.md, from section 3"
}

# ---------------------------------------------------------------- Tasks

function Install-All {
    Write-Step 'Checking this PC'
    if (-not [Environment]::Is64BitOperatingSystem) {
        Stop-Setup 'This booth needs a 64-bit Windows.'
    }
    Test-Port80
    [void](Test-ApacheService)

    $hasApache = Test-Path -LiteralPath $HttpdExe
    $hasPhp = Test-Path -LiteralPath "$PhpDir\php8apache2_4.dll"
    if (-not $hasPhp -and (Test-Path -LiteralPath "$PhpDir\php.exe")) {
        Stop-Setup "$PhpDir holds another PHP that does not work with Apache. Rename that folder and start the setup again."
    }
    if ($hasPhp) {
        $version = (Invoke-Program "$PhpDir\php.exe" @('-n', '-r', 'echo PHP_VERSION;')).Text
        if ($version -notlike '8.4.*') {
            Stop-Setup "$PhpDir holds PHP $version, but the booth needs 8.4. Rename that folder and start the setup again."
        }
    }
    if ($hasApache -and ([IO.File]::ReadAllText($HttpdConf) -match '(?m)^\s*LoadModule\s+php\w*_module\s+"?([^"\r\n]+)')) {
        if ($Matches[1].Trim().Replace('\', '/') -ne 'C:/php/php8apache2_4.dll') {
            Stop-Setup "$HttpdConf already loads another PHP: $($Matches[1])`nRemove that line first."
        }
    }

    $apacheZip = Find-ApacheZip
    $phpZip = Find-PhpZip
    $boothZip = Find-BoothZip
    $vcFile = Find-File 'vc_redist.x64*.exe' | Select-Object -First 1
    $installedBuild = Get-InstalledBuild
    $requiredVc = Get-RequiredVcVersion $apacheZip
    # Apache and PHP that are already installed run with the Visual C++ of this PC.
    $needsVc = -not ($hasApache -and $hasPhp) -and (Get-InstalledVcVersion) -lt $requiredVc
    if ($needsVc -and $vcFile) {
        $info = $vcFile.VersionInfo
        if ([version]"$($info.FileMajorPart).$($info.FileMinorPart)" -lt $requiredVc) {
            Write-Note "$($vcFile.Name) is too old. Version $requiredVc or newer is needed."
            $vcFile = $null
        }
    }

    # Parts that are already installed do not need their file again.
    $missing = @()
    if ($needsVc -and -not $vcFile) { $missing += "vc_redist.x64.exe`n      $($Links.VcRedist)" }
    if (-not $hasApache -and -not $apacheZip) { $missing += "httpd-2.4...Win64....zip`n      $($Links.Apache)" }
    if (-not $hasPhp -and -not $phpZip) { $missing += "php-8.4...x64.zip, Thread Safe`n      $($Links.Php)" }
    if (-not $installedBuild -and -not $boothZip) { $missing += "photobooth.zip`n      $($Links.Booth)" }
    if ($missing) {
        Stop-Setup "Nothing was changed. These files are missing:`n`n  - $($missing -join "`n  - ")`n`nSave them in $Downloads or in $BundleDir and start the setup again."
    }
    Write-Done 'Everything needed is here, and port 80 is free or already used by the booth'

    if ($needsVc) {
        Write-Step 'Visual C++'
        Install-VcRedist $vcFile
    }

    Write-Step 'Apache and PHP'
    if ($hasApache) {
        Write-Skip "$ApacheDir is already installed"
    } else {
        Expand-Zip $apacheZip.FullName $ApacheDir 'Apache24/' -Keep 'htdocs', 'conf', 'logs' -Last 'Apache24/bin/httpd.exe'
        Write-Done "$ApacheDir ($($apacheZip.Name))"
    }
    if ($hasPhp) {
        Write-Skip "$PhpDir is already installed"
    } else {
        Expand-Zip $phpZip.FullName $PhpDir -Last 'php8apache2_4.dll'
        Write-Done "$PhpDir ($($phpZip.Name))"
    }

    Write-Step 'Photo booth'
    if ($boothZip -and ($Force -or -not $boothZip.Build -or $boothZip.Build -ne $installedBuild)) {
        Backup-Folders $OwnFolders
        Get-Service $ServiceName -ErrorAction SilentlyContinue | Stop-Service -Force -WarningAction SilentlyContinue
        Install-Booth $boothZip
    } else {
        Write-Skip 'This build of the booth is already installed'
    }
    Copy-WithBackup "$BoothDir\resources\windows\php.ini" "$PhpDir\php.ini"
    Set-ApacheConfig
    Set-BoothSettings

    Write-Step 'Web server'
    Start-Apache
    Test-Booth

    Write-Step 'Shortcuts and automatic start'
    Install-Launchers

    Write-Step 'Power settings'
    Set-PowerSettings

    Show-Checklist
}

function Update-Booth {
    Write-Step 'Checking the update'
    if (-not (Test-Path -LiteralPath "$BoothDir\index.php") -or -not (Test-ApacheService)) {
        Stop-Setup 'The booth is not installed yet. Double-click setup-sulyaptala.cmd first.'
    }
    $zip = Find-BoothZip
    if (-not $zip) {
        Stop-Setup "There is no photobooth.zip in $Downloads. Get it here:`n$($Links.Booth)"
    }
    if (-not $Force -and $zip.Build -and $zip.Build -eq (Get-InstalledBuild)) {
        Write-Skip "$($zip.Label) is already installed. Nothing was changed."
        return
    }
    Write-Done "Using $($zip.Label)"

    Write-Step 'Updating'
    try {
        Stop-Service $ServiceName -Force -WarningAction SilentlyContinue
        # Photos are not touched, so only settings and private files are copied.
        Backup-Folders 'config', 'private'
        Install-Booth $zip
    } finally {
        Start-Service $ServiceName -WarningAction SilentlyContinue
    }
    Test-Booth
    Write-Host "`nThe update is finished. Your photos and settings are unchanged. Open Photo Booth and take a test strip." -ForegroundColor Green
}

function Restart-AsAdministrator {
    Write-Host 'Windows now asks for permission to make changes. Click Yes.'
    $arguments = '-NoProfile -ExecutionPolicy Bypass -File "{0}" -Task {1} -Downloads "{2}" -Desktop "{3}" -Startup "{4}"' -f $PSCommandPath, $Task, $Downloads, $Desktop, $Startup
    if ($Force) { $arguments += ' -Force' }
    if ($NoPause) { $arguments += ' -NoPause' }
    try {
        $process = Start-Process -FilePath 'powershell.exe' -ArgumentList $arguments -Verb RunAs -Wait -PassThru
    } catch {
        Write-Host "`nThe setup needs administrator rights, but Windows did not give them. Nothing was changed." -ForegroundColor Red
        Write-Host 'Start it again and click Yes. If Windows asks for a password, use the one of an administrator.'
        return 1
    }

    return [int]$process.ExitCode
}

# ---------------------------------------------------------------- Start

# Loaded by a test
if ($MyInvocation.InvocationName -eq '.') {
    return
}

if (-not $Downloads) { $Downloads = Get-DownloadsPath }
# A backslash before the closing quote would break the command line below.
if ($Downloads.EndsWith('\')) { $Downloads += '.' }
if (-not $Desktop) { $Desktop = [Environment]::GetFolderPath('Desktop') }
if (-not $Startup) { $Startup = [Environment]::GetFolderPath('Startup') }

if (-not (Test-Administrator)) {
    exit (Restart-AsAdministrator)
}

$exitCode = 0
$hasLog = $false
try {
    Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
    New-Item -ItemType Directory -Force $ToolsDir | Out-Null
    try {
        Start-Transcript -Path "$ToolsDir\setup.log" -Append | Out-Null
        $hasLog = $true
    } catch {
        Write-Note 'No log file is written.'
    }
    if ($Task -eq 'Update') {
        Update-Booth
    } else {
        Install-All
    }
} catch {
    $exitCode = 1
    Write-Host "`nSTOPPED: $($_.Exception.Message)" -ForegroundColor Red
    if ($_.Exception -isnot [System.OperationCanceledException]) {
        Write-Host "$($_.InvocationInfo.PositionMessage)" -ForegroundColor DarkGray
    }
    Write-Host "`nIt is safe to start this again after the problem is solved. Log: $ToolsDir\setup.log"
} finally {
    # Only holds the ZIP that was inside photobooth.zip
    Remove-Item -LiteralPath "$ToolsDir\temp" -Recurse -Force -ErrorAction SilentlyContinue
    if ($hasLog) { Stop-Transcript | Out-Null }
}
if (-not $NoPause) {
    [void](Read-Host "`nPress Enter to close this window")
}
exit $exitCode
