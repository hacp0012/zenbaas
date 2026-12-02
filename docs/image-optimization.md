# Optimisation & Transformation d'Images Serveur (Zenbase Storage)

Zenbase intègre un moteur de **compression, redimensionnement, mise à l'échelle et recadrage d'images côté serveur** avec mise en cache disque persistante par application. Tout le traitement est effectué côté serveur : vos applications Web, Mobile (Flutter/Dart) ou Node.js reçoivent directement une image allégée au bon format et aux bonnes dimensions.

---

## 1. Transformation à la demande par URL

Ajoutez simplement des paramètres de requête sur n'importe quelle URL de fichier image servie par Zenbase (`/storage/files/{id}/{filename}` ou `/storage/tenants/{app_id}/...`) :

```text
GET /storage/files/{file_id}/photo.jpg?w=400&h=400&fit=cover&q=80&format=auto
```

### Paramètres pris en charge

| Paramètre | Alias | Plage / Valeurs | Description |
| :--- | :--- | :--- | :--- |
| `w` | `width` | `16` à `2048` px | Largeur cible en pixels. |
| `h` | `height` | `16` à `2048` px | Hauteur cible en pixels. |
| `scale` | — | `0.1` à `1.0` | Facteur d'échelle relatif à la résolution originale (ex. `0.5` = 50 %). |
| `dpr` | — | `1.0` à `3.0` | Multiplicateur Retina (borné automatiquement à `max_dimension`). |
| `fit` | — | `inside` *(défaut)*, `cover`, `contain`, `fill` | Mode d'ajustement (`inside` conserve le ratio sans rogner ni agrandir ; `cover` recadre au centre en `w×h` exact). |
| `q` | `quality` | `10` à `95` *(défaut : `80`)* | Niveau de qualité de compression. |
| `format` | — | `auto`, `webp`, `jpeg`, `png`, `original` | `auto` négocie automatiquement **WebP** si le navigateur envoie `Accept: image/webp`. |
| `download` | — | `1` | Force le téléchargement en pièce jointe avec l'extension optimisée (ex. `.webp`). |

### Cache disque, ETag & garde-fous anti-abus

- **Cache disque isolé** : chaque variante est calculée une seule fois (protégée contre les accès concurrents par `Cache::lock`) dans `storage/app/image-cache/{app_id}/{file_id}/` puis servie avec `Cache-Control: public, max-age=31536000, immutable`, `ETag` (`304 Not Modified`) et `Vary: Accept` (en mode `format=auto`).
- **En-tête de diagnostic** : `X-Zenbase-Image-Transform` retourne `miss` (première génération), `hit` (servi depuis le cache disque), ou `bypass-*` (fichier non-image, limite atteinte ou driver PHP absent — l'original est toujours servi sans erreur 500).
- **Purge automatique** : la suppression d'un fichier dans Zenbase Storage supprime immédiatement ses variantes cachées. Vous pouvez aussi vider tout le cache depuis le Dashboard (**Fichiers / Stockage → Vider le cache d'images**).
- **Sécurité** : dimension maximale `2048 px`, plafond `25 MP` sur l'image source, `20` variantes max en cache par fichier et limitation à `60` nouvelles générations/minute par IP.

---

## 2. Utilisation dans les SDKs Officiels

### SDK JavaScript / TypeScript (`@hacp0012/zenbase-sdk`)

```ts
// 1. Générer une URL optimisée prête pour <img src={...} />
const avatarUrl = zb.storage.getImageUrl(file.id, {
  width: 300,
  height: 300,
  fit: 'cover',
  quality: 80,
  format: 'auto',
});

// 2. Réduire par échelle (50% de la résolution originale en WebP)
const halfUrl = zb.storage.getImageUrl(file.url, {
  scale: 0.5,
  quality: 75,
  format: 'webp',
});

// 3. Générer un attribut HTML responsive srcSet
const srcSet = zb.storage.getImageSrcSet(file.id, [320, 640, 960, 1280], {
  quality: 80,
  format: 'auto',
});

// 4. Télécharger directement le Blob déjà compressé par le serveur
const { data: blob, error } = await zb.storage.downloadImage(file.id, {
  width: 1080,
  quality: 75,
  format: 'webp',
});

// 5. Optionnel : compresser dès l'upload pour économiser le quota de stockage
const uploadRes = await zb.storage.upload('photos/banner.jpg', rawFile, {
  folder: '/banners',
  optimize: {
    maxWidth: 1920,
    quality: 82,
    format: 'webp',
  },
});
```

### SDK Dart / Flutter (`zenbase_sdk`)

```dart
// 1. URL optimisée directement utilisable dans Image.network() ou CachedNetworkImage
final thumbUrl = zb.storage.getImageUrl(
  file.id,
  width: 300,
  height: 300,
  fit: ZenbaseImageFit.cover,
  quality: 80,
  format: ZenbaseImageFormat.webp,
);

// 2. Télécharger les octets déjà compressés par le serveur
final res = await zb.storage.downloadImage(
  file.id,
  scale: 0.5,
  quality: 75,
  format: ZenbaseImageFormat.webp,
);

// 3. Compression facultative dès l'upload
final uploaded = await zb.storage.uploadBytes(
  path: 'avatars/me.jpg',
  bytes: rawBytes,
  optimize: const ZenbaseImageOptions(
    width: 1200,
    quality: 80,
    format: ZenbaseImageFormat.webp,
  ),
);
```

### Web Functions (JavaScript & PHP)

```js
// Web Function JavaScript (Node.js)
const thumbUrl = await context.storage.getImageUrl(fileId, {
  width: 400,
  height: 400,
  fit: 'cover',
  format: 'webp',
});
```

```php
// Web Function PHP 8.5
$thumbUrl = $context->storage->getImageUrl($fileId, [
    'width' => 400,
    'height' => 400,
    'fit' => 'cover',
    'format' => 'webp',
]);
```

---

## 3. Configuration du serveur PHP (Production & Local)

Le moteur sélectionne automatiquement le meilleur driver disponible (`ZENBASE_IMAGES_DRIVER=auto`) :
1. **`ext-imagick`** *(recommandé en production Linux)* : `sudo apt install php8.5-imagick`
2. **`ext-gd`** *(natif léger)* : `sudo apt install php8.5-gd` (ou décommenter `extension=gd` dans `php.ini` sous XAMPP Windows)
3. **Fallback gracieux** : si aucune extension n'est activée, Zenbase sert l'image originale sans erreur (`X-Zenbase-Image-Transform: bypass-no-driver`).
