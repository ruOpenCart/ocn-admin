$ErrorActionPreference = 'Stop'
$project = 'bulk5-' + [guid]::NewGuid().ToString('N').Substring(0, 8)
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
