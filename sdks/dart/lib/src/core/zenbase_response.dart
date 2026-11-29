/// Exception thrown by [ZenbaseResponse.requireData] when a request failed.
class ZenbaseException implements Exception {
  /// Human-readable error message returned by Zenbase or the HTTP layer.
  final String message;

  /// Optional HTTP status code associated with the failure.
  final int? statusCode;

  /// Creates a [ZenbaseException].
  const ZenbaseException(this.message, {this.statusCode});

  @override
  String toString() {
    if (statusCode != null) {
      return 'ZenbaseException (HTTP $statusCode): $message';
    }
    return 'ZenbaseException: $message';
  }
}

/// Standardized response envelope returned by all Zenbase SDK methods.
///
/// Mirrors Zenbase's `{ data, error, meta }` API convention so callers never
/// have to wrap every call in `try/catch` unless they explicitly call
/// [requireData].
class ZenbaseResponse<T> {
  /// Decoded payload when the request succeeded, or `null` on failure.
  final T? data;

  /// Error message when the request failed, or `null` on success.
  final String? error;

  /// Optional metadata returned by the gateway (e.g. function `duration_ms`).
  final Map<String, dynamic>? meta;

  /// Optional HTTP status code returned by the server.
  final int? statusCode;

  /// Creates a [ZenbaseResponse].
  const ZenbaseResponse({
    this.data,
    this.error,
    this.meta,
    this.statusCode,
  });

  /// Creates a successful response.
  const ZenbaseResponse.success(
    T this.data, {
    this.meta,
    this.statusCode,
  }) : error = null;

  /// Creates a failed response.
  const ZenbaseResponse.failure(
    String this.error, {
    this.meta,
    this.statusCode,
  }) : data = null;

  /// Whether the call completed without an error.
  bool get isSuccess => error == null;

  /// Whether the call returned an error.
  bool get hasError => error != null;

  /// Returns [data] if present and error-free, or throws a [ZenbaseException].
  T requireData() {
    if (error != null) {
      throw ZenbaseException(error!, statusCode: statusCode);
    }
    if (data == null) {
      throw ZenbaseException(
        'La réponse Zenbase ne contient aucune donnée.',
        statusCode: statusCode,
      );
    }
    return data as T;
  }
}
