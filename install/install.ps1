# Installs rwp for the current user on Windows. Safe to run again.
# Uses the rwp folder this script sits in (its parent folder); it doesn't move anything.
#   1. checks Python 3.9+ and the OpenSSH client;
#   2. writes two launchers to %USERPROFILE%\.local\bin:
#        rwp.cmd  for cmd.exe and PowerShell,
#        rwp      for Git Bash (the shell Claude Code uses on Windows);
#   3. puts that folder on the user PATH (no admin rights needed);
#   4. adds (or refreshes) the rwp section in the instruction files of the AI agents
#      found here: Claude Code, Codex, Gemini CLI (see install\agent_section.py).
# Run:  powershell -NoProfile -ExecutionPolicy Bypass -File <rwp folder>\install\install.ps1 [-Agents claude,codex,gemini|all]
#   -Agents picks the agents explicitly, and creates their settings folder if needed.
# macOS/Linux: use install.sh next to this file.
# Keep this file ASCII: Windows PowerShell 5.1 reads BOM-less files in the ANSI code page.

param([string]$Agents = '')

$ErrorActionPreference = 'Stop'
$Dir = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$Bin = Join-Path $HOME '.local\bin'

function Say([string]$m) { Write-Output $m }
function Fail([string]$m) { [Console]::Error.WriteLine("install: $m"); exit 1 }

# Runs a program and returns its exit code and combined output, without PowerShell 5.1
# turning stderr lines into terminating errors.
function Invoke-Native([string]$exe, [string[]]$a) {
    $old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        $out = & $exe @a 2>&1 | ForEach-Object { "$_" }
        return @{ Code = $LASTEXITCODE; Out = (@($out) -join "`n").Trim() }
    } catch {
        return @{ Code = -1; Out = "$_" }
    } finally { $ErrorActionPreference = $old }
}

if (-not (Test-Path (Join-Path $Dir 'rwp')) -or -not (Test-Path (Join-Path $Dir 'install\agent_section.py'))) {
    Fail 'run this script from inside the rwp folder (install\install.ps1)'
}
if ($Dir -match '[%"]') { Fail "the rwp folder path must not contain % or double quotes: $Dir" }
$env:PYTHONUTF8 = '1'   # our Python calls print paths; keep them safe in any console code page

# --- 1. prerequisites ---------------------------------------------------------
# Prefer the py launcher, like rwp.cmd. "python" may be the Microsoft Store stub, which
# fails when run with arguments, so every candidate is actually run.
$Py = $null
foreach ($cand in @(@('py', '-3'), @('python'))) {
    $cmd = Get-Command $cand[0] -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if (-not $cmd) { continue }
    $pre = @($cand | Select-Object -Skip 1)
    $r = Invoke-Native $cmd.Source ($pre + @('-c', 'import sys; print(sys.version.split()[0]); sys.exit(0 if sys.version_info >= (3, 9) else 3)'))
    if ($r.Code -eq 0) { $Py = @{ Exe = $cmd.Source; Pre = $pre; Name = $cand[0]; Version = $r.Out }; break }
    if ($r.Code -eq 3) { Fail "Python $($r.Out) is too old; rwp needs 3.9 or newer. Install it from python.org." }
}
if (-not $Py) { Fail 'Python 3.9+ not found. Install it from python.org (keep "py launcher" checked), then run this again.' }
Say "ok: Python $($Py.Version) ($($Py.Name))"

# No double quotes inside -c code: PowerShell 5.1 drops them when it passes arguments on.
$r = Invoke-Native $Py.Exe ($Py.Pre + @('-c', "import sys; compile(open(sys.argv[1], encoding='utf-8').read(), sys.argv[1], 'exec')", (Join-Path $Dir 'rwp')))
if ($r.Code -ne 0) { Fail "the rwp client does not compile:`n$($r.Out)" }

$sftp = Get-Command sftp -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
if (-not $sftp) {
    Say 'warning: sftp not found; only ftp/ftps/local transports will work. Add the "OpenSSH Client" optional feature for sftp.'
} else {
    $v = (Invoke-Native 'ssh' @('-V')).Out
    if ($v -match 'OpenSSH[^\d]*(\d+)\.(\d+)') {
        $ver = [int]$Matches[1] * 100 + [int]$Matches[2]
        if ($ver -lt 804) { Say "warning: $v is older than 8.4; sftp password login won't work, use an SSH key." }
        else { Say "ok: $v" }
    }
}

# --- 2. launchers ----------------------------------------------------------------
New-Item -ItemType Directory -Force -Path $Bin | Out-Null

# cmd.exe reads a .cmd file in the OEM code page, so write it in that encoding and make
# sure the folder path survives the round trip (a name with letters the code page lacks won't).
$oem = [Text.Encoding]::GetEncoding([Globalization.CultureInfo]::CurrentCulture.TextInfo.OEMCodePage)
if ($oem.GetString($oem.GetBytes($Dir)) -ne $Dir) {
    Fail "cmd.exe can't read the folder name $Dir in code page $($oem.CodePage); move rwp to a folder with a plain name."
}
$client = Join-Path $Dir 'rwp'
$cmdText = @(
    '@echo off',
    "rem rwp launcher made by install\install.ps1; runs the client in $Dir",
    'where py >nul 2>nul',
    'if %errorlevel%==0 (',
    "    py -3 `"$client`" %*",
    ') else (',
    "    python `"$client`" %*",
    ')',
    'exit /b %errorlevel%'
) -join "`r`n"
[IO.File]::WriteAllBytes((Join-Path $Bin 'rwp.cmd'), $oem.GetBytes($cmdText + "`r`n"))

# Git Bash finds this extensionless script on PATH. It also converts arguments that look
# like /paths into C:/... paths for Windows programs, which would break remote paths such
# as "rwp site ls /public_html"; the two MSYS variables turn that off.
$posix = ($client -replace '\\', '/') -replace "'", "'\''"
$shText = @(
    '#!/bin/sh',
    "# rwp launcher for Git Bash, made by install/install.ps1; runs the client in $($Dir -replace '\\', '/')",
    "export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'",
    "if command -v py >/dev/null 2>&1; then exec py -3 '$posix' `"`$@`"; fi",
    "exec python '$posix' `"`$@`""
) -join "`n"
[IO.File]::WriteAllBytes((Join-Path $Bin 'rwp'), (New-Object Text.UTF8Encoding $false).GetBytes($shText + "`n"))
Say "ok: $Bin\rwp.cmd and $Bin\rwp -> $client"

# --- 3. PATH ---------------------------------------------------------------------
# Edit HKCU\Environment directly: [Environment]::SetEnvironmentVariable would rewrite the
# value as REG_SZ and freeze any %VARIABLES% the user has in it.
$key = [Microsoft.Win32.Registry]::CurrentUser.OpenSubKey('Environment', $true)
$cur = [string]$key.GetValue('Path', '', [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
$parts = @($cur -split ';' | Where-Object { $_ })
$norm = { param($p) [Environment]::ExpandEnvironmentVariables($p).TrimEnd('\') }
$want = & $norm $Bin
$PathChanged = $false
if (@($parts | Where-Object { (& $norm $_) -ieq $want }).Count -gt 0) {
    Say 'ok: %USERPROFILE%\.local\bin is already on the user PATH'
} else {
    $kind = if ($cur) { $key.GetValueKind('Path') } else { [Microsoft.Win32.RegistryValueKind]::ExpandString }
    $entry = if ($kind -eq [Microsoft.Win32.RegistryValueKind]::ExpandString) { '%USERPROFILE%\.local\bin' } else { $Bin }
    $key.SetValue('Path', (($parts + $entry) -join ';'), $kind)
    # Tell Explorer (and so newly started programs) that the environment changed.
    Add-Type -Namespace RwpInstall -Name Native -MemberDefinition @'
[DllImport("user32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
public static extern IntPtr SendMessageTimeout(IntPtr hWnd, uint msg, UIntPtr wParam, string lParam, uint flags, uint timeout, out UIntPtr result);
'@
    $res = [UIntPtr]::Zero
    [void][RwpInstall.Native]::SendMessageTimeout([IntPtr]0xffff, 0x1A, [UIntPtr]::Zero, 'Environment', 2, 5000, [ref]$res)
    $PathChanged = $true
    Say 'ok: added %USERPROFILE%\.local\bin to the user PATH'
}
$key.Close()

# --- 4. AI agents -------------------------------------------------------------------
$sectionArgs = @((Join-Path $Dir 'install\agent_section.py'), $Dir)
if ($Agents) { $sectionArgs += @('--agents', $Agents) }
$r = Invoke-Native $Py.Exe ($Py.Pre + $sectionArgs)
if ($r.Code -ne 0) { Fail "could not update the AI agents' instruction files:`n$($r.Out)" }
Say $r.Out

# --- done ----------------------------------------------------------------------------
$r = Invoke-Native (Join-Path $Bin 'rwp.cmd') @('site', 'list')
if ($r.Code -ne 0) { Fail "rwp was installed but does not run:`n$($r.Out)" }
Say ''
Say 'rwp is installed. "rwp guide" prints the rules for AI agents.'
if ($PathChanged) { Say 'PATH changed: restart VS Code (or open a new terminal) so "rwp" is found.' }
exit 0
