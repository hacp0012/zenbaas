import '../core/http_client.dart';
import '../core/zenbase_response.dart';
import '../models/function_models.dart';

/// Module for discovering and invoking serverless Web Functions (JavaScript & PHP) on Zenbase.
class FunctionsModule {
  final ZenbaseHttpClient _http;

  /// Creates a [FunctionsModule].
  const FunctionsModule(this._http);

  /// Lists all active Web Functions (JS & PHP) available on the current application.
  Future<ZenbaseResponse<List<ZenbaseFunctionSummary>>> list() {
    return _http.request<List<ZenbaseFunctionSummary>>(
      'GET',
      '/functions',
      parser: (raw) {
        if (raw is! List) {
          return const [];
        }
        return raw
            .whereType<Map<dynamic, dynamic>>()
            .map(
              (item) => ZenbaseFunctionSummary.fromJson(
                Map<String, dynamic>.from(item),
              ),
            )
            .toList();
      },
    );
  }

  /// Invokes a deployed serverless Web Function (JavaScript or PHP) named [functionName].
  ///
  /// Pass an optional [payload], custom [headers], and an optional typed
  /// [parser] to transform the decoded JSON response. Execution duration in
  /// milliseconds is available in `response.meta?['duration_ms']`.
  Future<ZenbaseResponse<T>> invoke<T>(
    String functionName, {
    Map<String, dynamic> payload = const {},
    Map<String, String>? headers,
    T Function(dynamic rawData)? parser,
  }) {
    return _http.request<T>(
      'POST',
      '/functions/${Uri.encodeComponent(functionName)}/invoke',
      body: payload,
      headers: headers,
      parser: parser,
    );
  }
}
