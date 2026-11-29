import 'dart:convert';
import 'dart:typed_data';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:test/test.dart';
import 'package:zenbase_sdk/zenbase_sdk.dart';

void main() {
  group('DatabaseModule & CollectionQueryBuilder', () {
    test('builds filtered, sorted, paginated queries and parses documents',
        () async {
      late Uri capturedUri;
      late Map<String, String> capturedHeaders;

      final mockClient = MockClient((request) async {
        capturedUri = request.url;
        capturedHeaders = request.headers;

        return http.Response(
          jsonEncode({
            'data': [
              {
                'id': 'doc-1',
                'collection': 'products',
                'name': 'Mechanical Keyboard',
                'price': 129.0,
                'data': {'name': 'Mechanical Keyboard', 'price': 129.0},
                'created_at': '2026-11-29T10:00:00Z',
                'updated_at': '2026-11-29T10:00:00Z',
              },
            ],
            'error': null,
          }),
          200,
        );
      });

      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test/',
          apiKey: 'zb_pub_test_123',
          httpClient: mockClient,
        ),
      );

      final result = await zb
          .collection('products')
          .where('price', ZenbaseFilterOperator.gte, 50)
          .whereIn('category', ['hardware', 'audio'])
          .whereContains('name', 'Keyboard')
          .orderBy('price', direction: ZenbaseSortDirection.desc)
          .limit(10)
          .offset(5)
          .get();

      expect(result.isSuccess, isTrue);
      expect(result.data, hasLength(1));
      expect(result.data!.first.id, equals('doc-1'));
      expect(result.data!.first['name'], equals('Mechanical Keyboard'));

      expect(capturedUri.path, equals('/api/v1/collections/products/records'));
      expect(capturedUri.queryParameters['orderBy'], equals('price'));
      expect(capturedUri.queryParameters['direction'], equals('desc'));
      expect(capturedUri.queryParameters['limit'], equals('10'));
      expect(capturedUri.queryParameters['offset'], equals('5'));

      final filters =
          jsonDecode(capturedUri.queryParameters['where']!) as List<dynamic>;
      expect(filters, hasLength(3));
      expect((filters[0] as Map)['operator'], equals('>='));
      expect((filters[1] as Map)['operator'], equals('in'));
      expect((filters[2] as Map)['operator'], equals('contains'));

      expect(capturedHeaders['X-Zenbase-Api-Key'], equals('zb_pub_test_123'));
      expect(
        capturedHeaders['Authorization'],
        equals('Bearer zb_pub_test_123'),
      );

      await zb.dispose();
    });

    test(
        'supports create, update, replace, upsert, find, count, exists, paginate, and delete',
        () async {
      final calls = <String>[];

      final mockClient = MockClient((request) async {
        calls.add('${request.method} ${request.url.path}');

        if (request.method == 'POST' &&
            request.url.path == '/api/v1/collections/todos/records') {
          final body = jsonDecode(request.body) as Map<String, dynamic>;
          expect((body['attachment'] as Map)['__type'], equals('blob'));
          return http.Response(
            jsonEncode({
              'data': {
                'id': 'todo-1',
                'collection': 'todos',
                'data': body,
              },
              'error': null,
            }),
            201,
          );
        }

        if (request.method == 'PATCH' &&
            request.url.path == '/api/v1/collections/todos/records/todo-1') {
          final body = jsonDecode(request.body) as Map<String, dynamic>;
          return http.Response(
            jsonEncode({
              'data': {
                'id': 'todo-1',
                'collection': 'todos',
                'data': {'title': body['title'], 'replaced': body['_replace']},
              },
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'PUT' &&
            request.url.path == '/api/v1/collections/todos/records/custom-1') {
          final body = jsonDecode(request.body) as Map<String, dynamic>;
          expect(body['_upsert'], isTrue);
          return http.Response(
            jsonEncode({
              'data': {
                'id': 'custom-1',
                'collection': 'todos',
                'data': {'title': body['title']},
              },
              'error': null,
            }),
            201,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/api/v1/collections/todos/count') {
          return http.Response(
            jsonEncode({
              'data': {'collection': 'todos', 'count': 4},
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/api/v1/collections/todos/paginate') {
          return http.Response(
            jsonEncode({
              'data': {
                'items': [
                  {
                    'id': 'todo-1',
                    'collection': 'todos',
                    'data': {'title': 'Ship Dart SDK'},
                  },
                ],
                'total': 12,
                'page': 2,
                'per_page': 5,
                'last_page': 3,
              },
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/api/v1/collections/todos/records/missing') {
          return http.Response(
            jsonEncode({'data': null, 'error': 'Document introuvable.'}),
            404,
          );
        }

        if (request.method == 'DELETE' &&
            request.url.path == '/api/v1/collections/todos/records/todo-1') {
          return http.Response(
            jsonEncode({
              'data': {'deleted': true, 'id': 'todo-1'},
              'error': null,
            }),
            200,
          );
        }

        return http.Response(
            jsonEncode({'data': null, 'error': 'Unhandled'}), 500);
      });

      final zb = Zenbase(
        ZenbaseConfig(
          endpoint: 'https://api.zenbase.test/api/v1',
          apiKey: 'zb_sec_server_key',
          httpClient: mockClient,
        ),
      );

      final blob = ZenbaseBlob.fromText('hello dart', name: 'note.txt');
      final created = await zb.collection('todos').create({
        'title': 'Initial',
        'attachment': blob,
      });
      expect(created.requireData().id, equals('todo-1'));

      final updated =
          await zb.collection('todos').update('todo-1', {'title': 'Updated'});
      expect(updated.requireData()['replaced'], isFalse);

      final replaced =
          await zb.collection('todos').replace('todo-1', {'title': 'Replaced'});
      expect(replaced.requireData()['replaced'], isTrue);

      final upserted = await zb
          .collection('todos')
          .upsert('custom-1', {'title': 'Upserted'});
      expect(upserted.requireData().id, equals('custom-1'));

      final count = await zb.collection('todos').count();
      expect(count.requireData(), equals(4));

      final existsMissing = await zb.collection('todos').exists('missing');
      expect(existsMissing.requireData(), isFalse);

      final paginated = await zb.collection('todos').paginate(
            page: 2,
            perPage: 5,
            search: 'Dart',
          );
      expect(paginated.requireData().total, equals(12));
      expect(paginated.requireData().hasNextPage, isTrue);
      expect(paginated.requireData().hasPreviousPage, isTrue);

      final deleted = await zb.collection('todos').delete('todo-1');
      expect(deleted.requireData(), isTrue);

      expect(calls, contains('POST /api/v1/collections/todos/records'));
      expect(
          calls, contains('DELETE /api/v1/collections/todos/records/todo-1'));

      await zb.dispose();
    });

    test('manages collections and optional validation schemas', () async {
      final mockClient = MockClient((request) async {
        if (request.method == 'POST' &&
            request.url.path == '/api/v1/collections') {
          final body = jsonDecode(request.body) as Map<String, dynamic>;
          return http.Response(
            jsonEncode({
              'data': {'name': body['name'], 'schema': body['schema']},
              'error': null,
            }),
            201,
          );
        }

        if (request.method == 'GET' &&
            request.url.path == '/api/v1/collections') {
          return http.Response(
            jsonEncode({
              'data': [
                {
                  'name': 'invoices',
                  'count': 3,
                  'schema': {
                    'strict': true,
                    'fields': [
                      {'name': 'total', 'type': 'number', 'required': true},
                    ],
                  },
                },
              ],
              'error': null,
            }),
            200,
          );
        }

        if (request.method == 'PUT' &&
            request.url.path == '/api/v1/collections/invoices/schema') {
          return http.Response(
            jsonEncode({
              'data': {'collection': 'invoices', 'schema': null},
              'error': null,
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
          apiKey: 'zb_sec_test',
          httpClient: mockClient,
        ),
      );

      final created = await zb.database.createCollection(
        'invoices',
        schema: const ZenbaseCollectionSchema(
          strict: true,
          fields: [
            ZenbaseSchemaField(
              name: 'total',
              type: ZenbaseFieldType.number,
              required: true,
            ),
          ],
        ),
      );
      expect(created.requireData().name, equals('invoices'));
      expect(created.requireData().schema?.strict, isTrue);

      final listed = await zb.database.listCollections();
      expect(listed.requireData(), hasLength(1));
      expect(listed.requireData().first.count, equals(3));

      final cleared = await zb.collection('invoices').setSchema(null);
      expect(cleared.isSuccess, isTrue);
      expect(cleared.data, isNull);

      await zb.dispose();
    });

    test(
        'ZenbaseBlob encodes and decodes bytes, base64, data URLs, and UTF-8 text',
        () {
      final rawBytes = Uint8List.fromList([0, 1, 2, 254, 255]);
      final blob = ZenbaseBlob.fromBytes(
        rawBytes,
        mimeType: 'application/octet-stream',
        name: 'chunk.bin',
      );

      expect(ZenbaseBlob.isBlob(blob), isTrue);
      expect(ZenbaseBlob.isBlob(blob.toJson()), isTrue);
      expect(blob.size, equals(5));
      expect(ZenbaseBlob.toBytes(blob), equals(rawBytes));

      final textBlob = ZenbaseBlob.fromText('Bonjour Zenbase 🚀');
      expect(ZenbaseBlob.toText(textBlob), equals('Bonjour Zenbase 🚀'));

      final dataUrl = ZenbaseBlob.toDataUrl(textBlob);
      expect(dataUrl, startsWith('data:text/plain;charset=utf-8;base64,'));

      final roundTripped = ZenbaseBlob.fromBase64(dataUrl);
      expect(ZenbaseBlob.toText(roundTripped), equals('Bonjour Zenbase 🚀'));
    });
  });
}
