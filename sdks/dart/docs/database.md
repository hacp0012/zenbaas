# Base de données NoSQL — `zenbase_sdk`

Le module `zb.database` (et le raccourci `zb.collection(name)`) interagit avec la base SQLite JSON1 isolée de votre application.

## Opérations CRUD

```dart
// Créer un document
final created = await zb.collection('products').create({
  'name': 'Casque Bluetooth Pro',
  'price': 79.99,
  'inStock': true,
  'tags': ['audio', 'wireless'],
});

final id = created.requireData().id;

// Lire un document par ID
final found = await zb.collection('products').find(id);
print(found.data?['name']);

// Mise à jour partielle (fusion des clés JSON)
await zb.collection('products').update(id, {'price': 69.99});

// Remplacement intégral
await zb.collection('products').replace(id, {
  'name': 'Casque Bluetooth Pro v2',
  'price': 89.99,
  'inStock': true,
});

// Upsert (met à jour ou crée avec cet identifiant exact)
await zb.collection('products').upsert('sku-100', {
  'name': 'Clavier Mécanique',
  'price': 129.0,
});

// Supprimer
await zb.collection('products').delete(id);
```

## Requêtes filtrées, tri & pagination

```dart
// Requêtes chaînées
final items = await zb
    .collection('products')
    .where('price', ZenbaseFilterOperator.gte, 50)
    .whereEquals('inStock', true)
    .whereIn('category', ['audio', 'peripherals'])
    .whereContains('name', 'Pro')
    .orderBy('price', direction: ZenbaseSortDirection.desc)
    .limit(20)
    .offset(0)
    .get();

// Premier élément, comptage et existence
final firstDoc = await zb.collection('products').whereEquals('inStock', true).first();
final total = await zb.collection('products').whereEquals('inStock', true).count();
final exists = await zb.collection('products').exists('sku-100');

// Pagination serveur avec recherche plein texte
final page = await zb.collection('products').paginate(
  page: 1,
  perPage: 25,
  search: 'Bluetooth',
  orderBy: 'created_at',
  direction: ZenbaseSortDirection.desc,
);

if (page.isSuccess) {
  final result = page.data!;
  print('Page ${result.page}/${result.lastPage} (${result.total} résultats)');
}
```

## Gestion des collections & schémas optionnels

```dart
final collections = await zb.database.listCollections();

await zb.database.createCollection(
  'invoices',
  schema: const ZenbaseCollectionSchema(
    strict: true,
    fields: [
      ZenbaseSchemaField(name: 'number', type: ZenbaseFieldType.string, required: true),
      ZenbaseSchemaField(name: 'amount', type: ZenbaseFieldType.number, required: true),
      ZenbaseSchemaField(name: 'paid', type: ZenbaseFieldType.boolean, defaultValue: false),
    ],
  ),
);

// Modifier ou supprimer un schéma (passer null pour repasser en schema-less)
await zb.collection('invoices').setSchema(null);
```

## Champs binaires `ZenbaseBlob`

```dart
final blob = ZenbaseBlob.fromText('Contrat signé', name: 'contrat.txt');

final saved = await zb.collection('archives').create({
  'reference': 'CTR-2026-001',
  'attachment': blob,
});

final rawAttachment = saved.data?['attachment'];
if (ZenbaseBlob.isBlob(rawAttachment)) {
  final bytes = ZenbaseBlob.toBytes(rawAttachment!);
  final text = ZenbaseBlob.toText(rawAttachment);
  print('${bytes.length} octets : $text');
}
```
