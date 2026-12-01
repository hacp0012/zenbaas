# Guide de Déploiement & Migrations Sans Perte — Zenbase

Ce guide décrit la procédure sûre pour déployer une nouvelle version de **Zenbase** sur un serveur en production **sans jamais perdre les données existantes** (comptes, applications, bases clients, fichiers).

---

## 1. Comprendre les 2 couches de données de Zenbase

Zenbase repose sur deux niveaux de stockage distincts :

1. **Base centrale** (MySQL/MariaDB/PostgreSQL ou `database/database.sqlite` selon votre fichier `.env`)
   - Contient les comptes Zenbase (`users`), les applications (`apps`), les clés API/Push, les réglages plateforme (`platform_settings`), les logs (`app_logs`) et le support (`support_messages`).
   - Se met à jour de manière incrémentale et **sans perte** via `php artisan migrate --force`.

2. **Bases SQLite des applications clients (`storage/app/tenants/app_*.sqlite`) et fichiers uploadés (`storage/app/`)**
   - **Aucune migration manuelle à lancer pour les bases tenants !**
   - `App\Services\TenantManagerService::ensureSchemaInitialized()` applique automatiquement et sans perte les nouvelles tables (`push_devices`, `push_topics`, `push_messages`, etc.) et nouvelles colonnes (`collections.rules`, `collections.schema`, `auth_users.name`, etc.) dès qu'une application est sollicitée.

> **Règle absolue lors d'un transfert FTP / SFTP / copie manuelle :**
> N'écrasez **jamais** les fichiers/dossiers suivants sur le serveur de production :
> - `.env`
> - `storage/` (contient `storage/app/tenants/*.sqlite` et les fichiers stockés)
> - `database/database.sqlite` (si votre base centrale utilise SQLite)
>
> Avec `git pull`, ces éléments sont déjà protégés par `.gitignore`, `database/.gitignore` et `storage/app/.gitignore`.

---

## 2. La règle d'or des migrations Laravel

### Commandes SÛRES en production

```bash
# Voir l'état des migrations (Ran / Pending) sans rien modifier
php artisan migrate:status

# Simuler les migrations en attente et afficher le SQL exact sans l'exécuter
php artisan migrate --pretend --force

# Appliquer UNIQUEMENT les nouvelles migrations (ne supprime aucune donnée)
php artisan migrate --force
```

Laravel enregistre dans la table `migrations` la liste des fichiers déjà exécutés. `php artisan migrate --force` n'exécute **que les nouveaux fichiers** de `database/migrations/` (ajout de nouvelles tables ou colonnes).

### Commandes INTERDITES en production

Ne lancez **JAMAIS** ces commandes sur un serveur contenant des données réelles :

- ❌ `php artisan migrate:fresh` *(supprime toutes les tables !)*
- ❌ `php artisan migrate:refresh` *(annule et recrée toutes les tables !)*
- ❌ `php artisan migrate:reset` *(annule toutes les migrations !)*
- ❌ `php artisan db:wipe` *(vide complètement la base de données !)*

---

## 3. Procédure complète de déploiement sans perte

### Étape 1 — Sauvegarde rapide avant toute mise à jour

Créez toujours une sauvegarde datée avant de déployer :

```bash
mkdir -p ~/backups

# Option A : Si la base centrale est MySQL / MariaDB
mysqldump -u VOTRE_USER -p VOTRE_DB > ~/backups/central_$(date +%F_%H%M).sql

# Option B : Si la base centrale est PostgreSQL
pg_dump -U VOTRE_USER VOTRE_DB > ~/backups/central_$(date +%F_%H%M).sql

# Option C : Si la base centrale est SQLite
cp database/database.sqlite ~/backups/central_$(date +%F_%H%M).sqlite

# Sauvegarder toutes les bases SQLite des applications clients (tenants)
tar -czf ~/backups/tenants_$(date +%F_%H%M).tar.gz storage/app/tenants
```

### Étape 2 — Mise à jour du code et exécution des migrations

```bash
# 1. Passer brièvement en mode maintenance (évite les écritures concurrentes pendant la migration)
php artisan down --retry=60

# 2. Récupérer la nouvelle version du code
git pull origin main

# 3. Installer les dépendances PHP de production
composer install --no-dev --optimize-autoloader

# 4. Vérifier les migrations en attente puis les exécuter sans perte
php artisan migrate:status
php artisan migrate --force

# 5. Recompiler le frontend (ignorer si vous transférez déjà public/build/ compilé en local)
npm ci
npm run build

# 6. Rafraîchir les caches Laravel et redémarrer les workers de file d'attente
php artisan optimize:clear
php artisan optimize
php artisan queue:restart

# 7. Remettre l'application en ligne
php artisan up
```

### Étape 3 — Serveur Realtime / Push Node.js (uniquement si `realtime/` a changé)

Si la mise à jour inclut des modifications dans le dossier `realtime/` :

```bash
npm --prefix realtime ci
npm --prefix realtime run build
sudo systemctl restart zenbase-realtime
```

*(Note : le mode Live des interfaces Dashboard/Admin réutilise le serveur Realtime déjà déployé sans nécessiter de modification côté Node.js.)*

---

## 4. Bonnes pratiques & Pièges courants à éviter

### 1. Ne jamais modifier une migration déjà déployée en production
Si vous devez ajouter une colonne à une table existante (ex. `users` ou `apps`), créez **toujours une nouvelle migration** :

```bash
php artisan make:migration add_ma_colonne_to_apps_table
```

Privilégiez toujours `->nullable()` ou `->default(...)` pour que l'ajout soit compatible avec les lignes déjà présentes en base.

### 2. Erreur « Table already exists » ou « Column already exists »
Si une migration échoue parce qu'une table ou une colonne existe déjà (ex. ajout manuel précédent ou migration interrompue) :
- **Ne faites surtout pas** `migrate:fresh`.
- Inspectez l'état exact avec `php artisan migrate:status`.
- Protégez l'ajout dans la migration avec `if (! Schema::hasTable(...))` ou `if (! Schema::hasColumn(...))`, puis relancez `php artisan migrate --force`.

### 3. Permissions sur `storage/` et `bootstrap/cache/`
Si vous exécutez des commandes en `root`, de nouveaux fichiers de cache/logs ou bases SQLite peuvent devenir illisibles par Apache/Nginx/PHP-FPM. Rétablissez les droits si nécessaire :

```bash
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

### 4. Restaurer une sauvegarde en cas de problème

```bash
# Restaurer la base centrale MySQL / MariaDB
mysql -u VOTRE_USER -p VOTRE_DB < ~/backups/central_YYYY-MM-DD_HHMM.sql

# OU restaurer la base centrale SQLite
cp ~/backups/central_YYYY-MM-DD_HHMM.sqlite database/database.sqlite

# Restaurer les bases SQLite des applications clients
tar -xzf ~/backups/tenants_YYYY-MM-DD_HHMM.tar.gz -C .
```
