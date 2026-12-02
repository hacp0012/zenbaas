<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\AuditAppSecurityPrompt;
use App\Mcp\Prompts\BuildWebFunctionPrompt;
use App\Mcp\Prompts\BuildWebhookFunctionPrompt;
use App\Mcp\Prompts\DebugWebFunctionPrompt;
use App\Mcp\Prompts\DesignCollectionSchemaPrompt;
use App\Mcp\Prompts\DesignSecurityRulesPrompt;
use App\Mcp\Prompts\GenerateSdkTypesPrompt;
use App\Mcp\Prompts\ScaffoldCrudModulePrompt;
use App\Mcp\Prompts\SetupAuthFlowPrompt;
use App\Mcp\Prompts\SetupPushNotificationsPrompt;
use App\Mcp\Prompts\SetupRealtimeFeaturePrompt;
use App\Mcp\Resources\AppOverviewResource;
use App\Mcp\Resources\AppSecurityResource;
use App\Mcp\Resources\CollectionSchemaResource;
use App\Mcp\Resources\FunctionCodeResource;
use App\Mcp\Resources\FunctionJsStubsResource;
use App\Mcp\Resources\FunctionStubsResource;
use App\Mcp\Resources\ImageOptimizationDocsResource;
use App\Mcp\Resources\PushDocsResource;
use App\Mcp\Resources\SdkDocsResource;
use App\Mcp\Resources\SdkReferenceResource;
use App\Mcp\Resources\SecurityRulesDocsResource;
use App\Mcp\Resources\WebFunctionsDocsResource;
use App\Mcp\Tools\App\GetAppInfoTool;
use App\Mcp\Tools\Auth\CreateTenantUserTool;
use App\Mcp\Tools\Auth\ListTenantUsersTool;
use App\Mcp\Tools\Auth\ManageTenantUserTool;
use App\Mcp\Tools\Database\CreateCollectionTool;
use App\Mcp\Tools\Database\CreateRecordTool;
use App\Mcp\Tools\Database\DeleteCollectionTool;
use App\Mcp\Tools\Database\DeleteRecordTool;
use App\Mcp\Tools\Database\GetCollectionRulesTool;
use App\Mcp\Tools\Database\GetCollectionSchemaTool;
use App\Mcp\Tools\Database\GetRecordTool;
use App\Mcp\Tools\Database\ListCollectionsTool;
use App\Mcp\Tools\Database\QueryRecordsTool;
use App\Mcp\Tools\Database\UpdateCollectionRulesTool;
use App\Mcp\Tools\Database\UpdateCollectionSchemaTool;
use App\Mcp\Tools\Database\UpdateRecordTool;
use App\Mcp\Tools\Functions\GetFunctionCodeTool;
use App\Mcp\Tools\Functions\InvokeFunctionTool;
use App\Mcp\Tools\Functions\ListFunctionsTool;
use App\Mcp\Tools\Functions\UpsertFunctionTool;
use App\Mcp\Tools\Push\ListPushDevicesTool;
use App\Mcp\Tools\Push\ListPushMessagesTool;
use App\Mcp\Tools\Push\ListPushTopicsTool;
use App\Mcp\Tools\Push\SendPushNotificationTool;
use App\Mcp\Tools\Realtime\GetRealtimeStatusTool;
use App\Mcp\Tools\Realtime\PublishRealtimeBroadcastTool;
use App\Mcp\Tools\Storage\DeleteStorageFileTool;
use App\Mcp\Tools\Storage\GetImageTransformUrlTool;
use App\Mcp\Tools\Storage\ListStorageFilesTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('zenbase-app')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
Serveur MCP officiel d'une application Zenbase (BaaS multi-tenant Laravel + SQLite JSON1).
Utilise `get_app_info` ou les ressources `zenbase://app/overview` et `zenbase://app/security` pour inspecter l'application courante, ses collections, ses fonctions serverless, sa configuration Realtime & Push et ses permissions MCP actives.
Avant d'écrire ou déboguer une Web Function, note que **JavaScript (`runtime: "js"`, Node.js `worker_threads`) est le langage par défaut** pour toute nouvelle Web Function (sauf demande explicite de PHP), et que `context.auth` (JS) / `$context->auth` (PHP) prend aussi en charge la réinitialisation de mot de passe (`forgotPassword`, `generatePasswordReset` pour e-mail/SMS personnalisé, `verifyPasswordReset`, `resetPassword`). Lis `zenbase://docs/function-js-stubs` (JS/TS), `zenbase://docs/function-stubs` (PHP) et `zenbase://docs/web-functions` (ou `zenbase://functions/{function}/code`).
Pour intégrer le SDK JavaScript/TypeScript côté client, consulte `zenbase://docs/sdk-js` et `zenbase://docs/sdk-reference`.
**Règle Auth stricte** : les utilisateurs d'authentification doivent **toujours** être créés dans le module Auth natif (`auth_users`) via `create_tenant_user` (si `allow_auth_management` est activé) ou l'API/SDK `zb.auth.signUp(...)` — ne crée **jamais** de collection NoSQL (`users`, `accounts`, `auth_users`) contenant des mots de passe via `create_record` (ces documents n'apparaissent pas dans la page Auth et cassent RLS/`context.auth`). Stocke uniquement les profils métier additionnels (sans mot de passe) dans une collection NoSQL `profiles` liée par `user_id`.
Pour diagnostiquer ou intégrer Zenbase Realtime et Zenbase Push, utilise `get_realtime_status`, `list_push_devices`, `list_push_topics`, `list_push_messages` et consulte `zenbase://docs/push`.
Pour l'optimisation et la transformation d'images côté serveur (compression, dimensions `w`/`h`, échelle `scale`, recadrage `fit`, format `auto`/`webp`), utilise `get_image_transform_url` et consulte `zenbase://docs/image-optimization`.
MARKDOWN)]
class ZenbaseAppServer extends Server
{
    public int $maxPaginationLength = 50;

    public int $defaultPaginationLength = 50;

    protected array $tools = [
        GetAppInfoTool::class,
        ListCollectionsTool::class,
        GetCollectionSchemaTool::class,
        GetCollectionRulesTool::class,
        QueryRecordsTool::class,
        GetRecordTool::class,
        CreateCollectionTool::class,
        UpdateCollectionSchemaTool::class,
        UpdateCollectionRulesTool::class,
        DeleteCollectionTool::class,
        CreateRecordTool::class,
        UpdateRecordTool::class,
        DeleteRecordTool::class,
        ListTenantUsersTool::class,
        CreateTenantUserTool::class,
        ManageTenantUserTool::class,
        ListStorageFilesTool::class,
        GetImageTransformUrlTool::class,
        DeleteStorageFileTool::class,
        ListFunctionsTool::class,
        GetFunctionCodeTool::class,
        UpsertFunctionTool::class,
        InvokeFunctionTool::class,
        GetRealtimeStatusTool::class,
        PublishRealtimeBroadcastTool::class,
        ListPushDevicesTool::class,
        ListPushTopicsTool::class,
        ListPushMessagesTool::class,
        SendPushNotificationTool::class,
    ];

    protected array $resources = [
        AppOverviewResource::class,
        AppSecurityResource::class,
        CollectionSchemaResource::class,
        FunctionCodeResource::class,
        FunctionJsStubsResource::class,
        FunctionStubsResource::class,
        WebFunctionsDocsResource::class,
        SdkDocsResource::class,
        SdkReferenceResource::class,
        PushDocsResource::class,
        SecurityRulesDocsResource::class,
        ImageOptimizationDocsResource::class,
    ];

    protected array $prompts = [
        GenerateSdkTypesPrompt::class,
        BuildWebFunctionPrompt::class,
        DebugWebFunctionPrompt::class,
        DesignCollectionSchemaPrompt::class,
        DesignSecurityRulesPrompt::class,
        ScaffoldCrudModulePrompt::class,
        SetupAuthFlowPrompt::class,
        SetupRealtimeFeaturePrompt::class,
        SetupPushNotificationsPrompt::class,
        BuildWebhookFunctionPrompt::class,
        AuditAppSecurityPrompt::class,
    ];

    /**
     * Return static catalog metadata for the Dashboard MCP UI.
     *
     * @param  array{
     *     enabled: bool,
     *     read_only: bool,
     *     allow_functions: bool,
     *     allow_auth_management: bool,
     *     allow_storage_write: bool,
     *     allow_realtime_push: bool
     * }  $settings
     * @return array<int, array{name: string, module: string, access: string, active: bool, description: string}>
     */
    public static function toolCatalog(array $settings): array
    {
        $canWriteDb = $settings['enabled'] && ! $settings['read_only'];
        $canManageAuth = $canWriteDb && $settings['allow_auth_management'];
        $canWriteStorage = $canWriteDb && $settings['allow_storage_write'];
        $canManageFunctions = $canWriteDb && $settings['allow_functions'];
        $canManageRealtimePush = $canWriteDb && $settings['allow_realtime_push'];

        return [
            ['name' => 'get_app_info', 'module' => 'App', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Métadonnées, compteurs, CORS, clés env et permissions MCP.'],
            ['name' => 'list_collections', 'module' => 'Database', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lister les collections NoSQL et leurs schémas.'],
            ['name' => 'get_collection_schema', 'module' => 'Database', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Inspecter le schéma de validation d\'une collection.'],
            ['name' => 'get_collection_rules', 'module' => 'Database', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Inspecter les règles de sécurité (RLS) et la politique par défaut d\'une collection.'],
            ['name' => 'query_records', 'module' => 'Database', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Requêter, filtrer (SQLite JSON1), paginer ou compter des documents.'],
            ['name' => 'get_record', 'module' => 'Database', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lire un document JSON par son ID.'],
            ['name' => 'create_collection', 'module' => 'Database', 'access' => 'write', 'active' => $canWriteDb, 'description' => 'Créer une collection avec schéma optionnel.'],
            ['name' => 'update_collection_schema', 'module' => 'Database', 'access' => 'write', 'active' => $canWriteDb, 'description' => 'Définir, modifier ou retirer le schéma d\'une collection.'],
            ['name' => 'update_collection_rules', 'module' => 'Database', 'access' => 'write', 'active' => $canWriteDb, 'description' => 'Définir (preset ou expressions), modifier ou supprimer les règles de sécurité d\'une collection.'],
            ['name' => 'delete_collection', 'module' => 'Database', 'access' => 'destructive', 'active' => $canWriteDb, 'description' => 'Supprimer définitivement une collection et ses documents.'],
            ['name' => 'create_record', 'module' => 'Database', 'access' => 'write', 'active' => $canWriteDb, 'description' => 'Insérer un nouveau document JSON.'],
            ['name' => 'update_record', 'module' => 'Database', 'access' => 'write', 'active' => $canWriteDb, 'description' => 'Mettre à jour ou remplacer un document existant.'],
            ['name' => 'delete_record', 'module' => 'Database', 'access' => 'destructive', 'active' => $canWriteDb, 'description' => 'Supprimer un document JSON par ID.'],
            ['name' => 'list_tenant_users', 'module' => 'Auth', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lister les utilisateurs finaux de l\'application (sans secrets).'],
            ['name' => 'create_tenant_user', 'module' => 'Auth', 'access' => 'write', 'active' => $canManageAuth, 'description' => 'Créer un utilisateur final dans le module Auth natif (auth_users, mot de passe hashé bcrypt).'],
            ['name' => 'manage_tenant_user', 'module' => 'Auth', 'access' => 'destructive', 'active' => $canManageAuth, 'description' => 'Bloquer, débloquer ou supprimer un utilisateur tenant.'],
            ['name' => 'list_storage_files', 'module' => 'Storage', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lister les fichiers stockés, consulter le quota et les capacités d\'optimisation d\'images.'],
            ['name' => 'get_image_transform_url', 'module' => 'Storage', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Générer une URL d\'image compressée/redimensionnée/recadrée côté serveur et ses snippets SDK (JS & Flutter).'],
            ['name' => 'delete_storage_file', 'module' => 'Storage', 'access' => 'destructive', 'active' => $canWriteStorage, 'description' => 'Supprimer un fichier du stockage isolé (purge aussi son cache d\'images).'],
            ['name' => 'list_functions', 'module' => 'Functions', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lister les Web Functions (JS & PHP), leur runtime et leurs derniers logs.'],
            ['name' => 'get_function_code', 'module' => 'Functions', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lire le runtime, le code source (JS/PHP) et l\'historique d\'une fonction.'],
            ['name' => 'upsert_function', 'module' => 'Functions', 'access' => 'destructive', 'active' => $canManageFunctions, 'description' => 'Créer ou mettre à jour une Web Function JS ou PHP (validée sandbox).'],
            ['name' => 'invoke_function', 'module' => 'Functions', 'access' => 'destructive', 'active' => $canManageFunctions, 'description' => 'Exécuter une Web Function JS ou PHP avec un payload JSON.'],
            ['name' => 'get_realtime_status', 'module' => 'Realtime', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Inspecter la configuration Realtime, les URLs WS/SSE et les connexions en direct.'],
            ['name' => 'publish_realtime_broadcast', 'module' => 'Realtime', 'access' => 'destructive', 'active' => $canManageRealtimePush, 'description' => 'Publier un événement Broadcast éphémère sur un salon Realtime.'],
            ['name' => 'list_push_devices', 'module' => 'Push', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lister les appareils Push enregistrés et leurs topics (sans clés VAPID/p256dh).'],
            ['name' => 'list_push_topics', 'module' => 'Push', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Lister les topics Push actifs et le nombre d\'appareils abonnés.'],
            ['name' => 'list_push_messages', 'module' => 'Push', 'access' => 'read', 'active' => $settings['enabled'], 'description' => 'Consulter l\'historique Store & Forward des notifications Push (statut, transport, erreurs).'],
            ['name' => 'send_push_notification', 'module' => 'Push', 'access' => 'destructive', 'active' => $canManageRealtimePush, 'description' => 'Envoyer une notification Push souveraine (token, tokens, topic, user_id ou all).'],
        ];
    }

    /**
     * Return catalog metadata of MCP Resources for the Dashboard UI.
     *
     * @return array<int, array{
     *     uri: string,
     *     mime_type: string,
     *     is_template: bool,
     *     description: string,
     *     usage_example: string
     * }>
     */
    public static function resourceCatalog(): array
    {
        return [
            [
                'uri' => 'zenbase://app/overview',
                'mime_type' => 'application/json',
                'is_template' => false,
                'description' => 'Résumé JSON complet de l’application (collections, functions, CORS, noms de clés .env, quotas, permissions MCP).',
                'usage_example' => '« Lis zenbase://app/overview et résume l’architecture backend actuelle. »',
            ],
            [
                'uri' => 'zenbase://app/security',
                'mime_type' => 'application/json',
                'is_template' => false,
                'description' => 'Posture de sécurité consolidée : origines CORS (wildcard), collections sans schéma, fonctions actives, utilisateurs bloqués et permissions MCP.',
                'usage_example' => '« Lis zenbase://app/security et signale les risques prioritaires avant la mise en production. »',
            ],
            [
                'uri' => 'zenbase://collections/{collection}/schema',
                'mime_type' => 'application/json',
                'is_template' => true,
                'description' => 'Schéma de validation JSON et types autorisés d’une collection précise (remplacez {collection} par son nom réel).',
                'usage_example' => '« Lis zenbase://collections/orders/schema puis génère un formulaire React validé par Zod. »',
            ],
            [
                'uri' => 'zenbase://functions/{function}/code',
                'mime_type' => 'text/plain',
                'is_template' => true,
                'description' => 'Code source complet (JavaScript ou PHP) d’une Web Function déployée (remplacez {function} par son slug).',
                'usage_example' => '« Attache zenbase://functions/create-order/code et explique sa logique de validation. »',
            ],
            [
                'uri' => 'zenbase://docs/function-js-stubs',
                'mime_type' => 'text/typescript',
                'is_template' => false,
                'description' => 'Définitions TypeScript/JS officielles (zenbase-functions.d.ts) documentant les signatures async de event et context pour les Web Functions Node.js.',
                'usage_example' => '« Lis zenbase://docs/function-js-stubs avant d’écrire la Web Function JS sync-invoices. »',
            ],
            [
                'uri' => 'zenbase://docs/function-stubs',
                'mime_type' => 'text/x-php',
                'is_template' => false,
                'description' => 'Stubs PHP officiels (zenbase-stubs.php) documentant les signatures exactes de $event et $context.',
                'usage_example' => '« Lis zenbase://docs/function-stubs avant d’écrire une Web Function PHP. »',
            ],
            [
                'uri' => 'zenbase://docs/web-functions',
                'mime_type' => 'text/markdown',
                'is_template' => false,
                'description' => 'Guide complet des Web Functions (JavaScript Node.js worker_threads & PHP 8.5) : règles du sandbox, API context, réponses HTTP, timeout 5 s et exemples.',
                'usage_example' => '« Consulte zenbase://docs/web-functions pour vérifier les APIs autorisées dans le sandbox JS ou PHP. »',
            ],
            [
                'uri' => 'zenbase://docs/sdk-js',
                'mime_type' => 'text/markdown',
                'is_template' => false,
                'description' => 'Guide de démarrage rapide du client @hacp0012/zenbase-sdk (Node.js, TypeScript, React, Next.js, Vue).',
                'usage_example' => '« Lis zenbase://docs/sdk-js et initialise le client Zenbase dans mon app Vite. »',
            ],
            [
                'uri' => 'zenbase://docs/sdk-reference',
                'mime_type' => 'text/markdown',
                'is_template' => false,
                'description' => 'Référence API exhaustive de @hacp0012/zenbase-sdk : toutes les méthodes Database, ZenbaseBlob, Auth, Storage, Functions et types TypeScript.',
                'usage_example' => '« Consulte zenbase://docs/sdk-reference pour implémenter une pagination et un upload binaire. »',
            ],
            [
                'uri' => 'zenbase://docs/push',
                'mime_type' => 'text/markdown',
                'is_template' => false,
                'description' => 'Guide officiel Zenbase Push (FCM-like souverain) : clé zb_push_key_, Web Push VAPID + Service Worker, Flutter/Dart, Store & Forward, Topics, UnifiedPush et $context->push.',
                'usage_example' => '« Lis zenbase://docs/push et intègre les notifications Web Push avec zenbase-sw.js. »',
            ],
            [
                'uri' => 'zenbase://docs/database-rules',
                'mime_type' => 'text/markdown',
                'is_template' => false,
                'description' => 'Guide officiel des Règles de Sécurité de Base de Données (RLS) : syntaxe AST, variables auth/doc/input/changed, pushdown SQLite JSON1, 5 presets et Realtime.',
                'usage_example' => '« Lis zenbase://docs/database-rules et sécurise la collection orders en mode propriétaire uniquement. »',
            ],
            [
                'uri' => 'zenbase://docs/image-optimization',
                'mime_type' => 'text/markdown',
                'is_template' => false,
                'description' => 'Guide officiel de l’Optimisation & Transformation d’Images côté serveur : paramètres URL (w, h, scale, dpr, fit, q, format), cache disque, compression à l’upload et méthodes SDK (JS/TS & Flutter).',
                'usage_example' => '« Lis zenbase://docs/image-optimization et ajoute des miniatures WebP responsives avec zb.storage.getImageUrl et getImageSrcSet. »',
            ],
        ];
    }

    /**
     * Return catalog metadata of MCP guided Prompts for the Dashboard UI.
     *
     * @return array<int, array{
     *     name: string,
     *     description: string,
     *     use_case: string,
     *     arguments: array<int, array{name: string, required: bool, description: string}>
     * }>
     */
    public static function promptCatalog(): array
    {
        return [
            [
                'name' => 'generate-sdk-types',
                'description' => 'Génère des interfaces TypeScript strictes et un client @hacp0012/zenbase-sdk typé à partir des collections et schémas réels de l’application.',
                'use_case' => 'Idéal au démarrage d’un frontend ou après modification d’un schéma pour synchroniser automatiquement tous vos types TS.',
                'arguments' => [
                    ['name' => 'target_file', 'required' => false, 'description' => 'Chemin du fichier TS cible (défaut : src/lib/zenbase-types.ts).'],
                ],
            ],
            [
                'name' => 'build-web-function',
                'description' => 'Guide l’agent pour écrire une Web Function JS (Node.js) ou PHP conforme au sandbox en injectant vos collections et noms de clés .env.',
                'use_case' => 'Créer un endpoint métier serverless (calcul serveur, export vers Storage, agrégation NoSQL protégée par auth).',
                'arguments' => [
                    ['name' => 'function_name', 'required' => true, 'description' => 'Slug de la fonction (ex. daily-summary).'],
                    ['name' => 'goal', 'required' => true, 'description' => 'Comportement métier attendu.'],
                    ['name' => 'runtime', 'required' => false, 'description' => 'js (défaut, Node.js worker_threads) ou php (PHP 8.5).'],
                ],
            ],
            [
                'name' => 'debug-web-function',
                'description' => 'Injecte automatiquement le code source actuel d’une fonction, ses 10 derniers logs/erreurs, ses clés .env et les règles du sandbox.',
                'use_case' => 'Diagnostiquer rapidement une erreur 500, un blocage sandbox ou un dépassement du timeout 5 s sans copier-coller les logs.',
                'arguments' => [
                    ['name' => 'function_name', 'required' => true, 'description' => 'Slug de la Web Function à analyser.'],
                ],
            ],
            [
                'name' => 'design-collection-schema',
                'description' => 'Analyse vos collections existantes et conçoit un schéma de validation JSON Zenbase strict (types, champs requis, valeurs par défaut).',
                'use_case' => 'Structurer proprement une nouvelle entité métier (ex. invoices, bookings) avant de la créer avec create_collection.',
                'arguments' => [
                    ['name' => 'collection', 'required' => true, 'description' => 'Nom de la collection cible.'],
                    ['name' => 'requirements', 'required' => true, 'description' => 'Champs, contraintes et relations métier.'],
                ],
            ],
            [
                'name' => 'design-security-rules',
                'description' => 'Analyse le schéma réel et les règles actuelles d’une collection pour concevoir des règles RLS prêtes pour la production (list, get, create, update, delete).',
                'use_case' => 'Sécuriser les accès directs via la clé publique zb_pub_ (propriétaire uniquement, brouillons privés, champs immuables).',
                'arguments' => [
                    ['name' => 'collection', 'required' => true, 'description' => 'Nom de la collection à sécuriser.'],
                    ['name' => 'requirements', 'required' => false, 'description' => 'Exigences d’accès métier.'],
                ],
            ],
            [
                'name' => 'scaffold-crud-module',
                'description' => 'Lit le schéma réel et des exemples de documents d’une collection pour générer un module CRUD typé complet avec @hacp0012/zenbase-sdk.',
                'use_case' => 'Générer en une commande les services, hooks, filtres JSON1 et pagination pour une collection dans React, Next.js ou Vue.',
                'arguments' => [
                    ['name' => 'collection', 'required' => true, 'description' => 'Nom de la collection existante.'],
                    ['name' => 'framework', 'required' => false, 'description' => 'Stack cible (défaut : React + TypeScript).'],
                ],
            ],
            [
                'name' => 'setup-auth-flow',
                'description' => 'Génère un flux d’authentification complet avec zb.auth (Mot de passe, OTP 6 chiffres, onAuthStateChange et protection de routes).',
                'use_case' => 'Mettre en place login, inscription et gestion de session côté frontend en respectant la séparation zb_pub_ / CORS.',
                'arguments' => [
                    ['name' => 'method', 'required' => false, 'description' => 'password, otp ou both (défaut : both).'],
                    ['name' => 'framework', 'required' => false, 'description' => 'Stack frontend cible (défaut : React + TypeScript).'],
                ],
            ],
            [
                'name' => 'setup-realtime-feature',
                'description' => 'Guide l’agent pour intégrer Zenbase Realtime (abonnements DB, Presence ou Broadcast) en JS/TS ou Flutter/Dart selon la politique Realtime de l’application.',
                'use_case' => 'Ajouter un tableau temps réel, des indicateurs de présence en ligne ou un chat/tableau collaboratif en WebSocket + fallback SSE.',
                'arguments' => [
                    ['name' => 'feature', 'required' => false, 'description' => 'db, presence ou broadcast (défaut : db).'],
                    ['name' => 'collection', 'required' => false, 'description' => 'Collection ou nom de salon cible (optionnel).'],
                    ['name' => 'framework', 'required' => false, 'description' => 'Stack client cible (ex. React + TypeScript, Flutter / Dart).'],
                ],
            ],
            [
                'name' => 'setup-push-notifications',
                'description' => 'Guide l’agent pour intégrer Zenbase Push souverain (Web Push VAPID + zenbase-sw.js, Flutter/Dart Store & Forward, envoi backend zb_push_key_ ou UnifiedPush).',
                'use_case' => 'Mettre en place des notifications Push de bout en bout sans Google FCM/Firebase tout en respectant la séparation zb_pub_ / zb_push_key_.',
                'arguments' => [
                    ['name' => 'platform', 'required' => false, 'description' => 'web, flutter, backend ou unifiedpush (défaut : web).'],
                    ['name' => 'topic', 'required' => false, 'description' => 'Topic d’exemple à abonner ou cibler (défaut : announcements).'],
                ],
            ],
            [
                'name' => 'build-webhook-function',
                'description' => 'Génère une Web Function sécurisée (JS ou PHP) pour recevoir des webhooks avec vérification de signature et idempotence.',
                'use_case' => 'Intégrer des événements Stripe, GitHub, Resend ou LemonSqueezy avec vérification de signature et journalisation NoSQL.',
                'arguments' => [
                    ['name' => 'provider', 'required' => true, 'description' => 'Fournisseur du webhook (ex. Stripe, GitHub).'],
                    ['name' => 'function_name', 'required' => false, 'description' => 'Slug souhaité (défaut : <provider>-webhook).'],
                    ['name' => 'runtime', 'required' => false, 'description' => 'js ou php (défaut : php pour hash_hmac/hash_equals natifs).'],
                ],
            ],
            [
                'name' => 'audit-app-security',
                'description' => 'Inspecte CORS, permissions MCP, collections sans schéma, fonctions actives, quotas et utilisateurs bloqués pour produire un audit priorisé.',
                'use_case' => 'Check-list de sécurité avant mise en production ou revue périodique de la configuration de votre application Zenbase.',
                'arguments' => [],
            ],
        ];
    }
}
