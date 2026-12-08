# Stockage de fichiers — `zenbase_sdk`

Le module `zb.storage` gère les fichiers isolés par application (`tenants/{app_id}/`) en s'appuyant uniquement sur des octets (`List<int>` / `Uint8List`), ce qui garantit une compatibilité identique sur **Flutter Mobile, Desktop, Web et Dart CLI**.

## Téléverser un fichier (`uploadBytes` / `uploadText`)

```dart
// Depuis des octets (ex. image_picker, file_picker, Uint8List)
final uploaded = await zb.storage.uploadBytes(
  path: 'avatars/profile.png',
  bytes: imageBytes,
  folder: '/avatars',
  mimeType: 'image/png',
);

if (uploaded.isSuccess) {
  print('URL publique : ${uploaded.url}');
  print('ID fichier : ${uploaded.data?.id}');
} else if (uploaded.statusCode == 413) {
  print('Quota de stockage dépassé : ${uploaded.error}');
}

// Upload rapide de contenu texte UTF-8
await zb.storage.uploadText(
  path: 'notes/readme.txt',
  content: 'Bonjour depuis Flutter !',
  folder: '/notes',
);
```

## Lister, consulter le quota & télécharger

```dart
// Lister les fichiers d'un dossier logique
final files = await zb.storage.list(folder: '/avatars');

// Suivre l'utilisation et le quota du compte
final usage = await zb.storage.getUsage();
print('Utilisé : ${usage.data?.appBytes} octets / Quota : ${usage.data?.maxStorageMb} Mo');

// Construire les URLs publiques / téléchargement
final publicUrl = zb.storage.getPublicUrl(fileId);
final downloadUrl = zb.storage.getDownloadUrl(fileId);

// Télécharger les octets bruts (Uint8List)
final downloaded = await zb.storage.download(fileId);
if (downloaded.isSuccess) {
  final Uint8List bytes = downloaded.data!;
  print('Téléchargé : ${bytes.length} octets');
}
```

## Supprimer un ou plusieurs fichiers

```dart
await zb.storage.delete(fileId);

final batch = await zb.storage.deleteMany(['file-id-1', 'file-id-2']);
print('Supprimés : ${batch.data?.deleted.length}, échecs : ${batch.data?.failed.length}');
```
