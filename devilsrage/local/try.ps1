# Runs the packaged mapper the way the desktop app does, and uses it: a pilot, a jump, a copy of a map.
param([Parameter(Mandatory)][string]$Folder)
$ErrorActionPreference = 'Stop'
$php = "$Folder\php\php.exe"
$data = Join-Path $env:RUNNER_TEMP 'mapper data'   # with a space, like many people's user folders
foreach ($d in 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views', 'storage\logs', 'storage\app') { New-Item -ItemType Directory -Force "$data\$d" | Out-Null }
$key = -join ((1..48) | ForEach-Object { '{0:x}' -f (Get-Random -Max 16) })
$web = 18390; $ws = 18391
$settings = @{
  APP_ENV = 'production'; APP_DEBUG = 'false'; APP_NAME = 'Devils Mapper'; APP_KEY = 'base64:' + [Convert]::ToBase64String((1..32 | ForEach-Object { [byte](Get-Random -Max 256) })); APP_URL = "http://127.0.0.1:$web"
  LOCAL_MAPPER = 'true'; LOCAL_MAPPER_KEY = $key; LOCAL_MAPPER_REVERB_PORT = "$ws"; CONTACT_EMAIL = 'none@example.com'
  DB_CONNECTION = 'sqlite'; DB_DATABASE = "$data\mapper.sqlite"; DB_BUSY_TIMEOUT = '10000'; DB_JOURNAL_MODE = 'wal'; DB_SYNCHRONOUS = 'normal'; DB_TRANSACTION_MODE = 'IMMEDIATE'
  CACHE_STORE = 'file'; QUEUE_CONNECTION = 'sync'; SESSION_DRIVER = 'file'; SESSION_COOKIE = 'dr_local_mapper'; BROADCAST_CONNECTION = 'reverb'; LOG_CHANNEL = 'single'; LOG_LEVEL = 'warning'; LARAVEL_STORAGE_PATH = "$data\storage"
  REVERB_APP_ID = 'local'; REVERB_APP_KEY = 'try'; REVERB_APP_SECRET = 'try'; REVERB_HOST = '127.0.0.1'; REVERB_PORT = "$ws"; REVERB_SCHEME = 'http'; REVERB_SERVER_HOST = '127.0.0.1'; REVERB_SERVER_PORT = "$ws"
}
foreach ($name in $settings.Keys) { Set-Item "env:$name" $settings[$name] }
$with = @('-c', "`"$Folder\php\php.ini`"", '-d', "`"extension_dir=$Folder\php\ext`"", '-d', "`"curl.cainfo=$Folder\php\cacert.pem`"", '-d', "`"openssl.cafile=$Folder\php\cacert.pem`"")

function Run([string[]]$what) {
  $p = Start-Process $php -ArgumentList ($with + $what) -WorkingDirectory "$Folder\app" -NoNewWindow -Wait -PassThru
  if ($p.ExitCode -ne 0) { Get-Content "$data\storage\logs\laravel.log" -Tail 20 -ErrorAction SilentlyContinue; throw "$($what -join ' ') failed: $($p.ExitCode)" }
}
$sw = [Diagnostics.Stopwatch]::StartNew()
Run @('artisan', 'local:prepare', "`"$Folder\start.sqlite`"")
Write-Output "prepared in $($sw.ElapsedMilliseconds) ms"
Run @('artisan', 'local:prepare', "`"$Folder\start.sqlite`"")
Run @('artisan', 'local:work', '--once')

$router = "$Folder\app\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"
$running = @(
  Start-Process $php -ArgumentList ($with + @('-S', "127.0.0.1:$web", '-t', '.', "`"$router`"")) -WorkingDirectory "$Folder\app\public" -WindowStyle Hidden -PassThru
  Start-Process $php -ArgumentList ($with + @('artisan', 'reverb:start')) -WorkingDirectory "$Folder\app" -WindowStyle Hidden -PassThru
)
try {
  $base = "http://127.0.0.1:$web"; $h = @{ 'X-Local-Key' = $key; Accept = 'application/json' }
  for ($i = 0; $i -lt 60; $i++) { try { Invoke-RestMethod "$base/local/state" -Headers $h | Out-Null; break } catch { Start-Sleep -Milliseconds 500 } }
  Write-Output "answers after $($sw.ElapsedMilliseconds) ms"
  Invoke-RestMethod "$base/local/pilots" -Method Post -Headers $h -ContentType 'application/json' -Body '{"pilots":[{"id":2112000001,"name":"Some Pilot"}],"main":2112000001}' | ConvertTo-Json -Compress
  $moved = Invoke-RestMethod "$base/local/report" -Method Post -Headers $h -ContentType 'application/json' -Body '{"locations":[{"id":2112000001,"system":"J145735"}],"open":["Some Pilot"]}'
  if ($moved.moved -ne 1) { throw 'the jump was not seen' }
  $page = Invoke-WebRequest "$base/local/enter?key=$key" -SessionVariable session
  if ($page.Content -notmatch 'maps/ShowMap' -and $page.Content -notmatch 'maps\\/ShowMap') { throw 'no map page' }
  if ($page.Content -notmatch 'Some Pilot') { throw 'the pilot is not on the page' }
  $asset = [regex]::Match($page.Content, '/build/assets/[^"]+\.js').Value
  if ((Invoke-WebRequest "$base$asset").StatusCode -ne 200) { throw 'no script' }
  $times = 1..10 | ForEach-Object { (Measure-Command { Invoke-RestMethod "$base/local/state" -Headers $h }).TotalMilliseconds }
  Write-Output ("::notice::a request takes {0:n0} ms, the map page {1:n0} ms" -f (($times | Sort-Object)[5]), (Measure-Command { Invoke-WebRequest $page.BaseResponse.RequestMessage.RequestUri -WebSession $session }).TotalMilliseconds)
  try { Invoke-WebRequest "$base/local/enter?key=wrong" | Out-Null; throw 'let a stranger in' } catch { if ($_.Exception.Response.StatusCode.value__ -ne 403) { throw } }
  $tcp = [Net.Sockets.TcpClient]::new('127.0.0.1', $ws); $tcp.Close()
  $bad = Get-Content "$data\storage\logs\laravel.log" -ErrorAction SilentlyContinue | Select-String -CaseSensitive '\.ERROR:|Failed to record'
  if ($bad) { $bad | Select-Object -First 5; throw 'errors in its log' }
} finally {
  $running | ForEach-Object { Stop-Process $_ -Force -ErrorAction SilentlyContinue }
  Get-Content "$data\storage\logs\laravel.log" -Tail 15 -ErrorAction SilentlyContinue | ForEach-Object { $_.Substring(0, [Math]::Min(600, $_.Length)) }
}
