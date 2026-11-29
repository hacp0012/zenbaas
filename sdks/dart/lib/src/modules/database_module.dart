import 'dart:convert';

import '../core/http_client.dart';
import '../core/zenbase_response.dart';
import '../models/database_models.dart';
import 'realtime_module.dart';

/// Fluent query builder and CRUD client for a single Zenbase NoSQL collection.
class CollectionQueryBuilder {
  final ZenbaseHttpClient _http;
  final String _collectionName;
  final RealtimeModule? _realtime;
  final List<ZenbaseQueryFilter> _filters = [];
  String? _sortField;
  ZenbaseSortDirection _sortDirection = ZenbaseSortDirection.asc;
  int? _limitValue;
  int? _offsetValue;

  /// Creates a [CollectionQueryBuilder] targeting [_collectionName].
  CollectionQueryBuilder(this._http, this._collectionName, [this._realtime]);

  String get _encodedCollection => Uri.encodeComponent(_collectionName);

  /// Adds a JSON1 filter clause on [field] using [operator] (either a
  /// [ZenbaseFilterOperator] or a raw operator string like `'=='`, `'>='`, `'in'`).
  CollectionQueryBuilder where(
    String field,
    Object operator,
    Object? value,
  ) {
    final opString = operator is ZenbaseFilterOperator
        ? operator.value
        : operator.toString();
    _filters.add(
      ZenbaseQueryFilter(field: field, operator: opString, value: value),
    );
    return this;
  }

  /// Shorthand for `where(field, ZenbaseFilterOperator.eq, value)`.
  CollectionQueryBuilder whereEquals(String field, Object? value) {
    return where(field, ZenbaseFilterOperator.eq, value);
  }

  /// Shorthand for `where(field, ZenbaseFilterOperator.inList, values)`.
  CollectionQueryBuilder whereIn(String field, List<Object?> values) {
    return where(field, ZenbaseFilterOperator.inList, values);
  }

  /// Shorthand for `where(field, ZenbaseFilterOperator.contains, value)`.
  CollectionQueryBuilder whereContains(String field, String value) {
    return where(field, ZenbaseFilterOperator.contains, value);
  }

  /// Sorts matching documents by a JSON field or system column
  /// (`id`, `created_at`, `updated_at`).
  CollectionQueryBuilder orderBy(
    String field, {
    ZenbaseSortDirection direction = ZenbaseSortDirection.asc,
  }) {
    _sortField = field;
    _sortDirection = direction;
    return this;
  }

  /// Limits the maximum number of returned documents (server-capped at `1000`).
  CollectionQueryBuilder limit(int count) {
    _limitValue = count;
    return this;
  }

  /// Skips the first [count] matching documents.
  CollectionQueryBuilder offset(int count) {
    _offsetValue = count;
    return this;
  }

  /// Executes the query and returns matching [ZenbaseDocument] items.
  Future<ZenbaseResponse<List<ZenbaseDocument>>> get() async {
    final query = <String, dynamic>{};

    if (_filters.isNotEmpty) {
      query['where'] = jsonEncode(_filters.map((f) => f.toJson()).toList());
    }
    if (_sortField != null && _sortField!.isNotEmpty) {
      query['orderBy'] = _sortField;
      query['direction'] = _sortDirection.value;
    }
    if (_limitValue != null) {
      query['limit'] = _limitValue;
    }
    if (_offsetValue != null) {
      query['offset'] = _offsetValue;
    }

    return _http.request<List<ZenbaseDocument>>(
      'GET',
      '/collections/$_encodedCollection/records',
      query: query.isEmpty ? null : query,
      parser: _parseDocumentList,
    );
  }

  /// Alias of [get] enabling `zb.database.from('users').select()`.
  Future<ZenbaseResponse<List<ZenbaseDocument>>> select() => get();

  /// Returns only the first matching document (or `null` when none matches).
  Future<ZenbaseResponse<ZenbaseDocument?>> first() async {
    final previousLimit = _limitValue;
    _limitValue = 1;
    final result = await get();
    _limitValue = previousLimit;

    if (result.hasError) {
      return ZenbaseResponse<ZenbaseDocument?>.failure(
        result.error!,
        meta: result.meta,
        statusCode: result.statusCode,
      );
    }

    final items = result.data ?? const <ZenbaseDocument>[];
    return ZenbaseResponse<ZenbaseDocument?>(
      data: items.isNotEmpty ? items.first : null,
      meta: result.meta,
      statusCode: result.statusCode,
    );
  }

  /// Counts documents matching the current filters on the server.
  Future<ZenbaseResponse<int>> count() async {
    final query = <String, dynamic>{};
    if (_filters.isNotEmpty) {
      query['where'] = jsonEncode(_filters.map((f) => f.toJson()).toList());
    }

    return _http.request<int>(
      'GET',
      '/collections/$_encodedCollection/count',
      query: query.isEmpty ? null : query,
      parser: (raw) {
        if (raw is Map && raw['count'] is num) {
          return (raw['count'] as num).toInt();
        }
        return 0;
      },
    );
  }

  /// Checks whether a document with [id] exists, or whether at least one
  /// document matches the current filters when [id] is omitted.
  Future<ZenbaseResponse<bool>> exists([String? id]) async {
    if (id != null && id.isNotEmpty) {
      final found = await find(id);
      if (found.isSuccess && found.data != null) {
        return ZenbaseResponse<bool>.success(true,
            statusCode: found.statusCode);
      }
      if (found.statusCode == 404) {
        return const ZenbaseResponse<bool>.success(false, statusCode: 404);
      }
      return ZenbaseResponse<bool>.failure(
        found.error ?? 'Erreur lors de la vérification d\'existence.',
        statusCode: found.statusCode,
      );
    }

    final counted = await count();
    if (counted.hasError) {
      return ZenbaseResponse<bool>.failure(
        counted.error!,
        statusCode: counted.statusCode,
      );
    }

    return ZenbaseResponse<bool>.success(
      (counted.data ?? 0) > 0,
      statusCode: counted.statusCode,
    );
  }

  /// Paginates documents on the server with optional full-text [search] and sorting.
  Future<ZenbaseResponse<ZenbasePaginatedResult>> paginate({
    int page = 1,
    int perPage = 25,
    String? search,
    String? orderBy,
    ZenbaseSortDirection? direction,
  }) async {
    final query = <String, dynamic>{
      'page': page,
      'per_page': perPage,
      if (search != null && search.isNotEmpty) 'search': search,
      if (orderBy != null || _sortField != null)
        'orderBy': orderBy ?? _sortField,
      'direction': (direction ?? _sortDirection).value,
    };

    return _http.request<ZenbasePaginatedResult>(
      'GET',
      '/collections/$_encodedCollection/paginate',
      query: query,
      parser: (raw) => ZenbasePaginatedResult.fromJson(
          Map<String, dynamic>.from(raw as Map)),
    );
  }

  /// Retrieves a single document by its UUID or custom [id].
  Future<ZenbaseResponse<ZenbaseDocument>> find(String id) async {
    return _http.request<ZenbaseDocument>(
      'GET',
      '/collections/$_encodedCollection/records/${Uri.encodeComponent(id)}',
      parser: _parseDocument,
    );
  }

  /// Inserts a new JSON document into the collection.
  ///
  /// Any [ZenbaseBlobValue] instances inside [document] are automatically
  /// serialized via `toJson()`.
  Future<ZenbaseResponse<ZenbaseDocument>> create(
    Map<String, dynamic> document,
  ) async {
    return _http.request<ZenbaseDocument>(
      'POST',
      '/collections/$_encodedCollection/records',
      body: _serializePayload(document),
      parser: _parseDocument,
    );
  }

  /// Updates an existing document by [id].
  ///
  /// Merges top-level JSON keys by default (`replace: false`). Set
  /// `replace: true` to replace the entire JSON payload.
  Future<ZenbaseResponse<ZenbaseDocument>> update(
    String id,
    Map<String, dynamic> partialDocument, {
    bool replace = false,
  }) async {
    final serialized = _serializePayload(partialDocument);
    return _http.request<ZenbaseDocument>(
      'PATCH',
      '/collections/$_encodedCollection/records/${Uri.encodeComponent(id)}',
      body: {
        ...serialized,
        '_replace': replace,
      },
      parser: _parseDocument,
    );
  }

  /// Replaces the entire JSON payload of document [id].
  Future<ZenbaseResponse<ZenbaseDocument>> replace(
    String id,
    Map<String, dynamic> document,
  ) {
    return update(id, document, replace: true);
  }

  /// Updates document [id] if it exists, or creates it with that exact [id] otherwise.
  Future<ZenbaseResponse<ZenbaseDocument>> upsert(
    String id,
    Map<String, dynamic> document, {
    bool replace = false,
  }) async {
    final serialized = _serializePayload(document);
    return _http.request<ZenbaseDocument>(
      'PUT',
      '/collections/$_encodedCollection/records/${Uri.encodeComponent(id)}',
      body: {
        ...serialized,
        '_replace': replace,
        '_upsert': true,
      },
      parser: _parseDocument,
    );
  }

  /// Permanently deletes document [id] from the collection.
  Future<ZenbaseResponse<bool>> delete(String id) async {
    return _http.request<bool>(
      'DELETE',
      '/collections/$_encodedCollection/records/${Uri.encodeComponent(id)}',
      parser: (raw) => raw is Map && raw['deleted'] == true,
    );
  }

  /// Fetches the optional validation schema of this collection (or `null` if schema-less).
  Future<ZenbaseResponse<ZenbaseCollectionSchema?>> getSchema() async {
    return _http.request<ZenbaseCollectionSchema?>(
      'GET',
      '/collections/$_encodedCollection/schema',
      parser: (raw) {
        if (raw is Map && raw['schema'] is Map) {
          return ZenbaseCollectionSchema.fromJson(
            Map<String, dynamic>.from(raw['schema'] as Map),
          );
        }
        return null;
      },
    );
  }

  /// Sets, updates, or clears (pass `null`) the validation schema of this collection.
  Future<ZenbaseResponse<ZenbaseCollectionSchema?>> setSchema(
    ZenbaseCollectionSchema? schema,
  ) async {
    return _http.request<ZenbaseCollectionSchema?>(
      'PUT',
      '/collections/$_encodedCollection/schema',
      body: {'schema': schema?.toJson()},
      parser: (raw) {
        if (raw is Map && raw['schema'] is Map) {
          return ZenbaseCollectionSchema.fromJson(
            Map<String, dynamic>.from(raw['schema'] as Map),
          );
        }
        return null;
      },
    );
  }

  /// Permanently deletes this collection and all of its documents.
  Future<ZenbaseResponse<bool>> deleteCollection() async {
    return _http.request<bool>(
      'DELETE',
      '/collections/$_encodedCollection',
      parser: (raw) => raw is Map && raw['deleted'] == true,
    );
  }

  ZenbaseDocument _parseDocument(dynamic raw) {
    return ZenbaseDocument.fromJson(Map<String, dynamic>.from(raw as Map));
  }

  List<ZenbaseDocument> _parseDocumentList(dynamic raw) {
    if (raw is! List) {
      return const [];
    }
    return raw
        .whereType<Map<dynamic, dynamic>>()
        .map(
            (item) => ZenbaseDocument.fromJson(Map<String, dynamic>.from(item)))
        .toList();
  }

  Map<String, dynamic> _serializePayload(Map<String, dynamic> payload) {
    return payload.map((key, value) => MapEntry(key, _serializeValue(value)));
  }

  /// Subscribes to live Realtime mutations on this collection, forwarding
  /// any `.where(...)` filters already added to this builder.
  Future<ZenbaseRealtimeSubscription> subscribe({
    String? recordId,
    List<String>? events,
    bool useSse = false,
  }) {
    final realtime = _realtime;
    if (realtime == null) {
      throw StateError(
        'RealtimeModule is not attached to this DatabaseModule instance.',
      );
    }

    return realtime.subscribeCollection(
      _collectionName,
      recordId: recordId,
      filters: List<ZenbaseQueryFilter>.unmodifiable(_filters),
      events: events,
      useSse: useSse,
    );
  }

  dynamic _serializeValue(dynamic value) {
    if (value is ZenbaseBlobValue) {
      return value.toJson();
    }
    if (value is Map) {
      return value.map(
        (k, v) => MapEntry(k.toString(), _serializeValue(v)),
      );
    }
    if (value is List) {
      return value.map(_serializeValue).toList();
    }
    return value;
  }
}

/// Module providing access to Zenbase's SQLite JSON1 NoSQL database.
class DatabaseModule {
  final ZenbaseHttpClient _http;
  final RealtimeModule? _realtime;

  /// Creates a [DatabaseModule].
  const DatabaseModule(this._http, [this._realtime]);

  /// Creates a fluent [CollectionQueryBuilder] targeting [name].
  CollectionQueryBuilder collection(String name) {
    return CollectionQueryBuilder(_http, name, _realtime);
  }

  /// Alias for [collection] enabling `zb.database.from('products').select()`.
  CollectionQueryBuilder from(String name) => collection(name);

  /// Lists all collections in the current application with counts and schemas.
  Future<ZenbaseResponse<List<ZenbaseCollectionSummary>>> listCollections() {
    return _http.request<List<ZenbaseCollectionSummary>>(
      'GET',
      '/collections',
      parser: (raw) {
        if (raw is! List) {
          return const [];
        }
        return raw
            .whereType<Map<dynamic, dynamic>>()
            .map(
              (item) => ZenbaseCollectionSummary.fromJson(
                Map<String, dynamic>.from(item),
              ),
            )
            .toList();
      },
    );
  }

  /// Explicitly creates a collection with an optional validation [schema].
  Future<ZenbaseResponse<ZenbaseCollectionSummary>> createCollection(
    String name, {
    ZenbaseCollectionSchema? schema,
  }) {
    return _http.request<ZenbaseCollectionSummary>(
      'POST',
      '/collections',
      body: {
        'name': name,
        'schema': schema?.toJson(),
      },
      parser: (raw) {
        final map = Map<String, dynamic>.from(raw as Map);
        return ZenbaseCollectionSummary(
          name: (map['name'] ?? name).toString(),
          count: 0,
          schema: map['schema'] is Map
              ? ZenbaseCollectionSchema.fromJson(
                  Map<String, dynamic>.from(map['schema'] as Map),
                )
              : null,
        );
      },
    );
  }

  /// Permanently deletes a collection and all of its documents.
  Future<ZenbaseResponse<bool>> deleteCollection(String name) {
    return _http.request<bool>(
      'DELETE',
      '/collections/${Uri.encodeComponent(name)}',
      parser: (raw) => raw is Map && raw['deleted'] == true,
    );
  }
}
