import { HttpClient } from './core/http-client.js';
import { AuthModule } from './modules/auth.js';
import { CollectionQueryBuilder, DatabaseModule, ZenbaseBlob } from './modules/database.js';
import { FunctionsModule } from './modules/functions.js';
import { PushModule } from './modules/push.js';
import { RealtimeChannel, RealtimeModule } from './modules/realtime.js';
import { StorageModule } from './modules/storage.js';
import type { ZenbaseConfig } from './types/index.js';

export class Zenbase {
    private readonly http: HttpClient;

    public readonly database: DatabaseModule;
    public readonly storage: StorageModule;
    public readonly auth: AuthModule;
    public readonly functions: FunctionsModule;
    public readonly realtime: RealtimeModule;
    public readonly push: PushModule;
    public readonly blob = ZenbaseBlob;

    constructor(config: ZenbaseConfig) {
        this.http = new HttpClient(config);
        this.realtime = new RealtimeModule(this.http, config.webSocket);
        this.push = new PushModule(this.http, this.realtime);
        this.database = new DatabaseModule(this.http, this.realtime);
        this.storage = new StorageModule(this.http);
        this.auth = new AuthModule(this.http);
        this.functions = new FunctionsModule(this.http);
    }

    /**
     * Raccourci direct pour interagir avec une collection NoSQL (`zb.collection('todos')`).
     */
    public collection<T = Record<string, unknown>>(name: string): CollectionQueryBuilder<T> {
        return this.database.collection<T>(name);
    }

    /**
     * Ajoute ou met à jour un en-tête HTTP personnalisé envoyé avec toutes les requêtes SDK.
     */
    public setHeader(key: string, value: string): void {
        this.http.setHeader(key, value);
    }

    /**
     * Supprime un en-tête HTTP personnalisé précédemment configuré.
     */
    public removeHeader(key: string): void {
        this.http.removeHeader(key);
    }

    /**
     * Retourne l'URL de base de la passerelle API Zenbase (`/api/v1`).
     */
    public getEndpoint(): string {
        return this.http.getBaseUrl();
    }
}

/**
 * Alias de `Zenbase` pour la compatibilité avec `new BaaSClient({ endpoint, apiKey })`.
 */
export class BaaSClient extends Zenbase {}

export {
    AuthModule,
    CollectionQueryBuilder,
    DatabaseModule,
    FunctionsModule,
    HttpClient,
    PushModule,
    RealtimeChannel,
    RealtimeModule,
    StorageModule,
    ZenbaseBlob,
};

export type * from './types/index.js';
export default Zenbase;
