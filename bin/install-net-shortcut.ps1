# Ikona „Hades" na ploche -> priehľadné okno so sieťou (electron/net.js).
#
#   powershell -NoProfile -ExecutionPolicy Bypass -File bin\install-net-shortcut.ps1 [-Remove]
#
# Zástupca spúšťa priamo electron.exe projektu s argumentom electron\net.js
# (GUI proces, žiadne okno konzoly). Token v ňom NIE JE a byť nesmie: net.js si
# HADES_UI_TOKEN prečíta z .env projektu sám, až pri spustení, v main procese.
# Keď server nebeží, net.js spustí Docker (docker compose up -d) a počká naň.

param([switch]$Remove)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$electron = Join-Path $root 'node_modules\electron\dist\electron.exe'
$icon = Join-Path $root 'electron\assets\hades-net.ico'
$link = Join-Path ([Environment]::GetFolderPath('Desktop')) 'Hades.lnk'

if ($Remove) {
    if (Test-Path $link) { Remove-Item $link; "Odstránené: $link" } else { "Nič na odstránenie: $link" }
    return
}

if (-not (Test-Path $electron)) { throw "Chýba $electron — spusti najprv 'npm ci' v $root." }
if (-not (Test-Path $icon)) { throw "Chýba $icon — vyrob ju: python electron\assets\build-net-icon.py" }

$sh = New-Object -ComObject WScript.Shell
$lnk = $sh.CreateShortcut($link)
$lnk.TargetPath = $electron
$lnk.Arguments = 'electron\net.js'
$lnk.WorkingDirectory = $root
$lnk.IconLocation = "$icon,0"
$lnk.Description = 'Hades — sieť poznatkov a živý stav'
$lnk.WindowStyle = 1
$lnk.Save()
"Vytvorené: $link"
