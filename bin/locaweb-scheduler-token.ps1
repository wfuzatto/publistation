param(
    [Parameter(Mandatory=$true)][ValidateSet('New','Copy','Check')][string]$Mode,
    [Parameter(Mandatory=$true)][string]$TokenFile,
    [string]$HashFile,
    [string]$Url
)
$ErrorActionPreference = 'Stop'
if ($env:OS -ne 'Windows_NT') { throw 'Este utilitário usa a proteção de credenciais do Windows.' }
if ($Mode -eq 'New') {
    if (-not $HashFile) { throw 'Informe -HashFile.' }
    if ((Test-Path -LiteralPath $TokenFile) -or (Test-Path -LiteralPath $HashFile)) { throw 'Os arquivos já existem. Escolha novos caminhos para rotacionar.' }
    $bytes = New-Object byte[] 32
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $token = ([BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()
    $sha = [System.Security.Cryptography.SHA256]::Create()
    try { $hash = ([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::ASCII.GetBytes($token)))).Replace('-','').ToLowerInvariant() }
    finally { $sha.Dispose() }
    ConvertTo-SecureString $token -AsPlainText -Force | Export-Clixml -LiteralPath $TokenFile
    [IO.File]::WriteAllText([IO.Path]::GetFullPath($HashFile),$hash+[Environment]::NewLine,[Text.Encoding]::ASCII)
    [Array]::Clear($bytes,0,$bytes.Length)
    $token = $null
    Write-Output 'Token protegido pelo Windows e verificador criado.'
} elseif ($Mode -eq 'Copy') {
    $secure = Import-Clixml -LiteralPath $TokenFile
    if ($secure -isnot [Security.SecureString]) { throw 'Arquivo de token inválido.' }
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try { ('scheduler_token=' + [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)) | Set-Clipboard }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
    Write-Output 'Parâmetro copiado. Cole apenas em Parâmetros, com método POST, no agendador Locaweb.'
} else {
    $uri = [Uri]$Url
    if (-not $uri.IsAbsoluteUri -or $uri.Scheme -ne 'https' -or $uri.UserInfo -or $uri.Query -or $uri.Fragment -or -not $uri.AbsolutePath.EndsWith('/scheduler.php')) { throw 'Informe uma URL HTTPS de scheduler.php, sem parâmetros.' }
    $secure = Import-Clixml -LiteralPath $TokenFile
    if ($secure -isnot [Security.SecureString]) { throw 'Arquivo de token inválido.' }
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try {
        $token = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
        $result = Invoke-RestMethod -Uri $uri -Method Post -MaximumRedirection 0 -Body @{scheduler_token=$token;probe='1'}
        $result | Select-Object ok,mode,last_completed_at,last_error,worker_last_completed_at,worker_last_error
    } finally { $token = $null; [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
}
