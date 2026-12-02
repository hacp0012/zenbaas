import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:test/test.dart';
import 'package:zenbase_sdk/zenbase_sdk.dart';

void main() {
  group('StorageModule', () {
    test(
        'uploads bytes/text, lists files, fetches usage, downloads bytes, and deletes',
        () async {
      final mockClient = MockClient((request) async {
        if (request.method == 'POST' &&
            request.url.path == '/api/v1/storage/upload') {
          expect(
              request.headers['content-type'], contains('multipart/form-data'));
          return http.Response(
            jsonEncode({
              'url': 'https://api.zenbase.test/storage/files/f-1/hello.txt',
              'fileUrl': 'https://api.zenbase.test/storage/files/f-1/hello.txt',
              'data': {
                'id': 'f-1',
                'url': 'https://api.zenbase.test/storage/files/f-1/hello.txt',
                'path': 'tenants/app-1/docs/hello.txt',
                'folder': '/docs',
                'original_name': 'hello.txt',
                'size': 11,
                'mime_type': 'text/plain',
              },
              'error': null,
            }),
            201,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/api/v1/storage/files') {
          expect(request.url.queryParameters['folder'], equals('/docs'));
          return http.Response(
            jsonEncode({
              'data': [
                {
                  'id': 'f-1',
                  'folder': '/docs',
                  'path': 'tenants/app-1/docs/hello.txt',
                  'original_name': 'hello.txt',
                  'size': 11,
                  'mime_type': 'text/plain',
                  'url': 'https://api.zenbase.test/storage/files/f-1/hello.txt',
                },
              ],
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/api/v1/storage/usage') {
          return http.Response(
            jsonEncode({
              'data': {
                'app_bytes': 1024,
                'app_files_count': 2,
                'user_used_bytes': 2048,
                'max_storage_mb': 100,
                'max_storage_bytes': 104857600,
                'remaining_bytes': 104855552,
              },
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/storage/files/f-1' &&
            request.url.queryParameters['download'] == '1') {
          return http.Response.bytes(utf8.encode('hello world'), 200);
        }

        if (request.method == 'DELETE' &&
            request.url.path == '/api/v1/storage/files/f-1') {
          return http.Response(
            jsonEncode({
              'data': {'deleted': true, 'file': 'f-1'},
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'DELETE' &&
            request.url.path == '/api/v1/storage/files/f-missing') {
          return http.Response(
            jsonEncode({'data': null, 'error': 'Fichier introuvable.'}),
            404,
          );
        }

        return http.Response(
            jsonEncode({'data': null, 'error': 'Unhandled'}), 500);
      });

      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test',
          apiKey: 'zb_pub_key',
          httpClient: mockClient,
        ),
      );

      final uploaded = await zb.storage.uploadText(
        path: 'docs/hello.txt',
        content: 'hello world',
        folder: '/docs',
      );
      expect(uploaded.isSuccess, isTrue);
      expect(uploaded.url, contains('/storage/files/f-1/hello.txt'));
      expect(uploaded.data?.id, equals('f-1'));

      final files = await zb.storage.list(folder: '/docs');
      expect(files.requireData(), hasLength(1));

      final usage = await zb.storage.getUsage();
      expect(usage.requireData().maxStorageMb, equals(100));
      expect(usage.requireData().appFilesCount, equals(2));

      expect(
        zb.storage.getPublicUrl('f-1'),
        equals('https://api.zenbase.test/storage/files/f-1'),
      );
      expect(
        zb.storage.getDownloadUrl('tenants/app-1/a.png'),
        equals(
            'https://api.zenbase.test/storage/tenants/app-1/a.png?download=1'),
      );

      final downloaded = await zb.storage.download('f-1');
      expect(utf8.decode(downloaded.requireData()), equals('hello world'));

      final batch = await zb.storage.deleteMany(['f-1', 'f-missing']);
      expect(batch.hasError, isTrue);
      expect(batch.data?.deleted, equals(['f-1']));
      expect(batch.data?.failed, hasLength(1));
      expect(batch.data?.failed.first.file, equals('f-missing'));

      await zb.dispose();
    });

    test('builds optimized image URLs, downloads compressed images, and sends upload optimize fields', () async {
      final mockClient = MockClient((request) async {
        if (request.method == 'POST' &&
            request.url.path == '/api/v1/storage/upload') {
          expect(request.body, contains('name="optimize"'));
          expect(request.body, contains('name="width"'));
          expect(request.body, contains('1200'));
          return http.Response(
            jsonEncode({
              'url': 'https://api.zenbase.test/storage/files/img-1/photo.webp',
              'data': {
                'id': 'img-1',
                'url': 'https://api.zenbase.test/storage/files/img-1/photo.webp',
                'path': 'tenants/app-1/photos/photo.webp',
                'folder': '/photos',
                'original_name': 'photo.webp',
                'size': 200,
                'mime_type': 'image/webp',
              },
              'error': null,
            }),
            201,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/storage/files/img-1' &&
            request.url.queryParameters['w'] == '300' &&
            request.url.queryParameters['fit'] == 'cover' &&
            request.url.queryParameters['download'] == '1') {
          return http.Response.bytes(utf8.encode('WEBP-BYTES'), 200);
        }

        return http.Response(
            jsonEncode({'data': null, 'error': 'Unhandled'}), 500);
      });

      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test',
          apiKey: 'zb_pub_key',
          httpClient: mockClient,
        ),
      );

      final thumbUrl = zb.storage.getImageUrl(
        'img-1',
        width: 300,
        height: 300,
        fit: ZenbaseImageFit.cover,
        quality: 80,
        format: ZenbaseImageFormat.webp,
      );
      expect(
        thumbUrl,
        equals(
          'https://api.zenbase.test/storage/files/img-1?w=300&h=300&fit=cover&q=80&format=webp',
        ),
      );

      final scaledUrl = zb.storage.getImageUrl('img-1', scale: 0.5);
      expect(
        scaledUrl,
        equals('https://api.zenbase.test/storage/files/img-1?scale=0.5'),
      );

      final downloaded = await zb.storage.downloadImage(
        'img-1',
        width: 300,
        height: 300,
        fit: ZenbaseImageFit.cover,
        format: ZenbaseImageFormat.webp,
      );
      expect(utf8.decode(downloaded.requireData()), equals('WEBP-BYTES'));

      final uploaded = await zb.storage.uploadBytes(
        path: 'photos/raw.jpg',
        bytes: utf8.encode('RAW-IMAGE'),
        mimeType: 'image/jpeg',
        optimize: const ZenbaseImageOptions(
          width: 1200,
          quality: 80,
          format: ZenbaseImageFormat.webp,
        ),
      );
      expect(uploaded.isSuccess, isTrue);
      expect(uploaded.data?.mimeType, equals('image/webp'));

      await zb.dispose();
    });

    test('surfaces HTTP 413 quota exceeded errors cleanly', () async {
      final mockClient = MockClient((request) async {
        return http.Response(
          jsonEncode({
            'url': null,
            'fileUrl': null,
            'data': null,
            'error': 'Quota de stockage dépassé.',
          }),
          413,
        );
      });

      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test',
          apiKey: 'zb_pub_key',
          httpClient: mockClient,
        ),
      );

      final uploaded = await zb.storage.uploadBytes(
        path: 'large.bin',
        bytes: [1, 2, 3],
      );
      expect(uploaded.isSuccess, isFalse);
      expect(uploaded.statusCode, equals(413));
      expect(uploaded.error, contains('Quota'));

      await zb.dispose();
    });
  });

  group('FunctionsModule', () {
    test(
        'lists active functions and invokes a function with custom headers and meta',
        () async {
      final mockClient = MockClient((request) async {
        if (request.method == 'GET' &&
            request.url.path == '/api/v1/functions') {
          return http.Response(
            jsonEncode({
              'data': [
                {
                  'name': 'send-welcome-email',
                  'description': 'Sends a welcome notification.',
                  'is_active': true,
                },
              ],
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'POST' &&
            request.url.path == '/api/v1/functions/send-welcome-email/invoke') {
          expect(request.headers['X-Custom-Trace'], equals('trace-42'));
          final body = jsonDecode(request.body) as Map<String, dynamic>;
          return http.Response(
            jsonEncode({
              'data': {'greeted': body['name'], 'ok': true},
              'error': null,
              'meta': {'duration_ms': 14, 'status': 200},
            }),
            200,
          );
        }

        return http.Response(
            jsonEncode({'data': null, 'error': 'Unhandled'}), 500);
      });

      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test',
          apiKey: 'zb_pub_key',
          httpClient: mockClient,
        ),
      );

      final list = await zb.functions.list();
      expect(list.requireData(), hasLength(1));
      expect(list.requireData().first.name, equals('send-welcome-email'));

      final invoked = await zb.functions.invoke<Map<String, dynamic>>(
        'send-welcome-email',
        payload: {'name': 'Alex'},
        headers: {'X-Custom-Trace': 'trace-42'},
        parser: (raw) => Map<String, dynamic>.from(raw as Map),
      );

      expect(invoked.isSuccess, isTrue);
      expect(invoked.requireData()['greeted'], equals('Alex'));
      expect(invoked.meta?['duration_ms'], equals(14));

      await zb.dispose();
    });
  });
}
