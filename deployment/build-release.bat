@echo off
setlocal EnableExtensions EnableDelayedExpansion

REM ============================================================================
REM  Zenbase - Generateur d'archive de deploiement securise (Zero perte)
REM  Emplacement : deployment\build-release.bat
REM
REM  Usage interactif : double-cliquer sur build-release.bat
REM  Usage CLI        : build-release.bat [--yes] [--no-build] [--with-realtime] [--with-vendor] [--targz]
REM ============================================================================

chcp 65001 >nul 2>&1
title Zenbase - Creation d'archive de production

REM Resoudre la racine du projet (parent du dossier deployment\)
set "DEPLOY_DIR=%~dp0"
if "%DEPLOY_DIR:~-1%"=="\" set "DEPLOY_DIR=%DEPLOY_DIR:~0,-1%"
for %%I in ("%DEPLOY_DIR%\..") do set "ROOT_DIR=%%~fI"

set "RELEASES_DIR=%DEPLOY_DIR%\releases"
set "STAGE_DIR=%DEPLOY_DIR%\.tmp\stage"

REM Options par defaut
set "AUTO_YES=0"
set "DO_BUILD=1"
set "INCLUDE_REALTIME=0"
set "INCLUDE_VENDOR=0"
set "ARCHIVE_FORMAT=zip"

:parse_args
if "%~1"=="" goto :args_done
if /I "%~1"=="--yes" set "AUTO_YES=1"
if /I "%~1"=="-y" set "AUTO_YES=1"
if /I "%~1"=="--no-build" set "DO_BUILD=0"
if /I "%~1"=="--with-realtime" set "INCLUDE_REALTIME=1"
if /I "%~1"=="--with-vendor" set "INCLUDE_VENDOR=1"
if /I "%~1"=="--targz" set "ARCHIVE_FORMAT=targz"
if /I "%~1"=="--zip" set "ARCHIVE_FORMAT=zip"
shift
goto :parse_args
:args_done

echo.
echo ============================================================================
echo   ZENBASE - GENERATION D'ARCHIVE DE PRODUCTION (SANS PERTE DE DONNEES)
echo ============================================================================
echo   Projet : %ROOT_DIR%
echo.

REM Verifier qu'on est bien dans la racine Laravel de Zenbase
if not exist "%ROOT_DIR%\artisan" (
    echo [ERREUR] Fichier "artisan" introuvable dans : %ROOT_DIR%
    goto :fail
)

REM Verifier la presence de tar.exe (inclus dans Windows 10/11)
where tar >nul 2>&1
if errorlevel 1 (
    echo [ERREUR] L'outil "tar" est introuvable dans le PATH Windows.
    goto :fail
)

REM Questions interactives (sauf si --yes)
if "%AUTO_YES%"=="0" (
    echo Repondez aux options ci-dessous ^(appuyez sur ENTREE pour garder la valeur par defaut^) :
    echo.

    set "ANS_BUILD="
    set /p "ANS_BUILD=1. Lancer 'npm run build' avant d'archiver ? [O/n] : "
    if /I "!ANS_BUILD!"=="n" set "DO_BUILD=0"
    if /I "!ANS_BUILD!"=="non" set "DO_BUILD=0"

    set "ANS_RT="
    set /p "ANS_RT=2. Inclure 'realtime/' (code compile, SANS .env ni node_modules) ? [o/N] : "
    if /I "!ANS_RT!"=="o" set "INCLUDE_REALTIME=1"
    if /I "!ANS_RT!"=="oui" set "INCLUDE_REALTIME=1"
    if /I "!ANS_RT!"=="y" set "INCLUDE_REALTIME=1"

    set "ANS_VENDOR="
    set /p "ANS_VENDOR=3. Inclure 'vendor/' (uniquement si Composer n'est pas sur le serveur) ? [o/N] : "
    if /I "!ANS_VENDOR!"=="o" set "INCLUDE_VENDOR=1"
    if /I "!ANS_VENDOR!"=="oui" set "INCLUDE_VENDOR=1"
    if /I "!ANS_VENDOR!"=="y" set "INCLUDE_VENDOR=1"

    set "ANS_FMT="
    set /p "ANS_FMT=4. Format : [1] .zip (cPanel/aaPanel/Win)  [2] .tar.gz (VPS Linux) [1] : "
    if "!ANS_FMT!"=="2" set "ARCHIVE_FORMAT=targz"
    echo.
)

REM Etape 1 : Build frontend Vite si demande
if "%DO_BUILD%"=="1" (
    echo [1/5] Compilation des assets frontend ^(npm run build^)...
    pushd "%ROOT_DIR%"
    call npm run build
    if errorlevel 1 (
        popd
        echo [ERREUR] Echec de "npm run build". Archive annulee.
        goto :fail
    )
    popd
) else (
    echo [1/5] Build frontend ignore ^(--no-build^).
)

REM Verifier que public\build\manifest.json existe
if not exist "%ROOT_DIR%\public\build\manifest.json" (
    echo [AVERTISSEMENT] "public\build\manifest.json" est introuvable !
    echo                 Le frontend risque de ne pas se charger en production sans "npm run build".
)

REM Etape 2 : Preparation du dossier temporaire de staging
echo [2/5] Preparation du dossier de staging propre...
if exist "%DEPLOY_DIR%\.tmp" rmdir /S /Q "%DEPLOY_DIR%\.tmp"
mkdir "%STAGE_DIR%" || goto :fail
if not exist "%RELEASES_DIR%" mkdir "%RELEASES_DIR%" || goto :fail

REM Etape 3 : Copie par LISTE BLANCHE (garantit que .env, storage/, *.sqlite* ne sont JAMAIS inclus)
echo [3/5] Copie des fichiers de production ^(liste blanche stricte^)...

REM Dossiers Laravel essentiels
call :copy_dir "app" "" ""
if errorlevel 1 goto :fail

call :copy_dir "bootstrap" "cache ssr" ""
if errorlevel 1 goto :fail

call :copy_dir "config" "" ""
if errorlevel 1 goto :fail

REM database/ : uniquement migrations, seeders, factories (JAMAIS *.sqlite*)
if exist "%ROOT_DIR%\database\migrations" (
    call :copy_dir "database\migrations" "" "*.sqlite *.sqlite-wal *.sqlite-shm *.sqlite-journal"
    if errorlevel 1 goto :fail
)
if exist "%ROOT_DIR%\database\seeders" (
    call :copy_dir "database\seeders" "" "*.sqlite*"
    if errorlevel 1 goto :fail
)
if exist "%ROOT_DIR%\database\factories" (
    call :copy_dir "database\factories" "" "*.sqlite*"
    if errorlevel 1 goto :fail
)

if exist "%ROOT_DIR%\docs" (
    call :copy_dir "docs" "" ""
    if errorlevel 1 goto :fail
)

REM sdks/<sdk>/ : uniquement README.md et docs/ (ou doc/) pour le lecteur /docs (sans code source ni node_modules)
if exist "%ROOT_DIR%\sdks" (
    for /D %%D in ("%ROOT_DIR%\sdks\*") do (
        set "SDK_NAME=%%~nxD"
        set "SDK_HAS_DOCS=0"
        if exist "%%~fD\docs" set "SDK_HAS_DOCS=1"
        if exist "%%~fD\doc" set "SDK_HAS_DOCS=1"
        if exist "%%~fD\README.md" set "SDK_HAS_DOCS=1"

        if "!SDK_HAS_DOCS!"=="1" (
            if not exist "%STAGE_DIR%\sdks\!SDK_NAME!" mkdir "%STAGE_DIR%\sdks\!SDK_NAME!" >nul 2>&1

            for /f "delims=" %%R in ('dir /B /A:-D "%%~fD\README.md" 2^>nul') do (
                copy /Y "%%~fD\%%R" "%STAGE_DIR%\sdks\!SDK_NAME!\%%R" >nul
                if errorlevel 1 (
                    echo [ERREUR] Impossible de copier sdks\!SDK_NAME!\%%R
                    goto :fail
                )
            )

            if exist "%%~fD\docs" (
                call :copy_dir "sdks\!SDK_NAME!\docs" "" ""
                if errorlevel 1 goto :fail
            )

            if exist "%%~fD\doc" (
                call :copy_dir "sdks\!SDK_NAME!\doc" "" ""
                if errorlevel 1 goto :fail
            )
        )
    )
)

REM public/ : inclut public\build, EXCLUT public\storage (symlink prod), public\.htaccess et public\hot
call :copy_dir "public" "storage" "hot .htaccess fonts-manifest.dev.json"
if errorlevel 1 goto :fail

call :copy_dir "resources" "" ""
if errorlevel 1 goto :fail

call :copy_dir "routes" "" ""
if errorlevel 1 goto :fail

REM Fichiers racine indispensables (JAMAIS .env)
for %%F in (artisan composer.json composer.lock package.json package-lock.json .env.example) do (
    if exist "%ROOT_DIR%\%%F" (
        copy /Y "%ROOT_DIR%\%%F" "%STAGE_DIR%\%%F" >nul
        if errorlevel 1 (
            echo [ERREUR] Impossible de copier %%F
            goto :fail
        )
    )
)

REM Dossier realtime/ optionnel (JAMAIS realtime\.env ni realtime\node_modules)
if "%INCLUDE_REALTIME%"=="1" (
    echo       + Inclusion de realtime/ ^(sans .env ni node_modules^)...
    mkdir "%STAGE_DIR%\realtime" >nul 2>&1
    if exist "%ROOT_DIR%\realtime\dist" (
        call :copy_dir "realtime\dist" "" ""
        if errorlevel 1 goto :fail
    )
    if exist "%ROOT_DIR%\realtime\src" (
        call :copy_dir "realtime\src" "" ""
        if errorlevel 1 goto :fail
    )
    if exist "%ROOT_DIR%\realtime\deploy" (
        call :copy_dir "realtime\deploy" "" ""
        if errorlevel 1 goto :fail
    )
    for %%F in (package.json package-lock.json tsconfig.json Dockerfile .env.example) do (
        if exist "%ROOT_DIR%\realtime\%%F" (
            copy /Y "%ROOT_DIR%\realtime\%%F" "%STAGE_DIR%\realtime\%%F" >nul
        )
    )
)

REM Dossier vendor/ optionnel
if "%INCLUDE_VENDOR%"=="1" (
    echo       + Inclusion de vendor/ ^(cela peut prendre quelques secondes^)...
    call :copy_dir "vendor" ".git" ""
    if errorlevel 1 goto :fail
)

REM Etape 4 : Audit de securite avant compression (double verrou anti-ecrasement)
echo [4/5] Verification de securite anti-ecrasement...

set "SAFETY_FAILED=0"
if exist "%STAGE_DIR%\.env" set "SAFETY_FAILED=1" & echo [SECURITE] .env detecte dans le staging !
if exist "%STAGE_DIR%\.env.production" set "SAFETY_FAILED=1" & echo [SECURITE] .env.production detecte !
if exist "%STAGE_DIR%\storage" set "SAFETY_FAILED=1" & echo [SECURITE] storage\ detecte dans le staging !
if exist "%STAGE_DIR%\database\database.sqlite" set "SAFETY_FAILED=1" & echo [SECURITE] database.sqlite detecte !
if exist "%STAGE_DIR%\public\storage" set "SAFETY_FAILED=1" & echo [SECURITE] public\storage detecte !
if exist "%STAGE_DIR%\public\.htaccess" set "SAFETY_FAILED=1" & echo [SECURITE] public\.htaccess detecte !
if exist "%STAGE_DIR%\public\hot" set "SAFETY_FAILED=1" & echo [SECURITE] public\hot detecte !
if exist "%STAGE_DIR%\realtime\.env" set "SAFETY_FAILED=1" & echo [SECURITE] realtime\.env detecte !

for /R "%STAGE_DIR%" %%S in (*.sqlite *.sqlite-wal *.sqlite-shm *.sqlite-journal) do (
    set "SAFETY_FAILED=1"
    echo [SECURITE] Fichier SQLite detecte : %%S
)

if "%SAFETY_FAILED%"=="1" (
    echo [ERREUR] L'audit de securite a bloque la creation de l'archive pour proteger la production.
    goto :fail
)
echo       OK - Aucun fichier sensible ^(.env, storage/, *.sqlite*, public/storage, public/.htaccess, public/hot^) present.

REM Generer l'horodatage fiable independant de la langue Windows
for /f "usebackq delims=" %%T in (`powershell -NoProfile -Command "Get-Date -Format 'yyyyMMdd-HHmmss'"`) do set "STAMP=%%T"
if "%STAMP%"=="" set "STAMP=latest"

if /I "%ARCHIVE_FORMAT%"=="targz" (
    set "ARCHIVE_NAME=zenbase-release-%STAMP%.tar.gz"
    set "ARCHIVE_PATH=%RELEASES_DIR%\!ARCHIVE_NAME!"
    echo [5/5] Compression en .tar.gz : !ARCHIVE_NAME!...
    tar -czf "!ARCHIVE_PATH!" -C "%STAGE_DIR%" .
) else (
    set "ARCHIVE_NAME=zenbase-release-%STAMP%.zip"
    set "ARCHIVE_PATH=%RELEASES_DIR%\!ARCHIVE_NAME!"
    echo [5/5] Compression en .zip : !ARCHIVE_NAME!...
    tar -a -cf "!ARCHIVE_PATH!" -C "%STAGE_DIR%" .
)

if errorlevel 1 (
    echo [ERREUR] Echec lors de la creation de l'archive.
    goto :fail
)

REM Nettoyage du dossier temporaire
rmdir /S /Q "%DEPLOY_DIR%\.tmp" >nul 2>&1

REM Calcul de la taille en Mo
for %%A in ("!ARCHIVE_PATH!") do set "BYTES=%%~zA"
for /f "usebackq delims=" %%M in (`powershell -NoProfile -Command "[math]::Round(!BYTES! / 1MB, 2)"`) do set "SIZE_MB=%%M"

echo.
echo ============================================================================
echo   ARCHIVE PRETE POUR LA PRODUCTION
echo ============================================================================
echo   Fichier : !ARCHIVE_PATH!
echo   Taille  : !SIZE_MB! Mo
echo.
echo   ELEMENTS PROTEGES ^(EXCLUS DE L'ARCHIVE^) :
echo     - .env, .env.production, realtime/.env
echo     - storage/ ^(bases SQLite tenants app_*.sqlite, uploads, logs, sessions^)
echo     - database/*.sqlite* ^(base centrale SQLite^)
echo     - public/storage ^(lien symbolique^), public/.htaccess et public/hot
echo     - bootstrap/cache/*.php ^(caches locaux Windows^)
echo     - node_modules/, .git/, tests/, deployment/
echo.
echo   ETAPES SUR LE SERVEUR DE PRODUCTION :
echo     1. Sauvegarder la base centrale + storage/app/tenants
echo     2. php artisan down --retry=60
echo     3. Transferer et extraire !ARCHIVE_NAME! a la racine du projet sur le serveur :
if /I "%ARCHIVE_FORMAT%"=="targz" (
    echo        tar -xzf !ARCHIVE_NAME!
) else (
    echo        unzip -o !ARCHIVE_NAME!
)
if "%INCLUDE_VENDOR%"=="0" (
    echo     4. composer install --no-dev --optimize-autoloader
)
echo     5. php artisan migrate --force
echo     6. php artisan optimize:clear ^&^& php artisan optimize ^&^& php artisan queue:restart
echo     7. php artisan up
if "%INCLUDE_REALTIME%"=="1" (
    echo     8. npm --prefix realtime ci --omit=dev ^&^& sudo systemctl restart zenbase-realtime
)
echo ============================================================================
echo.

if "%AUTO_YES%"=="0" pause
exit /b 0

REM ----------------------------------------------------------------------------
REM Sous-routine : copie robuste via robocopy (codes 0..7 = succes, >=8 = erreur)
REM   %1 = chemin relatif depuis ROOT_DIR
REM   %2 = dossiers a exclure (/XD)
REM   %3 = fichiers a exclure (/XF)
REM ----------------------------------------------------------------------------
:copy_dir
set "REL_PATH=%~1"
set "EXCL_DIRS=%~2"
set "EXCL_FILES=%~3"
set "SRC=%ROOT_DIR%\%REL_PATH%"
set "DST=%STAGE_DIR%\%REL_PATH%"

if not exist "%SRC%" exit /b 0

set "RC_ARGS=/E /NFL /NDL /NJH /NJS /NC /NS /NP"
if not "%EXCL_DIRS%"=="" set "RC_ARGS=%RC_ARGS% /XD %EXCL_DIRS%"
if not "%EXCL_FILES%"=="" set "RC_ARGS=%RC_ARGS% /XF %EXCL_FILES%"

robocopy "%SRC%" "%DST%" %RC_ARGS% >nul
if errorlevel 8 (
    echo [ERREUR] Echec robocopy pour "%REL_PATH%" ^(code !ERRORLEVEL!^)
    exit /b 1
)
exit /b 0

:fail
if exist "%DEPLOY_DIR%\.tmp" rmdir /S /Q "%DEPLOY_DIR%\.tmp" >nul 2>&1
echo.
echo [ECHEC] La generation de l'archive a ete interrompue.
if "%AUTO_YES%"=="0" pause
exit /b 1
