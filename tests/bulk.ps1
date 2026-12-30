$ErrorActionPreference = 'Stop'
$project = $env:OCN_PROJECT
if ($env:OCN_COMPONENT -ne 'admin' -or !$project) { throw 'Run via php docker/ports.php admin temp vanilla -- pwsh -File ocn/admin/tests/bulk.ps1' }
$env:BULK_DB_PASS = [guid]::NewGuid().ToString('N')
$env:BULK_ROOT_PASS = [guid]::NewGuid().ToString('N')
$compose = @('compose','-f',"$PSScriptRoot/bulk.yml",'-p',$project)
try {
    docker @compose up --pull never -d --wait db
    if ($LASTEXITCODE) { throw 'Fixture database unavailable' }
    docker @compose run --rm --no-deps --pull never test
    if ($LASTEXITCODE) { throw 'Test failed' }
} finally {
    docker @compose down -v
    $env:BULK_DB_PASS = $null
    $env:BULK_ROOT_PASS = $null
    $filter = "label=com.docker.compose.project=$project"
    docker ps -a --filter $filter
    docker network ls --filter $filter
    docker volume ls --filter $filter
}
