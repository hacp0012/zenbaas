/// Metadata for a file stored inside a Zenbase application's isolated storage.
class ZenbaseStoredFile {
  /// File UUID.
  final String id;

  /// Parent application UUID (when returned by list endpoints).
  final String? appId;

  /// Storage disk name (e.g. `'public'`).
  final String? disk;

  /// Logical folder path (e.g. `'/'` or `'/avatars'`).
  final String folder;

  /// Relative disk path (e.g. `'tenants/<app_id>/avatars/photo.png'`).
  final String path;

  /// Original filename.
  final String originalName;

  /// File size in bytes.
  final int size;

  /// File MIME type.
  final String mimeType;

  /// Public URL to access the file.
  final String url;

  /// ISO-8601 upload timestamp.
  final String? createdAt;

  /// Creates a [ZenbaseStoredFile].
  const ZenbaseStoredFile({
    required this.id,
    this.appId,
    this.disk,
    required this.folder,
    required this.path,
    required this.originalName,
    required this.size,
    required this.mimeType,
    required this.url,
    this.createdAt,
  });

  /// Parses a [ZenbaseStoredFile] from JSON.
  factory ZenbaseStoredFile.fromJson(Map<String, dynamic> json) {
    return ZenbaseStoredFile(
      id: (json['id'] ?? '').toString(),
      appId: json['app_id'] as String?,
      disk: json['disk'] as String?,
      folder: (json['folder'] ?? '/').toString(),
      path: (json['path'] ?? '').toString(),
      originalName: (json['original_name'] ?? '').toString(),
      size: (json['size'] as num?)?.toInt() ?? 0,
      mimeType: (json['mime_type'] ?? 'application/octet-stream').toString(),
      url: (json['url'] ?? json['fileUrl'] ?? '').toString(),
      createdAt: json['created_at'] as String?,
    );
  }
}

/// Result returned by `StorageModule.uploadBytes` and `StorageModule.uploadText`.
class ZenbaseUploadResult {
  /// Public URL of the uploaded file.
  final String? url;

  /// Alias for [url] matching the Zenbase API envelope.
  final String? fileUrl;

  /// Stored file metadata when successful.
  final ZenbaseStoredFile? data;

  /// Error message on failure (e.g. HTTP 413 quota exceeded).
  final String? error;

  /// Optional HTTP status code.
  final int? statusCode;

  /// Creates a [ZenbaseUploadResult].
  const ZenbaseUploadResult({
    this.url,
    this.fileUrl,
    this.data,
    this.error,
    this.statusCode,
  });

  /// Whether the upload succeeded.
  bool get isSuccess => error == null && data != null;
}

/// Storage usage and quota summary for the current application and its owner.
class ZenbaseStorageUsage {
  /// Bytes currently stored by this application.
  final int appBytes;

  /// Number of stored files in this application.
  final int appFilesCount;

  /// Total bytes consumed across all applications owned by the account.
  final int userUsedBytes;

  /// Maximum allowed storage quota in megabytes (`null` when unlimited).
  final int? maxStorageMb;

  /// Maximum allowed storage quota in bytes (`null` when unlimited).
  final int? maxStorageBytes;

  /// Remaining bytes before hitting the owner quota (`null` when unlimited).
  final int? remainingBytes;

  /// Creates a [ZenbaseStorageUsage].
  const ZenbaseStorageUsage({
    required this.appBytes,
    required this.appFilesCount,
    required this.userUsedBytes,
    this.maxStorageMb,
    this.maxStorageBytes,
    this.remainingBytes,
  });

  /// Parses a [ZenbaseStorageUsage] from JSON.
  factory ZenbaseStorageUsage.fromJson(Map<String, dynamic> json) {
    return ZenbaseStorageUsage(
      appBytes: (json['app_bytes'] as num?)?.toInt() ?? 0,
      appFilesCount: (json['app_files_count'] as num?)?.toInt() ?? 0,
      userUsedBytes: (json['user_used_bytes'] as num?)?.toInt() ?? 0,
      maxStorageMb: (json['max_storage_mb'] as num?)?.toInt(),
      maxStorageBytes: (json['max_storage_bytes'] as num?)?.toInt(),
      remainingBytes: (json['remaining_bytes'] as num?)?.toInt(),
    );
  }
}

/// Single failure entry returned by `StorageModule.deleteMany`.
class ZenbaseBatchDeleteFailure {
  /// File ID or path that failed to delete.
  final String file;

  /// Error message returned by Zenbase.
  final String error;

  /// Creates a [ZenbaseBatchDeleteFailure].
  const ZenbaseBatchDeleteFailure({
    required this.file,
    required this.error,
  });
}

/// Summary returned by `StorageModule.deleteMany`.
class ZenbaseBatchDeleteResult {
  /// Successfully deleted file IDs or paths.
  final List<String> deleted;

  /// Files that could not be deleted with their error messages.
  final List<ZenbaseBatchDeleteFailure> failed;

  /// Creates a [ZenbaseBatchDeleteResult].
  const ZenbaseBatchDeleteResult({
    required this.deleted,
    required this.failed,
  });
}
