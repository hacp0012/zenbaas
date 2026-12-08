# Déploiement par Archive Sécurisée — Zenbase

Ce dossier contient le script Windows [build-release.bat](./build-release.bat) permettant de générer une archive de production **100 % sûre** (`.zip` ou `.tar.gz`), prête à être transférée et extraite sur votre serveur **sans jamais écraser vos données ni votre configuration de production**.

> Pour la procédure complète de déploiement manuel via Git, sauvegardes et migrations sans perte, consultez [../manual_deployment.md](../manual_deployment.md).

---

## 1. Générer une archive sur Windows

### Mode interactif (recommandé)

Double-cliquez sur **`deployment\build-release.bat`** (ou lancez-le depuis un terminal). Appuyez simplement sur `Entrée` pour accepter les valeurs par défaut :

1. **Lancer `npm run build` avant d'archiver ?** (`O` par défaut) — compile les assets Vite dans `public/build/`.
2. **Inclure `realtime/` ?** (`N` par défaut) — n'inclut que le code compilé et `package.json`, **sans `.env` ni `node_modules`**.
3. **Inclure `vendor/` ?** (`N` par défaut) — cochez `o` uniquement si Composer n'est pas installé sur votre serveur.
4. **Format de l'archive** : `[1] .zip` (cPanel / aaPanel / Windows, par défaut) ou `[2] .tar.gz` (VPS Linux).

### Mode ligne de commande (non interactif)

```bat
REM Archive .zip standard avec npm run build automatique
deployment\build-release.bat --yes

REM Archive .tar.gz sans relancer npm run build, avec le serveur realtime/
deployment\build-release.bat --yes --no-build --with-realtime --targz

REM Archive .zip autonome incluant vendor/ (serveur sans Composer)
deployment\build-release.bat --yes --with-vendor
```

Options disponibles :

- `--yes` / `-y` : mode non interactif (utilise les options par défaut + drapeaux passés)
- `--no-build` : ignore `npm run build` (si déjà compilé)
- `--with-realtime` : inclut `realtime/` (hors `.env`, `node_modules/`, `tests/`)
- `--with-vendor` : inclut `vendor/`
- `--zip` / `--targz` : choisit le format de sortie

Les archives générées sont enregistrées dans `deployment\releases\zenbase-release-YYYYMMDD-HHMMSS.zip` (ou `.tar.gz`). Ce dossier est ignoré par Git via [deployment/.gitignore](./.gitignore).

---

## 2. Ce qui est protégé (exclu) vs inclus

Le script utilise une **copie par liste blanche** suivie d'un **audit de sécurité automatique** qui bloque la création de l'archive si un fichier sensible est détecté.

### Toujours EXCLUS (jamais écrasés en production)

- `.env`, `.env.production`, `.env.backup`, `realtime/.env`
- `storage/` _(protège les bases SQLite des apps clients `storage/app/tenants/app\__.sqlite`, les fichiers uploadés, les logs et les sessions)\*
- `database/*.sqlite*` _(protège la base centrale SQLite si utilisée)_
- `public/storage` _(protège le lien symbolique `storage:link`)_ et `public/hot`
- `bootstrap/cache/*.php` _(évite d'importer des caches Windows sur Linux)_
- `node_modules/`, `.git/`, `tests/`, `deployment/`, outils de dev

### Toujours INCLUS

- `app/`, `bootstrap/` _(hors `cache/` et `ssr/`)_, `config/`, `database/migrations/` _(+ `seeders/`, `factories/`)_, `docs/`, `sdks/*/README.md` et `sdks/*/docs/` / `sdks/*/doc/` _(documentation des SDKs uniquement)_, `public/` _(dont `public/build/`, hors `.htaccess`)_, `resources/`, `routes/`
- `artisan`, `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `.env.example`

---

## 3. Étapes sur le serveur de production après transfert

1. **Sauvegarder la base centrale et les bases clients** :

    ```bash
    mkdir -p ~/backups
    # Base centrale MySQL/MariaDB :
    mysqldump -u VOTRE_USER -p VOTRE_DB > ~/backups/central_$(date +%F_%H%M).sql
    # OU base centrale SQLite :
    # cp database/database.sqlite ~/backups/central_$(date +%F_%H%M).sqlite

    # Bases SQLite des applications clients :
    tar -czf ~/backups/tenants_$(date +%F_%H%M).tar.gz storage/app/tenants
    ```

2. **Passer brièvement en maintenance et extraire l'archive à la racine du projet** :

    ```bash
    php artisan down --retry=60

    # Si .zip :
    unzip -o zenbase-release-YYYYMMDD-HHMMSS.zip
    # OU si .tar.gz :
    # tar -xzf zenbase-release-YYYYMMDD-HHMMSS.tar.gz
    ```

3. **Mettre à jour les dépendances, migrer sans perte et rafraîchir les caches** :

    ```bash
    # Ignorer si vous avez utilisé --with-vendor :
    composer install --no-dev --optimize-autoloader

    # Applique uniquement les nouvelles migrations (aucune donnée supprimée) :
    php artisan migrate --force

    php artisan optimize:clear
    php artisan optimize
    php artisan queue:restart
    php artisan up
    ```

4. **Si l'option `--with-realtime` a été utilisée** :

    ```bash
    npm --prefix realtime ci --omit=dev
    sudo systemctl restart zenbase-realtime
    ```

5. **Nettoyer l'archive uploadée et vérifier les droits si besoin** :
    ```bash
    rm -f zenbase-release-YYYYMMDD-HHMMSS.zip
    chown -R www-data:www-data storage bootstrap/cache
    ```

## Update node version

`nvm install --lts`
