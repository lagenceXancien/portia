#requires -Version 5.1

[CmdletBinding()]
param(
    [string] $ApacheExecutable = '',
    [ValidateRange(1024, 65535)]
    [int] $Port = 8443,
    [switch] $ValidateOnly,
    [switch] $SelfTest
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# Windows PowerShell 5.1 ne charge pas toujours System.Security avant la
# premiere utilisation de ProtectedData. Le charger explicitement garantit
# que le chiffrement DPAPI fonctionne dans le meme moteur que XAMPP.
Add-Type -AssemblyName System.Security

$script:ManagedVariables = @(
    'PINECONE_API_KEY',
    'PINECONE_API_VERSION',
    'PINECONE_REGION',
    'PINECONE_GLOBAL_ENABLED',
    'PINECONE_REFERENCE_KEY',
    'PINECONE_MIN_SCORE'
)

function Write-Stage {
    param([Parameter(Mandatory = $true)][string] $Message)

    Write-Host ''
    Write-Host ("== {0}" -f $Message) -ForegroundColor Cyan
}

function ConvertTo-ApachePath {
    param([Parameter(Mandatory = $true)][string] $Path)

    return [IO.Path]::GetFullPath($Path).Replace('\', '/')
}

function Resolve-ApacheExecutable {
    param([string] $RequestedPath)

    if ($RequestedPath -ne '') {
        return (Resolve-Path -LiteralPath $RequestedPath -ErrorAction Stop).Path
    }

    $runningPath = Get-Process -Name 'httpd' -ErrorAction SilentlyContinue |
        Where-Object { $_.Path } |
        Select-Object -ExpandProperty Path -Unique |
        Select-Object -First 1

    if ($runningPath) {
        return $runningPath
    }

    $xamppPath = 'C:\xampp\apache\bin\httpd.exe'
    if (Test-Path -LiteralPath $xamppPath -PathType Leaf) {
        return $xamppPath
    }

    throw 'Apache/XAMPP est introuvable. Relancez avec -ApacheExecutable "C:\chemin\vers\httpd.exe".'
}

function Test-LocalPortAvailable {
    param([Parameter(Mandatory = $true)][int] $LocalPort)

    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, $LocalPort)
    try {
        $listener.Start()
    } catch {
        throw ("Le port local {0} est deja utilise. Fermez le programme concerne ou relancez avec -Port 8444." -f $LocalPort)
    } finally {
        $listener.Stop()
    }
}

function New-IsolatedApacheConfiguration {
    param(
        [Parameter(Mandatory = $true)][string] $Executable,
        [Parameter(Mandatory = $true)][string] $ProjectRoot,
        [Parameter(Mandatory = $true)][string] $RuntimeDirectory,
        [Parameter(Mandatory = $true)][int] $LocalPort
    )

    $binDirectory = Split-Path -Parent $Executable
    $serverRoot = Split-Path -Parent $binDirectory
    $sourceConfiguration = Join-Path $serverRoot 'conf\httpd.conf'
    $certificate = Join-Path $serverRoot 'conf\ssl.crt\avatawork.localhost.crt'
    $certificateKey = Join-Path $serverRoot 'conf\ssl.key\avatawork.localhost.key'

    foreach ($requiredPath in @($sourceConfiguration, $certificate, $certificateKey)) {
        if (-not (Test-Path -LiteralPath $requiredPath -PathType Leaf)) {
            throw ("Fichier Apache local introuvable : {0}" -f $requiredPath)
        }
    }

    New-Item -ItemType Directory -Path $RuntimeDirectory -Force | Out-Null
    # Apache on this XAMPP build only accepts a -f configuration below its
    # ServerRoot. The generated configuration contains no secret and keeps all
    # runtime data (PID and logs) in the project-local smoke directory.
    $configurationPath = Join-Path $serverRoot 'conf\httpd-pinecone-smoke.conf'
    $content = [IO.File]::ReadAllText($sourceConfiguration)

    $listenPattern = '(?m)^\s*Listen\s+80\s*$'
    if (-not [Regex]::IsMatch($content, $listenPattern)) {
        throw 'La directive Listen 80 attendue est absente de la configuration XAMPP.'
    }

    $content = [Regex]::Replace($content, $listenPattern, ("Listen 127.0.0.1:{0}" -f $LocalPort), 1)
    $content = [Regex]::Replace(
        $content,
        '(?m)^\s*ServerName\s+localhost:80\s*$',
        ("ServerName avatawork.localhost:{0}" -f $LocalPort),
        1
    )

    # Retirer les surfaces et ports XAMPP partages. Le processus de smoke ne
    # sert que le document root public d'Avatawork et ne charge aucun phpinfo.
    $excludedIncludes = '(?mi)^\s*Include\s+"?conf/extra/(?:httpd-(?:vhosts|info|userdir|xampp|ssl|ajp|proxy)|proxy-html)\.conf"?\s*$'
    $content = [Regex]::Replace($content, $excludedIncludes, '# Disabled in isolated Pinecone smoke instance')

    $runtimeApachePath = ConvertTo-ApachePath $RuntimeDirectory
    $publicPath = ConvertTo-ApachePath (Join-Path $ProjectRoot 'public')
    $serverRootApachePath = ConvertTo-ApachePath $serverRoot
    $certificateApachePath = ConvertTo-ApachePath $certificate
    $certificateKeyApachePath = ConvertTo-ApachePath $certificateKey
    $phpRoot = ConvertTo-ApachePath (Join-Path (Split-Path -Parent $serverRoot) 'php')

    $isolatedConfiguration = @"

# --- Avatawork isolated Pinecone smoke instance ---
PidFile "$runtimeApachePath/httpd.pid"
ErrorLog "$runtimeApachePath/error.log"
SSLSessionCache "shmcb:$runtimeApachePath/ssl_scache(512000)"
SSLSessionCacheTimeout 300

<IfModule env_module>
    SetEnv MIBDIRS "$phpRoot/extras/mibs"
    SetEnv MYSQL_HOME "C:/xampp/mysql/bin"
    SetEnv OPENSSL_CONF "$serverRootApachePath/bin/openssl.cnf"
    SetEnv PHP_PEAR_SYSCONF_DIR "$phpRoot"
    SetEnv PHPRC "$phpRoot"
    SetEnv TMP "C:/xampp/tmp"
</IfModule>

LoadFile "$phpRoot/php8ts.dll"
LoadFile "$phpRoot/libpq.dll"
LoadFile "$phpRoot/libsqlite3.dll"
LoadModule php_module "$phpRoot/php8apache2_4.dll"

<FilesMatch "\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
<IfModule php_module>
    PHPINIDir "$phpRoot"
</IfModule>

<VirtualHost 127.0.0.1:$LocalPort>
    ServerName avatawork.localhost
    # avatawork.localhost est l'URL locale de reference et correspond au
    # certificat de developpement. lvh.me reste uniquement un alias local
    # de compatibilite, jamais l'URL affichee a l'utilisateur.
    ServerAlias avatawork.lvh.me avatawork.test avatawork.localtest.me
    DocumentRoot "$publicPath"
    ErrorLog "$runtimeApachePath/avatawork-error.log"
    CustomLog "$runtimeApachePath/avatawork-access.log" combined

    SSLEngine on
    SSLCertificateFile "$certificateApachePath"
    SSLCertificateKeyFile "$certificateKeyApachePath"
    SSLProtocol all -SSLv2 -SSLv3 -TLSv1 -TLSv1.1

    <Directory "$publicPath">
        AllowOverride All
        Options -Indexes +FollowSymLinks
        Require all granted
    </Directory>

    <LocationMatch "^/(?:cgi-bin|dashboard|phpmyadmin|server-info|server-status)(?:/|$)">
        Require all denied
    </LocationMatch>
</VirtualHost>
# --- End Avatawork isolated Pinecone smoke instance ---
"@

    [IO.File]::WriteAllText(
        $configurationPath,
        $content + $isolatedConfiguration,
        [Text.UTF8Encoding]::new($false)
    )

    return $configurationPath
}

function Test-ApacheConfiguration {
    param(
        [Parameter(Mandatory = $true)][string] $Executable,
        [Parameter(Mandatory = $true)][string] $ConfigurationPath
    )

    $apacheConfigurationPath = ConvertTo-ApachePath $ConfigurationPath
    $serverRoot = ConvertTo-ApachePath (Split-Path -Parent (Split-Path -Parent $Executable))
    & $Executable -d $serverRoot -t -f $apacheConfigurationPath
    if ($LASTEXITCODE -ne 0) {
        throw 'La configuration Apache isolee est invalide. L''Apache principal est reste intact.'
    }
}

function Wait-LocalPort {
    param(
        [Parameter(Mandatory = $true)][int] $LocalPort,
        [int] $TimeoutSeconds = 20
    )

    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    do {
        $client = [Net.Sockets.TcpClient]::new()
        try {
            $connection = $client.ConnectAsync('127.0.0.1', $LocalPort)
            if ($connection.Wait(250) -and $client.Connected) {
                return
            }
        } catch {
            # Le processus peut etre encore en phase d'initialisation.
        } finally {
            $client.Dispose()
        }
    } while ((Get-Date) -lt $deadline)

    throw ("L'instance Apache isolee n'ecoute pas sur le port {0}." -f $LocalPort)
}

function Get-LocalHttpsStatus {
    param(
        [Parameter(Mandatory = $true)][int] $LocalPort,
        [Parameter(Mandatory = $true)][string] $Path
    )

    # The smoke server deliberately uses the local development certificate.
    # curl is scoped to this loopback probe only; it never changes the trust
    # policy of PowerShell, Apache, the browser, or outbound Pinecone calls.
    $url = "https://avatawork.localhost:$LocalPort$Path"
    $status = & curl.exe `
        '--insecure' '--silent' '--show-error' '--max-time' '10' `
        '--resolve' ("avatawork.localhost:{0}:127.0.0.1" -f $LocalPort) `
        '--output' 'NUL' '--write-out' '%{http_code}' $url
    if ($LASTEXITCODE -ne 0 -or $status -notmatch '^\d{3}$') {
        throw ("Le controle HTTPS local a echoue pour {0}." -f $Path)
    }

    return [int]$status
}

function Start-IsolatedApache {
    param(
        [Parameter(Mandatory = $true)][string] $Executable,
        [Parameter(Mandatory = $true)][string] $ConfigurationPath,
        [Parameter(Mandatory = $true)][int] $LocalPort,
        [Parameter(Mandatory = $true)][string] $StatePath
    )

    $existingProcessIds = @(Get-Process -Name 'httpd' -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Id)
    $apacheConfigurationPath = ConvertTo-ApachePath $ConfigurationPath
    $serverRoot = ConvertTo-ApachePath (Split-Path -Parent (Split-Path -Parent $Executable))
    # A splat avoids PowerShell line-continuation ambiguity: a backtick before
    # a comment ends the command and turns -ArgumentList into a new command.
    $startArguments = @{
        FilePath = $Executable
        ArgumentList = @('-d', $serverRoot, '-f', $apacheConfigurationPath, '-D', 'FOREGROUND')
        WorkingDirectory = Split-Path -Parent $Executable
        WindowStyle = 'Hidden'
        PassThru = $true
    }
    $process = Start-Process @startArguments

    Wait-LocalPort -LocalPort $LocalPort
    $launchedProcesses = @(
        Get-Process -Name 'httpd' -ErrorAction SilentlyContinue |
            Where-Object {
                $_.Id -notin $existingProcessIds -and
                $_.Path -eq $Executable -and
                $_.StartTime -ge $process.StartTime.AddSeconds(-2)
            }
    )
    if ($launchedProcesses.Count -eq 0 -or $process.Id -notin $launchedProcesses.Id) {
        throw 'Les processus de l instance Apache isolee n ont pas pu etre identifies de maniere sure.'
    }

    $state = [ordered]@{
        executable = [IO.Path]::GetFullPath($Executable)
        started_at_utc = $process.StartTime.ToUniversalTime().ToString('O')
        process_ids = @($launchedProcesses | Select-Object -ExpandProperty Id)
    }
    [IO.File]::WriteAllText(
        $StatePath,
        ($state | ConvertTo-Json -Depth 3),
        [Text.UTF8Encoding]::new($false)
    )

    return [pscustomobject] $state
}

function Stop-IsolatedApache {
    param(
        [Parameter(Mandatory = $true)][string] $Executable,
        [Parameter(Mandatory = $true)][psobject] $Instance,
        [Parameter(Mandatory = $true)][string] $StatePath
    )

    $startedAt = [DateTime]::Parse(
        [string] $Instance.started_at_utc,
        [Globalization.CultureInfo]::InvariantCulture,
        [Globalization.DateTimeStyles]::RoundtripKind
    ).ToLocalTime()
    $processesToStop = @()

    foreach ($processId in @($Instance.process_ids)) {
        $candidate = Get-Process -Id ([int] $processId) -ErrorAction SilentlyContinue
        if ($null -eq $candidate) {
            continue
        }

        if (
            $candidate.ProcessName -ne 'httpd' -or
            $candidate.Path -ne $Executable -or
            $candidate.StartTime -lt $startedAt.AddSeconds(-2)
        ) {
            throw 'Un PID de l instance isolee appartient maintenant a un autre processus. Aucun arret force n a ete tente.'
        }

        $processesToStop += $candidate
    }

    if ($processesToStop.Count -gt 0) {
        # XAMPP lance cette instance en mode console et -k shutdown ne cible
        # que les services Windows. Les PID ont donc ete captures au lancement
        # puis revalides (nom, executable et horodatage) avant cet arret cible.
        Stop-Process -Id @($processesToStop | Select-Object -ExpandProperty Id) -Force
    }

    foreach ($process in $processesToStop) {
        if (-not $process.WaitForExit(15000)) {
            throw 'Un processus de l instance Apache isolee ne s est pas arrete dans le delai attendu.'
        }
    }

    Remove-Item -LiteralPath $StatePath -Force -ErrorAction SilentlyContinue
}

function Start-ManagedRagWorker {
    param(
        [Parameter(Mandatory = $true)][string] $ProjectRoot,
        [Parameter(Mandatory = $true)][string] $RuntimeDirectory,
        [Parameter(Mandatory = $true)][string] $ApiKey,
        [Parameter(Mandatory = $true)][string] $ReferenceKey,
        [Parameter(Mandatory = $true)][string] $StatePath
    )

    $php = (Get-Command php -ErrorAction Stop).Source
    $outputPath = Join-Path $RuntimeDirectory 'rag-worker.log'
    $errorPath = Join-Path $RuntimeDirectory 'rag-worker-error.log'
    [IO.File]::WriteAllText($outputPath, '', [Text.UTF8Encoding]::new($false))
    [IO.File]::WriteAllText($errorPath, '', [Text.UTF8Encoding]::new($false))

    # Start-Process can inherit a stale environment in Windows PowerShell.
    # Build the child process explicitly: its credentials exist only in the
    # child environment block and never in a file nor on the command line.
    $startInfo = [System.Diagnostics.ProcessStartInfo]::new()
    $startInfo.FileName = $php
    $startInfo.Arguments = 'bin\\console app:rag:reconcile --watch --interval=5'
    $startInfo.WorkingDirectory = $ProjectRoot
    $startInfo.UseShellExecute = $false
    $startInfo.CreateNoWindow = $true
    $startInfo.RedirectStandardOutput = $true
    $startInfo.RedirectStandardError = $true
    $startInfo.EnvironmentVariables['PINECONE_API_KEY'] = $ApiKey
    $startInfo.EnvironmentVariables['PINECONE_REFERENCE_KEY'] = $ReferenceKey
    $startInfo.EnvironmentVariables['PINECONE_API_VERSION'] = '2026-04'
    $startInfo.EnvironmentVariables['PINECONE_REGION'] = 'eu'
    $startInfo.EnvironmentVariables['PINECONE_GLOBAL_ENABLED'] = 'true'
    $startInfo.EnvironmentVariables['PINECONE_MIN_SCORE'] = '0'

    $process = [System.Diagnostics.Process]::new()
    $process.StartInfo = $startInfo
    $outputAction = {
        param($sender, $eventArgs)
        if ($null -ne $eventArgs.Data) {
            [IO.File]::AppendAllText(
                $outputPath,
                $eventArgs.Data + [Environment]::NewLine,
                [Text.UTF8Encoding]::new($false)
            )
        }
    }.GetNewClosure()
    $errorAction = {
        param($sender, $eventArgs)
        if ($null -ne $eventArgs.Data) {
            [IO.File]::AppendAllText(
                $errorPath,
                $eventArgs.Data + [Environment]::NewLine,
                [Text.UTF8Encoding]::new($false)
            )
        }
    }.GetNewClosure()
    $outputHandler = [Diagnostics.DataReceivedEventHandler] $outputAction
    $errorHandler = [Diagnostics.DataReceivedEventHandler] $errorAction
    $process.add_OutputDataReceived($outputHandler)
    $process.add_ErrorDataReceived($errorHandler)

    if (-not $process.Start()) {
        throw 'Le traitement local des operations Pinecone n a pas pu demarrer.'
    }
    $process.BeginOutputReadLine()
    $process.BeginErrorReadLine()

    Start-Sleep -Milliseconds 300
    if ($process.HasExited) {
        throw 'Le traitement local des operations Pinecone n a pas pu demarrer.'
    }

    try {
        $state = [IO.File]::ReadAllText($StatePath) | ConvertFrom-Json
        $workerState = [ordered]@{
            executable = [IO.Path]::GetFullPath($php)
            started_at_utc = $process.StartTime.ToUniversalTime().ToString('O')
            process_id = $process.Id
        }
        $state | Add-Member -NotePropertyName rag_worker -NotePropertyValue ([pscustomobject] $workerState) -Force
        [IO.File]::WriteAllText(
            $StatePath,
            ($state | ConvertTo-Json -Depth 4),
            [Text.UTF8Encoding]::new($false)
        )
    } catch {
        Stop-Process -Id $process.Id -Force -ErrorAction SilentlyContinue
        throw 'L etat du worker Pinecone n a pas pu etre enregistre de maniere sure.'
    }

    $process | Add-Member -NotePropertyName ManagedOutputHandler -NotePropertyValue $outputHandler
    $process | Add-Member -NotePropertyName ManagedErrorHandler -NotePropertyValue $errorHandler

    return $process
}

function Stop-ManagedRagWorker {
    param([Parameter(Mandatory = $true)][Diagnostics.Process] $Process)

    $candidate = Get-Process -Id $Process.Id -ErrorAction SilentlyContinue
    if ($null -eq $candidate) {
        return
    }
    if ($candidate.ProcessName -notmatch '^php') {
        throw 'Le processus de reconciliation ne correspond plus au processus PHP attendu.'
    }
    Stop-Process -Id $candidate.Id -Force
    if (-not $candidate.WaitForExit(15000)) {
        throw 'Le traitement local des operations Pinecone ne s est pas arrete dans le delai attendu.'
    }
}

function Set-ManagedEnvironment {
    param(
        [AllowNull()][string] $ApiKey,
        [AllowNull()][string] $ReferenceKey,
        [bool] $Enabled
    )

    if ($null -eq $ApiKey) {
        Remove-Item Env:PINECONE_API_KEY -ErrorAction SilentlyContinue
    } else {
        $env:PINECONE_API_KEY = $ApiKey
    }

    if ($null -eq $ReferenceKey) {
        Remove-Item Env:PINECONE_REFERENCE_KEY -ErrorAction SilentlyContinue
    } else {
        $env:PINECONE_REFERENCE_KEY = $ReferenceKey
    }

    $env:PINECONE_API_VERSION = '2026-04'
    $env:PINECONE_REGION = 'eu'
    $env:PINECONE_GLOBAL_ENABLED = if ($Enabled) { 'true' } else { 'false' }
    $env:PINECONE_MIN_SCORE = '0'
}

function Restore-Environment {
    param([Parameter(Mandatory = $true)][hashtable] $Snapshot)

    foreach ($name in $script:ManagedVariables) {
        if ($Snapshot.ContainsKey($name)) {
            Set-Item -LiteralPath ("Env:{0}" -f $name) -Value $Snapshot[$name]
        } else {
            Remove-Item -LiteralPath ("Env:{0}" -f $name) -ErrorAction SilentlyContinue
        }
    }
}

function New-ReferenceKey {
    $bytes = New-Object byte[] 32
    $generator = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $generator.GetBytes($bytes)
        return [Convert]::ToBase64String($bytes)
    } finally {
        $generator.Dispose()
        [Array]::Clear($bytes, 0, $bytes.Length)
    }
}

function Assert-ReferenceKey {
    param([Parameter(Mandatory = $true)][string] $ReferenceKey)

    $decoded = $null
    try {
        $decoded = [Convert]::FromBase64String($ReferenceKey)
        if ($decoded.Length -ne 32) {
            throw 'La cle de pseudonymisation locale n a pas la longueur attendue.'
        }
    } catch [FormatException] {
        throw 'La cle de pseudonymisation locale est illisible.'
    } finally {
        if ($null -ne $decoded) {
            [Array]::Clear($decoded, 0, $decoded.Length)
        }
    }
}

function Protect-ReferenceKey {
    param(
        [Parameter(Mandatory = $true)][string] $ReferenceKey,
        [Parameter(Mandatory = $true)][string] $Path
    )

    Assert-ReferenceKey -ReferenceKey $ReferenceKey
    $plainBytes = [Text.Encoding]::UTF8.GetBytes($ReferenceKey)
    $protectedBytes = $null
    try {
        # Cette cle doit rester stable entre deux redemarrages : elle produit
        # les references HMAC des workspaces, documents et ACL envoyees a
        # Pinecone. DPAPI CurrentUser la rend inutilisable hors de ce compte
        # Windows, sans jamais persister la cle API du fournisseur.
        $protectedBytes = [System.Security.Cryptography.ProtectedData]::Protect(
            $plainBytes,
            $null,
            [System.Security.Cryptography.DataProtectionScope]::CurrentUser
        )
        [IO.File]::WriteAllText(
            $Path,
            [Convert]::ToBase64String($protectedBytes),
            [Text.UTF8Encoding]::new($false)
        )
    } finally {
        [Array]::Clear($plainBytes, 0, $plainBytes.Length)
        if ($null -ne $protectedBytes) {
            [Array]::Clear($protectedBytes, 0, $protectedBytes.Length)
        }
    }
}

function Unprotect-ReferenceKey {
    param([Parameter(Mandatory = $true)][string] $Path)

    $protectedBytes = $null
    $plainBytes = $null
    try {
        $encoded = [IO.File]::ReadAllText($Path).Trim()
        $protectedBytes = [Convert]::FromBase64String($encoded)
        $plainBytes = [System.Security.Cryptography.ProtectedData]::Unprotect(
            $protectedBytes,
            $null,
            [System.Security.Cryptography.DataProtectionScope]::CurrentUser
        )
        $referenceKey = [Text.Encoding]::UTF8.GetString($plainBytes)
        Assert-ReferenceKey -ReferenceKey $referenceKey

        return $referenceKey
    } catch {
        throw 'La cle de pseudonymisation locale ne peut pas etre dechiffree par ce compte Windows. Aucun remplacement automatique n a ete effectue.'
    } finally {
        if ($null -ne $protectedBytes) {
            [Array]::Clear($protectedBytes, 0, $protectedBytes.Length)
        }
        if ($null -ne $plainBytes) {
            [Array]::Clear($plainBytes, 0, $plainBytes.Length)
        }
    }
}

function Get-OrCreateReferenceKey {
    param([Parameter(Mandatory = $true)][string] $Path)

    if (Test-Path -LiteralPath $Path -PathType Leaf) {
        return Unprotect-ReferenceKey -Path $Path
    }

    $referenceKey = New-ReferenceKey
    Protect-ReferenceKey -ReferenceKey $referenceKey -Path $Path

    return $referenceKey
}

$projectRoot = Split-Path -Parent $PSScriptRoot
$runtimeDirectory = Join-Path $projectRoot 'var\pinecone-smoke'
$statePath = Join-Path $runtimeDirectory 'httpd-processes.json'
$referenceKeyPath = Join-Path $runtimeDirectory 'reference-key.dpapi'

# Une seule instance isolee est autorisee : le fichier d'etat contient les
# PID valides a arreter. Le remplacer pendant qu'une instance tourne ferait
# perdre cette preuve et pourrait laisser un worker avec des secrets charges.
# La validation hors demarrage reste possible meme lorsqu'une instance existe.
if (-not $ValidateOnly -and (Test-Path -LiteralPath $statePath -PathType Leaf)) {
    throw 'Une instance Pinecone isolee est deja enregistree. Arretez-la avec .\scripts\stop-pinecone-local-smoke.ps1 avant de relancer ce script.'
}

$environmentSnapshot = @{}
foreach ($name in $script:ManagedVariables) {
    $item = Get-Item -LiteralPath ("Env:{0}" -f $name) -ErrorAction SilentlyContinue
    if ($null -ne $item) {
        $environmentSnapshot[$name] = $item.Value
    }
}

$apiKey = $null
$referenceKey = $null
$secureApiKey = $null
$secretPointer = [IntPtr]::Zero
$isolatedInstance = $null
$ragWorker = $null
$configurationPath = $null
$failed = $false

try {
    Write-Stage 'Verification de l instance locale isolee'
    $apachePath = Resolve-ApacheExecutable -RequestedPath $ApacheExecutable
    Test-LocalPortAvailable -LocalPort $Port
    $configurationPath = New-IsolatedApacheConfiguration `
        -Executable $apachePath `
        -ProjectRoot $projectRoot `
        -RuntimeDirectory $runtimeDirectory `
        -LocalPort $Port
    Test-ApacheConfiguration -Executable $apachePath -ConfigurationPath $configurationPath

    Write-Host 'Configuration Apache isolee : OK'
    Write-Host 'L Apache XAMPP principal ne sera ni arrete ni modifie.'
    Write-Host 'Variables prevues : API 2026-04, region eu, score minimal 0.'
    Write-Host 'La cle API ne sera ecrite ni dans .env, ni dans la base, ni dans un fichier.'
    Write-Host 'La cle stable de pseudonymisation est conservee chiffree par DPAPI pour ce compte Windows.'

    if ($ValidateOnly) {
        Write-Host 'VALIDATION LOCALE OK' -ForegroundColor Green
        return
    }

    if ($SelfTest) {
        # Valeur factice strictement locale. La coupe-circuit reste fermee et
        # aucune route du self-test n'effectue un appel fournisseur.
        $apiKey = 'local-self-test-credential-never-sent'
        $referenceKey = New-ReferenceKey
        Set-ManagedEnvironment -ApiKey $apiKey -ReferenceKey $referenceKey -Enabled $false
    } else {
        Write-Stage 'Autorisation du smoke test'
        Write-Host 'Ce mode permettra a Avatawork d appeler Pinecone.'
        Write-Host 'Pendant la suite du test, n activez qu un workspace et n importez qu un document synthetique.'
        $confirmation = Read-Host 'Tapez OUI pour continuer'
        if ($confirmation.Trim().ToUpperInvariant() -ne 'OUI') {
            Write-Host 'Operation annulee. Rien n a ete active.' -ForegroundColor Yellow
            return
        }

        Write-Stage 'Saisie locale de la cle Pinecone'
        Write-Host 'Collez la cle dans l invite suivante. Elle ne s affichera pas.'
        $secureApiKey = Read-Host 'Cle Pinecone' -AsSecureString
        $secretPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureApiKey)
        $apiKey = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($secretPointer)

        if ([string]::IsNullOrWhiteSpace($apiKey) -or $apiKey.Length -lt 20 -or $apiKey -match '[\r\n]') {
            throw 'La cle saisie ne respecte pas le format minimal attendu. Rien n a ete transmis a Pinecone.'
        }

        $referenceKey = Get-OrCreateReferenceKey -Path $referenceKeyPath
        Set-ManagedEnvironment -ApiKey $apiKey -ReferenceKey $referenceKey -Enabled $true
    }

    Write-Stage 'Verification du backend Avatawork'
    Push-Location $projectRoot
    try {
        & php 'bin\console' 'app:cache:warm' '--clear'
        if ($LASTEXITCODE -ne 0) {
            throw 'Le backend Avatawork n a pas passe la verification de demarrage.'
        }
    } finally {
        Pop-Location
    }

    Write-Stage 'Demarrage temporaire du backend isole'
    $isolatedInstance = Start-IsolatedApache `
        -Executable $apachePath `
        -ConfigurationPath $configurationPath `
        -LocalPort $Port `
        -StatePath $statePath

    $ragWorker = Start-ManagedRagWorker `
        -ProjectRoot $projectRoot `
        -RuntimeDirectory $runtimeDirectory `
        -ApiKey $apiKey `
        -ReferenceKey $referenceKey `
        -StatePath $statePath

    # Apache a herite des variables. Elles sont immediatement retirees de cette
    # session PowerShell, sans modifier l environnement du processus enfant.
    Set-ManagedEnvironment -ApiKey $null -ReferenceKey $null -Enabled $false
    $apiKey = $null
    $referenceKey = $null
    if ($secretPointer -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($secretPointer)
        $secretPointer = [IntPtr]::Zero
    }
    if ($null -ne $secureApiKey) {
        $secureApiKey.Dispose()
        $secureApiKey = $null
    }

    $smokeUrl = "https://avatawork.localhost:$Port/admin/settings/pinecone"
    $smokeStatus = Get-LocalHttpsStatus -LocalPort $Port -Path '/admin/settings/pinecone'
    if ($smokeStatus -notin @(200, 302, 303)) {
        throw 'Le backend isole repond mal en HTTPS. Consultez var/pinecone-smoke/avatawork-error.log.'
    }

    $sensitiveStatus = Get-LocalHttpsStatus -LocalPort $Port -Path '/dashboard/phpinfo.php'
    if ($sensitiveStatus -notin @(403, 404)) {
        throw 'La route XAMPP phpinfo n est pas bloquee sur l instance isolee.'
    }

    if ($SelfTest) {
        Write-Host 'SELF TEST LOCAL OK : HTTPS et backend fonctionnels, aucun appel Pinecone.' -ForegroundColor Green
        return
    }

    Write-Host ''
    Write-Host 'BACKEND LOCAL PRET POUR LE SMOKE TEST' -ForegroundColor Green
    Write-Host 'Traitement local des operations Pinecone : actif.' -ForegroundColor Green
    Write-Host 'Laissez cette fenetre ouverte pendant le test visuel.'
    Write-Host ("Ouvrez ensuite : {0}" -f $smokeUrl)
    Write-Host 'Si la page ne s ouvre pas, revenez ici et appuyez sur Entree.'
    [void](Read-Host 'Quand le smoke test est termine, appuyez sur Entree pour desactiver Pinecone')
} catch {
    $failed = $true
    Write-Host ''
    Write-Host ("ECHEC : {0}" -f $_.Exception.Message) -ForegroundColor Red
    Write-Host 'Aucun secret n a ete affiche. Corrigez le point indique puis relancez ce script.' -ForegroundColor Yellow
} finally {
    if ($secretPointer -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($secretPointer)
    }
    $apiKey = $null
    $referenceKey = $null
    if ($null -ne $secureApiKey) {
        $secureApiKey.Dispose()
    }

    if ($null -ne $isolatedInstance) {
        try {
            Set-ManagedEnvironment -ApiKey $null -ReferenceKey $null -Enabled $false
            if ($null -ne $ragWorker) {
                Stop-ManagedRagWorker -Process $ragWorker
            }
            Stop-IsolatedApache `
                -Executable $apachePath `
                -Instance $isolatedInstance `
                -StatePath $statePath
            Write-Host 'Le backend Pinecone isole est arrete. La cle API n est plus chargee.' -ForegroundColor Green
            Write-Host 'La cle de pseudonymisation reste chiffree par DPAPI pour les prochains demarrages.' -ForegroundColor Green
        } catch {
            Write-Host 'ATTENTION : l instance isolee n a pas pu etre arretee automatiquement.' -ForegroundColor Red
            Write-Host 'Executez .\scripts\stop-pinecone-local-smoke.ps1 dans une nouvelle fenetre PowerShell.' -ForegroundColor Yellow
        }
    }

    Restore-Environment -Snapshot $environmentSnapshot
}

if ($failed) {
    exit 1
}
