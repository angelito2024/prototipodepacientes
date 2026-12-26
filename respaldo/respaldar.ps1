# =====================================================================
#  Respaldo de la base del Centro Psicológico MAGUSA
#
#  Guarda una copia completa con la fecha en el nombre y borra las que
#  pasen de 30 días, para que la carpeta no crezca sin fin.
#
#  Lo corre solo la tarea programada "MAGUSA respaldo" cada noche.
#  También se puede ejecutar a mano: clic derecho → Ejecutar con PowerShell.
#
#  Las copias contienen historias clínicas y datos de pacientes: la carpeta
#  está en .gitignore y NUNCA debe subirse a ningún repositorio.
# =====================================================================

$ErrorActionPreference = 'Stop'

$mysqldump = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysqldump.exe'
$base      = 'centro_psicologico'
$destino   = Join-Path $PSScriptRoot 'copias'
$registro  = Join-Path $destino 'registro.txt'
$diasQueGuarda = 30

function Anotar([string]$texto) {
    "$(Get-Date -Format 'yyyy-MM-dd HH:mm')  $texto" | Add-Content -Path $registro -Encoding utf8
}

# -----------------------------------------------------------------
#  El parte del respaldo, en un archivo que el panel pueda leer
#
#  El panel corre sobre Apache, con otro usuario de Windows: no alcanza
#  la carpeta de OneDrive ni puede saber si la copia salió. Y el
#  registro.txt es prosa, no se puede interpretar.
#
#  Así que el script deja acá lo que hizo. Es lo que mira el panel para
#  avisar en pantalla cuando hace días que no sale una copia, en vez de
#  que el fallo quede escondido en un .txt que nadie abre.
# -----------------------------------------------------------------
$estadoArchivo = Join-Path $destino 'estado.json'
$estado = [ordered]@{
    corrioEn    = (Get-Date -Format 'yyyy-MM-dd HH:mm')
    local       = $null
    fuera       = $null
    problema    = $null
}
function GuardarEstado {
    # Sin BOM: con BOM, json_decode() de PHP devuelve null y el panel
    # creería que nunca se respaldó nada.
    $sinBomJson = New-Object System.Text.UTF8Encoding $false
    [System.IO.File]::WriteAllText($estadoArchivo,
        ($estado | ConvertTo-Json -Depth 4), $sinBomJson)
}

if (-not (Test-Path $destino)) { New-Item -ItemType Directory -Path $destino | Out-Null }

if (-not (Test-Path $mysqldump)) {
    Anotar "ERROR: no se encontró mysqldump en $mysqldump"
    Write-Host "ERROR: no se encontró mysqldump. ¿Se actualizó Laragon y cambió la carpeta?" -ForegroundColor Red
    exit 1
}

# --- Encender la base si hace falta ---------------------------------
#
#  En esta máquina MySQL no es un servicio de Windows: lo levanta Laragon.
#  La tarea de la noche se dispara a las 21:30 esté Laragon abierto o no,
#  y si no lo está, mysqldump no devuelve nada y el respaldo falla. Pasó
#  el 5 y el 7 de octubre, y solo se supo porque el registro lo anotó.
#
#  Así que el respaldo enciende la base él mismo. No la apaga después:
#  apagarla podría cortarle el trabajo a alguien que esté usando el panel.
if (-not (Get-Process -Name 'mysqld' -ErrorAction SilentlyContinue)) {
    $mysqld = Get-ChildItem 'C:\laragon\bin\mysql\*\bin\mysqld.exe' -ErrorAction SilentlyContinue |
              Sort-Object Name -Descending | Select-Object -First 1
    if ($null -ne $mysqld) {
        Write-Host 'La base estaba apagada: encendiéndola...'
        $ini = Join-Path (Split-Path (Split-Path $mysqld.FullName)) 'my.ini'
        if (Test-Path $ini) {
            Start-Process -FilePath $mysqld.FullName -ArgumentList "--defaults-file=`"$ini`"" -WindowStyle Hidden
        } else {
            Start-Process -FilePath $mysqld.FullName -WindowStyle Hidden
        }
        # Esperar a que acepte conexiones: arrancar no es estar listo.
        $mysqladmin = Join-Path (Split-Path $mysqld.FullName) 'mysqladmin.exe'
        $fin = (Get-Date).AddSeconds(60)
        $lista = $false
        while ((Get-Date) -lt $fin -and -not $lista) {
            Start-Sleep -Seconds 2
            & $mysqladmin -uroot ping *>$null
            if ($LASTEXITCODE -eq 0) { $lista = $true }
        }
        if ($lista) {
            Anotar 'La base estaba apagada; se encendió para respaldar'
        } else {
            Anotar 'ERROR: la base no llegó a encender'
        }
    }
}

$sello   = Get-Date -Format 'yyyy-MM-dd_HHmm'
$archivo = Join-Path $destino "magusa_$sello.sql"

Write-Host "Respaldando $base ..."
try {
    # Se escribe UTF-8 SIN BOM. Out-File en PowerShell 5.1 mete un BOM al
    # inicio, y hay versiones de MySQL y MariaDB que con eso fallan al
    # restaurar con un error en la línea 1 que no dice nada de la causa.
    $lineas = & $mysqldump -uroot --single-transaction --routines --triggers --events `
                  --default-character-set=utf8mb4 $base
    $sinBom = New-Object System.Text.UTF8Encoding $false
    [System.IO.File]::WriteAllLines($archivo, $lineas, $sinBom)
} catch {
    $estado.problema = "No se pudo respaldar. ¿Está encendido Laragon?"
    GuardarEstado
    Anotar "ERROR al respaldar: $($_.Exception.Message)"
    Write-Host "ERROR: falló el respaldo. ¿Está encendido Laragon?" -ForegroundColor Red
    exit 1
}

# Un archivo muy chico significa que algo salió mal: no lo damos por bueno.
$tam = (Get-Item $archivo).Length
if ($tam -lt 10KB) {
    Remove-Item $archivo -Force
    $estado.problema = "El respaldo salió vacío. ¿Está encendido Laragon?"
    GuardarEstado
    Anotar "ERROR: el respaldo salió vacío ($tam bytes). ¿Está encendido Laragon?"
    Write-Host "ERROR: el respaldo salió vacío. ¿Está encendido Laragon?" -ForegroundColor Red
    exit 1
}

$mb = [math]::Round($tam / 1MB, 2)
$estado.local = [ordered]@{
    archivo = "magusa_$sello.sql"
    cuando  = (Get-Date -Format 'yyyy-MM-dd HH:mm')
    mb      = $mb
}
GuardarEstado
Anotar "OK  magusa_$sello.sql  ($mb MB)"
Write-Host "Listo: magusa_$sello.sql ($mb MB)" -ForegroundColor Green

# Borrar las copias viejas
$viejas = Get-ChildItem -Path $destino -Filter 'magusa_*.sql' |
          Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-$diasQueGuarda) }
foreach ($v in $viejas) {
    Remove-Item $v.FullName -Force
    Anotar "Borrada por antigua: $($v.Name)"
}

$cuantas = (Get-ChildItem -Path $destino -Filter 'magusa_*.sql').Count
Write-Host "Copias guardadas: $cuantas (se conservan las de los últimos $diasQueGuarda días)"

# =====================================================================
#  Una copia fuera de esta computadora
#
#  Todas las copias de arriba viven en el mismo disco que la base que
#  respaldan: un disco malogrado, un robo o un virus que cifre el equipo
#  se lleva el original y las copias de una sola vez.
#
#  Por eso sube una a OneDrive, y sube CIFRADA: contiene historias
#  clínicas, y en la nube la puede abrir quien entre a esa cuenta. El
#  archivo que sale es ilegible sin la contraseña de respaldo/clave.txt,
#  que se queda acá y nunca sube.
# =====================================================================

. (Join-Path $PSScriptRoot 'cifrar.ps1')

$nube = Join-Path $env:USERPROFILE 'OneDrive\Respaldos MAGUSA'
$clave = Get-ClaveRespaldo -Carpeta $PSScriptRoot

if ($null -eq $clave) {
    $estado.problema = "Falta respaldo\clave.txt: la copia no sale de esta computadora."
    GuardarEstado
    Anotar "AVISO: no hay respaldo/clave.txt, la copia NO salió del local"
    Write-Host ""
    Write-Host "AVISO: la copia no salió de esta computadora." -ForegroundColor Yellow
    Write-Host "  Crea el archivo respaldo\clave.txt con una contraseña de 12 o más" -ForegroundColor Yellow
    Write-Host "  caracteres y anótala en papel. Sin ella no se puede cifrar, y sin" -ForegroundColor Yellow
    Write-Host "  cifrar no se sube: en la nube esos datos quedan legibles." -ForegroundColor Yellow
} else {
    try {
        if (-not (Test-Path $nube)) { New-Item -ItemType Directory -Path $nube -Force | Out-Null }
        $cifrado = Join-Path $nube "magusa_$sello.sql.cifrado"
        Protect-Archivo -Origen $archivo -Destino $cifrado -Clave $clave

        # Afuera se guardan menos copias: la nube es el respaldo de último
        # recurso, no el archivo histórico.
        $viejasNube = Get-ChildItem -Path $nube -Filter 'magusa_*.sql.cifrado' |
                      Sort-Object LastWriteTime -Descending | Select-Object -Skip 14
        foreach ($v in $viejasNube) { Remove-Item $v.FullName -Force }

        $mbc = [math]::Round((Get-Item $cifrado).Length / 1MB, 2)
        $cuantasNube = (Get-ChildItem -Path $nube -Filter 'magusa_*.sql.cifrado').Count
        $estado.fuera = [ordered]@{
            archivo = "magusa_$sello.sql.cifrado"
            cuando  = (Get-Date -Format 'yyyy-MM-dd HH:mm')
            mb      = $mbc
            cuantas = $cuantasNube
            donde   = 'OneDrive'
        }
        GuardarEstado
        Anotar "OK  copia cifrada en OneDrive ($mbc MB)"
        Write-Host "Copia cifrada en OneDrive: $mbc MB" -ForegroundColor Green
    } catch {
        $estado.problema = "La copia local se hizo, pero no salió de la computadora."
        GuardarEstado
        Anotar "ERROR al sacar la copia del local: $($_.Exception.Message)"
        Write-Host "ERROR: la copia local sí se hizo, pero no salió de la PC." -ForegroundColor Red
        Write-Host "  $($_.Exception.Message)" -ForegroundColor Red
    }
}


# =====================================================================
#  Los adjuntos clínicos, que no están en la base
#
#  La base guarda el nombre del archivo y de qué sesión es; el archivo
#  en sí vive en disco, en storage\AAAA\MM. Un respaldo que solo vuelque
#  MySQL deja la historia clínica diciendo «dibujo de la persona bajo la
#  lluvia» encima de un archivo que ya no existe: queda el rótulo sin la
#  prueba, que para acreditar una atención no sirve de nada.
#
#  Lo que NO entra es storage\materiales: son 3.4 GB de packs de otros
#  autores que se vuelven a importar desde sus originales. Lo que sube
#  es lo irreemplazable —la producción del paciente, el protocolo
#  aplicado, el documento firmado—, que pesa poco y no se puede volver a
#  pedir.
#
#  Va cifrado por lo mismo que la base: es material clínico.
# =====================================================================

$almacen = Join-Path (Split-Path $PSScriptRoot -Parent) 'storage'
if (Test-Path $almacen) {
    try {
        # Todo lo de storage salvo la carpeta de materiales.
        $sueltos = Get-ChildItem -Path $almacen -Recurse -File |
                   Where-Object { $_.FullName -notlike '*\storage\materiales\*' }

        if ($sueltos.Count -eq 0) {
            $estado.adjuntos = [ordered]@{
                cuantos = 0
                nota    = 'Todavia no hay adjuntos clinicos que respaldar.'
            }
            Anotar "OK  sin adjuntos clinicos que respaldar"
        } else {
            $zip = Join-Path $destino "adjuntos_$sello.zip"
            # Se comprimen las carpetas de primer nivel salvo materiales,
            # no "storage\*": con el comodin entrarian los 3.4 GB de packs
            # y el respaldo nocturno pasaria de 1 MB a varios giga.
            # Se pasan las carpetas enteras y no los archivos uno por uno
            # para que el zip conserve las rutas AAAA\MM que guarda la base:
            # un zip plano no se puede restaurar.
            $aMeter = Get-ChildItem -Path $almacen |
                      Where-Object { $_.Name -ne 'materiales' }
            Compress-Archive -Path $aMeter.FullName -DestinationPath $zip -Force `
                             -CompressionLevel Optimal
            $mbz = [math]::Round((Get-Item $zip).Length / 1MB, 2)

            $estado.adjuntos = [ordered]@{
                archivo = "adjuntos_$sello.zip"
                cuando  = (Get-Date -Format 'yyyy-MM-dd HH:mm')
                cuantos = $sueltos.Count
                mb      = $mbz
                fuera   = $false
            }
            Anotar "OK  adjuntos_$sello.zip  ($($sueltos.Count) archivos, $mbz MB)"
            Write-Host "Adjuntos clinicos: $($sueltos.Count) archivos ($mbz MB)" -ForegroundColor Green

            if ($null -ne $clave) {
                $cifradoZ = Join-Path $nube "adjuntos_$sello.zip.cifrado"
                Protect-Archivo -Origen $zip -Destino $cifradoZ -Clave $clave
                Get-ChildItem -Path $nube -Filter 'adjuntos_*.zip.cifrado' |
                    Sort-Object LastWriteTime -Descending | Select-Object -Skip 14 |
                    ForEach-Object { Remove-Item $_.FullName -Force }
                $estado.adjuntos.fuera = $true
                Anotar "OK  adjuntos cifrados en OneDrive"
                Write-Host "Adjuntos cifrados en OneDrive" -ForegroundColor Green
            }

            # Las viejas, con el mismo criterio que las de la base.
            Get-ChildItem -Path $destino -Filter 'adjuntos_*.zip' |
                Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-$diasQueGuarda) } |
                ForEach-Object { Remove-Item $_.FullName -Force }
        }
        GuardarEstado
    } catch {
        $estado.problema = "La base se respaldo, pero los adjuntos clinicos no."
        GuardarEstado
        Anotar "ERROR al respaldar adjuntos: $($_.Exception.Message)"
        Write-Host "ERROR: los adjuntos clinicos no se respaldaron." -ForegroundColor Red
        Write-Host "  $($_.Exception.Message)" -ForegroundColor Red
    }
}
# =====================================================================
#  Las finanzas personales, que viven en su propia base
#
#  Desde que se separaron del sistema del centro, un respaldo que solo
#  copie `centro_psicologico` deja fuera los préstamos, las juntas y las
#  cuentas de casa. Se copian acá, con el mismo criterio: una copia
#  local y otra cifrada fuera de la computadora.
# =====================================================================

$basePersonal = 'finanzas_personales'
$existe = & $mysqldump --no-data --skip-comments -uroot $basePersonal 2>$null
if ($LASTEXITCODE -eq 0 -and $existe) {
    $archivoP = Join-Path $destino "misfinanzas_$sello.sql"
    try {
        $lineasP = & $mysqldump -uroot --single-transaction --routines --triggers --events `
                        --default-character-set=utf8mb4 $basePersonal
        [System.IO.File]::WriteAllLines($archivoP, $lineasP, (New-Object System.Text.UTF8Encoding $false))
        $tamP = (Get-Item $archivoP).Length
        if ($tamP -lt 2KB) {
            Remove-Item $archivoP -Force
            $estado.problema = "El respaldo de las finanzas personales salió vacío."
            Anotar "ERROR: respaldo personal vacío ($tamP bytes)"
        } else {
            $mbP = [math]::Round($tamP / 1MB, 2)
            $estado.personal = [ordered]@{
                archivo = "misfinanzas_$sello.sql"
                cuando  = (Get-Date -Format 'yyyy-MM-dd HH:mm')
                mb      = $mbP
                fuera   = $false
            }
            Anotar "OK  misfinanzas_$sello.sql  ($mbP MB)"
            Write-Host "Listo: misfinanzas_$sello.sql ($mbP MB)" -ForegroundColor Green

            if ($null -ne $clave) {
                $cifradoP = Join-Path $nube "misfinanzas_$sello.sql.cifrado"
                Protect-Archivo -Origen $archivoP -Destino $cifradoP -Clave $clave
                Get-ChildItem -Path $nube -Filter 'misfinanzas_*.sql.cifrado' |
                    Sort-Object LastWriteTime -Descending | Select-Object -Skip 14 |
                    ForEach-Object { Remove-Item $_.FullName -Force }
                $estado.personal.fuera = $true
                Anotar "OK  finanzas personales cifradas en OneDrive"
                Write-Host "Finanzas personales cifradas en OneDrive" -ForegroundColor Green
            }
        }
    } catch {
        $estado.problema = "No se pudo respaldar las finanzas personales."
        Anotar "ERROR al respaldar finanzas personales: $($_.Exception.Message)"
    }
    # Las viejas, igual que las del centro.
    Get-ChildItem -Path $destino -Filter 'misfinanzas_*.sql' |
        Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-$diasQueGuarda) } |
        ForEach-Object { Remove-Item $_.FullName -Force }
    GuardarEstado
}

# =====================================================================
#  La base de la WEB (citas.psicologiamagusa.com)
#
#  Desde que las psicólogas trabajan en la web, lo que escriben allá no
#  estaba en ninguna copia: lo de arriba respalda la base de ESTA
#  computadora. El hosting no deja correr mysqldump ni entrar por SSH,
#  así que la web arma su propia copia (api/respaldo_web.php) y esta PC
#  la baja, comprueba que llegó entera, la guarda 30 días y sube una
#  cifrada a OneDrive, igual que la local. Al final le avisa a la web
#  cuándo salió, que es lo que pinta el botón de copias del panel de allá.
#
#  La llave es respaldo\clave_web.txt: fuera de git, y en la web solo
#  está su hash. Sin ese archivo esta parte no corre.
# =====================================================================

$claveWebRuta = Join-Path $PSScriptRoot 'clave_web.txt'
$urlWeb = 'https://citas.psicologiamagusa.com/api/respaldo_web.php'
$urlPropia = Join-Path $PSScriptRoot 'web_url.txt'   # solo para pruebas
if (Test-Path $urlPropia) { $urlWeb = (Get-Content $urlPropia -Raw).Trim() }
if (Test-Path $claveWebRuta) {
    $claveWeb = (Get-Content $claveWebRuta -Raw -Encoding UTF8).Trim()
    $cab = @{ 'X-Respaldo-Clave' = $claveWeb }
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $archivoW = Join-Path $destino "web_$sello.sql.gz"
    $informe = [ordered]@{ cuando = (Get-Date -Format 'yyyy-MM-dd HH:mm'); mb = 0; cuantas = 0; fuera = $false; adjuntos = 0; adjuntosMb = 0; problema = '' }
    try {
        Write-Host "Bajando la base de la web ..."
        Invoke-WebRequest -Uri "$($urlWeb)?accion=base" -Headers $cab -OutFile $archivoW -UseBasicParsing -TimeoutSec 600

        # Llegó entera solo si termina con la línea «Fin del respaldo»: un
        # corte a mitad de camino deja un archivo que parece bueno y no sirve.
        $fs = [System.IO.File]::OpenRead($archivoW)
        $gzs = New-Object System.IO.Compression.GZipStream($fs, [System.IO.Compression.CompressionMode]::Decompress)
        $lector = New-Object System.IO.StreamReader($gzs, [System.Text.Encoding]::UTF8)
        $ultimaLinea = ''
        while (-not $lector.EndOfStream) { $l = $lector.ReadLine(); if ($l) { $ultimaLinea = $l } }
        $lector.Close()
        if ($ultimaLinea -notlike '-- Fin del respaldo*') {
            Remove-Item $archivoW -Force
            throw "la copia de la web llegó incompleta"
        }
        $mbW = [math]::Round((Get-Item $archivoW).Length / 1MB, 2)
        $informe.mb = $mbW
        Anotar "OK  web_$sello.sql.gz  ($mbW MB, $($ultimaLinea.Substring(3)))"
        Write-Host "Listo: base de la web ($mbW MB)" -ForegroundColor Green

        Get-ChildItem -Path $destino -Filter 'web_*.sql.gz' |
            Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-$diasQueGuarda) } |
            ForEach-Object { Remove-Item $_.FullName -Force }
        $informe.cuantas = (Get-ChildItem -Path $destino -Filter 'web_*.sql.gz').Count

        if ($null -ne $clave) {
            if (-not (Test-Path $nube)) { New-Item -ItemType Directory -Path $nube -Force | Out-Null }
            Protect-Archivo -Origen $archivoW -Destino (Join-Path $nube "web_$sello.sql.gz.cifrado") -Clave $clave
            Get-ChildItem -Path $nube -Filter 'web_*.sql.gz.cifrado' |
                Sort-Object LastWriteTime -Descending | Select-Object -Skip 14 |
                ForEach-Object { Remove-Item $_.FullName -Force }
            $informe.fuera = $true
            Anotar "OK  base de la web cifrada en OneDrive"
            Write-Host "Base de la web cifrada en OneDrive" -ForegroundColor Green
        } else {
            $informe.problema = 'La copia de la web se bajo, pero no salio cifrada a OneDrive: falta respaldo\clave.txt.'
        }

        # Los adjuntos de la web (dibujos, protocolos, documentos firmados):
        # se bajan solo los nuevos o cambiados a una carpeta espejo, y si
        # llegó algo nuevo se sube un zip cifrado.
        try {
            $espejo = Join-Path $destino 'web_adjuntos'
            if (-not (Test-Path $espejo)) { New-Item -ItemType Directory -Path $espejo | Out-Null }
            $lista = (Invoke-RestMethod -Uri "$($urlWeb)?accion=adjuntos" -Headers $cab -UseBasicParsing -TimeoutSec 120).archivos
            $nuevos = 0; $bytes = 0
            foreach ($a in $lista) {
                $bytes += [int64]$a.bytes
                $local = Join-Path $espejo ($a.ruta -replace '/', '\')
                if ((Test-Path $local) -and ((Get-Item $local).Length -eq [int64]$a.bytes)) { continue }
                $dir = Split-Path $local
                if (-not (Test-Path $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
                Invoke-WebRequest -Uri ("$($urlWeb)?accion=adjunto&ruta=" + [uri]::EscapeDataString($a.ruta)) -Headers $cab -OutFile $local -UseBasicParsing -TimeoutSec 600
                $nuevos++
            }
            $informe.adjuntos = @($lista).Count
            $informe.adjuntosMb = [math]::Round($bytes / 1MB, 2)
            Anotar "OK  adjuntos de la web: $(@($lista).Count) archivos, $nuevos nuevos"
            $hayZip = Get-ChildItem -Path $nube -Filter 'web_adjuntos_*.zip.cifrado' -ErrorAction SilentlyContinue
            if (@($lista).Count -gt 0 -and $null -ne $clave -and ($nuevos -gt 0 -or -not $hayZip)) {
                $zipW = Join-Path $destino "web_adjuntos_$sello.zip"
                Compress-Archive -Path (Join-Path $espejo '*') -DestinationPath $zipW -Force
                Protect-Archivo -Origen $zipW -Destino (Join-Path $nube "web_adjuntos_$sello.zip.cifrado") -Clave $clave
                Remove-Item $zipW -Force
                Get-ChildItem -Path $nube -Filter 'web_adjuntos_*.zip.cifrado' |
                    Sort-Object LastWriteTime -Descending | Select-Object -Skip 14 |
                    ForEach-Object { Remove-Item $_.FullName -Force }
                Anotar "OK  adjuntos de la web cifrados en OneDrive"
            }
        } catch {
            $informe.problema = 'La base de la web se respaldo, pero sus adjuntos no.'
            Anotar "ERROR adjuntos de la web: $($_.Exception.Message)"
        }
    } catch {
        $informe.problema = 'No se pudo bajar la copia de la web: ' + $_.Exception.Message
        Anotar "ERROR al respaldar la web: $($_.Exception.Message)"
        Write-Host "ERROR: no se pudo bajar la copia de la web." -ForegroundColor Red
        Write-Host "  $($_.Exception.Message)" -ForegroundColor Red
    }
    $estado.web = $informe
    GuardarEstado
    # Se le avisa a la web solo si hubo copia: un aviso de «salió» que no
    # salió es justo la mentira que este botón tiene que evitar.
    if ($informe.mb -gt 0) {
        try {
            $cuerpo = [System.Text.Encoding]::UTF8.GetBytes(($informe | ConvertTo-Json))
            Invoke-RestMethod -Uri "$($urlWeb)?accion=informar" -Method Post -Headers $cab `
                -ContentType 'application/json; charset=utf-8' -Body $cuerpo -UseBasicParsing -TimeoutSec 60 | Out-Null
        } catch {
            Anotar "AVISO: la copia de la web salio, pero no se pudo avisar a la web: $($_.Exception.Message)"
        }
    }
} else {
    Anotar "AVISO: falta respaldo\clave_web.txt, no se respaldo la base de la web"
}
