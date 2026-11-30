# Publishes StagePilot to alwaysdata from this PC: .\deploy\publier.ps1
# Needs the SSH key set up once (see deploy/README.md). Pushes the committed code only, never the local database.
# not 'Stop': Windows PowerShell treats any warning written by npm / git as an error; exit codes are checked instead
$ErrorActionPreference = 'Continue'
Set-Location (Split-Path $PSScriptRoot -Parent)

if (git status --porcelain) { throw "Des modifications ne sont pas enregistrées (git commit) : publication annulée." }

# The site must stay the commit of origin/main, the one the "tests" workflow checked and the "deploy" workflow
# publishes: a local branch or a commit not pushed yet would replace it without having been tested.
git fetch --quiet origin main
if ($LASTEXITCODE) { throw "git fetch a échoué : impossible de vérifier origin/main, publication annulée." }
$head = git rev-parse HEAD
$main = git rev-parse origin/main
if ($head -ne $main) {
    throw "Le commit courant ($($head.Substring(0, 7))) n'est pas celui de origin/main ($($main.Substring(0, 7))) : publication annulée. Seul main se publie : « git switch main ; git pull », puis relancer."
}

Write-Host ">> Construction du CSS / JS"
npm run build
if ($LASTEXITCODE) { throw "npm run build a échoué" }

Write-Host ">> Envoi du code"
ssh alwaysdata "test -d stagepilot.git || git init --bare -q stagepilot.git; mkdir -p stagepilot"
# HEAD, not the local branch "main": the code sent is the one just checked and built
git push alwaysdata HEAD:refs/heads/main --force
if ($LASTEXITCODE) { throw "git push a échoué" }

Write-Host ">> Envoi des fichiers CSS / JS construits"
ssh alwaysdata "rm -rf stagepilot/public/build; mkdir -p stagepilot/public"
scp -r -q public/build alwaysdata:stagepilot/public/build
if ($LASTEXITCODE) { throw "scp a échoué" }

Write-Host ">> Installation sur le serveur"
ssh alwaysdata "git --git-dir=stagepilot.git --work-tree=stagepilot checkout -f main && bash stagepilot/deploy/deploy.sh"
if ($LASTEXITCODE) { throw "deploy.sh a échoué" }

Write-Host ">> En ligne : https://akir.alwaysdata.net"
