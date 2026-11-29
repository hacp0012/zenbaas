import 'package:zenbase_sdk/zenbase_sdk.dart';

Future<void> main() async {
  final zb = Zenbase(
    const ZenbaseConfig(
      endpoint: 'http://localhost:8000',
      apiKey: 'zb_pub_replace_with_your_public_key',
    ),
  );

  // 1. Insert a document into a NoSQL collection
  final created = await zb.collection('todos').create({
    'title': 'Connect Flutter app to Zenbase',
    'completed': false,
    'priority': 'high',
  });

  if (created.isSuccess) {
    print('Created todo: ${created.data?.id} -> ${created.data?['title']}');
  } else {
    print('Error creating todo: ${created.error}');
  }

  // 2. Query with SQLite JSON1 filters
  final todos = await zb
      .collection('todos')
      .whereEquals('completed', false)
      .orderBy('created_at', direction: ZenbaseSortDirection.desc)
      .limit(10)
      .get();

  print('Pending todos: ${todos.data?.length ?? 0}');

  // 3. Sign in with email & password
  final session = await zb.auth.signInWithPassword(
    email: 'user@example.com',
    password: 'secret123',
  );
  print('Authenticated: ${session.isAuthenticated}');

  // 4. Invoke a serverless PHP Web Function
  final fnResult = await zb.functions.invoke<Map<String, dynamic>>(
    'send-welcome-email',
    payload: {'name': 'Alex'},
    parser: (raw) => Map<String, dynamic>.from(raw as Map),
  );
  print(
      'Function output: ${fnResult.data} (${fnResult.meta?['duration_ms']} ms)');

  await zb.dispose();
}
