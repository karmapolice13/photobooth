<#
    Runs switch-paper.ps1 on Linux, with replacements for Windows itself. tests/js/windows-paper.test.cjs starts it.
    Answers are given one after the other. The last line of the output is the state of the PC as JSON.
#>
param([string]$Root, [string]$Answers = '', [string]$Printers = 'PDF,HiTi Strips,HiTi Full 4x6', [string]$Default = 'PDF', [switch]$NoAdmin, [switch]$NoPrinterChange, [int]$OpenFor = 0)

$ErrorActionPreference = 'Stop'
$script = [IO.File]::ReadAllText("$PSScriptRoot/../../resources/windows/switch-paper.ps1")
$script = [regex]::Replace($script, '(?<=\$(?:BoothDir|ToolsDir))(?:\\[\w.]+)+', { param($match) $match.Value.Replace('\', '/') })
$script = $script.Replace('C:\photobooth', "$Root/photobooth").Replace('C:\Apache24\htdocs', "$Root/htdocs")
[IO.File]::WriteAllText("$Root/switch-paper.ps1", $script)
. "$Root/switch-paper.ps1"

$names = $Printers
$world = @{ default = $Default; policy = $false; isOwnChoice = $false; open = $OpenFor; asked = @(); order = @() }
$queue = [Collections.Queue]::new(@($Answers -split ','))

function Read-Host([string]$Text) {
    $world.asked += $Text.Trim()
    if ($queue.Count -eq 0) { throw 'No answer is left.' }

    return $queue.Dequeue()
}
function Start-Sleep { }
function Get-CimInstance([string]$Class, [string]$Filter) {
    if ($Class -eq 'Win32_Process') {
        $world.open -= 1
        if ($world.open -ge 0) { return [pscustomobject]@{ CommandLine = "chrome.exe --user-data-dir=`"$ToolsDir/chrome`"" } }

        return
    }
    foreach ($one in $names -split ',') { [pscustomobject]@{ Name = $one; Default = $one -eq $world.default } }
}
function Invoke-CimMethod($InputObject, [string]$MethodName) {
    if (-not $NoPrinterChange) { $world.default = $InputObject.Name }
    $world.order += "printer $($InputObject.Name)"

    return @{ ReturnValue = 0 }
}
function Set-ItemProperty { $world.isOwnChoice = $true }
function Test-ChromePolicy { return $world.policy }
function Start-Process([string]$FilePath, $ArgumentList, $Verb, [switch]$Wait, $WindowStyle) {
    if ($NoAdmin) { throw 'canceled' }
    if ($Verb -eq 'RunAs' -and $ArgumentList -match '/v PrintPreviewUseSystemDefaultPrinter /t REG_DWORD /d 1') { $world.policy = $true }
}

try {
    $world.isChanged = Switch-Paper
} catch {
    $world.error = $_.Exception.Message
}
Write-Output ($world | ConvertTo-Json -Compress)
