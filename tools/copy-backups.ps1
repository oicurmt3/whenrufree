# Copies locked WhenRUFree backups from Google Drive for desktop to this laptop.
# Run once with -Register to schedule it at sign-in and every day.
param(
    [string]$Source = 'G:\My Drive\WhenRUFree backups',
    [string]$Target = 'C:\WhenRUFreeBackups',
    [int]$KeepDays = 14,
    [switch]$Register
)

if ($Register) {
    New-Item -ItemType Directory -Force -Path $Target | Out-Null
    $script = Join-Path $Target 'copy-backups.ps1'
    if ($PSCommandPath -ne $script) { Copy-Item $PSCommandPath $script -Force }
    $taskArgs = "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$script`" -Source `"$Source`" -Target `"$Target`" -KeepDays $KeepDays"
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument $taskArgs
    $user = "$env:USERDOMAIN\$env:USERNAME"
    $triggers = @((New-ScheduledTaskTrigger -AtLogOn -User $user), (New-ScheduledTaskTrigger -Daily -At 9am))
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
    Register-ScheduledTask -TaskName 'WhenRUFree backups' -Action $action -Trigger $triggers -Settings $settings -Force | Out-Null
    Write-Output 'Scheduled. Running once now.'
}

New-Item -ItemType Directory -Force -Path $Target | Out-Null
$cutoff = (Get-Date).ToUniversalTime().Date.AddDays(-($KeepDays - 1))

if (Test-Path $Source) {
    Get-ChildItem $Source -Filter 'db_*.sql.gz.enc' | Where-Object {
        $_.Name -match '^db_(\d{4}-\d{2}-\d{2})\.sql\.gz\.enc$' -and [datetime]$Matches[1] -ge $cutoff
    } | ForEach-Object {
        $dest = Join-Path $Target $_.Name
        if (-not (Test-Path $dest)) { Copy-Item $_.FullName $dest }
    }
    $config = Get-ChildItem $Source -Filter 'config_*.enc' | Sort-Object Name -Descending | Select-Object -First 1
    if ($config -and -not (Test-Path (Join-Path $Target $config.Name))) { Copy-Item $config.FullName $Target }
}

# The newest copy is always kept
Get-ChildItem $Target -Filter 'db_*.sql.gz.enc' | Sort-Object Name -Descending | Select-Object -Skip 1 | Where-Object {
    $_.Name -match '^db_(\d{4}-\d{2}-\d{2})\.sql\.gz\.enc$' -and [datetime]$Matches[1] -lt $cutoff
} | Remove-Item

$configs = @(Get-ChildItem $Target -Filter 'config_*.enc' | Sort-Object Name -Descending)
if ($configs.Count -gt 1) { $configs[1..($configs.Count - 1)] | Remove-Item }
