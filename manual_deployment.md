# Guide Complet de Déploiement & Migrations Sans Perte — Zenbase

Ce guide couvre :
1. **Le déploiement complet sur un serveur neuf** (toutes les dépendances, extensions PHP, Redis, SQLite WAL, `.env`, Nginx, services `systemd` et vérifications indispensables pour ne rien oublier).
2. **Les mises à jour et migrations sans perte** sur un serveur déjà en production.

---

## 1. Comprendre les 3 couches de stockage de Zenbase

Zenbase repose sur une architecture **SQLite + Redis** volontairement légère et souveraine :

1. **Base centrale SQLite (`database/database.sqlite` en mode WAL)**
   - Contient les comptes Zenbase (`users`), les applications (`apps`), les clés API/Push, les règles CORS (`app_cors`), les réglages plateforme (`platform_settings`), les logs (`app_logs`) et le support (`support_messages`).
   - Se met à jour de manière incrémentale et **sans perte** via `php artisan migrate --force`.
   - **Ne basculez pas la base centrale vers MySQL ou PostgreSQL** : la montée en charge est assurée par Redis (cache + rate limiting + buffers d'écriture groupés).

2. **Bases SQLite des applications clients (`storage/app/tenants/app_*.sqlite`) et fichiers (`storage/app/`)**
   - Une base SQLite WAL dédiée par application client (`collections`, `records`, `auth_users`, `push_*`).
   - **Aucune migration manuelle à lancer pour les bases tenants !**
   - `App\Services\TenantManagerService` vérifie le schéma via `PRAGMA user_version` (une seule fois par version de schéma) et applique automatiquement les nouvelles tables/colonnes dès qu'une application est sollicitée.

3. **Redis (Cache passerelle, Rate Limiter & Buffers d'écriture asynchrones)**
   - Absorbe le trafic haute fréquence hors de SQLite : résolution cachée des clés API/CORS, compteurs de rate limiting (`throttle:zenbase-*`), buffer asynchrone des `AppLog` (`zenbase:buffer:app_logs`) et compteurs `api_calls_count` (`zenbase:buffer:api_calls`).
   - Le service `zenbase-buffers` (`php artisan zenbase:flush-buffers --daemon`) vide ces buffers dans la base centrale SQLite en **transactions groupées**.

> **Règle absolue lors d'un transfert FTP / SFTP / copie manuelle :**
> N'écrasez **jamais** les fichiers/dossiers suivants sur le serveur de production :
> - `.env` et `realtime/.env`
> - `storage/` (contient `storage/app/tenants/*.sqlite` et les fichiers stockés)
> - `database/database.sqlite` (ainsi que `database.sqlite-wal` et `database.sqlite-shm`)

---

## 2. Déploiement sur un NOUVEAU serveur (Checklist complète)

Suivez toutes les étapes dans l'ordre lors d'une première installation sur un VPS vierge (Ubuntu 22.04 / 24.04 ou Debian 12).

### Étape 2.1 — Paquets système et extensions PHP obligatoires

Installez PHP **8.3+** (8.5 recommandé), Composer, Node.js **20+**, **Redis**, Nginx et les extensions PHP requises :

```bash
sudo apt update && sudo apt upgrade -y

# PHP + extensions obligatoires (adaptez la version php8.4 / php8.5 selon votre dépôt)
sudo apt install -y \
  php-fpm php-cli php-sqlite3 php-pdo php-mbstring php-xml \
  php-curl php-zip php-bcmath php-intl php-redis php-gd php-imagick \
  nginx redis-server git unzip curl certbot python3-certbot-nginx

# Vérifier que les extensions critiques sont bien chargées
php -m | grep -iE "pdo_sqlite|sqlite3|redis|mbstring|openssl|curl|gd|imagick|pcntl"
```

> **Ne manquez pas `php-redis` !** Sans cette extension, `REDIS_CLIENT=phpredis` échouera et le cache/buffers Redis ne fonctionneront pas.

### Étape 2.2 — Configurer Redis pour Zenbase

Activez Redis au démarrage et sécurisez sa politique mémoire afin qu'il n'évince jamais les buffers d'écriture en attente :

```bash
sudo systemctl enable --now redis-server
redis-cli ping
# Réponse attendue : PONG
```

Dans `/etc/redis/redis.conf`, vérifiez :
```conf
bind 127.0.0.1 ::1
protected-mode yes
maxmemory 256mb
maxmemory-policy noeviction
appendonly yes
```

Puis redémarrez Redis :
```bash
sudo systemctl restart redis-server
```

### Étape 2.3 — Cloner le projet, installer les dépendances et préparer les dossiers

```bash
sudo mkdir -p /var/www/zenbase
sudo chown -R $USER:www-data /var/www/zenbase
cd /var/www/zenbase

git clone <URL_DU_DEPOT> .

# Dépendances PHP de production
composer install --no-dev --optimize-autoloader

# Build frontend (Vite + Inertia React)
npm ci
npm run build

# Build du serveur Realtime / Push / JS Functions
npm --prefix realtime ci
npm --prefix realtime run build

# Créer la base centrale SQLite et les répertoires de données
mkdir -p database storage/app/tenants storage/logs bootstrap/cache
touch database/database.sqlite

# Permissions strictes pour Nginx / PHP-FPM / workers
sudo chown -R www-data:www-data database storage bootstrap/cache
sudo chmod -R 775 database storage bootstrap/cache
```

### Étape 2.4 — Configuration complète du fichier `.env` (Laravel)

Copiez `.env.example` vers `.env` et configurez **tous** les blocs ci-dessous :

```bash
cp .env.example .env
php artisan key:generate
```

#### Bloc A — Application & URL
```dotenv
APP_NAME=Zenbase
APP_ENV=production
APP_DEBUG=false
APP_URL=https://zenbase.votre-domaine.tld
APP_LOCALE=fr
APP_FALLBACK_LOCALE=en
```

#### Bloc B — Base centrale SQLite (WAL optimisé — ne pas passer sur MySQL/PostgreSQL)
```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/var/www/zenbase/database/database.sqlite
DB_FOREIGN_KEYS=true
DB_SQLITE_JOURNAL_MODE=WAL
DB_SQLITE_SYNCHRONOUS=NORMAL
DB_SQLITE_BUSY_TIMEOUT=5000
DB_SQLITE_TRANSACTION_MODE=IMMEDIATE
```

#### Bloc C — Redis (Cache, Rate Limiting, Sessions & Queues)

**Option 1 — Connexion TCP standard (VPS dédié avec `redis-server` sur `127.0.0.1:6379`) :**
```dotenv
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
REDIS_DB=0
REDIS_CACHE_DB=1

CACHE_STORE=redis
SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=null
QUEUE_CONNECTION=redis
```

**Option 2 — Connexion par Socket Unix (hébergements managés / mutualisés fournissant un chemin du type `unix:///home/sys/redis.sock`) :**
```dotenv
REDIS_CLIENT=phpredis
# Laissez REDIS_URL vide ou commenté : Laravel/phpredis ne mappe pas correctement unix:// via REDIS_URL
# REDIS_URL=
REDIS_HOST=/home/sys/redis.sock
REDIS_PORT=0
REDIS_PASSWORD=null
REDIS_DB=0
REDIS_CACHE_DB=1

CACHE_STORE=redis
SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=null
QUEUE_CONNECTION=redis
```

> **Points d'attention (Socket Unix & CLI) :**
> - **`REDIS_PORT=0` est obligatoire** avec `phpredis` pour forcer le mode socket Unix (sinon vous aurez `RedisException: Connection refused`). Selon la version de `phpredis`, utilisez `/home/sys/redis.sock` (ou `unix:///home/sys/redis.sock`, toujours avec `REDIS_PORT=0`).
> - Si votre hébergeur fournit un mot de passe Redis, indiquez-le dans `REDIS_PASSWORD=...`.
> - Après toute modification du `.env`, videz et reconstruisez le cache Laravel (`php artisan config:clear && php artisan optimize`) puis redémarrez `zenbase-buffers` et `zenbase-queue`.
> - Si vous obtenez `Permission denied` sur le socket, vérifiez les droits avec `ls -la /home/sys/redis.sock` (l'utilisateur PHP doit avoir accès en lecture/écriture).
> - Si votre serveur possède plusieurs versions de PHP et que la CLI renvoie `Class "Redis" not found`, vérifiez quel binaire CLI charge `redis` (`which -a php php8.3 php8.4 php8.5` puis `php8.x -m | grep -i redis`) et utilisez ce chemin exact dans les services `systemd` et la tâche cron.

#### Bloc D — Performance : Cache passerelle & Buffers Redis asynchrones (Palier 1)
> **Indispensable en production** : déporte les écritures `AppLog` et `api_calls_count` dans Redis pour protéger SQLite central.
```dotenv
ZENBASE_GATEWAY_CACHE_ENABLED=true
ZENBASE_GATEWAY_CACHE_TTL=60

ZENBASE_BUFFER_DRIVER=redis
ZENBASE_BUFFER_REDIS_CONNECTION=default
ZENBASE_APP_LOGS_BUFFER_KEY=zenbase:buffer:app_logs
ZENBASE_APP_LOGS_BUFFER_MAX_SIZE=50000
ZENBASE_API_CALLS_BUFFER_KEY=zenbase:buffer:api_calls
ZENBASE_BUFFER_FLUSH_BATCH_SIZE=500
```

#### Bloc E — Passkeys / WebAuthn (HTTPS obligatoire)
```dotenv
PASSKEYS_RELYING_PARTY_ID=zenbase.votre-domaine.tld
PASSKEYS_RELYING_PARTY_NAME=Zenbase
PASSKEYS_USER_HANDLE_SECRET=REMPLACER_PAR_UNE_CHAINE_ALEATOIRE_64_CARACTERES
PASSKEYS_ALLOWED_ORIGINS=https://zenbase.votre-domaine.tld
```

#### Bloc F — Serveur Realtime (WebSockets / SSE), Push & Web Functions JS
Générez un secret partagé robuste (`openssl rand -hex 32`) et reportez-le à l'identique dans `realtime/.env` :
```dotenv
ZENBASE_REALTIME_ENABLED=true
ZENBASE_REALTIME_PUBLIC_URL=https://realtime.votre-domaine.tld
ZENBASE_REALTIME_INTERNAL_URL=http://127.0.0.1:6002
ZENBASE_REALTIME_SECRET=REMPLACER_PAR_OPENSSL_RAND_HEX_32
ZENBASE_REALTIME_TOKEN_TTL=300
ZENBASE_REALTIME_PUBLISH_TIMEOUT_MS=1500

ZENBASE_JS_FUNCTIONS_ENABLED=true
ZENBASE_JS_FUNCTIONS_TIMEOUT_MS=5000
ZENBASE_JS_FUNCTIONS_MAX_RPC_ROUNDS=25
```

#### Bloc G — Stockage, Images, E-mail SMTP & CLI Admin
```dotenv
FILESYSTEM_DISK=local
ZENBASE_STORAGE_MAX_UPLOAD_MB=100
ZENBASE_IMAGES_ENABLED=true
ZENBASE_IMAGES_DRIVER=auto

MAIL_MAILER=smtp
MAIL_HOST=smtp.votre-fournisseur.tld
MAIL_PORT=587
MAIL_USERNAME=votre-user
MAIL_PASSWORD=votre-mot-de-passe
MAIL_FROM_ADDRESS="no-reply@votre-domaine.tld"
MAIL_FROM_NAME="${APP_NAME}"

# Toujours garder à false en production (n'activer que ponctuellement pour créer/réinitialiser un admin)
ZENBASE_ADMIN_CLI_ENABLED=false
```

### Étape 2.5 — Configuration du serveur Realtime (`realtime/.env`)

```bash
cp realtime/.env.example realtime/.env
```

Éditez `realtime/.env` :
```dotenv
PORT=6002
HOST=127.0.0.1
# DOIT être strictement identique à ZENBASE_REALTIME_SECRET dans le .env Laravel
ZENBASE_REALTIME_SECRET=REMPLACER_PAR_OPENSSL_RAND_HEX_32

HEARTBEAT_INTERVAL_MS=30000
SSE_KEEPALIVE_INTERVAL_MS=25000
MAX_CHANNELS_PER_CONNECTION=50
MAX_MESSAGES_PER_SECOND=30
INTERNAL_TIMESTAMP_TOLERANCE_SECONDS=60
```

### Étape 2.6 — Initialiser la base centrale, les liens symboliques et le compte Admin

```bash
cd /var/www/zenbase
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan storage:link
sudo -u www-data php artisan optimize

# Créer le premier administrateur (en passant temporairement ZENBASE_ADMIN_CLI_ENABLED=true uniquement pour cette commande)
sudo -u www-data ZENBASE_ADMIN_CLI_ENABLED=true php artisan zenbase:admin
```

### Étape 2.7 — Configuration PHP-FPM & Nginx

1. **PHP-FPM** (`/etc/php/8.x/fpm/php.ini`) :
   ```ini
   upload_max_filesize = 100M
   post_max_size = 105M
   memory_limit = 256M
   max_execution_time = 60
   opcache.enable = 1
   opcache.memory_consumption = 128
   opcache.interned_strings_buffer = 16
   opcache.max_accelerated_files = 10000
   opcache.validate_timestamps = 0
   ```
   *(Avec `opcache.validate_timestamps = 0`, rechargez PHP-FPM à chaque déploiement : `sudo systemctl reload php8.x-fpm`.)*

2. **Nginx — Application Zenbase** (`/etc/nginx/sites-available/zenbase.conf`) :
   ```nginx
   server {
       listen 80;
       server_name zenbase.votre-domaine.tld;
       root /var/www/zenbase/public;
       index index.php;

       client_max_body_size 105M;

       location / {
           try_files $uri $uri/ /index.php?$query_string;
       }

       location ~ \.php$ {
           include snippets/fastcgi-php.conf;
           fastcgi_pass unix:/run/php/php8.4-fpm.sock;
           fastcgi_read_timeout 60;
       }

       location ~ /\.(?!well-known).* {
           deny all;
       }
   }
   ```

3. **Nginx — Reverse proxy Realtime (WebSocket + SSE)** (`/etc/nginx/sites-available/zenbase-realtime.conf`) :
   ```nginx
   server {
       listen 80;
       server_name realtime.votre-domaine.tld;

       location / {
           proxy_pass http://127.0.0.1:6002;
           proxy_http_version 1.1;
           proxy_set_header Upgrade $http_upgrade;
           proxy_set_header Connection "upgrade";
           proxy_set_header Host $host;
           proxy_set_header X-Real-IP $remote_addr;
           proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
           proxy_set_header X-Forwarded-Proto $scheme;
           proxy_buffering off;
           proxy_cache off;
           proxy_read_timeout 3600s;
           proxy_send_timeout 3600s;
       }
   }
   ```

4. **Activer les sites et le HTTPS (Certbot)** :
   ```bash
   sudo ln -s /etc/nginx/sites-available/zenbase.conf /etc/nginx/sites-enabled/
   sudo ln -s /etc/nginx/sites-available/zenbase-realtime.conf /etc/nginx/sites-enabled/
   sudo nginx -t && sudo systemctl reload nginx
   sudo certbot --nginx -d zenbase.votre-domaine.tld -d realtime.votre-domaine.tld
   ```

### Étape 2.8 — Services d'arrière-plan obligatoires (`systemd` + Cron)

Sur un nouveau serveur, **3 services `systemd` + 1 tâche cron** doivent être configurés pour un fonctionnement complet :

#### 1. Serveur Realtime / Push / JS Functions (`/etc/systemd/system/zenbase-realtime.service`)
```ini
[Unit]
Description=Zenbase Realtime, Push & JS Functions Server
After=network.target

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/zenbase/realtime
ExecStart=/usr/bin/node /var/www/zenbase/realtime/dist/index.js
Restart=always
RestartSec=3
Environment=NODE_ENV=production

[Install]
WantedBy=multi-user.target
```

#### 2. Flusher des buffers Redis → SQLite (`/etc/systemd/system/zenbase-buffers.service`)
> **Indispensable quand `ZENBASE_BUFFER_DRIVER=redis`** : vide `AppLog` et `api_calls_count` toutes les 2 secondes par lots dans SQLite central.
```ini
[Unit]
Description=Zenbase Redis Write Buffer Flusher (AppLogs & API Metrics)
After=network.target redis-server.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/zenbase
ExecStart=/usr/bin/php /var/www/zenbase/artisan zenbase:flush-buffers --daemon --batch=500 --sleep=2
Restart=always
RestartSec=3
KillSignal=SIGTERM
TimeoutStopSec=15

[Install]
WantedBy=multi-user.target
```

#### 3. Worker de files d'attente (`/etc/systemd/system/zenbase-queue.service`)
```ini
[Unit]
Description=Zenbase Laravel Queue Worker
After=network.target redis-server.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/zenbase
ExecStart=/usr/bin/php /var/www/zenbase/artisan queue:work --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

#### Activer et démarrer les 3 services :
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now zenbase-realtime zenbase-buffers zenbase-queue
```

#### 4. Planificateur Laravel (Cron pour `www-data`) :
```bash
sudo crontab -u www-data -e
```
Ajoutez cette ligne (exécute le scheduler Laravel, qui inclut aussi un filet de sécurité `zenbase:flush-buffers` chaque minute) :
```cron
* * * * * cd /var/www/zenbase && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### Étape 2.9 — Checklist de vérification post-installation (à valider avant mise en prod)

```bash
# 1. Tous les services tournent sans erreur
sudo systemctl status redis-server zenbase-realtime zenbase-buffers zenbase-queue --no-pager

# 2. Healthcheck HTTP Laravel
curl -fsS https://zenbase.votre-domaine.tld/up

# 3. Vérifier la connexion Redis (TCP ou Socket Unix) et la config effective
redis-cli ping
# OU en mode Socket Unix :
# redis-cli -s /home/sys/redis.sock ping
sudo -u www-data php artisan tinker --execute 'var_dump(\Illuminate\Support\Facades\Redis::ping());'
sudo -u www-data php artisan config:show database.default
sudo -u www-data php artisan config:show cache.default
sudo -u www-data php artisan config:show zenbase.performance

# 4. Tester un flush manuel des buffers
sudo -u www-data php artisan zenbase:flush-buffers

# 5. Vérifier qu'aucune erreur n'apparaît dans les logs Laravel
tail -n 50 /var/www/zenbase/storage/logs/laravel.log
```

---

## 3. La règle d'or des migrations Laravel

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

## 4. Procédure complète de mise à jour sans perte (serveur existant)

### Étape 1 — Sauvegarde rapide avant toute mise à jour

Créez toujours une sauvegarde datée avant de déployer (flushez d'abord les buffers Redis afin de tout capturer dans la sauvegarde SQLite) :

```bash
mkdir -p ~/backups
cd /var/www/zenbase

# Flusher les derniers logs et compteurs Redis vers SQLite avant sauvegarde
sudo -u www-data php artisan zenbase:flush-buffers

# Sauvegarder la base centrale SQLite (avec ses fichiers WAL/SHM si présents)
tar -czf ~/backups/central_$(date +%F_%H%M).tar.gz database/database.sqlite*

# Sauvegarder toutes les bases SQLite des applications clients (tenants)
tar -czf ~/backups/tenants_$(date +%F_%H%M).tar.gz storage/app/tenants
```

### Étape 2 — Mise à jour du code et exécution des migrations

```bash
cd /var/www/zenbase

# 1. Passer brièvement en mode maintenance (évite les écritures concurrentes pendant la migration)
sudo -u www-data php artisan down --retry=60

# 2. Récupérer la nouvelle version du code
git pull origin main

# 3. Installer les dépendances PHP de production
composer install --no-dev --optimize-autoloader

# 4. Vérifier les migrations en attente puis les exécuter sans perte
sudo -u www-data php artisan migrate:status
sudo -u www-data php artisan migrate --force

# 5. Recompiler le frontend (ignorer si vous transférez déjà public/build/ compilé en local)
npm ci
npm run build

# 6. Rafraîchir les caches Laravel et redémarrer les workers + PHP-FPM (OPcache)
sudo -u www-data php artisan optimize:clear
sudo -u www-data php artisan optimize
sudo -u www-data php artisan queue:restart
sudo systemctl restart zenbase-buffers zenbase-queue
sudo systemctl reload php8.4-fpm

# 7. Remettre l'application en ligne
sudo -u www-data php artisan up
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

## 5. Bonnes pratiques & Pièges courants à éviter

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

### 3. Permissions sur `database/`, `storage/` et `bootstrap/cache/`
Si vous exécutez des commandes en `root`, la base centrale SQLite (et ses fichiers `-wal`/`-shm`), les fichiers de cache/logs ou les bases tenants peuvent devenir illisibles par Nginx/PHP-FPM. Rétablissez les droits si nécessaire :

```bash
sudo chown -R www-data:www-data database storage bootstrap/cache
sudo chmod -R 775 database storage bootstrap/cache
```

### 4. Restaurer une sauvegarde en cas de problème

```bash
cd /var/www/zenbase

# Restaurer la base centrale SQLite
tar -xzf ~/backups/central_YYYY-MM-DD_HHMM.tar.gz -C .

# Restaurer les bases SQLite des applications clients
tar -xzf ~/backups/tenants_YYYY-MM-DD_HHMM.tar.gz -C .

sudo chown -R www-data:www-data database storage
```
