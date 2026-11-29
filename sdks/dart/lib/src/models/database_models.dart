import 'dart:convert';
import 'dart:typed_data';

/// Supported comparison operators for SQLite JSON1 queries on collections.
enum ZenbaseFilterOperator {
  /// Strict equality (`==`).
  eq('=='),

  /// Inequality (`!=`).
  neq('!='),

  /// Greater than (`>`).
  gt('>'),

  /// Greater than or equal (`>=`).
  gte('>='),

  /// Less than (`<`).
  lt('<'),

  /// Less than or equal (`<=`).
  lte('<='),

  /// SQL `LIKE` pattern match (`like`).
  like('like'),

  /// Substring match (`contains`).
  contains('contains'),

  /// Membership check against a list of values (`in`).
  inList('in');

  /// Wire operator value expected by the Zenbase `/api/v1` gateway.
  final String value;

  const ZenbaseFilterOperator(this.value);
}

/// Sort direction for collection queries and pagination.
enum ZenbaseSortDirection {
  /// Ascending order (`asc`).
  asc('asc'),

  /// Descending order (`desc`).
  desc('desc');

  /// Wire direction string.
  final String value;

  const ZenbaseSortDirection(this.value);
}

/// Supported schema field types for optional collection validation schemas.
enum ZenbaseFieldType {
  string('string'),
  number('number'),
  boolean('boolean'),
  object('object'),
  array('array'),
  blob('blob');

  /// Wire type name expected by the Zenbase database engine.
  final String value;

  const ZenbaseFieldType(this.value);

  /// Parses a wire type string into a [ZenbaseFieldType].
  static ZenbaseFieldType fromString(String raw) {
    final normalized = raw.trim().toLowerCase();
    for (final item in ZenbaseFieldType.values) {
      if (item.value == normalized) {
        return item;
      }
    }
    return ZenbaseFieldType.string;
  }
}

/// A single JSON filter clause sent inside the `where` query parameter.
class ZenbaseQueryFilter {
  /// Target field name (supports dotted paths like `author.name` or system columns).
  final String field;

  /// Comparison operator string (e.g. `'=='`, `'>='`, `'in'`, `'contains'`).
  final String operator;

  /// Comparison value.
  final Object? value;

  /// Creates a [ZenbaseQueryFilter].
  const ZenbaseQueryFilter({
    required this.field,
    required this.operator,
    this.value,
  });

  /// Serializes this filter to the JSON shape expected by Zenbase.
  Map<String, dynamic> toJson() => {
        'field': field,
        'operator': operator,
        'value': value,
      };
}

/// Definition of a single field inside a [ZenbaseCollectionSchema].
class ZenbaseSchemaField {
  /// Field name (`[a-zA-Z0-9_]+`).
  final String name;

  /// Expected value type.
  final ZenbaseFieldType type;

  /// Whether the field must be present and non-null.
  final bool required;

  /// Optional default value applied when omitted during creation.
  final Object? defaultValue;

  /// Optional human-readable description.
  final String? description;

  /// Creates a [ZenbaseSchemaField].
  const ZenbaseSchemaField({
    required this.name,
    required this.type,
    this.required = false,
    this.defaultValue,
    this.description,
  });

  /// Parses a [ZenbaseSchemaField] from JSON.
  factory ZenbaseSchemaField.fromJson(Map<String, dynamic> json) {
    return ZenbaseSchemaField(
      name: (json['name'] ?? '').toString(),
      type: ZenbaseFieldType.fromString((json['type'] ?? 'string').toString()),
      required: json['required'] == true,
      defaultValue: json.containsKey('default') ? json['default'] : null,
      description: json['description'] as String?,
    );
  }

  /// Serializes this schema field to JSON.
  Map<String, dynamic> toJson() => {
        'name': name,
        'type': type.value,
        'required': required,
        if (defaultValue != null) 'default': defaultValue,
        if (description != null) 'description': description,
      };
}

/// Optional validation schema attached to a NoSQL collection.
class ZenbaseCollectionSchema {
  /// When `true`, undeclared fields are rejected on create/update.
  final bool strict;

  /// Declared schema fields.
  final List<ZenbaseSchemaField> fields;

  /// Creates a [ZenbaseCollectionSchema].
  const ZenbaseCollectionSchema({
    this.strict = false,
    required this.fields,
  });

  /// Parses a [ZenbaseCollectionSchema] from JSON.
  factory ZenbaseCollectionSchema.fromJson(Map<String, dynamic> json) {
    final rawFields = json['fields'];
    final parsedFields = <ZenbaseSchemaField>[];

    if (rawFields is List) {
      for (final item in rawFields) {
        if (item is Map<String, dynamic>) {
          parsedFields.add(ZenbaseSchemaField.fromJson(item));
        } else if (item is Map) {
          parsedFields.add(
            ZenbaseSchemaField.fromJson(Map<String, dynamic>.from(item)),
          );
        }
      }
    }

    return ZenbaseCollectionSchema(
      strict: json['strict'] == true,
      fields: parsedFields,
    );
  }

  /// Serializes this schema to JSON.
  Map<String, dynamic> toJson() => {
        'strict': strict,
        'fields': fields.map((f) => f.toJson()).toList(),
      };
}

/// Summary metadata for a collection returned by `listCollections()`.
class ZenbaseCollectionSummary {
  /// Collection name.
  final String name;

  /// Number of stored documents in the collection.
  final int count;

  /// Optional validation schema, or `null` when schema-less.
  final ZenbaseCollectionSchema? schema;

  /// ISO-8601 creation timestamp, if available.
  final String? createdAt;

  /// Creates a [ZenbaseCollectionSummary].
  const ZenbaseCollectionSummary({
    required this.name,
    required this.count,
    this.schema,
    this.createdAt,
  });

  /// Parses a [ZenbaseCollectionSummary] from JSON.
  factory ZenbaseCollectionSummary.fromJson(Map<String, dynamic> json) {
    final rawSchema = json['schema'];
    return ZenbaseCollectionSummary(
      name: (json['name'] ?? '').toString(),
      count: (json['count'] as num?)?.toInt() ?? 0,
      schema: rawSchema is Map
          ? ZenbaseCollectionSchema.fromJson(
              Map<String, dynamic>.from(rawSchema),
            )
          : null,
      createdAt: json['created_at'] as String?,
    );
  }
}

/// A JSON document stored in a Zenbase NoSQL collection.
class ZenbaseDocument {
  /// Unique document identifier (UUID or custom ID).
  final String id;

  /// Parent collection name.
  final String collection;

  /// Document JSON payload (excluding system metadata columns).
  final Map<String, dynamic> data;

  /// ISO-8601 creation timestamp.
  final String? createdAt;

  /// ISO-8601 last update timestamp.
  final String? updatedAt;

  /// Creates a [ZenbaseDocument].
  const ZenbaseDocument({
    required this.id,
    required this.collection,
    required this.data,
    this.createdAt,
    this.updatedAt,
  });

  /// Convenience operator to read a top-level field from [data] (e.g. `doc['title']`).
  dynamic operator [](String key) => data[key];

  /// Parses a [ZenbaseDocument] from a Zenbase API JSON record.
  factory ZenbaseDocument.fromJson(Map<String, dynamic> json) {
    final Map<String, dynamic> payload;
    if (json['data'] is Map) {
      payload = Map<String, dynamic>.from(json['data'] as Map);
    } else {
      payload = Map<String, dynamic>.from(json)
        ..remove('id')
        ..remove('collection')
        ..remove('created_at')
        ..remove('updated_at');
    }

    return ZenbaseDocument(
      id: (json['id'] ?? '').toString(),
      collection: (json['collection'] ?? '').toString(),
      data: payload,
      createdAt: json['created_at'] as String?,
      updatedAt: json['updated_at'] as String?,
    );
  }

  /// Serializes this document back to a flat JSON map.
  Map<String, dynamic> toJson() => {
        'id': id,
        'collection': collection,
        ...data,
        'data': data,
        if (createdAt != null) 'created_at': createdAt,
        if (updatedAt != null) 'updated_at': updatedAt,
      };
}

/// Server-side pagination result returned by `CollectionQueryBuilder.paginate()`.
class ZenbasePaginatedResult {
  /// Documents on the current page.
  final List<ZenbaseDocument> items;

  /// Total number of matching documents across all pages.
  final int total;

  /// Current 1-based page number.
  final int page;

  /// Page size used for the query.
  final int perPage;

  /// Last available 1-based page number.
  final int lastPage;

  /// Creates a [ZenbasePaginatedResult].
  const ZenbasePaginatedResult({
    required this.items,
    required this.total,
    required this.page,
    required this.perPage,
    required this.lastPage,
  });

  /// Whether there is a subsequent page available.
  bool get hasNextPage => page < lastPage;

  /// Whether there is a previous page available.
  bool get hasPreviousPage => page > 1;

  /// Parses a [ZenbasePaginatedResult] from JSON.
  factory ZenbasePaginatedResult.fromJson(Map<String, dynamic> json) {
    final rawItems = json['items'];
    final parsedItems = <ZenbaseDocument>[];

    if (rawItems is List) {
      for (final item in rawItems) {
        if (item is Map) {
          parsedItems.add(
            ZenbaseDocument.fromJson(Map<String, dynamic>.from(item)),
          );
        }
      }
    }

    return ZenbasePaginatedResult(
      items: parsedItems,
      total: (json['total'] as num?)?.toInt() ?? parsedItems.length,
      page: (json['page'] as num?)?.toInt() ?? 1,
      perPage: (json['per_page'] as num?)?.toInt() ?? 25,
      lastPage: (json['last_page'] as num?)?.toInt() ?? 1,
    );
  }
}

/// Represents a binary BLOB descriptor stored inside a Zenbase JSON document.
class ZenbaseBlobValue {
  /// Always `'blob'`.
  final String type;

  /// MIME type of the binary payload (e.g. `image/png`, `application/pdf`).
  final String mimeType;

  /// Optional original filename.
  final String? name;

  /// Decoded byte length.
  final int size;

  /// Standard Base64-encoded binary content.
  final String data;

  /// Creates a [ZenbaseBlobValue].
  const ZenbaseBlobValue({
    this.type = 'blob',
    required this.mimeType,
    this.name,
    required this.size,
    required this.data,
  });

  /// Parses a [ZenbaseBlobValue] from a JSON map.
  factory ZenbaseBlobValue.fromJson(Map<String, dynamic> json) {
    final rawData = (json['data'] ?? '').toString();
    return ZenbaseBlobValue(
      type: (json['__type'] ?? 'blob').toString(),
      mimeType: (json['mime_type'] ?? 'application/octet-stream').toString(),
      name: json['name'] as String?,
      size: (json['size'] as num?)?.toInt() ?? base64Decode(rawData).length,
      data: rawData,
    );
  }

  /// Serializes this BLOB to the JSON descriptor expected by Zenbase.
  Map<String, dynamic> toJson() => {
        '__type': type,
        'mime_type': mimeType,
        'name': name,
        'size': size,
        'data': data,
      };
}

/// Utility helper for encoding and decoding Zenbase BLOB fields in Pure Dart.
class ZenbaseBlob {
  const ZenbaseBlob._();

  /// Creates a [ZenbaseBlobValue] from raw bytes ([Uint8List] or `List<int>`).
  static ZenbaseBlobValue fromBytes(
    List<int> bytes, {
    String mimeType = 'application/octet-stream',
    String? name,
  }) {
    final normalizedMime = mimeType.trim().isNotEmpty
        ? mimeType.trim()
        : 'application/octet-stream';
    final encoded = base64Encode(bytes);

    return ZenbaseBlobValue(
      mimeType: normalizedMime,
      name: name,
      size: bytes.length,
      data: encoded,
    );
  }

  /// Creates a [ZenbaseBlobValue] from a raw Base64 string or Data URL
  /// (`data:<mime>;base64,<data>`).
  static ZenbaseBlobValue fromBase64(
    String base64OrDataUrl, {
    String? mimeType,
    String? name,
  }) {
    final trimmed = base64OrDataUrl.trim();
    var resolvedMime = mimeType;
    var cleanBase64 = trimmed;

    final dataUrlMatch =
        RegExp(r'^data:([^,]+);base64,(.*)$', dotAll: true).firstMatch(trimmed);
    if (dataUrlMatch != null) {
      resolvedMime ??= dataUrlMatch.group(1);
      cleanBase64 = (dataUrlMatch.group(2) ?? '').trim();
    }

    final decodedBytes = base64Decode(cleanBase64);

    return ZenbaseBlobValue(
      mimeType: (resolvedMime != null && resolvedMime.trim().isNotEmpty)
          ? resolvedMime.trim()
          : 'application/octet-stream',
      name: name,
      size: decodedBytes.length,
      data: base64Encode(decodedBytes),
    );
  }

  /// Creates a [ZenbaseBlobValue] from a UTF-8 text string.
  static ZenbaseBlobValue fromText(
    String text, {
    String mimeType = 'text/plain;charset=utf-8',
    String? name,
  }) {
    return fromBytes(utf8.encode(text), mimeType: mimeType, name: name);
  }

  /// Checks whether [value] is a valid Zenbase BLOB map or [ZenbaseBlobValue].
  static bool isBlob(Object? value) {
    if (value is ZenbaseBlobValue) {
      return true;
    }
    if (value is Map) {
      return value['__type'] == 'blob' &&
          value['data'] is String &&
          value['mime_type'] is String;
    }
    return false;
  }

  /// Decodes a [ZenbaseBlobValue] (or BLOB JSON map) into raw [Uint8List] bytes.
  static Uint8List toBytes(Object blob) {
    final value = _coerce(blob);
    return Uint8List.fromList(base64Decode(value.data));
  }

  /// Decodes a [ZenbaseBlobValue] (or BLOB JSON map) into a UTF-8 string.
  static String toText(Object blob) {
    return utf8.decode(toBytes(blob));
  }

  /// Formats a [ZenbaseBlobValue] (or BLOB JSON map) as a `data:` URI.
  static String toDataUrl(Object blob) {
    final value = _coerce(blob);
    final mime =
        value.mimeType.isNotEmpty ? value.mimeType : 'application/octet-stream';
    return 'data:$mime;base64,${value.data}';
  }

  static ZenbaseBlobValue _coerce(Object blob) {
    if (blob is ZenbaseBlobValue) {
      return blob;
    }
    if (blob is Map) {
      return ZenbaseBlobValue.fromJson(Map<String, dynamic>.from(blob));
    }
    throw ArgumentError('Valeur BLOB Zenbase invalide.');
  }
}
