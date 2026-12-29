<#
.SYNOPSIS
    Changes the paper of the photo booth: strips with a cut, or whole 4x6 prints without one.

.DESCRIPTION
    Double-click "Switch Printer Paper" in the booth folder on the desktop to start this script.
    The HiTi is saved in Windows twice, with two names and two paper settings. This script makes one of them the
    default printer of the user who is signed in, and tells the booth. It never changes a printer or its settings.
    See docs/faq/windows-booth.md, "Whole 4x6 prints without a cut".

    Keep this file in plain ASCII and free of PowerShell 7 syntax. Windows PowerShell 5.1 runs it.
#>

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

$ToolsDir = 'C:\photobooth'
$BoothDir = 'C:\Apache24\htdocs'
# Names of the two printers in Windows, and the words that the booth knows
$Papers = @(
    @{ Id = 'strips'; Printer = 'HiTi Strips'; Text = 'Strips. The printer cuts each sheet into two strips.' }
    @{ Id = 'full'; Printer = 'HiTi Full 4x6'; Text = 'Whole 4x6 prints. The printer does not cut.' }
)
$ChromePolicy = 'HKLM:\SOFTWARE\Policies\Google\Chrome'
$ChromePolicyName = 'PrintPreviewUseSystemDefaultPrinter'

function Stop-Switch([string]$Text) {
    throw (New-Object System.OperationCanceledException $Text)
}

function Get-Printers { return @(Get-CimInstance Win32_Printer) }

function Set-DefaultPrinter($Printer) {
    $result = Invoke-CimMethod -InputObject $Printer -MethodName SetDefaultPrinter
    if ($result.ReturnValue -ne 0) {
        Stop-Switch "Windows did not change the printer (code $($result.ReturnValue)). Restart Windows, then try again."
    }
}

# Otherwise Windows makes the printer that was used last the default one.
function Disable-WindowsChoice {
    Set-ItemProperty -Path 'HKCU:\Software\Microsoft\Windows NT\CurrentVersion\Windows' -Name 'LegacyDefaultPrinterMode' -Value 1 -Type DWord
}

function Test-ChromePolicy {
    return (Get-ItemProperty -Path $ChromePolicy -Name $ChromePolicyName -ErrorAction SilentlyContinue).$ChromePolicyName -eq 1
}

# Without this, Chrome keeps printing on the printer that it used last. Only an administrator can set it, once.
function Enable-ChromePolicy {
    if (Test-ChromePolicy) {
        return
    }
    Write-Host "`nOnly this first time, Windows asks for permission to make changes. Click Yes."
    Write-Host 'It lets Chrome always print on the default printer of Windows.'
    try {
        Start-Process -FilePath 'reg.exe' -ArgumentList 'add "HKLM\SOFTWARE\Policies\Google\Chrome" /v PrintPreviewUseSystemDefaultPrinter /t REG_DWORD /d 1 /f' -Verb RunAs -Wait -WindowStyle Hidden
    } catch {
        Stop-Switch 'Windows did not give the permission. Start this again and click Yes.'
    }
    if (-not (Test-ChromePolicy)) {
        Stop-Switch 'Chrome could not be told to use the default printer. Start this again. If it stays, use an administrator account.'
    }
}

function Test-BoothOpen {
    $browsers = @(Get-CimInstance Win32_Process -Filter "Name='chrome.exe' OR Name='msedge.exe'")

    return [bool]@($browsers | Where-Object { $_.CommandLine -like "*$ToolsDir\chrome*" -or $_.CommandLine -like '*--kiosk http://localhost*' })
}

# Chrome only looks for the printer when it starts, and it saves its settings when it ends.
function Wait-BoothClosed {
    while (Test-BoothOpen) {
        [void](Read-Host "`nPhoto Booth or Booth Setup is still open. Let the guests finish, close it with Alt+F4, then press Enter")
        Start-Sleep -Seconds 2
    }
}

# Chrome remembers the paper of the last print with a dialog, and would use it for the other printer, too. Then it could
# cut a whole print. Without this part of its settings, Chrome takes the paper that is saved for each printer.
function Clear-PrintMemory([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) {
        return
    }
    $encoding = New-Object System.Text.UTF8Encoding $false
    $text = [IO.File]::ReadAllText($Path, $encoding)
    $pattern = '"print_preview_sticky_settings"\s*:\s*\{\s*"appState"\s*:\s*"(?:[^"\\]|\\.)*"\s*\}'
    $new = [regex]::Replace($text, $pattern, '"print_preview_sticky_settings":{}')
    if ($new -ne $text) {
        # The rename makes sure that a power cut never leaves half a file.
        [IO.File]::WriteAllText("$Path.new", $new, $encoding)
        Move-Item -LiteralPath "$Path.new" $Path -Force
    }
    if ($new -match '"print_preview_sticky_settings"\s*:\s*\{\s*"') {
        Stop-Switch 'The remembered paper of Chrome could not be cleared.'
    }
}

function Get-Paper {
    try {
        $id = (Get-Content -LiteralPath "$BoothDir\var\paper.json" -Raw | ConvertFrom-Json).paper
    } catch {
        return $null
    }

    return $Papers | Where-Object { $_.Id -eq $id }
}

function Save-Paper($Paper) {
    New-Item -ItemType Directory -Force "$BoothDir\var" | Out-Null
    $path = "$BoothDir\var\paper.json"
    [IO.File]::WriteAllText("$path.new", '{"paper":"' + $Paper.Id + '"}')
    Move-Item -LiteralPath "$path.new" $path -Force
}

function Select-Paper {
    Write-Host "`nWhich paper should the printer make now?`n"
    foreach ($number in 1..$Papers.Count) {
        Write-Host "   $number  $($Papers[$number - 1].Text)"
    }
    while ($true) {
        $answer = "$(Read-Host "`nEnter 1 or 2, or only press Enter to change nothing")".Trim()
        if ($answer -eq '') { return $null }
        if ($answer -in '1', '2') { return $Papers[[int]$answer - 1] }
    }
}

function Assert-Printers($Printers) {
    $missing = @($Papers | Where-Object { $_.Printer -notin $Printers.Name } | ForEach-Object { '"' + $_.Printer + '"' })
    if ($missing) {
        $names = ($Printers.Name | Sort-Object) -join ', '
        Stop-Switch ("This PC has no printer with the name $($missing -join ' and ').`n" +
            "It has: $names`n`n" +
            "The HiTi must be in Windows twice, once for each paper, with exactly the names ""HiTi Strips"" and ""HiTi Full 4x6"".`n" +
            'The guide shows how: Whole 4x6 prints without a cut. Nothing was changed.')
    }
}

function Switch-Paper {
    if (-not (Test-Path -LiteralPath "$BoothDir\index.php")) {
        Stop-Switch 'The booth is not installed on this PC.'
    }
    $printers = Get-Printers
    Assert-Printers $printers
    $current = Get-Paper
    if ($current) {
        Write-Host "Now: $($current.Text)"
    }
    $paper = Select-Paper
    if (-not $paper) {
        Write-Host "`nNothing was changed."
        return $false
    }

    Wait-BoothClosed
    Enable-ChromePolicy
    Clear-PrintMemory "$ToolsDir\chrome\Default\Preferences"
    Disable-WindowsChoice
    $before = $printers | Where-Object { $_.Default } | Select-Object -First 1
    Set-DefaultPrinter ($printers | Where-Object { $_.Name -eq $paper.Printer } | Select-Object -First 1)
    try {
        $now = Get-Printers | Where-Object { $_.Default } | Select-Object -First 1
        if ($now.Name -ne $paper.Printer) {
            Stop-Switch 'Windows still uses another printer. Restart Windows, then try again.'
        }
        Save-Paper $paper
    } catch {
        # The printer and what the booth knows about it must always be the same.
        if ($before) { Set-DefaultPrinter $before }
        throw
    }
    Write-Host "`nDone. $($paper.Text)" -ForegroundColor Green
    Write-Host 'Take one photo and print it before guests come, to see that the paper is right.'

    return $true
}

# ---------------------------------------------------------------- Start

# Loaded by a test
if ($MyInvocation.InvocationName -eq '.') {
    return
}

try {
    $isChanged = Switch-Paper
} catch {
    Write-Host "`nSTOPPED: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
if ($isChanged) {
    $answer = "$(Read-Host "`nOpen Photo Booth now? (Y = yes, N = no)")".Trim()
    if ($answer -match '^(y|yes)$') {
        Start-Process -FilePath "$ToolsDir\start-booth.cmd"
    }
} else {
    [void](Read-Host "`nPress Enter to close this window")
}
exit 0
