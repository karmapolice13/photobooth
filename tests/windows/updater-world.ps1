<#
Runs the real updater of resources/windows/setup-sulyaptala.ps1 on Linux in a small copy of the booth PC.
Only Windows itself is replaced: services, scheduled tasks, robocopy, php.exe, and curl.exe.
tests/js/windows-updater.test.cjs starts it. It needs PowerShell 7 and says nothing about a real Windows PC.
#>
param(
    [string]$Root,
    [ValidateSet('create', 'release', 'update', 'back', 'restore', 'repair', 'launchers', 'install', 'show', 'compare', 'lock', 'settings')][string]$Action,
    [string]$Version,
    [string]$Answers = '',
    [string]$Api = 'http://127.0.0.1:9/latest',
    [string]$Files = 'http://127.0.0.1:9/',
    [string]$Target,
    [string]$Broken = '',
    [string]$Zone = '',
    [string]$Locked = '',
    [long]$Free = 100GB,
    [int]$KillAt = 0,
    [int]$FailAt = 0,
    [switch]$NoIcons,
    [switch]$Trace,
    [switch]$Force
)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$World = @{}
foreach ($name in $PSBoundParameters.Keys) { $World[$name] = $PSBoundParameters[$name] }
$env:BOOTH_ROOT = $Root
$World.Repo = [IO.Path]::GetFullPath("$PSScriptRoot/../..")
$World.Self = $PSCommandPath
$World.Free = $Free
$World.KillAt = $KillAt
$World.FailAt = $FailAt
$World.Locked = $Locked
$World.Count = 0
$World.Answers = New-Object Collections.Queue
$World.Asked = 0
foreach ($answer in $Answers.Split(',')) { if ($answer) { $World.Answers.Enqueue($answer) } }

function Write-Text([string]$Path, [string]$Text) {
    [void][IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($Path))
    [IO.File]::WriteAllText($Path, $Text)
}

# Linux needs other paths. Nothing else in the script changes.
function Get-LinuxScript([string]$Build) {
    $text = [IO.File]::ReadAllText("$($World.Repo)/resources/windows/setup-sulyaptala.ps1")
    foreach ($name in 'Apache24', 'photobooth', 'php') { $text = $text.Replace("'C:\$name'", "`"`$env:BOOTH_ROOT/$name`"") }
    $text = [regex]::Replace($text, '"[^"\r\n]*"', {
            param($match)
            if ($match.Value -match '\$\w+\\|\)\\') { return $match.Value.Replace('\', '/') }
            return $match.Value
        })

    return "$text`r`n# build $Build`r`n"
}

# A small booth program with the files that the updater looks at
function New-Program([string]$Path, [string]$Number) {
    Write-Text "$Path/index.php" "page $Number"
    Write-Text "$Path/package.json" "{`"name`": `"photobooth`", `"version`": `"$Number`"}"
    Write-Text "$Path/lib/boot.php" 'boot'
    Write-Text "$Path/vendor/autoload.php" 'vendor'
    Write-Text "$Path/resources/js/core.js" "core $Number"
    Write-Text "$Path/resources/only-$Number.txt" $Number
    Write-Text "$Path/resources/windows/php.ini" "; settings $Number"
    Write-Text "$Path/config/.htaccess" 'deny'
    Write-Text "$Path/private/README.md" 'private'
    foreach ($name in 'start-booth.cmd', 'setup-booth.cmd', 'backup-booth.cmd', 'restore-booth.cmd', 'update-booth.cmd', 'previous-booth.cmd', 'switch-paper.cmd', 'switch-paper.ps1', 'setup-sulyaptala.cmd') {
        Write-Text "$Path/resources/windows/$name" "rem $name $Number"
    }
    Write-Text "$Path/resources/windows/setup-sulyaptala.ps1" (Get-LinuxScript $Number)
    if (-not $NoIcons) {
        foreach ($name in 'kiosk', 'setup', 'update', 'backup', 'restore', 'paper') { Write-Text "$Path/resources/windows/icons/booth-$name.ico" "$name $Number" }
    }
    Write-Text "$Path/HEAD" "commit of $Number"
}

switch ($Action) {
    'create' {
        # Like the versions before the icons
        $NoIcons = $true
        New-Program "$Root/Apache24/htdocs" $Version
        Write-Text "$Root/Apache24/htdocs/config/my.config.inc.php" 'my settings'
        Write-Text "$Root/Apache24/htdocs/private/logo.png" 'my logo'
        Write-Text "$Root/Apache24/htdocs/data/images/photo.jpg" 'guest photo'
        Write-Text "$Root/Apache24/htdocs/data/activity/2026-12.log" 'activity list'
        Write-Text "$Root/Apache24/htdocs/var/outbox/mail.json" 'unsent mail'
        Write-Text "$Root/Apache24/htdocs/resources/img/own-frame.png" 'own frame'
        Write-Text "$Root/php/php.ini" "; settings $Version"
        [void][IO.Directory]::CreateDirectory("$Root/photobooth")
        [void][IO.Directory]::CreateDirectory("$Root/Downloads")
        Copy-Item -Path "$Root/Apache24/htdocs/resources/windows/*" "$Root/photobooth" -Exclude 'php.ini'
        Write-Text "$Root/windows/apache" 'running'
        Write-Text "$Root/windows/start" 'Automatic'
        exit 0
    }
    'release' {
        $folder = "$Root/build-$([guid]::NewGuid())"
        New-Program $folder $Version
        if ($Broken) { Write-Text "$folder/$Broken" 'broken' }
        Add-Type -AssemblyName System.IO.Compression.FileSystem
        [void][IO.Directory]::CreateDirectory($Target)
        $file = "$Target/photobooth-$Version.zip"
        [IO.Compression.ZipFile]::CreateFromDirectory($folder, $file)
        Write-Text "$file.sha256" "$((Get-FileHash -LiteralPath $file).Hash.ToLower())  photobooth-$Version.zip`n"
        exit 0
    }
    'show' {
        $live = "$Root/Apache24/htdocs"
        $read = { param($path) if (Test-Path -LiteralPath $path) { [IO.File]::ReadAllText($path) } else { '' } }
        $number = { param($path) if ((& $read "$path/package.json") -match '"version": "([^"]+)') { $Matches[1] } else { '' } }
        [ordered]@{
            version  = & $number $live
            page     = & $read "$live/index.php"
            previous = & $number "$live-previous"
            isNew    = Test-Path -LiteralPath "$live-new"
            isCopy   = Test-Path -LiteralPath "$live-restore"
            isOld    = Test-Path -LiteralPath "$live-old"
            photo    = & $read "$live/data/images/photo.jpg"
            activity = & $read "$live/data/activity/2026-12.log"
            mail     = & $read "$live/var/outbox/mail.json"
            config   = & $read "$live/config/my.config.inc.php"
            logo     = & $read "$live/private/logo.png"
            frame    = & $read "$live/resources/img/own-frame.png"
            leftover = @(Get-ChildItem -LiteralPath "$live/resources" -Filter 'only-*' -ErrorAction SilentlyContinue | ForEach-Object Name)
            ini      = & $read "$Root/php/php.ini"
            launcher = & $read "$Root/photobooth/start-booth.cmd"
            updater  = ((& $read "$Root/photobooth/setup-sulyaptala.ps1") -split "`r`n")[-2]
            apache   = & $read "$Root/windows/apache"
            start    = & $read "$Root/windows/start"
            task     = Test-Path -LiteralPath "$Root/windows/task"
            state    = & $read "$Root/photobooth/update/state.txt"
            links    = @(Get-ChildItem -LiteralPath "$Root/windows" -Filter '*.lnk*' -Recurse | ForEach-Object {
                    $link = [IO.File]::ReadAllText($_.FullName) | ConvertFrom-Json
                    "$([IO.Path]::GetRelativePath("$Root/windows", $_.FullName)) > $($link.TargetPath.Replace("$Root/photobooth/", '')) > $($link.IconLocation.Replace("$Root/photobooth/", ''))"
                } | Sort-Object)
            icons    = @(Get-ChildItem -LiteralPath "$Root/photobooth/icons" -File -ErrorAction SilentlyContinue | ForEach-Object { [IO.File]::ReadAllText($_.FullName) } | Sort-Object)
            shell    = & $read "$Root/windows/icon-view"
            backups  = @(Get-ChildItem -LiteralPath "$Root/photobooth/backup" -Recurse -File -ErrorAction SilentlyContinue | ForEach-Object { "$($_.Name)=$([IO.File]::ReadAllText($_.FullName))" })
            files    = @(Get-ChildItem -LiteralPath "$Root/photobooth/update" -File -ErrorAction SilentlyContinue | ForEach-Object Name | Sort-Object)
        } | ConvertTo-Json
        exit 0
    }
}

# ---------------------------------------------------------------- Load the script without starting it

$script = "$Root/photobooth/setup-sulyaptala.ps1"
if ($Action -eq 'launchers') { $script = "$Root/Apache24/htdocs/resources/windows/setup-sulyaptala.ps1" }
# Without a kit, the owner starts the setup in C:\photobooth again.
if ($Action -eq 'install' -and (Test-Path -LiteralPath "$Root/kit")) { $script = "$Root/kit/resources/windows/setup-sulyaptala.ps1" }
if ($Action -in 'compare', 'settings') { Write-Text "$Root/setup.ps1" (Get-LinuxScript 'x'); $script = "$Root/setup.ps1" }
. $script -Task 'Update' -NoPause -Force:$Force -Downloads "$Root/Downloads" -Desktop "$Root/windows" -Startup "$Root/windows/startup"
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
$ReleaseApi = $Api
$ReleaseFiles = $Files

if ($Action -eq 'lock') {
    $first = Enter-Lock
    "$([bool]$first) $([bool](Enter-Lock))"
    $first.Dispose()
    "$([bool](Enter-Lock))"
    exit 0
}
if ($Action -eq 'compare') {
    foreach ($pair in $Answers.Split(',')) {
        $first, $second = $pair.Split('=')
        "$(Compare-BoothVersion $first $second)"
    }
    exit 0
}

if ($Action -eq 'settings') {
    Write-Text "$BoothDir/template/collage/community/1x4-02.json" 'layout'
    function Get-WindowsTimeZone { return $World.Zone }
    Set-BoothSettings
    exit 0
}

# ---------------------------------------------------------------- Instead of Windows

function Set-Windows([string]$Name, [string]$Value) { [IO.File]::WriteAllText("$Root/windows/$Name", $Value) }
function Start-Sleep { }
function Unblock-File { }
function Write-VolumeCache { }
function Update-IconView { Set-Windows 'icon-view' 'refreshed' }
function Get-BackupRoots { return @("$Root/usb") }
function Get-FreeSpace { return $World.Free }
function Test-ApacheService { return $true }
function Install-ApacheService { }
function Test-BoothOpen { return $false }
function Get-ApacheLog { return '' }
function Set-ApacheStart([string]$Type) { Set-Windows 'start' $Type }
function Start-ApacheService { Set-Windows 'apache' 'running' }
function Stop-Apache { Set-Windows 'apache' 'stopped' }
function Register-Repair { Set-Windows 'task' 'x' }
function Unregister-Repair { [IO.File]::Delete("$Root/windows/task") }
function Read-Host([string]$Text) {
    Write-Host $Text
    if ($World.Answers.Count -eq 0) { throw "No answer for: $Text" }
    return $World.Answers.Dequeue()
}
function New-Object {
    if ($args[0] -eq '-ComObject' -or $args[0] -eq '-ComObject:') {
        $shell = [pscustomobject]@{}
        $shell | Add-Member -MemberType ScriptMethod -Name CreateShortcut -Value {
            param($path)
            # The real one works with the code page of the PC.
            if ($path -match '[^\x20-\x7e]') { throw "Unable to save shortcut $path" }
            $link = [pscustomobject]@{ FullName = $path; TargetPath = ''; WorkingDirectory = ''; IconLocation = ',0' }
            if (Test-Path -LiteralPath $path) {
                $saved = [IO.File]::ReadAllText($path) | ConvertFrom-Json
                foreach ($name in 'TargetPath', 'WorkingDirectory', 'IconLocation') { $link.$name = $saved.$name }
            }
            $link | Add-Member -MemberType ScriptMethod -Name Save -Value {
                [IO.File]::WriteAllText($this.FullName, ($this | Select-Object TargetPath, WorkingDirectory, IconLocation | ConvertTo-Json))
            } -PassThru
        }
        return $shell
    }
    Microsoft.PowerShell.Utility\New-Object @args
}
function Invoke-Program([string]$Path, [string[]]$Arguments) {
    $answer = [pscustomobject]@{ ExitCode = 0; Text = '' }
    if ($Path -eq 'robocopy.exe') {
        [void][IO.Directory]::CreateDirectory($Arguments[1])
        Microsoft.PowerShell.Management\Get-ChildItem -LiteralPath $Arguments[0] -Force |
            ForEach-Object { Microsoft.PowerShell.Management\Copy-Item -LiteralPath $_.FullName $Arguments[1] -Recurse -Force }
        $answer.ExitCode = 1
    } elseif ($Path -like '*php.exe') {
        if ($Arguments -contains 'echo PHP_VERSION;') { return [pscustomobject]@{ ExitCode = 0; Text = '8.4.29' } }
        $folder = $Arguments[-1]
        $isReady = (Test-Path -LiteralPath "$folder/config/my.config.inc.php") -and -not (Test-Path -LiteralPath "$folder/cannot-read-settings")
        $answer.Text = if ($isReady) { 'BOOTH-OK' } else { 'invalid settings' }
    } elseif ($Path -like '*powershell.exe') {
        $text = & "$PSHOME/pwsh" -NoProfile -File $World.Self -Root $Root -Action launchers 2>&1
        $answer = [pscustomobject]@{ ExitCode = $LASTEXITCODE; Text = $text -join "`n" }
    } else {
        throw "Unexpected program $Path"
    }

    return $answer
}
function Get-BoothProblem {
    if ([IO.File]::ReadAllText("$Root/windows/apache") -ne 'running') { return 'The web server is off' }
    foreach ($name in 'index.php', 'vendor/autoload.php', 'config/my.config.inc.php', 'data/images/photo.jpg') {
        if (-not (Test-Path -LiteralPath "$BoothDir/$name")) { return "$name is missing" }
    }
    if (Test-Path -LiteralPath "$BoothDir/shows-an-error") { return 'The page shows an error' }

    return ''
}

# Every step that changes something counts. The program can end or fail right before each of them.
function Invoke-Point([string]$Name, [object[]]$Arguments) {
    $World.Count++
    if ($World.Trace) { Write-Host "POINT $($World.Count) $Name $Arguments" }
    if ($World.Count -eq $World.KillAt) { [Environment]::Exit(99) }
    if ($World.Count -eq $World.FailAt) { throw "Injected error at $Name" }
    if ($Name -eq 'Move-Folder' -and $World.Locked -and $Arguments[0] -eq "$Root/Apache24/$($World.Locked)") {
        throw 'Access to the path is denied.'
    }
}
foreach ($name in 'Move-Folder', 'Set-State', 'Register-Repair', 'Unregister-Repair', 'Set-ApacheStart', 'Stop-Apache', 'Start-ApacheService',
    'Clear-State', 'Set-Shipped', 'Remove-MadeFolder', 'New-MadeFolder', 'Expand-Zip', 'Copy-Folder', 'Copy-AddedFiles', 'Get-BoothProblem', 'Save-WebFile') {
    $World["real $name"] = (Get-Item "function:$name").ScriptBlock
    Set-Item "function:$name" ([scriptblock]::Create("Invoke-Point '$name' `$args; & `$World['real $name'] @args"))
}
foreach ($name in 'Copy-Item', 'Move-Item', 'Remove-Item') {
    Set-Item "function:$name" ([scriptblock]::Create("if (`$MyInvocation.ExpectingInput) { `$input | Microsoft.PowerShell.Management\$name @args } else { Invoke-Point '$name' `$args; Microsoft.PowerShell.Management\$name @args }"))
}

try {
    switch ($Action) {
        'update' { Update-Booth }
        'back' { Restore-PreviousVersion }
        'restore' { Restore-Backup }
        'repair' { Resume-Update }
        'launchers' { Install-Launchers -KeepOwn }
        'install' {
            foreach ($name in 'Test-Port80', 'Find-ApacheZip', 'Find-PhpZip', 'Set-ApacheConfig', 'Set-BoothSettings', 'Set-PowerSettings', 'Show-Checklist') {
                Set-Item "function:$name" { }
            }
            function Get-InstalledVcVersion { return [version]'14.51' }
            function Start-Apache { Start-ApacheService }
            function Test-Booth { if (Get-BoothProblem) { Stop-Setup 'The booth does not answer' } }
            Write-Text $HttpdExe 'x'
            Write-Text $HttpdConf 'x'
            Write-Text "$PhpDir/php8apache2_4.dll" 'x'
            Install-All
        }
    }
} catch {
    Write-Host "STOPPED: $($_.Exception.Message)"
    if ($_.Exception -isnot [OperationCanceledException]) { Write-Host "UNEXPECTED $($_.ScriptStackTrace)" }
    exit 1
}
Write-Host "POINTS $($World.Count)"
exit 0
