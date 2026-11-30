## Méthode 1 — Sans accès root : directement dans public/.htaccess (le plus rapide)

Si votre hébergeur/panel autorise mod_proxy dans .htaccess, vous pouvez réutiliser le certificat SSL de https://zenbase.bingo-dev.com sans créer de sous-domaine.

1. Ouvrez public/.htaccess sur votre serveur (/home/www/zenbase.bingo-dev.com/public/.htaccess) et ajoutez ce bloc juste après RewriteEngine On (ligne 6) :

    ```htaccess
        RewriteEngine On

        # Proxy Zenbase Realtime (WebSocket + SSE + HTTP) sur /rt/*
        RewriteCond %{HTTP:Upgrade} =websocket [NC]
        RewriteRule ^rt/(.*)$ ws://127.0.0.1:25977/$1 [P,L]
        RewriteRule ^rt/(.*)$ http://127.0.0.1:25977/$1 [P,L]
    ```

2. Dans .env :
   ZENBASE_REALTIME_ENABLED=true
   ZENBASE_REALTIME_INTERNAL_URL=http://127.0.0.1:25977
   ZENBASE_REALTIME_PUBLIC_URL=https://zenbase.com/rt

    > dans le .env du realtime ne mets pas `/rt` a la fin.

3. Videz le cache Laravel :
   php artisan config:clear && php artisan config:cache

4. Testez :

    curl -i https://zenbase.com/rt/health

│ Si cette commande renvoie 200 OK avec {"status":"ok",...}, tout est prêt !
