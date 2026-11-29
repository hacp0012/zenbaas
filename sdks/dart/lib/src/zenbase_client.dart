import 'core/http_client.dart';
import 'core/zenbase_config.dart';
import 'modules/auth_module.dart';
import 'modules/database_module.dart';
import 'modules/functions_module.dart';
import 'modules/push_module.dart';
import 'modules/realtime_module.dart';
import 'modules/storage_module.dart';

/// Main Pure Dart client for the Zenbase Backend-as-a-Service (BaaS) platform.
///
/// Works seamlessly across Flutter (iOS, Android, Web, Windows, macOS, Linux)
/// as well as Dart CLI tools and backend servers.
class Zenbase {
  final ZenbaseHttpClient _http;

  /// NoSQL SQLite JSON1 database module.
  late final DatabaseModule database;

  /// End-user authentication module (`auth_users` — Email/Password & OTP).
  late final AuthModule auth;

  /// Isolated per-application file storage module.
  late final StorageModule storage;

  /// Serverless PHP Web Functions invocation module.
  late final FunctionsModule functions;

  /// Real-time WebSocket & SSE module (DB Realtime, Presence, Broadcast).
  late final RealtimeModule realtime;

  /// Sovereign Push Notifications module (FCM-like tokens, topics, Store & Forward).
  late final PushModule push;

  /// Initializes a new [Zenbase] client from [config].
  Zenbase(ZenbaseConfig config) : _http = ZenbaseHttpClient(config) {
    realtime = RealtimeModule(_http);
    push = PushModule(_http, realtime);
    database = DatabaseModule(_http, realtime);
    auth = AuthModule(_http, tokenStorage: config.tokenStorage);
    storage = StorageModule(_http);
    functions = FunctionsModule(_http);
  }

  /// Normalized API gateway URL ending with `/api/v1`.
  String get endpoint => _http.baseUrl;

  /// Root origin URL of the Zenbase instance (without `/api/v1`).
  String get origin => _http.originUrl;

  /// Shorthand for `database.collection(name)`.
  CollectionQueryBuilder collection(String name) => database.collection(name);

  /// Adds or updates a global custom HTTP header sent on every request.
  void setHeader(String key, String value) => _http.setHeader(key, value);

  /// Removes a global custom HTTP header previously added with [setHeader].
  void removeHeader(String key) => _http.removeHeader(key);

  /// Releases HTTP resources and closes authentication, push, and realtime streams.
  Future<void> dispose() async {
    await push.dispose();
    await realtime.dispose();
    await auth.dispose();
    _http.close();
  }
}

/// Alias matching the JS/TS SDK's `BaaSClient` export.
typedef BaaSClient = Zenbase;
