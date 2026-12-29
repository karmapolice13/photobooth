<#
.SYNOPSIS
    Installs or updates the photo booth on a Windows Mini PC.

.DESCRIPTION
    Double-click setup-sulyaptala.cmd to start this script.
    It follows steps 1.3 to 2.2 of docs/install/windows-kiosk-setup.md and can run again at any time.
    Existing photos, settings, and private files are only replaced by the task Restore, which keeps the old ones.

    Keep this file in plain ASCII and free of PowerShell 7 syntax. Windows PowerShell 5.1 runs it.

.PARAMETER Task
    Install   sets up everything (setup-sulyaptala.cmd).
    Update    looks for a new version and installs it (update-booth.cmd).
    Back      returns to the version before the last update (previous-booth.cmd).
    Restore   brings back a backup from a USB drive (restore-booth.cmd).
    Repair    ends an interrupted update or restore. Windows starts it by itself.
    Launchers renews the files in C:\photobooth. The updater starts it from the new version,
              so keep this name.

.PARAMETER Force
    Unpacks the booth again, even if this build is already installed.

.PARAMETER NoPause
    Does not wait for a key at the end.
#>
param(
    [ValidateSet('Install', 'Update', 'Back', 'Restore', 'Repair', 'Launchers')]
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
# These two can be large or hold unsent mails, so an update moves them instead of copying them.
$MovedFolders = 'data', 'var'

# The updater. All program folders are next to each other, so each of them can be renamed at once.
$ReleaseApi = 'https://api.github.com/repos/karmapolice13/photobooth/releases/latest'
$ReleaseFiles = 'https://github.com/karmapolice13/photobooth/releases/download/'
$UpdateDir = "$ToolsDir\update"
$StateFile = "$UpdateDir\state.txt"
$ShippedFile = "$UpdateDir\shipped.json"
$NewDir = "$ApacheDir\htdocs-new"
$PreviousDir = "$ApacheDir\htdocs-previous"
# Holds the running version for the short time until the new one has passed its test
$OldDir = "$ApacheDir\htdocs-old"
# Holds a copy of a backup until it has replaced the folders of the booth
$RestoreDir = "$ApacheDir\htdocs-restore"
# Only folders with this file may be deleted.
$FolderMark = 'made-by-booth-updater.txt'
$FileList = 'booth-files.txt'
$RepairTask = 'Photo booth update repair'

$Links = @{
    VcRedist = 'https://aka.ms/vc14/vc_redist.x64.exe'
    Apache   = 'https://www.apachelounge.com/download/  (Win64 ZIP, for example httpd-2.4...Win64....zip)'
    Php      = 'https://windows.php.net/download  (PHP 8.4, VS17 x64 Thread Safe, Zip)'
    Booth    = 'https://github.com/karmapolice13/photobooth/releases/latest  (the file photobooth-....zip)'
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
    DirectoryIndex index.php index.html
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

# Time zones of Windows and their names in the booth settings, for the regions where this booth may be used.
# Windows has one zone for Singapore, Kuala Lumpur, and Manila. The shop is in the Philippines.
$TimeZones = @{
    'Singapore Standard Time'        = 'Asia/Manila'
    'China Standard Time'            = 'Asia/Shanghai'
    'Taipei Standard Time'           = 'Asia/Taipei'
    'W. Australia Standard Time'     = 'Australia/Perth'
    'SE Asia Standard Time'          = 'Asia/Bangkok'
    'Tokyo Standard Time'            = 'Asia/Tokyo'
    'Korea Standard Time'            = 'Asia/Seoul'
    'India Standard Time'            = 'Asia/Kolkata'
    'Arabian Standard Time'          = 'Asia/Dubai'
    'Arab Standard Time'             = 'Asia/Kuwait'
    'AUS Eastern Standard Time'      = 'Australia/Sydney'
    'E. Australia Standard Time'     = 'Australia/Brisbane'
    'GMT Standard Time'              = 'Europe/London'
    'Romance Standard Time'          = 'Europe/Paris'
    'W. Europe Standard Time'        = 'Europe/Berlin'
    'Central Europe Standard Time'   = 'Europe/Prague'
    'Central European Standard Time' = 'Europe/Warsaw'
    'E. Europe Standard Time'        = 'Europe/Chisinau'
    'GTB Standard Time'              = 'Europe/Athens'
    'Eastern Standard Time'          = 'America/New_York'
    'Central Standard Time'          = 'America/Chicago'
    'Mountain Standard Time'         = 'America/Denver'
    'Pacific Standard Time'          = 'America/Los_Angeles'
}
$DefaultTimeZone = 'Asia/Manila'

# ---------------------------------------------------------------- Messages

function Write-Step([string]$Text) { Write-Host "`n== $Text" -ForegroundColor Cyan }
function Write-Done([string]$Text) { Write-Host "   OK    $Text" -ForegroundColor Green }
function Write-Skip([string]$Text) { Write-Host "   KEEP  $Text" -ForegroundColor Gray }
function Write-Note([string]$Text) { Write-Host "   NOTE  $Text" -ForegroundColor Yellow }

# Ends the script with a message for the operator.
function Stop-Setup([string]$Text) {
    throw (New-Object System.OperationCanceledException $Text)
}

# Asks until the answer is clear.
function Confirm-Choice([string]$Question) {
    while ($true) {
        $answer = "$(Read-Host "`n$Question (Y = yes, N = no)")".Trim()
        if ($answer -match '^(y|yes)$') { return $true }
        if ($answer -match '^(n|no)$') { return $false }
    }
}

function Wait-Enter([string]$Text) { [void](Read-Host "`n$Text") }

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

# Remembers which version of a file came with the booth. It shows later whether the owner changed the file.
function Get-Shipped {
    $list = @{}
    try {
        $data = [IO.File]::ReadAllText($ShippedFile) | ConvertFrom-Json
        foreach ($property in $data.PSObject.Properties) { $list[$property.Name] = "$($property.Value)" }
    } catch {
        Write-Verbose "No list yet: $_"
    }

    return $list
}

function Set-Shipped([string]$Name, [string]$Value) {
    $list = Get-Shipped
    $list[$Name] = $Value
    New-Item -ItemType Directory -Force $UpdateDir | Out-Null
    [IO.File]::WriteAllText($ShippedFile, ($list | ConvertTo-Json))
}

# Same: nothing to do. Keep: the owner changed it, and the booth did not. Replace: unchanged by the owner.
# Backup: both changed, or it is not known.
function Get-FileAction([string]$Current, [string]$New, [string]$Shipped) {
    if (-not (Test-Path -LiteralPath $Current)) { return 'Replace' }
    $currentHash = (Get-FileHash -LiteralPath $Current).Hash
    $newHash = (Get-FileHash -LiteralPath $New).Hash
    if ($currentHash -eq $newHash) { return 'Same' }
    if ($Shipped -and $Shipped -eq $newHash) { return 'Keep' }
    if ($Shipped -and $Shipped -eq $currentHash) { return 'Replace' }

    return 'Backup'
}

function Save-OldFile([string]$Path) {
    $name = Split-Path $Path -Leaf
    New-Item -ItemType Directory -Force $BackupDir | Out-Null
    Copy-Item -LiteralPath $Path "$BackupDir\$name" -Force
    Write-Note "$name was different. Your old one is in $BackupDir"
}

# Copies a file. A different older file goes to the backup folder first.
# With -KeepOwn, a file that only the owner changed stays.
function Copy-WithBackup([string]$Source, [string]$Target, [switch]$KeepOwn) {
    $name = Split-Path $Target -Leaf
    $action = Get-FileAction $Target $Source (Get-Shipped)[$name]
    if ($action -eq 'Keep' -and -not $KeepOwn) { $action = 'Backup' }
    if ($action -eq 'Same') {
        Write-Skip "$Target is up to date"
    } elseif ($action -eq 'Keep') {
        Write-Skip "$Target with your own changes"
    } else {
        if ($action -eq 'Backup') { Save-OldFile $Target }
        # A second file and a rename, so that a power cut never leaves half a file.
        Copy-Item -LiteralPath $Source "$Target.new" -Force
        Move-Item -LiteralPath "$Target.new" $Target -Force
        Write-Done $Target
    }
    Set-Shipped $name (Get-FileHash -LiteralPath $Source).Hash
}

function Get-FolderSize([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return 0 }

    return [long](Get-ChildItem -LiteralPath $Path -Recurse -Force -File | Measure-Object Length -Sum).Sum
}

function Get-FreeSpace { return (New-Object IO.DriveInfo 'C').AvailableFreeSpace }

# Existing files with the same name are replaced. Others stay.
function Copy-Folder([string]$Source, [string]$Target) {
    $result = Invoke-Program 'robocopy.exe' @($Source, $Target, '/E', '/R:2', '/W:2', '/NP', '/NFL', '/NDL', '/NJH')
    if ($result.ExitCode -ge 8) {
        Stop-Setup "Copying $Source failed. The booth was not changed.`n$($result.Text)"
    }
}

function Backup-Folders([string[]]$Folders) {
    $existing = @($Folders | Where-Object { Test-Path -LiteralPath "$BoothDir\$_" })
    if (-not $existing) {
        return
    }

    $size = 0
    foreach ($folder in $existing) { $size += Get-FolderSize "$BoothDir\$folder" }
    if ($size + 2GB -gt (Get-FreeSpace)) {
        Stop-Setup ("Drive C: has too little space for a backup of {0:N1} GB. Copy the booth to a USB drive with backup-booth.cmd, make space, and try again." -f ($size / 1GB))
    }

    foreach ($folder in $existing) { Copy-Folder "$BoothDir\$folder" "$BackupDir\$folder" }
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

# Returns the ZIP in the bundle folder, or else the one with the newest version in Downloads. The date of a file
# alone is not enough: a copied, synchronized, or unpacked file can look older than earlier downloads.
function Find-BoothZip {
    $files = @(Find-File 'photobooth*.zip')
    $bundled = @($files | Where-Object { $_.DirectoryName -ne $Downloads })
    if ($bundled.Count) {
        return Read-BoothZip $bundled[0]
    }
    if (-not $files.Count) {
        return
    }

    $newest = Read-BoothZip $files[0]
    foreach ($file in ($files | Select-Object -Skip 1)) {
        try {
            $version = Get-PackageVersion (Read-ZipText $file.FullName 'package.json')
            if ((Compare-BoothVersion $version $newest.Version) -eq 1) {
                $newest = Read-BoothZip $file
            }
        } catch {
            # An old file that is damaged does not matter.
            Write-Verbose "Skipped $($file.FullName): $_"
        }
    }

    return $newest
}

# Checks the ZIP that has index.php at its top. GitHub puts test builds into a second ZIP.
function Read-BoothZip($File) {
    $names = Get-ZipNames $File.FullName
    $inner = @($names | Where-Object { $_ -match '^photobooth-[^/]+\.zip$' })
    $path = $File.FullName

    if ($names -notcontains 'index.php' -and $inner.Count -eq 1) {
        $temp = "$ToolsDir\temp"
        Expand-Zip $File.FullName $temp
        $path = "$temp\$($inner[0])"
        $names = Get-ZipNames $path
    }
    foreach ($required in 'index.php', 'package.json', 'lib/boot.php', 'vendor/autoload.php', 'resources/js/core.js', 'resources/windows/php.ini') {
        if ($names -notcontains $required) {
            Stop-Setup "$($File.FullName) is not a finished booth ZIP ($required is missing).`nThe green button 'Code > Download ZIP' gives the wrong file. Delete it and get the right one here:`n$($Links.Booth)"
        }
    }

    return [pscustomobject]@{
        Path    = $path
        Label   = "$($File.Name) from $($File.LastWriteTime.ToString('yyyy-MM-dd HH:mm'))"
        Build   = Read-ZipText $path 'HEAD'
        Version = Get-PackageVersion (Read-ZipText $path 'package.json')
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
    [IO.File]::WriteAllLines("$BoothDir\$FileList", [string[]](Get-ZipNames $Zip.Path))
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

function Get-WindowsTimeZone { return [TimeZoneInfo]::Local.Id }

function Get-BoothTimeZone {
    $name = Get-WindowsTimeZone
    if ($TimeZones.ContainsKey($name)) { return $TimeZones[$name] }
    Write-Note "The time zone '$name' is not known here. The booth uses $DefaultTimeZone. You can change it in the admin panel under General."

    return $DefaultTimeZone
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
        $zone = Get-BoothTimeZone
        $text = $BoothConfig.Replace("'skip_welcome' => true", "'skip_welcome' => true, 'local_timezone' => '$zone'")
        [IO.File]::WriteAllText($config, "$text`r`n")
        Write-Done "Booth settings for strips, time zone $zone"
    }
}

function Install-ApacheService {
    if (Test-ApacheService) {
        return
    }
    $install = Invoke-Program $HttpdExe @('-k', 'install', '-n', $ServiceName)
    if (-not (Get-Service $ServiceName -ErrorAction SilentlyContinue)) {
        Stop-Setup "The service $ServiceName could not be installed:`n$($install.Text)"
    }
}

function Start-Apache {
    $test = Invoke-Program $HttpdExe @('-t')
    if ($test.ExitCode -ne 0) {
        Stop-Setup "Apache reports a problem:`n$($test.Text)`nIf Windows blocked a file, read the notes on Smart App Control in README.md."
    }
    Write-Done 'Apache settings: Syntax OK'

    Install-ApacheService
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

function Get-HttpText([string]$Url) {
    return (Invoke-Program 'curl.exe' @('-s', '-L', '--noproxy', '*', '--max-time', '20', $Url)).Text
}

function Get-HttpStatus([string]$Url) {
    return (Invoke-Program 'curl.exe' @('-s', '-L', '--noproxy', '*', '--max-time', '20', '-o', 'NUL', '-w', '%{http_code}', $Url)).Text
}

# Returns an empty text if the booth works.
function Get-BoothProblem {
    $status = ''
    foreach ($try in 1..10) {
        $status = Get-HttpStatus 'http://localhost/api/csrf.php'
        if ($status -eq '200') {
            break
        }
        Start-Sleep -Seconds 1
    }
    $page = Get-HttpText 'http://localhost/api/csrf.php'
    # Without the PHP module, Apache would send the program code.
    if ($status -ne '200' -or $page -notmatch '"token":') {
        return "http://localhost does not answer as expected (status $status).`n$(Get-ApacheLog)"
    }
    $status = Get-HttpStatus 'http://localhost/'
    $page = Get-HttpText 'http://localhost/'
    if ($status -ne '200' -or $page -notmatch '</html>' -or $page -match 'Fatal error') {
        return "The start page of the booth shows an error (status $status).`n$(Get-ApacheLog)"
    }

    return ''
}

function Test-Booth {
    $problem = Get-BoothProblem
    if ($problem) {
        Stop-Setup $problem
    }
    Write-Done 'http://localhost answers'

    if ((Get-HttpStatus 'http://localhost/config/my.config.inc.php') -ne '403') {
        Write-Note "The folder config is not blocked. Compare the Photobooth block in $HttpdConf with step 1.4 of the guide before phones join the Wi-Fi."
    }
}

# They stay in one place, because the shortcuts keep the path and an update renames the folder of the booth.
function Install-Icons([switch]$KeepOwn) {
    foreach ($name in 'booth-kiosk.ico', 'booth-setup.ico', 'booth-update.ico', 'booth-backup.ico', 'booth-restore.ico', 'booth-paper.ico') {
        $source = "$PSScriptRoot\icons\$name"
        $target = "$ToolsDir\icons\$name"
        if ($PSScriptRoot -eq $ToolsDir -and -not (Test-Path -LiteralPath $target)) {
            # The setup in C:\photobooth runs again to repair something.
            $source = "$BoothDir\resources\windows\icons\$name"
        }
        try {
            if ($source -ne $target -and (Test-Path -LiteralPath $source)) {
                New-Item -ItemType Directory -Force "$ToolsDir\icons" | Out-Null
                Copy-WithBackup $source $target -KeepOwn:$KeepOwn
            }
            if (Test-Path -LiteralPath $target) {
                Unblock-File -LiteralPath $target
            } else {
                Write-Note "The icon $name is missing. The shortcut works, but Windows shows its normal icon."
            }
        } catch {
            Write-Note "The icon $name could not be copied: $($_.Exception.Message)"
        }
    }
}

# WScript.Shell can fail if a path has characters that this Windows does not use, such as the last letter of the
# brand or one in a user name. So it only sees a copy with a plain name.
function Open-Shortcut($Shell, [string]$Path) {
    $copy = "$ToolsDir\temp\shortcut.lnk"
    New-Item -ItemType Directory -Force "$ToolsDir\temp" | Out-Null
    Remove-Item -LiteralPath $copy -Force -ErrorAction SilentlyContinue
    if (Test-Path -LiteralPath $Path) {
        Copy-Item -LiteralPath $Path $copy -Force
    }

    return $Shell.CreateShortcut($copy)
}

# Creates or repairs a shortcut. Says no if one with this name opens something else, because the setup did not make it.
function Save-Shortcut($Shell, [string]$Path, [string]$Target, [string]$Icon) {
    $shortcut = Open-Shortcut $Shell $Path
    if ($shortcut.TargetPath -and $shortcut.TargetPath -ne $Target) {
        return $false
    }
    $shortcut.TargetPath = $Target
    $shortcut.WorkingDirectory = $ToolsDir
    # An icon that the owner chose stays. ",0" means none.
    if ((Test-Path -LiteralPath $Icon) -and "$($shortcut.IconLocation)" -in '', ',0') {
        $shortcut.IconLocation = "$Icon,0"
    }
    $shortcut.Save()
    New-Item -ItemType Directory -Force (Split-Path $Path) | Out-Null
    # Copied, not moved, so that it gets the permissions of its new folder.
    # The rename makes sure that a power cut never leaves half a file.
    Copy-Item -LiteralPath $shortcut.FullName "$Path.new" -Force
    Move-Item -LiteralPath "$Path.new" $Path -Force
    Remove-Item -LiteralPath $shortcut.FullName -Force

    return $true
}

# Older versions put the shortcuts directly on the desktop. Only call this when the new one exists.
function Remove-OldShortcut($Shell, [string]$Path, [string]$Target, [string]$Key) {
    try {
        if (Test-Path -LiteralPath $Path) {
            $shortcut = Open-Shortcut $Shell $Path
            Remove-Item -LiteralPath "$ToolsDir\temp\shortcut.lnk" -Force
            if ($shortcut.TargetPath -eq $Target) {
                Remove-Item -LiteralPath $Path -Force
                Write-Done "$Path moved to the new folder"
            } else {
                Write-Skip "$Path, because it is your own"
            }
        }
        # From now on, everything with this name on the desktop belongs to the owner.
        Set-Shipped $Key 'moved'
    } catch {
        Write-Note "The old shortcut $Path could not be removed. You can delete it yourself."
    }
}

# Otherwise the desktop can show the old pictures until the next sign-in.
function Update-IconView {
    try {
        $type = Add-Type -Namespace Booth -Name Shell -PassThru -MemberDefinition '[DllImport("shell32.dll")] public static extern void SHChangeNotify(int id, uint flags, IntPtr first, IntPtr second);'
        # SHCNE_ASSOCCHANGED
        $type::SHChangeNotify(0x08000000, 0, [IntPtr]::Zero, [IntPtr]::Zero)
    } catch {
        Write-Note 'Windows may show the old icons until you sign in again.'
    }
}

# With -KeepOwn, files that only the owner changed stay, and deleted shortcuts do not come back.
function Install-Launchers([switch]$KeepOwn) {
    New-Item -ItemType Directory -Force $ToolsDir | Out-Null
    foreach ($name in 'start-booth.cmd', 'setup-booth.cmd', 'backup-booth.cmd', 'restore-booth.cmd', 'update-booth.cmd', 'previous-booth.cmd', 'switch-paper.cmd', 'switch-paper.ps1', 'setup-sulyaptala.cmd', 'setup-sulyaptala.ps1') {
        $source = "$PSScriptRoot\$name"
        if (-not (Test-Path -LiteralPath $source)) {
            Stop-Setup "$name is missing next to this script. Copy the whole folder resources\windows again."
        }
        if ($PSScriptRoot -ne $ToolsDir) {
            Copy-WithBackup $source "$ToolsDir\$name" -KeepOwn:$KeepOwn
        }
        # Otherwise Windows asks at every start whether the downloaded file is safe.
        Unblock-File -LiteralPath "$ToolsDir\$name"
    }

    Install-Icons -KeepOwn:$KeepOwn

    $shell = New-Object -ComObject WScript.Shell
    $folder = "$Desktop\$Brand Booth"
    # Path, file to open, icon, name in the list of shipped files, and name of the old shortcut on the desktop
    $shortcuts = @(
        @("$folder\Photo Booth.lnk", 'start-booth.cmd', 'booth-kiosk.ico', 'folder: Photo Booth', 'Photo Booth'),
        @("$folder\Booth Setup.lnk", 'setup-booth.cmd', 'booth-setup.ico', 'folder: Booth Setup', 'Booth Setup'),
        @("$folder\Update Booth.lnk", 'update-booth.cmd', 'booth-update.ico', 'folder: Update Booth', 'Update booth'),
        @("$folder\Backup Booth.lnk", 'backup-booth.cmd', 'booth-backup.ico', 'folder: Backup Booth', ''),
        @("$folder\Restore Booth.lnk", 'restore-booth.cmd', 'booth-restore.ico', 'folder: Restore Booth', ''),
        @("$folder\Switch Printer Paper.lnk", 'switch-paper.cmd', 'booth-paper.ico', 'folder: Switch Printer Paper', ''),
        @("$Startup\Photo Booth.lnk", 'start-booth.cmd', 'booth-kiosk.ico', 'startup: Photo Booth', '')
    )
    $known = Get-Shipped
    foreach ($item in $shortcuts) {
        $path, $file, $icon, $key, $oldName = $item
        $target = "$ToolsDir\$file"
        $oldPath = "$Desktop\$oldName.lnk"
        $oldKey = "desktop: $oldName"
        $isMoving = $oldName -and $known[$oldKey] -ne 'moved'
        if ($KeepOwn -and -not (Test-Path -LiteralPath $path)) {
            $hasOld = $isMoving -and (Test-Path -LiteralPath $oldPath)
            if (-not $hasOld -and ($known[$key] -or $known[$oldKey])) {
                continue
            }
        }
        if (-not (Save-Shortcut $shell $path $target "$ToolsDir\icons\$icon")) {
            Write-Skip "$path, because it is your own"
            continue
        }
        Set-Shipped $key 'created'
        Write-Done $path
        if ($isMoving) {
            Remove-OldShortcut $shell $oldPath $target $oldKey
        }
    }
    Update-IconView
    Set-Shipped 'launchers' (Get-InstalledBuild)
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
        'Open the folder "' + $Brand + ' Booth" on the desktop, then "Booth Setup". In the tab /test/preview.php, click Allow and choose EOS Webcam Utility.'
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

# ---------------------------------------------------------------- Versions and downloads

# Returns an empty text for builds without a real number. 4.99.0 is only a placeholder.
function Get-PackageVersion([string]$Text) {
    if ($Text -match '"version"\s*:\s*"(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)"' -and $Matches[1] -ne '4.99.0') {
        return $Matches[1]
    }

    return ''
}

function Get-InstalledVersion {
    try {
        return Get-PackageVersion ([IO.File]::ReadAllText("$BoothDir\package.json"))
    } catch {
        return ''
    }
}

function Format-Version([string]$Version) {
    if ($Version) { return $Version }

    return 'a test build without a version number'
}

# 1: the first is newer, -1: it is older, 0: same. Nothing if the first has no number.
# A test build such as 1.2.1-dev-SNAPSHOT.2026 comes before 1.2.1 and after 1.2.0.
function Compare-BoothVersion([string]$First, [string]$Second) {
    if (-not $First) { return $null }
    if (-not $Second) { return 1 }
    $firstNumber, $firstTest = $First -split '-', 2
    $secondNumber, $secondTest = $Second -split '-', 2
    $result = ([version]$firstNumber).CompareTo([version]$secondNumber)
    if ($result -eq 0 -and $firstTest -ne $secondTest) {
        if (-not $firstTest) { return 1 }
        if (-not $secondTest) { return -1 }
        # Test builds end with the time when they were made.
        $result = [string]::CompareOrdinal(($First -replace '^.*\.', ''), ($Second -replace '^.*\.', ''))
    }

    return [Math]::Sign($result)
}

# Asks GitHub for the newest release. Problem holds the reason if there is none.
function Get-LatestRelease {
    try {
        # Windows PowerShell 5.1 can start with older protocols that GitHub refuses.
        [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
        $answer = Invoke-RestMethod -Uri $ReleaseApi -UseBasicParsing -TimeoutSec 10 -Headers @{ 'User-Agent' = 'photobooth-updater' }
    } catch {
        $response = $_.Exception.Response
        if ($response -and [int]$response.StatusCode -eq 404) {
            return [pscustomobject]@{ Version = ''; Problem = 'GitHub has no release of this booth yet.' }
        }
        return [pscustomobject]@{ Version = ''; Problem = 'GitHub cannot be reached. Check the internet connection, or try again later.' }
    }
    if ("$($answer.tag_name)" -notmatch '^v?(\d+\.\d+\.\d+)$') {
        return [pscustomobject]@{ Version = ''; Problem = 'GitHub gave no useful answer. Try again later.' }
    }
    $version = $Matches[1]
    $date = "$($answer.published_at)"
    try { $date = ([datetime]$answer.published_at).ToString('yyyy-MM-dd') } catch { Write-Verbose "No date: $_" }
    $name = "photobooth-$version.zip"
    $links = @{}
    foreach ($asset in @($answer.assets)) {
        if ($asset) { $links["$($asset.name)"] = "$($asset.browser_download_url)" }
    }

    return [pscustomobject]@{
        Version  = $version
        Date     = $date
        Name     = $name
        Zip      = $links[$name]
        Checksum = $links["$name.sha256"]
        Problem  = ''
    }
}

function Test-Checksum([string]$Path, [string]$ChecksumPath, [string]$Name) {
    $text = [IO.File]::ReadAllText($ChecksumPath).Trim()
    if ($text -notmatch '^([0-9a-fA-F]{64}) [ *](\S+)$' -or $Matches[2] -cne $Name) {
        return $false
    }

    return $Matches[1] -eq (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash
}

function Save-WebFile([string]$Url, [string]$Path) {
    if (-not $Url.StartsWith($ReleaseFiles)) {
        Stop-Setup "The release has an unexpected download address: $Url`nNothing was changed."
    }
    try {
        Invoke-WebRequest -Uri $Url -OutFile $Path -UseBasicParsing -TimeoutSec 60 -Headers @{ 'User-Agent' = 'photobooth-updater' }
    } catch {
        Remove-Downloads
        Stop-Setup "The download stopped: $($_.Exception.Message)`nNothing was changed. Check the internet connection and start the update again."
    }
}

function Remove-Downloads {
    Get-ChildItem -LiteralPath $UpdateDir -Filter 'photobooth-*' -File -ErrorAction SilentlyContinue |
        Remove-Item -Force -ErrorAction SilentlyContinue
}

# Downloads a release and returns the file. A wrong or missing checksum ends the update.
function Get-ReleaseZip($Release) {
    if (-not $Release.Zip -or -not $Release.Checksum) {
        Stop-Setup "The release $($Release.Version) has no ZIP or no checksum file. It may still be uploading. Nothing was changed. Try again in some minutes."
    }
    New-Item -ItemType Directory -Force $UpdateDir | Out-Null
    Remove-Downloads
    if ((Get-FreeSpace) -lt 1GB) {
        Stop-Setup 'Drive C: has less than 1 GB of free space. Make space and try again. Nothing was changed.'
    }
    Write-Host "   Downloading $($Release.Name). This can take some minutes..."
    $path = "$UpdateDir\$($Release.Name)"
    Save-WebFile $Release.Checksum "$path.sha256"
    Save-WebFile $Release.Zip $path
    if (-not (Test-Checksum $path "$path.sha256" $Release.Name)) {
        Remove-Downloads
        Stop-Setup 'The download is damaged or was changed: its SHA-256 checksum is wrong. It was deleted, and nothing was changed. Try again.'
    }
    Write-Done 'The download is complete and its checksum is correct'

    return Get-Item -LiteralPath $path
}

# Shows what is there and asks. Returns the checked ZIP, or nothing.
function Select-Update {
    $installed = Get-InstalledVersion
    Write-Host "   Installed: $(Format-Version $installed)"
    $release = Get-LatestRelease
    if ($release.Problem) {
        Write-Note $release.Problem
    } else {
        Write-Host "   On GitHub: $($release.Version) ($($release.Date))"
        if ((Compare-BoothVersion $release.Version $installed) -eq 1) {
            if (-not (Confirm-Choice "Install version $($release.Version) now?")) {
                return
            }
            return Read-BoothZip (Get-ReleaseZip $release)
        }
    }

    $zip = $null
    try {
        $zip = Find-BoothZip
    } catch {
        # A wrong file in Downloads does not matter while GitHub answers.
        if ($release.Problem) { throw }
    }
    if (-not $zip) {
        if (-not $release.Problem) {
            Write-Done 'The newest version is already installed'
            Write-Host "   To install a file that you got another way, save its ZIP in this folder and start again:`n   $Downloads"
            return
        }
        Stop-Setup "There is also no photobooth ZIP in $Downloads. On a PC with internet, get it here and copy it there:`n$($Links.Booth)"
    }
    $order = Compare-BoothVersion $zip.Version $installed
    if (-not $release.Problem -and $order -ne 1 -and -not $Force) {
        Write-Done 'The newest version is already installed'
        Write-Host "   The ZIP in your files is not newer: $(Format-Version $zip.Version)`n   Location: $($zip.Path)"
        return
    }
    # The version counts more than the list of commits, which can be left over from an earlier build.
    $isSame = $order -ne 1 -and $zip.Build -and $zip.Build -eq (Get-InstalledBuild)
    if ($isSame -and -not $Force) {
        Write-Skip "$($zip.Label) is already installed"
        return
    }

    Write-Host "   In your files: $(Format-Version $zip.Version), $($zip.Label)`n   Location:      $($zip.Path)"
    Write-Note 'This file has no checksum to compare. Use it only if you got it from the GitHub page of this booth.'
    $question = 'Install this file?'
    if ($order -eq -1) { $question = 'This file is OLDER than the installed version. Install it anyway?' }
    if ($order -eq 0) { $question = 'This version is already installed. Install it again?' }
    if ($null -eq $order) { $question = 'It is not known whether this file is newer. Install it?' }
    if (Confirm-Choice $question) {
        return $zip
    }
}

# ---------------------------------------------------------------- Program folders of the updater

# Another program, for example a virus scanner, can hold a file for a moment.
function Move-Folder([string]$Source, [string]$Target) {
    foreach ($try in 1..10) {
        try {
            [IO.Directory]::Move($Source, $Target)
            return
        } catch {
            if ($try -eq 10) {
                throw (New-Object System.OperationCanceledException "Windows cannot rename $Source. Close all windows that show this folder. $($_.Exception.Message)")
            }
            Start-Sleep -Seconds 1
        }
    }
}

function New-MadeFolder([string]$Path) {
    New-Item -ItemType Directory $Path | Out-Null
    [IO.File]::WriteAllText("$Path\$FolderMark", "update-booth.cmd made this folder and deletes it again. Do not keep own files here.`r`n")
}

# Stops unless the folder is one of those that may be deleted, was made by the updater, and holds no photos.
# The folder of a restore may hold some, because they are only copies of a backup.
function Assert-Removable([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) {
        return
    }
    $full = [IO.Path]::GetFullPath($Path)
    $isRestore = $full -eq [IO.Path]::GetFullPath($RestoreDir)
    if (-not $isRestore -and $full -ne [IO.Path]::GetFullPath($NewDir) -and $full -ne [IO.Path]::GetFullPath($PreviousDir)) {
        throw "The updater must not delete $full"
    }
    $isLink = ([IO.File]::GetAttributes($full) -band [IO.FileAttributes]::ReparsePoint) -ne 0
    if ($isLink -or -not (Test-Path -LiteralPath "$Path\$FolderMark")) {
        Stop-Setup "$Path was not made by this updater. Rename or move it, then try again. Nothing was changed."
    }
    if ($isRestore) {
        return
    }
    foreach ($folder in $MovedFolders) {
        if ((Test-Path -LiteralPath "$Path\$folder") -and (Get-ChildItem -LiteralPath "$Path\$folder" -Recurse -Force -File | Select-Object -First 1)) {
            Stop-Setup "$Path\$folder still holds files, maybe photos. Move them to a safe place, then try again. Nothing was changed."
        }
    }
}

function Remove-MadeFolder([string]$Path) {
    Assert-Removable $Path
    if (-not (Test-Path -LiteralPath $Path)) {
        return
    }
    # The mark goes last, so that a deletion that was interrupted can continue later.
    foreach ($item in @(Get-ChildItem -LiteralPath $Path -Force | Where-Object { $_.Name -ne $FolderMark })) {
        if ($item -is [IO.DirectoryInfo]) {
            if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -eq 0) {
                Get-ChildItem -LiteralPath $item.FullName -Recurse -Force -File | Where-Object { $_.IsReadOnly } | ForEach-Object { $_.IsReadOnly = $false }
            }
            # Does not follow links to other folders
            [IO.Directory]::Delete($item.FullName, $true)
        } else {
            if ($item.IsReadOnly) { $item.IsReadOnly = $false }
            $item.Delete()
        }
    }
    [IO.Directory]::Delete([IO.Path]::GetFullPath($Path), $true)
}

function New-NameSet([string[]]$Names) {
    $set = New-Object 'System.Collections.Generic.HashSet[string]' ([StringComparer]::OrdinalIgnoreCase)
    foreach ($name in $Names) { [void]$set.Add($name) }

    # The comma keeps the set together.
    return , $set
}

# All files below a folder, with names like in a ZIP
function Get-RelativeNames([string]$Path, [string[]]$Skip = @()) {
    $length = [IO.Path]::GetFullPath($Path).TrimEnd('\', '/').Length + 1
    foreach ($item in Get-ChildItem -LiteralPath $Path -Force | Where-Object { $Skip -notcontains $_.Name }) {
        $files = $item
        if ($item -is [IO.DirectoryInfo]) { $files = Get-ChildItem -LiteralPath $item.FullName -Recurse -Force -File }
        foreach ($file in $files) { $file.FullName.Substring($length).Replace('\', '/') }
    }
}

# Files that the owner added between the program files, for example a picture in resources.
# Without a list of the installed version, old program files count as added too. They do no harm.
function Get-AddedFiles($NewNames) {
    $shipped = New-NameSet @()
    if (Test-Path -LiteralPath "$BoothDir\$FileList") {
        $shipped = New-NameSet ([IO.File]::ReadAllLines("$BoothDir\$FileList"))
    }
    $skip = @($OwnFolders) + $MovedFolders + $FolderMark + $FileList
    Get-RelativeNames $BoothDir $skip | Where-Object { -not $NewNames.Contains($_) -and -not $shipped.Contains($_) }
}

function Copy-AddedFiles([string[]]$Names, [string]$Target) {
    foreach ($name in $Names) {
        [void][IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName("$Target\$name"))
        Copy-Item -LiteralPath "$BoothDir\$name" "$Target\$name" -Force
    }
    if ($Names) {
        Write-Done "Kept $($Names.Count) files that do not belong to the booth program"
    }
}

function Assert-Unpacked([string]$ZipPath, [string]$Path) {
    $zip = [IO.Compression.ZipFile]::OpenRead($ZipPath)
    try {
        foreach ($entry in @($zip.Entries | Where-Object { $_.Name -ne '' })) {
            $file = New-Object IO.FileInfo "$Path\$($entry.FullName)"
            if (-not $file.Exists -or $file.Length -ne $entry.Length) {
                Stop-Setup "The file $($entry.FullName) is not complete after unpacking. Nothing was changed. A virus scanner may have removed it."
            }
        }
    } finally {
        $zip.Dispose()
    }
}

# Loads the settings with the new program and the PHP settings that it will use.
function Get-ProgramProblem([string]$Path) {
    $ini = "$PhpDir\php.ini"
    if (Test-Path -LiteralPath "$UpdateDir\php.ini.new") { $ini = "$UpdateDir\php.ini.new" }
    $code = 'foreach ([''gd'', ''mbstring'', ''zip'', ''fileinfo''] as $e) { if (!extension_loaded($e)) { exit(''PHP extension missing: '' . $e); } } ' +
        'require $argv[1] . ''/vendor/autoload.php''; ' +
        'echo (new Photobooth\Service\ConfigurationService())->getConfiguration() ? ''BOOTH-OK'' : ''no settings'';'
    $result = Invoke-Program "$PhpDir\php.exe" @('-c', $ini, '-d', 'display_errors=1', '-r', $code, '--', $Path)
    if ($result.ExitCode -eq 0 -and $result.Text.EndsWith('BOOTH-OK')) {
        return ''
    }

    return "The program cannot load your settings: $($result.Text)"
}

# ---------------------------------------------------------------- Web server and background work

function Set-ApacheStart([string]$Type) { Set-Service $ServiceName -StartupType $Type }
function Start-ApacheService { Start-Service $ServiceName -WarningAction SilentlyContinue }

# Programs that work inside the booth folder would stop Windows from renaming it.
function Stop-Apache {
    Stop-Service $ServiceName -Force -WarningAction SilentlyContinue
    foreach ($try in 1..10) {
        $left = @(Get-Process -Name 'httpd' -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $HttpdExe })
        if (-not $left) { break }
        if ($try -eq 10) { $left | Stop-Process -Force }
        Start-Sleep -Seconds 1
    }
    # Helpers of the booth, for example for portraits
    foreach ($process in @(Get-CimInstance Win32_Process)) {
        $isHelper = $process.ExecutablePath -like "$PhpDir\*" -or ($process.Name -eq 'node.exe' -and $process.CommandLine -like "*$BoothDir*")
        if ($isHelper) {
            Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue
        }
    }
}

function Test-BoothOpen {
    $browsers = @(Get-CimInstance Win32_Process -Filter "Name='chrome.exe' OR Name='msedge.exe'")

    return [bool]@($browsers | Where-Object { $_.CommandLine -like "*$ToolsDir\chrome*" -or $_.CommandLine -like '*--kiosk http://localhost*' })
}

function Wait-BoothClosed {
    if (Test-BoothOpen) {
        Wait-Enter 'Photo Booth or Booth Setup is still open. Let the guests finish, close it with Alt+F4, then press Enter'
        Start-Sleep -Seconds 2
        if ((Test-BoothOpen) -and -not (Confirm-Choice 'A window of the booth still seems to be open. Continue anyway? Guests would lose their photos.')) {
            Stop-Setup 'The booth is still open. Nothing was changed.'
        }
    }
}

# Only one setup or update can run. Windows frees the file when the program ends, also after a crash.
function Enter-Lock {
    New-Item -ItemType Directory -Force $UpdateDir | Out-Null
    try {
        return [IO.File]::Open("$UpdateDir\lock", 'OpenOrCreate', 'ReadWrite', 'None')
    } catch [IO.IOException] {
        return $null
    }
}

# Ends an interrupted update without anybody at the PC: one minute after the window was closed, or when Windows starts.
function Register-Repair {
    $script = "$UpdateDir\repair.ps1"
    if ($PSCommandPath -ne $script) {
        Copy-Item -LiteralPath $PSCommandPath $script -Force
    }
    $action = New-ScheduledTaskAction -Execute "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe" -Argument "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$script`" -Task Repair -NoPause"
    $triggers = @(
        New-ScheduledTaskTrigger -AtStartup
        New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 1)
    )
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
    Register-ScheduledTask -TaskName $RepairTask -Action $action -Trigger $triggers -Settings $settings -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
}

function Unregister-Repair {
    if (Get-ScheduledTask -TaskName $RepairTask -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $RepairTask -Confirm:$false -ErrorAction SilentlyContinue
    }
}

# ---------------------------------------------------------------- Switching between two versions

# "swap" until the new version has passed its test, then "done". The folder of the new version follows.
# "restore" and "restored" are the same for a backup. The folder with the files from before follows.
function Set-State([string]$State, [string]$Source) {
    New-Item -ItemType Directory -Force $UpdateDir | Out-Null
    $bytes = [Text.Encoding]::ASCII.GetBytes("$State $(Split-Path $Source -Leaf)")
    $file = [IO.File]::Open("$StateFile.new", 'Create', 'Write')
    try {
        $file.Write($bytes, 0, $bytes.Length)
        # Waits until the disk has it
        $file.Flush($true)
    } finally {
        $file.Dispose()
    }
    Move-Item -LiteralPath "$StateFile.new" $StateFile -Force
}

function Get-State {
    if (Test-Path -LiteralPath $StateFile) {
        return "$(Get-Content -LiteralPath $StateFile -Raw)".Trim()
    }
    # Never happens without a power cut at that moment. The old version is the safe choice.
    if (Test-Path -LiteralPath $OldDir) {
        return 'swap htdocs-new'
    }

    return ''
}

function Clear-State {
    foreach ($file in "$UpdateDir\php.ini.new", "$UpdateDir\php.ini.before", $StateFile) {
        if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file -Force }
    }
    Unregister-Repair
}

# Puts the old version back. It looks at the folders, so it can start again after it was interrupted itself.
function Restore-Booth {
    $source = $NewDir
    if ((Get-State) -like '* htdocs-previous') { $source = $PreviousDir }
    Stop-Apache
    if (Test-Path -LiteralPath $OldDir) {
        if (Test-Path -LiteralPath $BoothDir) {
            foreach ($folder in $MovedFolders) {
                if (-not (Test-Path -LiteralPath "$BoothDir\$folder")) {
                    continue
                }
                if (Test-Path -LiteralPath "$OldDir\$folder") {
                    # The one in the old folder is the real one. Keep this one too, in case it holds something.
                    New-Item -ItemType Directory -Force $BackupDir | Out-Null
                    Move-Folder "$BoothDir\$folder" "$BackupDir\$folder-from-update"
                } else {
                    Move-Folder "$BoothDir\$folder" "$OldDir\$folder"
                }
            }
            Move-Folder $BoothDir $source
        }
        Move-Folder $OldDir $BoothDir
    }
    if (Test-Path -LiteralPath "$UpdateDir\php.ini.before") {
        Copy-Item -LiteralPath "$UpdateDir\php.ini.before" "$PhpDir\php.ini" -Force
    }
    Set-ApacheStart 'Automatic'
    Start-ApacheService
    Clear-State
}

# Cleans up after a successful switch. The version before it becomes the previous version.
function Complete-Switch {
    Set-ApacheStart 'Automatic'
    if (Test-Path -LiteralPath $OldDir) {
        Remove-MadeFolder $PreviousDir
        [IO.File]::WriteAllText("$OldDir\$FolderMark", "The version before the last update. The next update deletes this folder. Do not keep own files here.`r`n")
        Move-Folder $OldDir $PreviousDir
    }
    if (Test-Path -LiteralPath "$UpdateDir\php.ini.before") {
        Copy-Item -LiteralPath "$UpdateDir\php.ini.before" "$UpdateDir\php.ini.previous" -Force
    }
    Set-Shipped 'php.ini' (Get-FileHash -LiteralPath "$BoothDir\resources\windows\php.ini").Hash
    Clear-State
}

# Replaces the running version with the one in $Source. The booth is closed only during this step.
function Switch-Booth([string]$Source) {
    Write-Step 'Switching the version. Do not switch off the PC'
    if (Test-Path -LiteralPath $OldDir) {
        throw "$OldDir exists, although no update is running"
    }
    try { Write-VolumeCache -DriveLetter C } catch { Write-Verbose "The disk cache was not written: $_" }
    Remove-Item -LiteralPath "$UpdateDir\php.ini.before" -Force -ErrorAction SilentlyContinue
    try {
        Set-State 'swap' $Source
        Register-Repair
        # After a power cut, Apache must wait until the repair is finished.
        Set-ApacheStart 'Manual'
        Stop-Apache
        Copy-Item -LiteralPath "$PhpDir\php.ini" "$UpdateDir\php.ini.part" -Force
        Move-Item -LiteralPath "$UpdateDir\php.ini.part" "$UpdateDir\php.ini.before"
        Move-Folder $BoothDir $OldDir
        Move-Folder $Source $BoothDir
        foreach ($folder in $MovedFolders) {
            if (Test-Path -LiteralPath "$OldDir\$folder") {
                Move-Folder "$OldDir\$folder" "$BoothDir\$folder"
            }
        }
        if (Test-Path -LiteralPath "$UpdateDir\php.ini.new") {
            Copy-Item -LiteralPath "$UpdateDir\php.ini.new" "$PhpDir\php.ini" -Force
        }
        Start-ApacheService
        $problem = Get-BoothProblem
        if ($problem) {
            Stop-Setup $problem
        }
        Set-State 'done' $Source
    } catch {
        $reason = $_.Exception.Message
        Write-Note 'The new version does not work. The old version comes back now...'
        try {
            Restore-Booth
            $problem = Get-BoothProblem
        } catch {
            Stop-Setup "$reason`n`nThe old version could not be put back yet: $($_.Exception.Message)`nWait two minutes, or restart the PC. The booth then repairs itself."
        }
        if ($problem) {
            Stop-Setup "$reason`n`nThe old version is back, but it does not answer either: $problem"
        }
        Stop-Setup "$reason`n`nThe old version is back and works. Photos and settings are unchanged."
    }
    Write-Done 'The booth answers with the new version'
    try {
        Complete-Switch
    } catch {
        Write-Note "The update works, but cleaning up is not finished: $($_.Exception.Message)`n         It is tried again by itself."
    }
}

# Ends a switch that was interrupted by a power cut or a closed window.
function Resume-Update {
    $state = Get-State
    if (-not $state) {
        Unregister-Repair
        return
    }
    if ($state -match '^(restored?) (.+)$') {
        Resume-Restore $Matches[1] $Matches[2]
        return
    }
    Write-Step 'Finishing an interrupted update'
    if ($state -like 'done *') {
        Complete-Switch
        Write-Done 'The update was already complete. Its last step is now finished.'
        return
    }
    Restore-Booth
    Write-Done 'The old version is back. Photos and settings are unchanged.'
}

# Decides about php.ini and stages a new one in the folder of the updater.
function Set-StagedIni([string]$NewIni) {
    Remove-Item -LiteralPath "$UpdateDir\php.ini.new" -Force -ErrorAction SilentlyContinue
    $action = Get-FileAction "$PhpDir\php.ini" $NewIni (Get-Shipped)['php.ini']
    if ($action -eq 'Keep') { Write-Skip 'php.ini with your own changes' }
    if ($action -eq 'Backup') { Save-OldFile "$PhpDir\php.ini" }
    if ($action -eq 'Backup' -or $action -eq 'Replace') {
        Copy-Item -LiteralPath $NewIni "$UpdateDir\php.ini.new" -Force
    }
}

function Assert-CanSwitch {
    New-Item -ItemType Directory -Force $UpdateDir | Out-Null
    if (([IO.File]::GetAttributes($BoothDir) -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
        Stop-Setup "$BoothDir is a link to another folder. The updater cannot work with it. Nothing was changed."
    }
}

# Builds the new version next to the running one, then switches.
function Install-NewVersion($Zip) {
    Wait-BoothClosed
    Write-Step 'Preparing the new version'
    Assert-CanSwitch
    Assert-Removable $PreviousDir
    Remove-MadeFolder $NewDir

    $names = Get-ZipNames $Zip.Path
    $added = @(Get-AddedFiles (New-NameSet $names))
    $archive = [IO.Compression.ZipFile]::OpenRead($Zip.Path)
    $needed = [long]($archive.Entries | Measure-Object Length -Sum).Sum
    $archive.Dispose()
    foreach ($name in $added) { $needed += (Get-Item -LiteralPath "$BoothDir\$name" -Force).Length }
    # Once for the new version and once for the backup
    $needed += 2 * ((Get-FolderSize "$BoothDir\config") + (Get-FolderSize "$BoothDir\private"))
    if ($needed + 2GB -gt (Get-FreeSpace)) {
        Stop-Setup ("Drive C: has too little space. The update needs {0:N1} GB. Copy photos to a USB drive with backup-booth.cmd, make space, and try again. Nothing was changed." -f (($needed + 2GB) / 1GB))
    }

    # Photos are not copied. They only move to the new version at the end.
    Backup-Folders 'config', 'private'
    Write-Host '   Unpacking the new version. This can take some minutes...'
    New-MadeFolder $NewDir
    Expand-Zip $Zip.Path $NewDir -Last 'HEAD'
    Assert-Unpacked $Zip.Path $NewDir
    [IO.File]::WriteAllLines("$NewDir\$FileList", [string[]]$names)
    Copy-AddedFiles $added $NewDir
    foreach ($folder in 'config', 'private') {
        if (Test-Path -LiteralPath "$BoothDir\$folder") { Copy-Folder "$BoothDir\$folder" "$NewDir\$folder" }
    }
    Set-StagedIni "$NewDir\resources\windows\php.ini"
    $problem = Get-ProgramProblem $NewDir
    if ($problem) {
        Stop-Setup "$problem`n`nThe booth was not changed."
    }
    Write-Done 'All files are complete, and your settings load'

    Wait-BoothClosed
    Switch-Booth $NewDir
}

function Install-PreviousVersion {
    Wait-BoothClosed
    Write-Step 'Preparing the previous version'
    Assert-CanSwitch
    Assert-Removable $PreviousDir
    Backup-Folders 'config', 'private'
    # Its own settings are needed if it cannot read those of the newer version.
    Copy-Folder "$PreviousDir\config" "$BackupDir\config-of-previous-version"
    $names = New-NameSet @(Get-RelativeNames $PreviousDir)
    Copy-AddedFiles @(Get-AddedFiles $names) $PreviousDir
    foreach ($folder in 'config', 'private') {
        if (Test-Path -LiteralPath "$BoothDir\$folder") { Copy-Folder "$BoothDir\$folder" "$PreviousDir\$folder" }
    }

    Remove-Item -LiteralPath "$UpdateDir\php.ini.new" -Force -ErrorAction SilentlyContinue
    $oldIni = "$UpdateDir\php.ini.previous"
    if ((Test-Path -LiteralPath $oldIni) -and -not (Test-SameFile $oldIni "$PhpDir\php.ini")) {
        Save-OldFile "$PhpDir\php.ini"
        Copy-Item -LiteralPath $oldIni "$UpdateDir\php.ini.new" -Force
    }
    if (Get-ProgramProblem $PreviousDir) {
        Copy-Folder "$BackupDir\config-of-previous-version" "$PreviousDir\config"
        $problem = Get-ProgramProblem $PreviousDir
        if ($problem) {
            Stop-Setup "$problem`n`nThe booth was not changed."
        }
        Write-Note "The previous version cannot read your current settings, so it uses its own from before the update. The current ones are in $BackupDir"
    }
    # The newer launchers and updater stay. They work with both versions.
    Set-Shipped 'launchers' "$(Get-Content -LiteralPath "$PreviousDir\HEAD" -Raw)".Trim()
    Switch-Booth $PreviousDir
}

# The new version knows best which files belong in C:\photobooth, so its own script copies them.
function Update-Launchers {
    Write-Step 'Renewing the files in C:\photobooth'
    $script = "$BoothDir\resources\windows\setup-sulyaptala.ps1"
    # Lets a start-booth.cmd that waited for the web server finish before its file changes
    Start-Sleep -Seconds 8
    $result = Invoke-Program "$PSHOME\powershell.exe" @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, '-Task', 'Launchers', '-NoPause', '-Downloads', $Downloads, '-Desktop', $Desktop, '-Startup', $Startup)
    Write-Host $result.Text
    if ($result.ExitCode -ne 0) {
        Write-Note 'The booth is updated, but some files in C:\photobooth are still old. Start "Update Booth" again.'
    }
}

# ---------------------------------------------------------------- Bringing a backup back

function Get-BackupRoots {
    $drives = [IO.DriveInfo]::GetDrives() | Where-Object { $_.DriveType -in 'Removable', 'Fixed' -and $_.IsReady }

    return @($drives | ForEach-Object { $_.RootDirectory.FullName })
}

# Returns nothing if the folder is not a backup of the booth.
function Read-Backup([string]$Path) {
    if (-not (Test-Path -LiteralPath "$Path\config\my.config.inc.php")) {
        return
    }
    $version = ''
    # Backup Booth writes this file last, so a backup without it was interrupted, or comes from 1.5.0 or older.
    $isComplete = Test-Path -LiteralPath "$Path\booth-version.json"
    if ($isComplete) { $version = Get-PackageVersion ([IO.File]::ReadAllText("$Path\booth-version.json")) }

    return [pscustomobject]@{
        Path       = $Path
        Name       = Split-Path $Path -Leaf
        Version    = $version
        IsComplete = $isComplete
        HasPhotos  = Test-Path -LiteralPath "$Path\data"
    }
}

# Newest first. Looks at the folders of each drive and one level below them.
function Find-Backups([string[]]$Roots) {
    $found = foreach ($root in $Roots) {
        $folders = @(Get-ChildItem -LiteralPath $root -Directory -ErrorAction SilentlyContinue)
        foreach ($folder in $folders) {
            if ($folder.Name -like 'booth-backup-*') {
                $folder
            } else {
                Get-ChildItem -LiteralPath $folder.FullName -Directory -Filter 'booth-backup-*' -ErrorAction SilentlyContinue
            }
        }
    }
    foreach ($folder in @($found | Sort-Object Name -Descending)) { Read-Backup $folder.FullName }
}

# Asks until the answer is clear. Returns nothing if the owner stops.
function Select-Backup {
    $backups = @(Find-Backups (Get-BackupRoots) | Select-Object -First 9)
    while ($true) {
        if ($backups) {
            Write-Host "`n   Backups on this PC and its USB drives, newest first:`n"
            $number = 0
            foreach ($backup in $backups) {
                $number++
                $hint = ''
                if (-not $backup.HasPhotos) { $hint = '  (without photos)' }
                Write-Host "   $number  $($backup.Path)$hint"
            }
            $question = 'Which one? Enter its number, or N to stop'
        } else {
            Write-Note 'No backup was found. Plug in the USB drive and press Enter to look again.'
            $question = 'Or enter the folder of the backup, for example E:\booth-backup-2026-12-29_180000, or N to stop'
        }
        $answer = "$(Read-Host "`n$question")".Trim().Trim('"')
        if ($answer -match '^(n|no)$') { return }
        if ($answer -match '^[1-9]$' -and [int]$answer -le $backups.Count) { return $backups[[int]$answer - 1] }
        if (-not $answer) {
            $backups = @(Find-Backups (Get-BackupRoots) | Select-Object -First 9)
        } elseif ($answer -notmatch '^\d+$') {
            $backup = Read-Backup $answer.TrimEnd('\')
            if ($backup) { return $backup }
            Write-Note 'This folder is not a backup of the booth. It must have the folder config inside.'
        }
    }
}

# Returns the folders to bring back, or nothing.
function Select-Folders($Backup) {
    $settings = 'config', 'private'
    if ($Backup.HasPhotos) {
        Write-Host "`n   1  Everything: settings, designs, events, photos, and counts"
        Write-Host '   2  Only settings, designs, and events, for example for a second booth'
        while ($true) {
            $answer = "$(Read-Host "`nWhat should come back? Enter 1 or 2, or N to stop")".Trim()
            if ($answer -match '^(n|no)$') { return }
            if ($answer -eq '1') { $settings += 'data'; break }
            if ($answer -eq '2') { break }
        }
    }

    return $settings | Where-Object { Test-Path -LiteralPath "$($Backup.Path)\$_" }
}

function Assert-Copied([string]$Source, [string]$Target) {
    foreach ($name in Get-RelativeNames $Source) {
        $file = New-Object IO.FileInfo "$Target\$name"
        if (-not $file.Exists -or $file.Length -ne (New-Object IO.FileInfo "$Source\$name").Length) {
            Stop-Setup "The file $name could not be copied from the backup. Nothing was changed. Check the USB drive, then try again."
        }
    }
}

# Puts the folders from before back. It looks at the folders, so it can start again after it was interrupted itself.
function Undo-Restore([string]$OldName) {
    $old = "$ToolsDir\backup\$OldName"
    Stop-Apache
    foreach ($folder in $OwnFolders) {
        if (-not (Test-Path -LiteralPath "$old\$folder")) {
            continue
        }
        if (Test-Path -LiteralPath "$BoothDir\$folder") { Move-Folder "$BoothDir\$folder" "$RestoreDir\$folder" }
        Move-Folder "$old\$folder" "$BoothDir\$folder"
    }
    Start-ApacheService
    Complete-Restore
}

# The folder that is deleted here only holds copies of the backup.
function Complete-Restore {
    Set-ApacheStart 'Automatic'
    Clear-State
    try {
        Remove-MadeFolder $RestoreDir
    } catch {
        Write-Note "$RestoreDir could not be deleted. The next restore tries it again."
    }
}

# Ends a restore that was interrupted by a power cut or a closed window.
function Resume-Restore([string]$State, [string]$OldName) {
    Write-Step 'Finishing an interrupted restore'
    if ($State -eq 'restored') {
        Start-ApacheService
        Complete-Restore
        Write-Done 'The backup was already back. The last step is now finished.'
        return
    }
    Undo-Restore $OldName
    Write-Done 'Your settings and photos are as they were before. You can start the restore again.'
}

# Replaces folders of the booth with those in $RestoreDir. The booth is closed only during this step.
function Switch-Folders([string[]]$Folders) {
    Write-Step 'Bringing the backup back. Do not switch off the PC'
    $oldName = Split-Path $BackupDir -Leaf
    try { Write-VolumeCache -DriveLetter C } catch { Write-Verbose "The disk cache was not written: $_" }
    try {
        New-Item -ItemType Directory -Force $BackupDir | Out-Null
        foreach ($folder in $Folders) { New-Item -ItemType Directory -Force "$BoothDir\$folder" | Out-Null }
        Set-State 'restore' $BackupDir
        Register-Repair
        # After a power cut, Apache must wait until the repair is finished.
        Set-ApacheStart 'Manual'
        Stop-Apache
        foreach ($folder in $Folders) {
            Move-Folder "$BoothDir\$folder" "$BackupDir\$folder"
            Move-Folder "$RestoreDir\$folder" "$BoothDir\$folder"
        }
        $problem = Get-ProgramProblem $BoothDir
        if (-not $problem) {
            Start-ApacheService
            $problem = Get-BoothProblem
        }
        if ($problem) {
            Stop-Setup $problem
        }
        Set-State 'restored' $BackupDir
    } catch {
        $reason = $_.Exception.Message
        Write-Note 'The booth does not work with this backup. Everything goes back to how it was...'
        try {
            Undo-Restore $oldName
            $problem = Get-BoothProblem
        } catch {
            Stop-Setup "$reason`n`nYour files could not be put back yet: $($_.Exception.Message)`nWait two minutes, or restart the PC. The booth then repairs itself."
        }
        if ($problem) {
            Stop-Setup "$reason`n`nYour files are back, but the booth does not answer: $problem"
        }
        Stop-Setup "$reason`n`nYour settings and photos are as they were before, and the booth works."
    }
    try {
        Complete-Restore
    } catch {
        Write-Note "The backup is back, but cleaning up is not finished: $($_.Exception.Message)`n         It is tried again by itself."
    }
}

# Copies the backup next to the booth first, so a slow or broken USB drive cannot leave half of it.
function Install-Backup($Backup, [string[]]$Folders) {
    Write-Step 'Copying the backup from the drive'
    Assert-CanSwitch
    Remove-MadeFolder $RestoreDir
    $size = 0
    foreach ($folder in $Folders) { $size += Get-FolderSize "$($Backup.Path)\$folder" }
    if ($size + 2GB -gt (Get-FreeSpace)) {
        Stop-Setup ("Drive C: has too little space. The backup needs {0:N1} GB. Make space and try again. Nothing was changed." -f (($size + 2GB) / 1GB))
    }
    Write-Host ("   {0:N0} MB. This can take some minutes..." -f ($size / 1MB))
    New-MadeFolder $RestoreDir
    foreach ($folder in $Folders) {
        Copy-Folder "$($Backup.Path)\$folder" "$RestoreDir\$folder"
        Assert-Copied "$($Backup.Path)\$folder" "$RestoreDir\$folder"
    }
    # Keeps the passwords in this folder private, even if the backup lost the file.
    if (Test-Path -LiteralPath "$BoothDir\config\.htaccess") {
        Copy-Item -LiteralPath "$BoothDir\config\.htaccess" "$RestoreDir\config\.htaccess" -Force
    }
    Write-Done 'All files were copied'
    Wait-BoothClosed
    Switch-Folders $Folders
}

# ---------------------------------------------------------------- Tasks

function Install-All {
    Resume-Update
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
    $isNew = $boothZip -and ($Force -or -not $boothZip.Build -or $boothZip.Build -ne $installedBuild)
    if ($isNew -and $installedBuild) {
        $installedVersion = Get-InstalledVersion
        if ((Compare-BoothVersion $boothZip.Version $installedVersion) -ne 1) {
            Write-Host "   Installed: $(Format-Version $installedVersion)`n   Found:     $(Format-Version $boothZip.Version), $($boothZip.Label)"
            $isNew = Confirm-Choice 'The version found is not newer. Install it anyway?'
        }
    }
    if ($isNew -and $installedBuild) {
        # Like an update, so that the old version comes back if the new one does not work
        if (-not (Test-Path -LiteralPath "$PhpDir\php.ini")) {
            Copy-WithBackup "$BoothDir\resources\windows\php.ini" "$PhpDir\php.ini"
        }
        Set-ApacheConfig
        Install-ApacheService
        Install-NewVersion $boothZip
    } elseif ($isNew) {
        Backup-Folders $OwnFolders
        Get-Service $ServiceName -ErrorAction SilentlyContinue | Stop-Service -Force -WarningAction SilentlyContinue
        Install-Booth $boothZip
    } else {
        Write-Skip 'The booth that is already installed'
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
    Resume-Update
    Write-Step 'Looking for a new version'
    if (-not (Test-Path -LiteralPath "$BoothDir\index.php") -or -not (Test-ApacheService)) {
        Stop-Setup 'The booth is not installed yet. Double-click setup-sulyaptala.cmd first.'
    }
    if ((Get-Shipped)['launchers'] -ne (Get-InstalledBuild)) {
        # The last update stopped after the switch.
        Update-Launchers
    }
    $zip = Select-Update
    if (-not $zip) {
        Write-Host "`nNothing was changed. You can close this window." -ForegroundColor Green
        return
    }

    Install-NewVersion $zip
    Update-Launchers
    Remove-Downloads
    Write-Host "`nThe update is finished. Your photos and settings are unchanged. Open Photo Booth and take a test strip." -ForegroundColor Green
    Write-Host "If something is wrong, double-click $ToolsDir\previous-booth.cmd to go back."
}

function Restore-PreviousVersion {
    Resume-Update
    Write-Step 'Going back to the previous version'
    if (-not (Test-Path -LiteralPath "$PreviousDir\index.php")) {
        Stop-Setup 'There is no previous version on this PC. Nothing was changed.'
    }
    $previous = Get-PackageVersion ([IO.File]::ReadAllText("$PreviousDir\package.json"))
    Write-Host "   Installed: $(Format-Version (Get-InstalledVersion))`n   Previous:  $(Format-Version $previous)"
    if (-not (Confirm-Choice 'Go back to the previous version? Photos and settings stay.')) {
        Write-Host "`nNothing was changed. You can close this window." -ForegroundColor Green
        return
    }

    Install-PreviousVersion
    Write-Host "`nThe previous version is back. Open Photo Booth and take a test strip." -ForegroundColor Green
    Write-Host 'Do the same again to return to the newer version.'
}

function Restore-Backup {
    Resume-Update
    Write-Step 'Bringing back a backup'
    if (-not (Test-Path -LiteralPath "$BoothDir\index.php") -or -not (Test-ApacheService)) {
        Stop-Setup 'The booth is not installed yet. Double-click setup-sulyaptala.cmd first, then start this again.'
    }
    $folders = $null
    $backup = Select-Backup
    if ($backup) {
        $installed = Get-InstalledVersion
        if ($installed -and (Compare-BoothVersion $backup.Version $installed) -eq 1) {
            Stop-Setup "This backup is from version $($backup.Version), but this booth has $installed. Double-click Update Booth first, then start this again. Nothing was changed."
        }
        if (-not $backup.IsComplete) {
            Write-Note 'This backup does not say if it is complete. That is normal if Backup Booth of version 1.5.0 or older made it.'
        }
        $folders = @(Select-Folders $backup)
    }
    if (-not $folders) {
        Write-Host "`nNothing was changed. You can close this window." -ForegroundColor Green
        return
    }

    $hasPhotos = $folders -contains 'data'
    $what = 'The settings, designs, and events'
    if ($hasPhotos) { $what = 'The settings, designs, events, photos, and counts' }
    Write-Host "`n   $what of this PC are replaced by those of:`n   $($backup.Path)`n`n   The ones from this PC are kept in:`n   $BackupDir"
    $waiting = @(Get-ChildItem -LiteralPath "$BoothDir\var\outbox" -Filter '*.json' -File -Recurse -ErrorAction SilentlyContinue).Count
    if ($hasPhotos -and $waiting) {
        Write-Note "$waiting strips or mails of this PC are not uploaded yet, and their photos would be missing. Better let the booth finish them first."
    }
    if (-not (Confirm-Choice 'Bring this backup back?')) {
        Write-Host "`nNothing was changed. You can close this window." -ForegroundColor Green
        return
    }

    Wait-BoothClosed
    Install-Backup $backup $folders
    Write-Host "`nThe backup is back. Open Photo Booth and take a test strip." -ForegroundColor Green
    Write-Host 'On another PC than before, also do this in Booth Setup:'
    Write-Host '  - Choose the camera, and print one strip with the dialog.'
    Write-Host '  - If you use QR Download: enter the keys again. They are never in a backup.'
    Write-Host '  - If you use Photo Cleanup: turn it on again.'
    if ($hasPhotos) {
        Write-Host "The photos from before are in $BackupDir. Delete this folder when you do not need them any more."
    }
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

# Windows cannot rename the booth while a program works inside its folder.
if ($Task -ne 'Launchers' -and "$PSScriptRoot\" -like "$BoothDir\*" -and (Test-Path -LiteralPath "$ToolsDir\previous-booth.cmd")) {
    Write-Host "Please use the files in $ToolsDir instead of these. Nothing was changed." -ForegroundColor Yellow
    if (-not $NoPause) { Wait-Enter 'Press Enter to close this window' }
    exit 0
}

if (-not (Test-Administrator)) {
    exit (Restart-AsAdministrator)
}

$exitCode = 0
$hasLog = $false
$lock = $null
# The updater that starts "Launchers" holds the lock.
if ($Task -ne 'Launchers') {
    $lock = Enter-Lock
}
if (-not $lock -and $Task -eq 'Repair') {
    exit 0
}
try {
    if ($Task -ne 'Launchers') {
        if (-not $lock) {
            Stop-Setup 'A setup or update is already running. Wait until it is finished, then try again.'
        }
    }
    Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
    New-Item -ItemType Directory -Force $ToolsDir | Out-Null
    # The updater that starts this task writes the log.
    if ($Task -ne 'Launchers') {
        try {
            Start-Transcript -Path "$ToolsDir\setup.log" -Append | Out-Null
            $hasLog = $true
        } catch {
            Write-Note 'No log file is written.'
        }
    }
    switch ($Task) {
        'Update' { Update-Booth }
        'Back' { Restore-PreviousVersion }
        'Restore' { Restore-Backup }
        'Repair' { Resume-Update }
        'Launchers' { Install-Launchers -KeepOwn }
        default { Install-All }
    }
} catch {
    $exitCode = 1
    Write-Host "`nSTOPPED: $($_.Exception.Message)" -ForegroundColor Red
    if ($_.Exception -isnot [System.OperationCanceledException]) {
        Write-Host "$($_.InvocationInfo.PositionMessage)" -ForegroundColor DarkGray
    }
    Write-Host "`nIt is safe to start this again after the problem is solved. Log: $ToolsDir\setup.log"
} finally {
    # Only holds the ZIP that was inside photobooth.zip and a copy of a shortcut
    if ($lock) { Remove-Item -LiteralPath "$ToolsDir\temp" -Recurse -Force -ErrorAction SilentlyContinue }
    if ($hasLog) { Stop-Transcript | Out-Null }
    if ($lock) { $lock.Dispose() }
}
if (-not $NoPause) {
    [void](Read-Host "`nPress Enter to close this window")
}
exit $exitCode
