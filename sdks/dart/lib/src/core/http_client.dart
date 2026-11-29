import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:http/http.dart' as http;
import 'package:http_parser/http_parser.dart';

import 'zenbase_config.dart';
import 'zenbase_response.dart';

/// Internal HTTP transport for communicating with the Zenbase `/api/v1` gateway.
class ZenbaseHttpClient {
  late final String _baseUrl;
  late final String _originUrl;
  final String _apiKey;
  final String? _pushKey;
  final Map<String, String> _customHeaders;
  final http.Client _client;
  final bool _ownsClient;
  final Duration? _timeout;
  String? _userToken;

  /// Creates a [ZenbaseHttpClient] from the provided [config].
  ZenbaseHttpClient(ZenbaseConfig config)
      : _apiKey = config.apiKey.trim(),
        _pushKey = config.pushKey?.trim().isNotEmpty == true
            ? config.pushKey!.trim()
            : null,
        _customHeaders = Map<String, String>.from(config.headers),
        _client = config.httpClient ?? http.Client(),
        _ownsClient = config.httpClient == null,
        _timeout = config.timeout {
    final trimmedEndpoint =
        config.endpoint.trim().replaceAll(RegExp(r'/+$'), '');
    if (trimmedEndpoint.isEmpty) {
      throw ArgumentError(
        '[Zenbase SDK] `endpoint` est requis lors de l\'initialisation.',
      );
    }
    if (_apiKey.isEmpty && _pushKey == null) {
      throw ArgumentError(
        '[Zenbase SDK] `apiKey` ou `pushKey` est requis lors de l\'initialisation.',
      );
    }

    if (trimmedEndpoint.endsWith('/api/v1')) {
      _baseUrl = trimmedEndpoint;
      _originUrl = trimmedEndpoint.substring(
        0,
        trimmedEndpoint.length - '/api/v1'.length,
      );
    } else {
      _baseUrl = '$trimmedEndpoint/api/v1';
      _originUrl = trimmedEndpoint;
    }
  }

  /// Normalized API gateway URL ending with `/api/v1`.
  String get baseUrl => _baseUrl;

  /// Root origin URL of the Zenbase instance (without `/api/v1`).
  String get originUrl => _originUrl;

  /// Currently active tenant user Bearer token (`zb_token_...`), if any.
  String? get userToken => _userToken;

  /// Sets or clears the authenticated user token.
  set userToken(String? token) {
    final clean = token?.trim();
    _userToken = (clean != null && clean.isNotEmpty) ? clean : null;
  }

  /// Adds or updates a global custom HTTP header sent on all subsequent requests.
  void setHeader(String key, String value) {
    _customHeaders[key] = value;
  }

  /// Removes a previously configured global custom HTTP header.
  void removeHeader(String key) {
    _customHeaders.remove(key);
  }

  /// Builds the standard Zenbase HTTP request headers.
  Map<String, String> buildHeaders({
    Map<String, String>? extraHeaders,
    bool isMultipart = false,
  }) {
    final headers = <String, String>{
      'Accept': 'application/json',
      if (_apiKey.isNotEmpty) 'X-Zenbase-Api-Key': _apiKey,
      if (_pushKey != null) 'X-Zenbase-Push-Key': _pushKey,
      if (_userToken != null)
        'Authorization': 'Bearer $_userToken'
      else if (_apiKey.isNotEmpty)
        'Authorization': 'Bearer $_apiKey'
      else if (_pushKey != null)
        'Authorization': 'Bearer $_pushKey',
      ..._customHeaders,
      if (extraHeaders != null) ...extraHeaders,
    };

    if (_userToken != null) {
      headers['X-Zenbase-User-Token'] = _userToken!;
    }

    if (!isMultipart && !headers.containsKey('Content-Type')) {
      headers['Content-Type'] = 'application/json';
    }

    return headers;
  }

  /// Executes a JSON HTTP request against the Zenbase `/api/v1` gateway.
  Future<ZenbaseResponse<T>> request<T>(
    String method,
    String path, {
    Map<String, dynamic>? query,
    Object? body,
    Map<String, String>? headers,
    T Function(dynamic rawData)? parser,
  }) async {
    final uri = _buildUri(path, query);
    final reqHeaders = buildHeaders(extraHeaders: headers);

    try {
      final request = http.Request(method.toUpperCase(), uri);
      request.headers.addAll(reqHeaders);

      if (body != null) {
        request.body = jsonEncode(body);
      }

      final streamed = await _sendWithTimeout(request);
      final response = await http.Response.fromStream(streamed);
      final decoded = _tryDecodeJson(response.body);

      if (response.statusCode < 200 || response.statusCode >= 300) {
        return ZenbaseResponse<T>.failure(
          _extractErrorMessage(decoded, response.statusCode),
          meta: _extractMeta(decoded),
          statusCode: response.statusCode,
        );
      }

      final dynamic rawData =
          (decoded is Map<String, dynamic> && decoded.containsKey('data'))
              ? decoded['data']
              : decoded;

      final errorText =
          decoded is Map<String, dynamic> && decoded['error'] is String
              ? decoded['error'] as String
              : null;

      if (errorText != null && errorText.isNotEmpty) {
        return ZenbaseResponse<T>.failure(
          errorText,
          meta: _extractMeta(decoded),
          statusCode: response.statusCode,
        );
      }

      final T? parsedData = rawData == null
          ? null
          : (parser != null ? parser(rawData) : rawData as T);

      return ZenbaseResponse<T>(
        data: parsedData,
        error: null,
        meta: _extractMeta(decoded),
        statusCode: response.statusCode,
      );
    } on TimeoutException {
      return ZenbaseResponse<T>.failure(
        'Délai d\'attente dépassé lors de la requête vers Zenbase.',
      );
    } catch (e) {
      return ZenbaseResponse<T>.failure(e.toString());
    }
  }

  /// Executes a `multipart/form-data` file upload request.
  Future<({Map<String, dynamic>? rawJson, ZenbaseResponse<T> response})>
      uploadMultipart<T>(
    String path, {
    required List<int> bytes,
    required String filename,
    required Map<String, String> fields,
    String fileFieldName = 'file',
    String? mimeType,
    T Function(dynamic rawData)? parser,
  }) async {
    final uri = _buildUri(path, null);

    try {
      final request = http.MultipartRequest('POST', uri);
      request.headers.addAll(buildHeaders(isMultipart: true));
      request.fields.addAll(fields);

      MediaType? contentType;
      if (mimeType != null && mimeType.trim().isNotEmpty) {
        try {
          contentType = MediaType.parse(mimeType.trim());
        } catch (_) {
          contentType = null;
        }
      }

      request.files.add(
        http.MultipartFile.fromBytes(
          fileFieldName,
          bytes,
          filename: filename,
          contentType: contentType,
        ),
      );

      final streamed = await _sendWithTimeout(request);
      final response = await http.Response.fromStream(streamed);
      final decoded = _tryDecodeJson(response.body);
      final jsonMap = decoded is Map<String, dynamic> ? decoded : null;

      if (response.statusCode < 200 || response.statusCode >= 300) {
        return (
          rawJson: jsonMap,
          response: ZenbaseResponse<T>.failure(
            _extractErrorMessage(decoded, response.statusCode),
            meta: _extractMeta(decoded),
            statusCode: response.statusCode,
          ),
        );
      }

      final dynamic rawData = (jsonMap != null && jsonMap.containsKey('data'))
          ? jsonMap['data']
          : decoded;

      final T? parsedData = rawData == null
          ? null
          : (parser != null ? parser(rawData) : rawData as T);

      return (
        rawJson: jsonMap,
        response: ZenbaseResponse<T>(
          data: parsedData,
          error: null,
          meta: _extractMeta(decoded),
          statusCode: response.statusCode,
        ),
      );
    } on TimeoutException {
      return (
        rawJson: null,
        response: ZenbaseResponse<T>.failure(
          'Délai d\'attente dépassé lors de l\'upload vers Zenbase.',
        ),
      );
    } catch (e) {
      return (
        rawJson: null,
        response: ZenbaseResponse<T>.failure(e.toString()),
      );
    }
  }

  /// Downloads raw binary bytes from an absolute URL or a path relative to [originUrl].
  Future<ZenbaseResponse<Uint8List>> downloadBytes(String urlOrPath) async {
    final targetUrl = RegExp(r'^https?://', caseSensitive: false)
            .hasMatch(urlOrPath)
        ? urlOrPath
        : '$_originUrl${urlOrPath.startsWith('/') ? urlOrPath : '/$urlOrPath'}';

    try {
      final request = http.Request('GET', Uri.parse(targetUrl));
      request.headers.addAll(_customHeaders);

      final streamed = await _sendWithTimeout(request);
      final response = await http.Response.fromStream(streamed);

      if (response.statusCode < 200 || response.statusCode >= 300) {
        return ZenbaseResponse<Uint8List>.failure(
          'Erreur HTTP ${response.statusCode} lors du téléchargement.',
          statusCode: response.statusCode,
        );
      }

      return ZenbaseResponse<Uint8List>.success(
        response.bodyBytes,
        statusCode: response.statusCode,
      );
    } on TimeoutException {
      return const ZenbaseResponse<Uint8List>.failure(
        'Délai d\'attente dépassé lors du téléchargement.',
      );
    } catch (e) {
      return ZenbaseResponse<Uint8List>.failure(e.toString());
    }
  }

  /// Releases the underlying HTTP client if it was created internally.
  void close() {
    if (_ownsClient) {
      _client.close();
    }
  }

  Uri _buildUri(String path, Map<String, dynamic>? query) {
    final cleanPath = path.startsWith('/') ? path : '/$path';
    final baseUri = Uri.parse('$_baseUrl$cleanPath');

    if (query == null || query.isEmpty) {
      return baseUri;
    }

    final queryParams = <String, String>{...baseUri.queryParameters};
    for (final entry in query.entries) {
      if (entry.value != null) {
        queryParams[entry.key] = entry.value.toString();
      }
    }

    return baseUri.replace(queryParameters: queryParams);
  }

  Future<http.StreamedResponse> _sendWithTimeout(http.BaseRequest request) {
    final future = _client.send(request);
    final timeout = _timeout;
    if (timeout != null && timeout > Duration.zero) {
      return future.timeout(timeout);
    }
    return future;
  }

  dynamic _tryDecodeJson(String source) {
    if (source.trim().isEmpty) {
      return null;
    }
    try {
      return jsonDecode(source);
    } catch (_) {
      return null;
    }
  }

  String _extractErrorMessage(dynamic decoded, int statusCode) {
    if (decoded is Map<String, dynamic>) {
      if (decoded['error'] is String &&
          (decoded['error'] as String).isNotEmpty) {
        return decoded['error'] as String;
      }
      if (decoded['message'] is String &&
          (decoded['message'] as String).isNotEmpty) {
        return decoded['message'] as String;
      }
    }
    return 'Erreur HTTP $statusCode';
  }

  Map<String, dynamic>? _extractMeta(dynamic decoded) {
    if (decoded is Map<String, dynamic> &&
        decoded['meta'] is Map<String, dynamic>) {
      return Map<String, dynamic>.from(decoded['meta'] as Map<String, dynamic>);
    }
    return null;
  }
}
