import 'dart:convert';
import 'dart:typed_data';

import '../core/http_client.dart';
import '../core/zenbase_response.dart';
import '../models/storage_models.dart';

/// Module for uploading, listing, downloading, and deleting files in Zenbase Storage.
class StorageModule {
  final ZenbaseHttpClient _http;

  /// Creates a [StorageModule].
  const StorageModule(this._http);

  /// Uploads raw binary [bytes] to the application's isolated storage.
  ///
  /// Works uniformly on Flutter Mobile, Desktop, Web, and Dart Server/CLI
  /// without requiring `dart:io`. Returns HTTP `413` error when the owner's
  /// storage quota is exceeded.
  Future<ZenbaseUploadResult> uploadBytes({
    required String path,
    required List<int> bytes,
    String? folder,
    String? filename,
    String? mimeType,
  }) async {
    final segments = path.replaceAll('\\', '/').split('/');
    final inferredName = (filename != null && filename.trim().isNotEmpty)
        ? filename.trim()
        : (segments.isNotEmpty && segments.last.trim().isNotEmpty
            ? segments.last.trim()
            : 'upload.bin');

    final fields = <String, String>{
      'path': path,
      if (folder != null && folder.trim().isNotEmpty) 'folder': folder.trim(),
    };

    final result = await _http.uploadMultipart<ZenbaseStoredFile>(
      '/storage/upload',
      bytes: bytes,
      filename: inferredName,
      fields: fields,
      mimeType: mimeType ?? 'application/octet-stream',
      parser: (raw) =>
          ZenbaseStoredFile.fromJson(Map<String, dynamic>.from(raw as Map)),
    );

    final stored = result.response.data;
    final rawJson = result.rawJson;
    final publicUrl = (rawJson?['url'] as String?) ??
        (rawJson?['fileUrl'] as String?) ??
        stored?.url;

    return ZenbaseUploadResult(
      url: publicUrl,
      fileUrl: publicUrl,
      data: stored,
      error: result.response.error,
      statusCode: result.response.statusCode,
    );
  }

  /// Convenience helper to upload a UTF-8 text string directly.
  Future<ZenbaseUploadResult> uploadText({
    required String path,
    required String content,
    String? folder,
    String? filename,
    String mimeType = 'text/plain; charset=utf-8',
  }) {
    return uploadBytes(
      path: path,
      bytes: utf8.encode(content),
      folder: folder,
      filename: filename,
      mimeType: mimeType,
    );
  }

  /// Lists all files stored for the current application, optionally filtered by [folder].
  Future<ZenbaseResponse<List<ZenbaseStoredFile>>> list({String? folder}) {
    return _http.request<List<ZenbaseStoredFile>>(
      'GET',
      '/storage/files',
      query: (folder != null && folder.isNotEmpty) ? {'folder': folder} : null,
      parser: (raw) {
        if (raw is! List) {
          return const [];
        }
        return raw
            .whereType<Map<dynamic, dynamic>>()
            .map(
              (item) => ZenbaseStoredFile.fromJson(
                Map<String, dynamic>.from(item),
              ),
            )
            .toList();
      },
    );
  }

  /// Returns storage usage and owner quota statistics for this application.
  Future<ZenbaseResponse<ZenbaseStorageUsage>> getUsage() {
    return _http.request<ZenbaseStorageUsage>(
      'GET',
      '/storage/usage',
      parser: (raw) =>
          ZenbaseStorageUsage.fromJson(Map<String, dynamic>.from(raw as Map)),
    );
  }

  /// Builds the direct public URL for a stored file from its UUID, tenant path, or URL.
  String getPublicUrl(String fileIdOrPath) {
    if (RegExp(r'^https?://', caseSensitive: false).hasMatch(fileIdOrPath)) {
      return fileIdOrPath;
    }

    final clean = fileIdOrPath.replaceFirst(RegExp(r'^/+'), '');
    final origin = _http.originUrl;

    if (clean.startsWith('storage/')) {
      return '$origin/$clean';
    }

    if (clean.startsWith('tenants/')) {
      return '$origin/storage/$clean';
    }

    return '$origin/storage/files/${Uri.encodeComponent(clean)}';
  }

  /// Builds the forced-download URL (`?download=1`) for a stored file.
  String getDownloadUrl(String fileIdOrPath) {
    final base = getPublicUrl(fileIdOrPath);
    return base.contains('?') ? '$base&download=1' : '$base?download=1';
  }

  /// Downloads the raw bytes of a stored file as a [Uint8List].
  Future<ZenbaseResponse<Uint8List>> download(String fileIdOrPath) {
    return _http.downloadBytes(getDownloadUrl(fileIdOrPath));
  }

  /// Deletes a single file by its UUID or relative path.
  Future<ZenbaseResponse<bool>> delete(String fileIdOrPath) {
    return _http.request<bool>(
      'DELETE',
      '/storage/files/${Uri.encodeComponent(fileIdOrPath)}',
      parser: (raw) => raw is Map && raw['deleted'] == true,
    );
  }

  /// Deletes multiple files concurrently and returns a summary of successes and failures.
  Future<ZenbaseResponse<ZenbaseBatchDeleteResult>> deleteMany(
    List<String> fileIdsOrPaths,
  ) async {
    final deleted = <String>[];
    final failed = <ZenbaseBatchDeleteFailure>[];

    await Future.wait(
      fileIdsOrPaths.map((item) async {
        final response = await delete(item);
        if (response.hasError) {
          failed.add(
              ZenbaseBatchDeleteFailure(file: item, error: response.error!));
        } else {
          deleted.add(item);
        }
      }),
    );

    final summary = ZenbaseBatchDeleteResult(deleted: deleted, failed: failed);

    return ZenbaseResponse<ZenbaseBatchDeleteResult>(
      data: summary,
      error: failed.isNotEmpty
          ? '${failed.length} fichier(s) n\'ont pas pu être supprimés.'
          : null,
    );
  }
}
