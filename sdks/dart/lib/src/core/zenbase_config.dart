import 'package:http/http.dart' as http;

import 'token_storage.dart';

/// Configuration options for initializing a [Zenbase] client.
class ZenbaseConfig {
  /// Base URL of your Zenbase instance (e.g. `https://api.example.com`).
  ///
  /// The `/api/v1` suffix is appended automatically when absent.
  final String endpoint;

  /// Application API key (`zb_pub_...` for Flutter/client apps, or `zb_sec_...`
  /// exclusively for trusted Dart server environments). Optional if [pushKey] is provided.
  final String apiKey;

  /// Optional dedicated sovereign Push Server Key (`zb_push_key_...`) for
  /// server-side packages or backends that only send Push notifications.
  final String? pushKey;

  /// Optional custom HTTP headers attached to every API request.
  final Map<String, String> headers;

  /// Optional custom [http.Client] (useful for unit tests, proxies, or custom TLS).
  final http.Client? httpClient;

  /// Optional timeout applied to each HTTP request.
  final Duration? timeout;

  /// Optional token storage adapter for persisting end-user auth sessions.
  final ZenbaseTokenStorage? tokenStorage;

  /// Creates a new [ZenbaseConfig].
  const ZenbaseConfig({
    required this.endpoint,
    this.apiKey = '',
    this.pushKey,
    this.headers = const {},
    this.httpClient,
    this.timeout,
    this.tokenStorage,
  });
}
